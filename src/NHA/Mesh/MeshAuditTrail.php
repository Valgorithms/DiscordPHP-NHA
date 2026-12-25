<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-NHA project.
 *
 * Copyright (c) 2025-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace NHA\Mesh;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Security\Audit\SignedAuditLog;
use Valgorithms\Rigmesh\Security\DeviceIdentity;

/**
 * Fail-soft Ed25519-signed, SHA-256 hash-chained audit trail backed by rigmesh-security.
 *
 * Persists an Ed25519 identity atomically (refusing symlinks) and appends sanitized
 * receipts for operator commands, mesh operations, and autoplay lifecycle events.
 */
final class MeshAuditTrail
{
    private function __construct(
        private readonly string $logPath,
        private readonly string $identityPath,
        private readonly ?DeviceIdentity $identity,
        private readonly ?SignedAuditLog $auditLog,
        private readonly ?LoggerInterface $logger,
        private readonly ?string $initError,
    ) {}

    public static function create(
        string $logPath,
        string $identityPath,
        ?LoggerInterface $logger = null,
    ): self {
        try {
            self::assertNotSymlink($identityPath, 'Identity file');
            self::assertNotSymlink($logPath, 'Audit log');

            if (is_file($identityPath)) {
                $identity = DeviceIdentity::loadFromFile($identityPath);
            } else {
                $identity = DeviceIdentity::generate();
                $identity->saveToFile($identityPath);
            }

            $auditLog = new SignedAuditLog($logPath, $identity);

            return new self($logPath, $identityPath, $identity, $auditLog, $logger, null);
        } catch (Throwable $e) {
            $err = PrivacySanitizer::sanitizeString($e->getMessage());
            $logger?->warning('[rigmesh] signed audit trail unavailable: ' . $err);

            return new self($logPath, $identityPath, null, null, $logger, $err);
        }
    }

    public function isAvailable(): bool
    {
        return $this->auditLog !== null && $this->identity !== null;
    }

    public function logPath(): string
    {
        return $this->logPath;
    }

    public function identityPath(): string
    {
        return $this->identityPath;
    }

    public function peerId(): ?string
    {
        return $this->identity?->peerId;
    }

    public function publicKeyB64(): ?string
    {
        return $this->identity !== null ? base64_encode($this->identity->publicKey) : null;
    }

    public function initError(): ?string
    {
        return $this->initError;
    }

    /**
     * Append a sanitized, signed receipt. Never throws so bot/autoplay flows keep working if disk fails.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @return array<string, mixed>|null
     */
    public function record(
        string $actorId,
        string $op,
        string $scope,
        string $outcome,
        array $metadata = [],
        ?int $timestampUnix = null,
        string $actorPrefix = 'discord',
    ): ?array {
        if ($this->auditLog === null) {
            return null;
        }

        try {
            $prefix = trim($actorPrefix) !== '' ? trim($actorPrefix) : 'nha';
            $cleanActor = PrivacySanitizer::sanitizeString(trim($actorId));
            $actor = $cleanActor !== '' ? "{$prefix}:{$cleanActor}" : "{$prefix}:system";
            $safeMeta = PrivacySanitizer::sanitizeArray($metadata);

            return $this->auditLog->append(
                actorPeerId: $actor,
                op: $op,
                scope: $scope,
                outcome: $outcome,
                metadata: $safeMeta,
                timestampUnix: $timestampUnix,
            );
        } catch (Throwable $e) {
            $this->logger?->warning('[rigmesh] audit append failed: ' . PrivacySanitizer::sanitizeString($e->getMessage()));

            return null;
        }
    }

    /**
     * Verify chain sequence, SHA-256 hashes, and Ed25519 signatures against this identity key.
     *
     * @return array{ok: bool, entries_verified: int, head_hash: string, signer_peer_id: ?string, provenance: string, error?: string, failed_seq?: int}
     */
    public function verify(): array
    {
        if ($this->identity === null || $this->auditLog === null) {
            return [
                'ok' => false,
                'entries_verified' => 0,
                'head_hash' => SignedAuditLog::GENESIS_HASH,
                'signer_peer_id' => null,
                'provenance' => Provenance::Measured->value,
                'error' => $this->initError ?? 'Signed audit trail is unavailable.',
            ];
        }

        clearstatcache(true, $this->logPath);
        if (is_link($this->logPath)) {
            return [
                'ok' => false,
                'entries_verified' => 0,
                'head_hash' => SignedAuditLog::GENESIS_HASH,
                'signer_peer_id' => $this->identity->peerId,
                'provenance' => Provenance::Measured->value,
                'error' => 'Audit log target must not be a symlink.',
            ];
        }

        if (! is_file($this->logPath)) {
            return [
                'ok' => true,
                'entries_verified' => 0,
                'head_hash' => SignedAuditLog::GENESIS_HASH,
                'signer_peer_id' => $this->identity->peerId,
                'provenance' => Provenance::Measured->value,
            ];
        }

        $result = SignedAuditLog::verify($this->logPath, base64_encode($this->identity->publicKey));
        $result['signer_peer_id'] = $this->identity->peerId;
        $result['provenance'] = Provenance::Measured->value;

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $verification = $this->verify();

        return [
            'available' => $this->isAvailable(),
            'ok' => $verification['ok'],
            'signer_peer_id' => $verification['signer_peer_id'],
            'entries_verified' => $verification['entries_verified'],
            'head_hash_short' => substr($verification['head_hash'], 0, 16),
            'provenance' => $verification['provenance'],
            'error' => $verification['error'] ?? null,
        ];
    }

    private static function assertNotSymlink(string $path, string $label): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new RuntimeException("{$label} path is invalid.");
        }
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException("{$label} path must not be a symlink.");
        }
    }
}
