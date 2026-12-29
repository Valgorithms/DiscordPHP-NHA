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

/**
 * Immutable Rigmesh integration settings loaded from environment variables
 * (`RIGMESH_*`) with optional array overrides.
 */
final readonly class MeshConfig
{
    public const int MIN_RAM_MB = 16;
    public const int MAX_RAM_MB = 4096;
    public const int DEFAULT_RAM_MB = 128;
    public const float MIN_TIMEOUT_SECONDS = 0.2;
    public const float MAX_TIMEOUT_SECONDS = 15.0;
    public const float DEFAULT_TIMEOUT_SECONDS = 3.0;
    public const string DEFAULT_PEER_ID = 'nha-bot';
    public const string DEFAULT_AUTOPLAY_PEER_ID = 'nha-autoplay';

    public function __construct(
        public bool $enabled = true,
        public string $stateDir = '',
        public bool $ramCache = true,
        public int $ramMb = self::DEFAULT_RAM_MB,
        public ?string $ramSpillDir = null,
        public ?string $auditLogPath = null,
        public ?string $identityPath = null,
        public ?string $backupDir = null,
        public int $shardId = 0,
        public int $shardCount = 1,
        public string $peerId = self::DEFAULT_PEER_ID,
        public float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {}

    /**
     * Build settings from optional config data overlaid with `RIGMESH_*` env vars.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $env
     */
    public static function fromArray(
        array $data,
        array $env,
        string $defaultPeerId = self::DEFAULT_PEER_ID,
        bool $defaultRamCache = true,
    ): self {
        $enabled = self::parseBool($env['RIGMESH_ENABLED'] ?? $data['enabled'] ?? true, true);
        $stateDirRaw = self::firstNonEmptyString([
            $env['RIGMESH_IPC_STATE'] ?? null,
            $env['RIGMESH_STATE_DIR'] ?? null,
            $data['state_dir'] ?? null,
        ]);
        $stateDir = $stateDirRaw ?? self::defaultStateDir($env);

        $ramCache = self::parseBool($env['RIGMESH_RAM_CACHE'] ?? $data['ram_cache'] ?? $defaultRamCache, $defaultRamCache);
        $ramMbRaw = $env['RIGMESH_RAM_MB'] ?? $data['ram_mb'] ?? self::DEFAULT_RAM_MB;
        $ramMb = self::clampInt($ramMbRaw, self::MIN_RAM_MB, self::MAX_RAM_MB, self::DEFAULT_RAM_MB);

        $ramSpillDir = self::firstNonEmptyString([
            $env['RIGMESH_RAM_SPILL_DIR'] ?? null,
            $data['ram_spill_dir'] ?? null,
        ]);
        $auditLogPath = self::firstNonEmptyString([
            $env['RIGMESH_AUDIT_LOG_PATH'] ?? null,
            $data['audit_log_path'] ?? null,
        ]);
        $identityPath = self::firstNonEmptyString([
            $env['RIGMESH_IDENTITY_PATH'] ?? null,
            $data['identity_path'] ?? null,
        ]);
        $backupDir = self::firstNonEmptyString([
            $env['RIGMESH_BACKUP_DIR'] ?? null,
            $data['backup_dir'] ?? null,
        ]);

        $shardCount = self::clampInt($env['RIGMESH_SHARD_COUNT'] ?? $data['shard_count'] ?? 1, 1, 4096, 1);
        $shardId = self::clampInt($env['RIGMESH_SHARD_ID'] ?? $data['shard_id'] ?? 0, 0, $shardCount - 1, 0);

        $fallbackPeer = self::sanitisePeerId($defaultPeerId, self::DEFAULT_PEER_ID);
        $peerRaw = self::firstNonEmptyString([
            $env['RIGMESH_PEER_ID'] ?? null,
            $data['peer_id'] ?? null,
        ]) ?? $fallbackPeer;
        $peerId = self::sanitisePeerId($peerRaw, $fallbackPeer);

        $timeoutRaw = $env['RIGMESH_TIMEOUT_SECONDS'] ?? $data['timeout_seconds'] ?? self::DEFAULT_TIMEOUT_SECONDS;
        $timeoutSeconds = self::clampFloat(
            $timeoutRaw,
            self::MIN_TIMEOUT_SECONDS,
            self::MAX_TIMEOUT_SECONDS,
            self::DEFAULT_TIMEOUT_SECONDS,
        );

        return new self(
            enabled: $enabled,
            stateDir: $stateDir,
            ramCache: $ramCache,
            ramMb: $ramMb,
            ramSpillDir: $ramSpillDir,
            auditLogPath: $auditLogPath,
            identityPath: $identityPath,
            backupDir: $backupDir,
            shardId: $shardId,
            shardCount: $shardCount,
            peerId: $peerId,
            timeoutSeconds: $timeoutSeconds,
        );
    }

    /**
     * Convenience wrapper for entry points reading solely from environment variables.
     *
     * @param array<string, mixed> $env
     */
    public static function fromEnv(
        array $env,
        string $defaultPeerId = self::DEFAULT_PEER_ID,
        bool $defaultRamCache = true,
    ): self {
        return self::fromArray([], $env, $defaultPeerId, $defaultRamCache);
    }

    /**
     * Resolve the platform-default Rigmesh state directory without hardcoding machine paths.
     *
     * @param array<string, mixed> $env
     */
    public static function defaultStateDir(array $env): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $localAppData = self::firstNonEmptyString([$env['LOCALAPPDATA'] ?? null]);
            if ($localAppData !== null) {
                return rtrim($localAppData, "\\/") . DIRECTORY_SEPARATOR . 'Rigmesh' . DIRECTORY_SEPARATOR . 'state';
            }
            $userProfile = self::firstNonEmptyString([$env['USERPROFILE'] ?? null]);
            if ($userProfile !== null) {
                return rtrim($userProfile, "\\/") . DIRECTORY_SEPARATOR . '.rigmesh' . DIRECTORY_SEPARATOR . 'state';
            }
        } else {
            $xdgConfig = self::firstNonEmptyString([$env['XDG_CONFIG_HOME'] ?? null]);
            if ($xdgConfig !== null) {
                return rtrim($xdgConfig, "\\/") . '/rigmesh/state';
            }
            $home = self::firstNonEmptyString([$env['HOME'] ?? null]);
            if ($home !== null) {
                return rtrim($home, "\\/") . '/.config/rigmesh/state';
            }
        }

        return '';
    }

    /**
     * Return a sanitized summary safe for logs and Discord responses (omits filesystem paths).
     *
     * @return array<string, scalar>
     */
    public function toSanitizedArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'state_dir_configured' => $this->stateDir !== '',
            'ram_cache' => $this->ramCache,
            'ram_mb' => $this->ramMb,
            'shard_id' => $this->shardId,
            'shard_count' => $this->shardCount,
            'peer_id' => $this->peerId,
            'timeout_seconds' => $this->timeoutSeconds,
        ];
    }

    private static function parseBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $parsed = filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            return $parsed ?? $default;
        }

        return $default;
    }

    private static function clampInt(mixed $value, int $min, int $max, int $default): int
    {
        if (is_int($value)) {
            $n = $value;
        } elseif (is_string($value) && preg_match('/^-?\d+$/D', trim($value)) === 1) {
            $n = (int) trim($value);
        } elseif (is_float($value) && is_finite($value)) {
            $n = (int) $value;
        } else {
            return $default;
        }

        return $min <= $max ? clamp($n, $min, $max) : max($min, min($max, $n));
    }

    private static function clampFloat(mixed $value, float $min, float $max, float $default): float
    {
        if (is_int($value) || is_float($value)) {
            $f = (float) $value;
        } elseif (is_string($value) && is_numeric(trim($value))) {
            $f = (float) trim($value);
        } else {
            return $default;
        }

        if (! is_finite($f)) {
            return $default;
        }

        return $min <= $max ? clamp($f, $min, $max) : max($min, min($max, $f));
    }

    /**
     * @param list<mixed> $candidates
     */
    private static function firstNonEmptyString(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate)) {
                $trimmed = trim($candidate);
                if ($trimmed !== '' && ! str_contains($trimmed, "\0")) {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    private static function sanitisePeerId(string $candidate, string $fallback): string
    {
        if (
            preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $candidate) === 1
            && $candidate !== '.'
            && ! str_contains($candidate, '..')
            && filter_var($candidate, FILTER_VALIDATE_IP) === false
        ) {
            return $candidate;
        }

        return $fallback;
    }
}
