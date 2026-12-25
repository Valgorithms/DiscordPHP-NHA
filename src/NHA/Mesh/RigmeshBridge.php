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
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Protocol\Framing\FrameCodec;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\resolve;

/**
 * Async loopback-only (127.0.0.1) RM01 IPC client for talking to a local Rigmesh daemon.
 *
 * Reads `<stateDir>/ipc.json` (`rigmesh.ipc.v1`) and its sibling token file, refusing
 * symlinks and non-loopback targets. Never logs or returns the IPC auth token.
 */
final class RigmeshBridge
{
    public const string IPC_SCHEMA = 'rigmesh.ipc.v1';
    public const string INFO_FILE = 'ipc.json';
    public const string LOOPBACK = '127.0.0.1';

    private readonly LoopInterface $loop;
    private readonly FrameCodec $codec;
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
        $this->codec = new FrameCodec();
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

        return $this->readDiscovery() !== null;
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

        return PrivacySanitizer::sanitizeString($message);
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
                'op' => PrivacySanitizer::sanitizeString($op),
                'error' => 'Invalid IPC operation name.',
                'provenance' => Provenance::Measured->value,
            ]);
        }

        if ($this->transport !== null) {
            return $this->dispatchInjected($op, $header, $payload);
        }

        $discovery = $this->readDiscovery();
        if ($discovery === null) {
            return resolve([
                'ok' => false,
                'offline' => true,
                'op' => $op,
                'error' => 'Local Rigmesh daemon IPC endpoint not found (ipc.json/token unavailable or unsafe).',
                'provenance' => Provenance::Untested->value,
            ]);
        }

        $token = $discovery['token'];
        $port = $discovery['port'];

        $requestHeader = $header;
        unset($requestHeader['token']);
        $requestHeader['op'] = $op;
        $requestHeader['token'] = $token;

        try {
            $encoded = $this->codec->encode(new Frame($requestHeader, $payload));
        } catch (Throwable $e) {
            return resolve([
                'ok' => false,
                'offline' => false,
                'op' => $op,
                'error' => self::scrubSecrets($e->getMessage(), [$token]),
                'provenance' => Provenance::Measured->value,
            ]);
        }

        /** @var Deferred<array<string, mixed>> $deferred */
        $deferred = new Deferred();
        $settled = false;
        /** @var TimerInterface|null $timer */
        $timer = null;
        /** @var ConnectionInterface|null $activeConn */
        $activeConn = null;

        $settle = function (array $result) use (&$settled, &$timer, &$activeConn, $deferred): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
                $timer = null;
            }
            if ($activeConn !== null) {
                $activeConn->close();
                $activeConn = null;
            }
            $deferred->resolve($result);
        };

        $timeout = max(MeshConfig::MIN_TIMEOUT_SECONDS, min(MeshConfig::MAX_TIMEOUT_SECONDS, $this->timeoutSeconds));
        $connector = new Connector([
            'dns' => false,
            'tls' => false,
            'unix' => false,
            'timeout' => $timeout,
        ], $this->loop);

        $connectPromise = $connector->connect('tcp://' . self::LOOPBACK . ':' . $port);

        $timer = $this->loop->addTimer($timeout, static function () use (&$connectPromise, $settle, $op): void {
            if (method_exists($connectPromise, 'cancel')) {
                $connectPromise->cancel();
            }
            $settle([
                'ok' => false,
                'offline' => true,
                'op' => $op,
                'error' => 'Local Rigmesh IPC request timed out.',
                'provenance' => Provenance::Measured->value,
            ]);
        });

        $connectPromise->then(
            function (ConnectionInterface $conn) use (&$settled, &$activeConn, $encoded, $settle, $op, $token): void {
                if ($settled) {
                    $conn->close();

                    return;
                }
                $activeConn = $conn;
                $buffer = '';

                $conn->on('data', function (string $chunk) use (&$buffer, $settle, $op, $token): void {
                    $buffer .= $chunk;
                    try {
                        $frames = $this->codec->drain($buffer);
                    } catch (Throwable $e) {
                        $settle([
                            'ok' => false,
                            'offline' => false,
                            'op' => $op,
                            'error' => 'Malformed RM01 IPC reply: ' . self::scrubSecrets($e->getMessage(), [$token]),
                            'provenance' => Provenance::Measured->value,
                        ]);

                        return;
                    }
                    if ($frames === []) {
                        return;
                    }
                    $settle($this->normalizeFrame($op, $frames[0], $token));
                });

                $conn->on('error', static function (Throwable $e) use ($settle, $op, $token): void {
                    $settle([
                        'ok' => false,
                        'offline' => true,
                        'op' => $op,
                        'error' => self::scrubSecrets($e->getMessage(), [$token]),
                        'provenance' => Provenance::Measured->value,
                    ]);
                });

                $conn->on('close', static function () use ($settle, $op): void {
                    $settle([
                        'ok' => false,
                        'offline' => true,
                        'op' => $op,
                        'error' => 'Local Rigmesh IPC connection closed before replying.',
                        'provenance' => Provenance::Measured->value,
                    ]);
                });

                $conn->write($encoded);
            },
            static function (Throwable $e) use ($settle, $op, $token): void {
                $settle([
                    'ok' => false,
                    'offline' => true,
                    'op' => $op,
                    'error' => self::scrubSecrets($e->getMessage(), [$token]),
                    'provenance' => Provenance::Measured->value,
                ]);
            },
        );

        return $deferred->promise();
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
                'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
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
                    'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
                    'provenance' => Provenance::Simulated->value,
                ],
            );
        }

        return resolve($this->normalizeInjected($op, $raw));
    }

    /** @return array<string, mixed> */
    private function normalizeInjected(string $op, mixed $value): array
    {
        if ($value instanceof Frame) {
            return $this->normalizeFrame($op, $value, '');
        }
        if (is_array($value)) {
            unset($value['token']);
            $hasError = isset($value['error']) && $value['error'] !== '';
            $ok = ($value['ok'] ?? ! $hasError) === true;

            return array_merge(
                ['ok' => $ok, 'offline' => false, 'op' => $op],
                PrivacySanitizer::sanitizeArray($value),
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
    private function normalizeFrame(string $op, Frame $frame, string $token): array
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

        $sanitized = PrivacySanitizer::sanitizeArray($header);
        $sanitized['ok'] = ($sanitized['ok'] ?? true) === true;
        $sanitized['offline'] = false;
        $sanitized['op'] = $op;
        if ($frame->payload !== '') {
            $sanitized['payload_bytes'] = strlen($frame->payload);
        }

        return $sanitized;
    }

    /**
     * Read and strictly validate `<stateDir>/ipc.json` and its sibling token file.
     * Refuses symlinks on stateDir, ipc.json, and token file, and only allows 127.0.0.1.
     *
     * @return array{port: int, pid: int, token: string}|null
     */
    private function readDiscovery(): ?array
    {
        if ($this->stateDir === '' || str_contains($this->stateDir, "\0")) {
            return null;
        }

        $dir = rtrim($this->stateDir, "\\/");
        clearstatcache(true, $dir);
        if (is_link($dir) || ! is_dir($dir)) {
            return null;
        }

        $infoPath = $dir . DIRECTORY_SEPARATOR . self::INFO_FILE;
        clearstatcache(true, $infoPath);
        if (is_link($infoPath) || ! is_file($infoPath) || ! is_readable($infoPath)) {
            return null;
        }

        $rawInfo = @file_get_contents($infoPath);
        if (! is_string($rawInfo)) {
            return null;
        }

        try {
            $info = json_decode($rawInfo, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (
            ! is_array($info)
            || ($info['schema'] ?? null) !== self::IPC_SCHEMA
            || ($info['host'] ?? null) !== self::LOOPBACK
            || ! is_int($info['port'] ?? null) || $info['port'] < 1 || $info['port'] > 65535
            || ! is_int($info['pid'] ?? null) || $info['pid'] < 1
            || ! is_string($info['token_file'] ?? null)
            || $info['token_file'] === ''
            || $info['token_file'] !== basename($info['token_file'])
            || str_contains($info['token_file'], '/')
            || str_contains($info['token_file'], '\\')
            || str_contains($info['token_file'], '..')
        ) {
            return null;
        }

        $tokenPath = $dir . DIRECTORY_SEPARATOR . $info['token_file'];
        clearstatcache(true, $tokenPath);
        if (is_link($tokenPath) || ! is_file($tokenPath) || ! is_readable($tokenPath)) {
            return null;
        }

        $token = @file_get_contents($tokenPath);
        if (! is_string($token)) {
            return null;
        }
        $token = trim($token);
        if ($token === '' || strlen($token) > 512) {
            return null;
        }

        return [
            'port' => $info['port'],
            'pid' => $info['pid'],
            'token' => $token,
        ];
    }
}
