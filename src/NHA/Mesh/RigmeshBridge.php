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

use Closure;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use Throwable;
use Valgorithms\Rigmesh\Client\Discovery\IpcDiscovery;
use Valgorithms\Rigmesh\Client\Discovery\IpcEndpoint;
use Valgorithms\Rigmesh\Client\Protocol\Rm01Frame;
use Valgorithms\Rigmesh\Client\RigmeshIpcClient;
use Valgorithms\Rigmesh\Client\Sanitizer\PrivacyRedactor;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;

use function React\Promise\resolve;

/**
 * Fail-soft DiscordPHP-NHA wrapper around `valgorithms/rigmesh-client-php`.
 *
 * Delegates RM01 framing, loopback-only `rigmesh.ipc.v1` discovery, symlink checks,
 * and async TCP transport to {@see RigmeshIpcClient} while preserving NHA's
 * normalized array responses, secret scrubbing, and injected mock transport contract.
 */
final class RigmeshBridge
{
    public const string IPC_SCHEMA = IpcEndpoint::SCHEMA;
    public const string INFO_FILE = IpcDiscovery::INFO_FILE;
    public const string LOOPBACK = IpcEndpoint::LOOPBACK_HOST;

    private readonly LoopInterface $loop;
    /** @var (Closure(string, array<string, mixed>, string): mixed)|null */
    private readonly ?Closure $transport;

    /**
     * @param (callable(string, array<string, mixed>, string): mixed)|null $transport Optional mock transport for offline tests.
     */
    public function __construct(
        private readonly string $stateDir,
        private readonly float $timeoutSeconds = MeshConfig::DEFAULT_TIMEOUT_SECONDS,
        ?LoopInterface $loop = null,
        ?callable $transport = null,
    ) {
        $this->loop = $loop ?? Loop::get();
        $this->transport = $transport !== null ? $transport(...) : null;
    }

    public function stateDir(): string
    {
        return $this->stateDir;
    }

    public function isConfigured(): bool
    {
        return $this->transport !== null || $this->stateDir !== '';
    }

    public function probeAvailable(): bool
    {
        if ($this->transport !== null) {
            return true;
        }

        return $this->discoverEndpoint() !== null;
    }

    /**
     * Scrub known secret values plus common token patterns from diagnostic strings.
     *
     * @param list<string> $extraSecrets
     */
    public static function scrubSecrets(string $message, array $extraSecrets = []): string
    {
        foreach ($extraSecrets as $secret) {
            if ($secret !== '') {
                $message = str_replace($secret, '[REDACTED_TOKEN]', $message);
            }
        }

        return PrivacyRedactor::sanitizeString($message);
    }

    /**
     * Send an RM01 request to the local Rigmesh daemon and resolve with a normalized array.
     *
     * @param array<string, mixed> $header
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function request(string $op, array $header = [], string $payload = ''): PromiseInterface
    {
        if ($op === '' || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $op) !== 1) {
            return resolve([
                'ok' => false,
                'offline' => false,
                'op' => PrivacyRedactor::sanitizeString($op),
                'error' => 'Invalid IPC operation name.',
                'provenance' => Provenance::Measured->value,
            ]);
        }

        if ($this->transport !== null) {
            return $this->dispatchInjected($op, $header, $payload);
        }

        $endpoint = $this->discoverEndpoint();
        if ($endpoint === null) {
            return resolve([
                'ok' => false,
                'offline' => true,
                'op' => $op,
                'error' => 'Local Rigmesh daemon IPC endpoint not found (ipc.json/token unavailable or unsafe).',
                'provenance' => Provenance::Untested->value,
            ]);
        }

        $requestHeader = $header;
        unset($requestHeader['token']);

        $timeout = max(MeshConfig::MIN_TIMEOUT_SECONDS, min(MeshConfig::MAX_TIMEOUT_SECONDS, $this->timeoutSeconds));
        $client = new RigmeshIpcClient($endpoint, $this->loop, timeoutSeconds: $timeout);
        $token = $endpoint->token;

        return $client->request($op, $requestHeader, $payload, $timeout)->then(
            fn(Rm01Frame $reply): array => $this->normalizeFrame($op, $reply, $token),
            static function (Throwable $e) use ($op, $token): array {
                $message = $e->getMessage();

                return [
                    'ok' => false,
                    'offline' => ! str_contains($message, 'RM01'),
                    'op' => $op,
                    'error' => self::scrubSecrets($message, [$token]),
                    'provenance' => Provenance::Measured->value,
                ];
            },
        );
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function status(): PromiseInterface
    {
        return $this->request('status');
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function metrics(?string $peer = null): PromiseInterface
    {
        $header = [];
        if ($peer !== null && $peer !== '') {
            $header['peer'] = $peer;
        }

        return $this->request('metrics', $header);
    }

    /**
     * Request peer list if the daemon registers a `peers` IPC op; otherwise fall back to `status`.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function peers(): PromiseInterface
    {
        return $this->request('peers')->then(function (array $reply): PromiseInterface|array {
            if (($reply['ok'] ?? false) === true || ($reply['offline'] ?? false) === true) {
                return $reply;
            }
            $err = strtolower((string) ($reply['error'] ?? ''));
            if (str_contains($err, 'unknown op')) {
                return $this->status()->then(static function (array $status): array {
                    if (($status['ok'] ?? false) !== true) {
                        return $status;
                    }

                    return [
                        'ok' => true,
                        'op' => 'peers',
                        'peers' => [],
                        'peer_id' => $status['peer_id'] ?? null,
                        'network_exposed' => $status['network_exposed'] ?? null,
                        'note' => 'Daemon does not expose a dedicated peers IPC op; showing local node summary.',
                        'provenance' => $status['provenance'] ?? Provenance::Measured->value,
                    ];
                });
            }

            return $reply;
        });
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function inventory(): PromiseInterface
    {
        return $this->request('inventory');
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function doctor(): PromiseInterface
    {
        return $this->request('doctor');
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function capabilities(): PromiseInterface
    {
        return $this->request('capabilities');
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function ramPool(): PromiseInterface
    {
        return $this->request('ram-pool');
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function storageShares(): PromiseInterface
    {
        return $this->request('storage-shares');
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function storagePool(): PromiseInterface
    {
        return $this->request('storage-pool');
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function updateCheck(): PromiseInterface
    {
        return $this->request('update-check');
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function jobSubmit(string $workloadId, array $params = [], ?string $jobId = null, ?int $timeoutSeconds = null): PromiseInterface
    {
        $header = [
            'workload_id' => $workloadId,
            'params' => $params,
        ];
        if ($jobId !== null && $jobId !== '') {
            $header['job_id'] = $jobId;
        }
        if ($timeoutSeconds !== null && $timeoutSeconds > 0) {
            $header['timeout_seconds'] = $timeoutSeconds;
        }

        return $this->request('job.submit', $header);
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function jobStatus(?string $jobId = null, ?string $state = null, int $limit = 20): PromiseInterface
    {
        $header = ['limit' => max(1, min(100, $limit))];
        if ($jobId !== null && $jobId !== '') {
            $header['job_id'] = $jobId;
        }
        if ($state !== null && $state !== '') {
            $header['state'] = $state;
        }

        return $this->request('job.status', $header);
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function jobLogs(string $jobId, int $limit = 50, int $offset = 0): PromiseInterface
    {
        return $this->request('job.logs', [
            'job_id' => $jobId,
            'limit' => max(1, min(200, $limit)),
            'offset' => max(0, $offset),
        ]);
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function jobCancel(string $jobId): PromiseInterface
    {
        return $this->request('job.cancel', ['job_id' => $jobId]);
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function bsmSnapshot(): PromiseInterface
    {
        return $this->request('bsm.snapshot');
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function bsmAction(string $action, array $params = []): PromiseInterface
    {
        return $this->request('bsm.action', ['action' => $action, 'params' => $params]);
    }

    private function discoverEndpoint(): ?IpcEndpoint
    {
        if ($this->stateDir === '' || str_contains($this->stateDir, "\0")) {
            return null;
        }

        clearstatcache(true);

        try {
            return IpcDiscovery::tryDiscover($this->stateDir);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $header
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    private function dispatchInjected(string $op, array $header, string $payload): PromiseInterface
    {
        $cleanHeader = $header;
        unset($cleanHeader['token']);

        try {
            $raw = ($this->transport)($op, $cleanHeader, $payload);
        } catch (Throwable $e) {
            return resolve([
                'ok' => false,
                'offline' => true,
                'op' => $op,
                'error' => PrivacyRedactor::sanitizeString($e->getMessage()),
                'provenance' => Provenance::Simulated->value,
            ]);
        }

        if ($raw instanceof PromiseInterface) {
            return $raw->then(
                fn(mixed $value): array => $this->normalizeInjected($op, $value),
                static fn(Throwable $e): array => [
                    'ok' => false,
                    'offline' => true,
                    'op' => $op,
                    'error' => PrivacyRedactor::sanitizeString($e->getMessage()),
                    'provenance' => Provenance::Simulated->value,
                ],
            );
        }

        return resolve($this->normalizeInjected($op, $raw));
    }

    /** @return array<string, mixed> */
    private function normalizeInjected(string $op, mixed $value): array
    {
        if ($value instanceof Rm01Frame || $value instanceof Frame) {
            return $this->normalizeFrame($op, $value, '');
        }
        if (is_array($value)) {
            unset($value['token']);
            $hasError = isset($value['error']) && $value['error'] !== '';
            $ok = ($value['ok'] ?? ! $hasError) === true;

            return array_merge(
                ['ok' => $ok, 'offline' => false, 'op' => $op],
                PrivacyRedactor::sanitizeArray($value),
            );
        }

        return [
            'ok' => false,
            'offline' => false,
            'op' => $op,
            'error' => 'Invalid IPC transport reply.',
            'provenance' => Provenance::Simulated->value,
        ];
    }

    /** @return array<string, mixed> */
    private function normalizeFrame(string $op, Rm01Frame|Frame $frame, string $token): array
    {
        $header = $frame->header;
        unset($header['token']);

        if (isset($header['error'])) {
            $err = is_string($header['error']) ? $header['error'] : 'IPC error.';

            return [
                'ok' => false,
                'offline' => false,
                'op' => $op,
                'error' => self::scrubSecrets($err, [$token]),
                'provenance' => Provenance::Measured->value,
            ];
        }

        $scrubbed = self::scrubValue($header, $token);
        $sanitized = PrivacyRedactor::sanitizeArray(is_array($scrubbed) ? $scrubbed : []);
        $sanitized['ok'] = ($sanitized['ok'] ?? true) === true;
        $sanitized['offline'] = false;
        $sanitized['op'] = $op;
        if ($frame->payload !== '') {
            $sanitized['payload_bytes'] = strlen($frame->payload);
        }

        return $sanitized;
    }

    private static function scrubValue(mixed $value, string $token): mixed
    {
        if (is_string($value)) {
            return $token !== '' ? str_replace($token, '[REDACTED_TOKEN]', $value) : $value;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::scrubValue($v, $token);
            }

            return $out;
        }

        return $value;
    }
}
