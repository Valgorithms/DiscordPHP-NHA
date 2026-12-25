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

use Discord\Helpers\CacheConfig;
use Psr\Log\LoggerInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use Throwable;
use Valgorithms\Rigmesh\Discord\AuthorizationGate;
use Valgorithms\Rigmesh\Discord\Sharding\RigmeshShardCoordinator;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Orchestrates every Rigmesh subsystem wired into DiscordPHP-NHA in a fail-soft container.
 */
final class MeshRuntime
{
    private bool $shutDown = false;

    public function __construct(
        private readonly MeshConfig $config,
        private readonly ?MeshCacheFactory $cacheFactory,
        private readonly RigmeshBridge $bridge,
        private readonly MeshAuditTrail $auditTrail,
        private readonly MeshStateBackup $backup,
        private readonly RigmeshShardCoordinator $shardCoordinator,
        private readonly AuthorizationGate $ownerGate,
        private readonly string $statePath,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public static function create(
        MeshConfig $config,
        string $baseDir,
        ?string $ownerId = null,
        ?string $statePath = null,
        ?LoggerInterface $logger = null,
        ?LoopInterface $loop = null,
        ?RigmeshBridge $bridgeOverride = null,
    ): self {
        $varDir = rtrim($baseDir, "\\/") . DIRECTORY_SEPARATOR . 'var';
        $spillDir = $config->ramSpillDir ?? ($varDir . DIRECTORY_SEPARATOR . 'rigmesh-spill');
        $auditPath = $config->auditLogPath ?? ($varDir . DIRECTORY_SEPARATOR . 'rigmesh-audit.jsonl');
        $identityPath = $config->identityPath ?? ($varDir . DIRECTORY_SEPARATOR . 'rigmesh-identity.json');
        $backupDir = $config->backupDir ?? ($varDir . DIRECTORY_SEPARATOR . 'rigmesh-backups');
        $resolvedState = $statePath ?? ($varDir . DIRECTORY_SEPARATOR . 'state.json');
        $activeLoop = $loop ?? Loop::get();

        $cacheFactory = null;
        if ($config->enabled && $config->ramCache) {
            try {
                $cacheFactory = MeshCacheFactory::create($config, $spillDir, $logger);
            } catch (Throwable $e) {
                $logger?->warning('[rigmesh] RAM cache disabled: ' . PrivacySanitizer::sanitizeString($e->getMessage()));
            }
        }

        $bridge = $bridgeOverride ?? new RigmeshBridge(
            stateDir: $config->stateDir,
            timeoutSeconds: $config->timeoutSeconds,
            loop: $activeLoop,
        );

        $auditTrail = MeshAuditTrail::create($auditPath, $identityPath, $logger);
        $backup = new MeshStateBackup($backupDir, $config->peerId);

        $shardCoordinator = new RigmeshShardCoordinator(
            transport: $config->enabled
                ? static fn(string $op, array $params): PromiseInterface => $bridge->request($op, $params)
                : null,
            provenance: Provenance::Measured,
        );

        $ownerList = ($ownerId !== null && trim($ownerId) !== '') ? [trim($ownerId)] : [];
        $ownerGate = new AuthorizationGate(
            ownerUserIds: $ownerList,
            enabledScopes: [
                CapabilityScope::Observe,
                CapabilityScope::Compute,
                CapabilityScope::Control,
                CapabilityScope::StorageWrite,
            ],
        );

        return new self(
            config: $config,
            cacheFactory: $cacheFactory,
            bridge: $bridge,
            auditTrail: $auditTrail,
            backup: $backup,
            shardCoordinator: $shardCoordinator,
            ownerGate: $ownerGate,
            statePath: $resolvedState,
            logger: $logger,
        );
    }

    public function config(): MeshConfig
    {
        return $this->config;
    }

    public function cacheConfig(): ?CacheConfig
    {
        return $this->cacheFactory?->cacheConfig();
    }

    public function cacheFactory(): ?MeshCacheFactory
    {
        return $this->cacheFactory;
    }

    public function bridge(): RigmeshBridge
    {
        return $this->bridge;
    }

    public function auditTrail(): MeshAuditTrail
    {
        return $this->auditTrail;
    }

    public function backup(): MeshStateBackup
    {
        return $this->backup;
    }

    public function shardCoordinator(): RigmeshShardCoordinator
    {
        return $this->shardCoordinator;
    }

    public function isOwnerAuthorized(string $userId, CapabilityScope $scope): bool
    {
        return $this->ownerGate->allows($userId, $scope);
    }

    /**
     * @return array<string, mixed>
     */
    public function registerLocalShard(int $guildCount, ?float $latencyMs, string $status = 'ready', string $app = 'nha-bot'): array
    {
        return $this->shardCoordinator->registerShard(
            shardId: $this->config->shardId,
            shardCount: $this->config->shardCount,
            peerId: $this->config->peerId,
            guildCount: max(0, $guildCount),
            latencyMs: $latencyMs,
            status: $status,
            meta: ['app' => $app],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function heartbeatLocalShard(int $guildCount, ?float $latencyMs, string $status = 'ready', string $app = 'nha-bot'): array
    {
        try {
            return $this->shardCoordinator->heartbeat(
                shardId: $this->config->shardId,
                peerId: $this->config->peerId,
                guildCount: max(0, $guildCount),
                latencyMs: $latencyMs,
                status: $status,
            );
        } catch (Throwable) {
            return $this->registerLocalShard($guildCount, $latencyMs, $status, $app);
        }
    }

    /**
     * Run an allowlisted, chunk-verified backup of NHA's runtime state and audit log.
     *
     * @return array<string, mixed>
     */
    public function runBackup(): array
    {
        return $this->backup->backup([
            'state.json' => $this->statePath,
            'rigmesh-audit.jsonl' => $this->auditTrail->logPath(),
        ]);
    }

    /**
     * Execute end-to-end health checks across every wired Rigmesh subsystem.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function runSelfTest(): PromiseInterface
    {
        $ramPromise = $this->cacheFactory !== null
            ? $this->cacheFactory->selfTest()
            : resolve([
                'ok' => false,
                'status' => 'untested',
                'reason' => 'RAM cache disabled by configuration.',
                'provenance' => Provenance::Untested->value,
            ]);

        $ipcPromise = $this->config->enabled
            ? $this->bridge->status()->then(static function (array $status): array {
                if (($status['ok'] ?? false) === true) {
                    return [
                        'ok' => true,
                        'status' => 'pass',
                        'peer_id' => $status['peer_id'] ?? null,
                        'os_env' => $status['os_env'] ?? null,
                        'network_exposed' => $status['network_exposed'] ?? null,
                        'provenance' => (string) ($status['provenance'] ?? Provenance::Measured->value),
                    ];
                }
                if (($status['offline'] ?? false) === true) {
                    return [
                        'ok' => false,
                        'status' => 'offline',
                        'error' => $status['error'] ?? 'Local Rigmesh daemon offline.',
                        'provenance' => Provenance::Untested->value,
                    ];
                }

                return [
                    'ok' => false,
                    'status' => 'fail',
                    'error' => $status['error'] ?? 'IPC error.',
                    'provenance' => Provenance::Measured->value,
                ];
            })
            : resolve([
                'ok' => false,
                'status' => 'offline',
                'error' => 'Rigmesh integration disabled by configuration.',
                'provenance' => Provenance::Untested->value,
            ]);

        return all([
            'ram_cache' => $ramPromise,
            'local_node_ipc' => $ipcPromise,
        ])->then(function (array $async): array {
            $auditCheck = $this->runAuditSelfTest();
            $shardCheck = $this->runShardSelfTest();
            $storageCheck = $this->backup->selfTest();

            $checks = [
                'ram_cache' => $async['ram_cache'],
                'signed_audit' => $auditCheck,
                'shard_coordinator' => $shardCheck,
                'storage_checkpoint' => $storageCheck,
                'local_node_ipc' => $async['local_node_ipc'],
            ];

            $localOk = true;
            foreach (['ram_cache', 'signed_audit', 'shard_coordinator', 'storage_checkpoint'] as $key) {
                if (($checks[$key]['status'] ?? 'fail') === 'fail') {
                    $localOk = false;
                }
            }
            if (($checks['local_node_ipc']['status'] ?? '') === 'fail') {
                $localOk = false;
            }

            return [
                'ok' => $localOk,
                'overall' => $localOk
                    ? (($checks['local_node_ipc']['status'] ?? '') === 'pass' ? 'pass' : 'pass_offline_ipc')
                    : 'fail',
                'config' => $this->config->toSanitizedArray(),
                'checks' => $checks,
                'provenance' => Provenance::Measured->value,
            ];
        });
    }

    /**
     * Unregister the local shard and zeroize RAM/spill buffers on shutdown (idempotent).
     */
    public function shutdown(): void
    {
        if ($this->shutDown) {
            return;
        }
        $this->shutDown = true;

        try {
            $this->shardCoordinator->unregisterShard($this->config->shardId, $this->config->peerId);
        } catch (Throwable) {
        }

        $this->cacheFactory?->close();
    }

    /** @return array<string, mixed> */
    private function runAuditSelfTest(): array
    {
        if (! $this->auditTrail->isAvailable()) {
            return [
                'ok' => false,
                'status' => 'fail',
                'error' => $this->auditTrail->initError() ?? 'Audit trail unavailable.',
                'provenance' => Provenance::Measured->value,
            ];
        }

        $receipt = $this->auditTrail->record('system', 'mesh.selftest', 'observe', 'ok', ['probe' => 'selftest'], actorPrefix: 'nha');
        $verification = $this->auditTrail->verify();
        $ok = $receipt !== null && ($verification['ok'] ?? false) === true;

        return [
            'ok' => $ok,
            'status' => $ok ? 'pass' : 'fail',
            'signer_peer_id' => $verification['signer_peer_id'],
            'entries_verified' => $verification['entries_verified'],
            'provenance' => Provenance::Measured->value,
            'error' => $verification['error'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function runShardSelfTest(): array
    {
        try {
            $probe = new RigmeshShardCoordinator(provenance: Provenance::Simulated);
            $probe->registerShard(0, 2, 'selftest-peer-a', 1, 12.5, 'ready');
            $probe->registerShard(1, 2, 'selftest-peer-b', 1, 18.0, 'ready');
            $plan = $probe->requestRollingRestart(['max_concurrent' => 1, 'reason' => 'selftest']);
            $ok = ($plan['all_shards_at_once'] ?? true) === false && ($plan['step_count'] ?? 0) === 2;

            return [
                'ok' => $ok,
                'status' => $ok ? 'pass' : 'fail',
                'local_shards_registered' => count($this->shardCoordinator->shards()),
                'rolling_plan_steps' => $plan['step_count'] ?? 0,
                'provenance' => Provenance::Simulated->value,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'status' => 'fail',
                'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
                'provenance' => Provenance::Simulated->value,
            ];
        }
    }
}
