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

namespace NHA\Bot;

use Discord\Builders\CommandBuilder;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Guild\Guild;
use Discord\Parts\Interactions\Command\Choice;
use Discord\Parts\Interactions\Command\Command;
use Discord\Parts\Interactions\Command\Option;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\OAuth\Application;
use Discord\Repository\Interaction\GlobalCommandRepository;
use NHA\Mesh\MeshRuntime;
use NHA\Mesh\RigmeshBridge;
use NHA\NHA;
use NHA\StateStore;
use React\Promise\PromiseInterface;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * `/mesh` — live operator surface and self-test suite for NHA's Rigmesh integration.
 *
 * Read-only diagnostics are gated on Manage Server / Administrator (or configured owner).
 * State-mutating operations (`backup`, `shards restart_plan`, `job submit/cancel`) are
 * strictly gated on `AuthorizationGate` (owner-only via `OWNER_ID`).
 */
final class MeshCommands
{
    private const int HEARTBEAT_SECONDS = 60;
    private const int BIT_ADMINISTRATOR = 3;
    private const int BIT_MANAGE_GUILD = 5;

    private ?float $lastLatencyMs = null;
    private bool $registeredListeners = false;

    public function __construct(
        private readonly NHA $nha,
        private readonly MeshRuntime $runtime,
        private readonly ?StateStore $state = null,
    ) {}

    public function runtime(): MeshRuntime
    {
        return $this->runtime;
    }

    /**
     * Wire shard coordinator registration/heartbeats and the `/mesh` command listener.
     * Call once both gateway (`init`) and application (`application-init`) are ready.
     */
    public function register(): void
    {
        if (! $this->registeredListeners) {
            $this->registeredListeners = true;

            $this->nha->listenCommand('mesh', fn(Interaction $i): PromiseInterface => $this->route($i));

            $this->runtime->registerLocalShard(count($this->nha->guilds ?? []), $this->lastLatencyMs, 'ready', 'nha-bot');

            $this->nha->on('heartbeat-ack', function (mixed $time): void {
                if (is_int($time) || is_float($time)) {
                    $ms = (float) $time;
                    if (is_finite($ms) && $ms >= 0.0) {
                        $this->lastLatencyMs = round($ms, 2);
                    }
                }
                $this->runtime->heartbeatLocalShard(count($this->nha->guilds ?? []), $this->lastLatencyMs, 'ready', 'nha-bot');
            });

            $this->nha->getLoop()->addPeriodicTimer(self::HEARTBEAT_SECONDS, function (): void {
                $this->runtime->heartbeatLocalShard(count($this->nha->guilds ?? []), $this->lastLatencyMs, 'ready', 'nha-bot');
            });
        }

        if ($this->nha->application?->commands === null) {
            return;
        }

        $this->nha->application->commands->freshen()->then(
            fn(GlobalCommandRepository $repo) => $this->define($repo),
            fn(Throwable $e) => $this->nha->logger?->warning('[rigmesh] failed to freshen commands for /mesh: ' . PrivacySanitizer::sanitizeString($e->getMessage())),
        );
    }

    /**
     * Pure authorization check for `/mesh` subcommands (unit-testable without a gateway).
     *
     * @return array{allowed: bool, reason?: string}
     */
    public function authorize(string $sub, ?string $jobAction, bool $restartPlan, string $userId, bool $isGuild, bool $isManager): array
    {
        $ownerOnlyScope = match (true) {
            $sub === 'backup' => CapabilityScope::StorageWrite,
            $sub === 'shards' && $restartPlan => CapabilityScope::Control,
            $sub === 'job' && $jobAction === 'submit' => CapabilityScope::Compute,
            $sub === 'job' && $jobAction === 'cancel' => CapabilityScope::Control,
            default => null,
        };

        if ($ownerOnlyScope !== null) {
            if ($this->runtime->isOwnerAuthorized($userId, $ownerOnlyScope)) {
                return ['allowed' => true];
            }

            return ['allowed' => false, 'reason' => 'This action is restricted to the configured bot owner (`OWNER_ID`).'];
        }

        if ($this->runtime->isOwnerAuthorized($userId, CapabilityScope::Observe)) {
            return ['allowed' => true];
        }

        if ($isGuild && $isManager) {
            return ['allowed' => true];
        }

        return [
            'allowed' => false,
            'reason' => $isGuild
                ? 'You need **Manage Server** (or be the configured `OWNER_ID`) to inspect Rigmesh.'
                : 'DM access to `/mesh` is restricted to the configured `OWNER_ID`.',
        ];
    }

    /**
     * Determine whether an interaction's member carries Administrator or Manage Server
     * from the raw interaction permission bitfield.
     */
    public static function interactionIsManager(object $interaction): bool
    {
        $candidates = [];
        if (method_exists($interaction, 'getRawAttributes')) {
            $candidates[] = $interaction->getRawAttributes()['member'] ?? null;
        }
        $candidates[] = $interaction->member ?? null;

        foreach ($candidates as $member) {
            $bits = null;
            if (is_array($member)) {
                $bits = $member['permissions'] ?? null;
            } elseif (is_object($member)) {
                if (method_exists($member, 'getRawAttributes')) {
                    $bits = $member->getRawAttributes()['permissions'] ?? null;
                }
                $bits ??= $member->permissions ?? null;
            }

            if (is_object($bits)) {
                $bits = (string) $bits;
            } elseif (is_int($bits)) {
                $bits = (string) $bits;
            }

            if (is_string($bits) && $bits !== '' && ctype_digit($bits)) {
                $n = (int) $bits;
                if ((($n >> self::BIT_ADMINISTRATOR) & 1) === 1 || (($n >> self::BIT_MANAGE_GUILD) & 1) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Format a self-test report into compact markdown text safe for Components V2.
     *
     * @param array<string, mixed> $report
     */
    public static function formatSelfTestReport(array $report): string
    {
        $overall = strtoupper((string) ($report['overall'] ?? 'fail'));
        $badge = match (strtolower($overall)) {
            'pass' => '✅',
            'pass_offline_ipc' => '🟡',
            default => '❌',
        };

        $lines = ["### {$badge} Rigmesh self-test — `{$overall}`"];
        $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
        foreach ($checks as $name => $check) {
            if (! is_array($check)) {
                continue;
            }
            $status = strtoupper((string) ($check['status'] ?? 'unknown'));
            $prov = (string) ($check['provenance'] ?? 'untested');
            $icon = match ($status) {
                'PASS' => '✅',
                'OFFLINE', 'UNTESTED' => '🟡',
                default => '❌',
            };
            $extra = [];
            if (isset($check['entries_verified'])) {
                $extra[] = 'entries=' . (int) $check['entries_verified'];
            }
            if (isset($check['secrets_excluded'])) {
                $extra[] = 'secrets_excluded=' . ($check['secrets_excluded'] ? 'yes' : 'no');
            }
            if (isset($check['peer_id']) && is_string($check['peer_id'])) {
                $extra[] = 'peer=' . PrivacySanitizer::sanitizeString($check['peer_id']);
            }
            if (isset($check['error']) && is_string($check['error']) && $check['error'] !== '') {
                $extra[] = PrivacySanitizer::sanitizeString($check['error']);
            }
            $suffix = $extra !== [] ? ' — ' . implode(', ', $extra) : '';
            $lines[] = "{$icon} **{$name}**: `{$status}` (`{$prov}`){$suffix}";
        }

        return implode("\n", $lines);
    }

    /**
     * Format RAM cache stats as compact markdown lines.
     *
     * @param array<string, mixed> $stats
     */
    public static function formatCacheStats(array $stats): string
    {
        $capMb = round(((int) ($stats['capacity_bytes'] ?? 0)) / 1048576, 1);
        $usedMb = round(((int) ($stats['used_bytes'] ?? 0)) / 1048576, 2);

        return implode("\n", [
            '### Rigmesh RAM cache',
            "- **Capacity:** {$usedMb} / {$capMb} MiB",
            '- **Pages / Regions:** ' . (int) ($stats['page_count'] ?? 0) . ' / ' . (int) ($stats['region_count'] ?? 0),
            '- **Encrypted Spill:** ' . (! empty($stats['spill_enabled']) ? 'enabled' : 'disabled'),
            '- **Compression:** PageCodec deflate-1; DiscordPHP compress=' . (! empty($stats['discord_compress_flag']) ? 'true' : 'false'),
            '- **Host Pressure:** ' . (! empty($stats['under_pressure']) ? 'HIGH' : 'normal (' . ($stats['free_host_ram_percent'] ?? 0) . '% free)'),
            '- **Provenance:** `' . (string) ($stats['provenance'] ?? 'untested') . '`',
        ]);
    }

    private function define(GlobalCommandRepository $repo): void
    {
        $sub = function (string $name, string $desc): Option {
            /** @var Option $opt */
            $opt = $this->nha->getFactory()->part(Option::class);

            return $opt->setType(Option::SUB_COMMAND)->setName($name)->setDescription($desc);
        };
        $opt = function (string $name, string $desc, int $type, bool $required = false): Option {
            /** @var Option $o */
            $o = $this->nha->getFactory()->part(Option::class);

            return $o->setType($type)->setName($name)->setDescription($desc)->setRequired($required);
        };

        $jobAction = $opt('action', 'Job operation.', Option::STRING, true);
        foreach (['status', 'logs', 'submit', 'cancel'] as $act) {
            /** @var Choice $choice */
            $choice = $this->nha->getFactory()->part(Choice::class);
            $jobAction->addChoice($choice->setName($act)->setValue($act));
        }

        $builder = CommandBuilder::new()
            ->setType(Command::CHAT_INPUT)
            ->setName('mesh')
            ->setDescription('Inspect and self-test Rigmesh RAM cache, audit log, backups, shards, and local IPC.')
            ->setContext([Interaction::CONTEXT_TYPE_GUILD, Interaction::CONTEXT_TYPE_BOT_DM])
            ->addIntegrationType(Application::INTEGRATION_TYPE_GUILD_INSTALL)
            ->addIntegrationType(Application::INTEGRATION_TYPE_USER_INSTALL)
            ->addOption($sub('status', 'Show local Rigmesh daemon, RAM cache, audit, and shard status.'))
            ->addOption($sub('metrics', 'Show live host metrics from the local Rigmesh daemon.')
                ->addOption($opt('peer', 'Optional peer id filter.', Option::STRING)))
            ->addOption($sub('peers', 'Show known Rigmesh peer status.'))
            ->addOption($sub('cache', 'Show rigmesh-ram VirtualRamPool stats and pressure status.'))
            ->addOption($sub('shards', 'Show registered shard coordinator stats (restart_plan is owner-only).')
                ->addOption($opt('restart_plan', 'Generate an advisory rolling restart plan (owner-only).', Option::BOOLEAN)))
            ->addOption($sub('audit', 'Verify the Ed25519-signed SHA-256 hash-chained audit trail.'))
            ->addOption($sub('backup', 'Run an allowlisted chunk-verified backup of NHA state (owner-only).'))
            ->addOption($sub('job', 'Query or control Rigmesh daemon jobs (submit/cancel owner-only).')
                ->addOption($jobAction)
                ->addOption($opt('job_id', 'Job identifier (for status/logs/cancel).', Option::STRING))
                ->addOption($opt('workload_id', 'Workload identifier (for submit).', Option::STRING))
                ->addOption($opt('params_json', 'Optional JSON object of workload params (for submit).', Option::STRING)))
            ->addOption($sub('selftest', 'Run end-to-end Rigmesh subsystem self-tests.'));

        $definition = $builder->jsonSerialize();
        $hash = sha1(json_encode($definition) ?: '');
        $current = $repo->get('name', 'mesh');

        $signatures = $this->state?->getCommandSignatures() ?? [];
        if ($current !== null && ($signatures['mesh'] ?? null) === $hash) {
            return;
        }

        if ($current !== null) {
            $current->fill($definition);
            $save = $current->save('mesh definition update');
        } else {
            $save = $builder->create($repo)->save('mesh initial creation');
        }

        $save->then(
            function () use ($hash): void {
                $this->state?->setCommandSignature('mesh', $hash);
                $this->nha->logger?->info('[rigmesh] Registered `/mesh` global command.');
            },
            fn(Throwable $e) => $this->nha->logger?->error('[rigmesh] Failed to register `/mesh` command: ' . PrivacySanitizer::sanitizeString($e->getMessage())),
        );
    }

    private function route(Interaction $interaction): PromiseInterface
    {
        $sub = $interaction->data?->options?->first();
        $name = (string) ($sub?->name ?? 'status');
        $args = Replies::flattenOptions($sub?->options ?? []);

        $jobAction = $name === 'job' ? (string) ($args['action'] ?? 'status') : null;
        $restartPlan = $name === 'shards' && ! empty($args['restart_plan']);
        $userId = (string) ($interaction->user->id ?? '');
        $isGuild = $interaction->guild instanceof Guild;
        $isManager = $isGuild && self::interactionIsManager($interaction);

        $auth = $this->authorize($name, $jobAction, $restartPlan, $userId, $isGuild, $isManager);
        if (! $auth['allowed']) {
            $this->runtime->auditTrail()->record($userId, 'mesh.' . $name, 'control', 'denied');

            return $interaction->respondWithMessage(
                self::textMessage($auth['reason'] ?? 'Not authorized.'),
                true,
            );
        }

        return $interaction->acknowledgeWithResponse(true)->then(fn() => match ($name) {
            'status' => $this->handleStatus($interaction),
            'metrics' => $this->handleMetrics($interaction, isset($args['peer']) ? (string) $args['peer'] : null),
            'peers' => $this->handlePeers($interaction),
            'cache' => $this->handleCache($interaction),
            'shards' => $this->handleShards($interaction, $restartPlan, $userId),
            'audit' => $this->handleAudit($interaction),
            'backup' => $this->handleBackup($interaction, $userId),
            'job' => $this->handleJob(
                $interaction,
                (string) $jobAction,
                isset($args['job_id']) ? (string) $args['job_id'] : null,
                isset($args['workload_id']) ? (string) $args['workload_id'] : null,
                isset($args['params_json']) ? (string) $args['params_json'] : null,
                $userId,
            ),
            'selftest' => $this->handleSelfTest($interaction, $userId),
            default => $interaction->updateOriginalResponse(self::textMessage('Unknown `/mesh` sub-command.')),
        });
    }

    private function handleStatus(Interaction $interaction): PromiseInterface
    {
        return $this->runtime->bridge()->status()->then(function (array $node) use ($interaction): PromiseInterface {
            $cache = $this->runtime->cacheFactory()?->stats();
            $audit = $this->runtime->auditTrail()->summary();
            $shardStats = $this->runtime->shardCoordinator()->aggregateStats();
            $online = ($node['ok'] ?? false) === true;

            $ipcLine = $online
                ? '🟢 online · peer `' . PrivacySanitizer::sanitizeString((string) ($node['peer_id'] ?? '?')) . '` · OS `' . PrivacySanitizer::sanitizeString((string) ($node['os_env'] ?? '?')) . '`'
                : '🟡 offline · ' . PrivacySanitizer::sanitizeString((string) ($node['error'] ?? 'daemon unreachable'));
            $cacheLine = $cache !== null
                ? sprintf('%.2f / %.1f MiB · spill=%s', ((int) $cache['used_bytes']) / 1048576, ((int) $cache['capacity_bytes']) / 1048576, $cache['spill_enabled'] ? 'on' : 'off')
                : 'disabled';
            $auditLine = ($audit['ok'] ? '✅ ' : '❌ ') . $audit['entries_verified'] . ' entries · head `' . $audit['head_hash_short'] . '`';
            $shardLine = $shardStats['active_shards'] . '/' . $shardStats['total_shards'] . ' active · guilds=' . $shardStats['total_guilds'];

            return $interaction->updateOriginalResponse(self::textMessage(implode("\n", [
                '### Rigmesh status',
                "- **Local Daemon IPC:** {$ipcLine}",
                "- **RAM Cache:** {$cacheLine}",
                "- **Signed Audit:** {$auditLine}",
                "- **Shards:** {$shardLine}",
            ])));
        });
    }

    private function handleMetrics(Interaction $interaction, ?string $peer): PromiseInterface
    {
        return $this->runtime->bridge()->metrics($peer)->then(
            fn(array $res): PromiseInterface => $interaction->updateOriginalResponse(self::jsonMessage('Rigmesh host metrics', $res)),
        );
    }

    private function handlePeers(Interaction $interaction): PromiseInterface
    {
        return $this->runtime->bridge()->peers()->then(
            fn(array $res): PromiseInterface => $interaction->updateOriginalResponse(self::jsonMessage('Rigmesh peers', $res)),
        );
    }

    private function handleCache(Interaction $interaction): PromiseInterface
    {
        $factory = $this->runtime->cacheFactory();
        if ($factory === null) {
            return $interaction->updateOriginalResponse(self::textMessage('Rigmesh RAM cache is disabled.'));
        }

        return $interaction->updateOriginalResponse(self::textMessage(self::formatCacheStats($factory->stats())));
    }

    private function handleShards(Interaction $interaction, bool $restartPlan, string $userId): PromiseInterface
    {
        $coord = $this->runtime->shardCoordinator();
        $payload = [
            'stats' => $coord->aggregateStats(),
            'shards' => $coord->shards(),
        ];
        if ($restartPlan) {
            $payload['restart_plan'] = $coord->requestRollingRestart(['max_concurrent' => 1, 'reason' => 'discord_mesh_command']);
            $this->runtime->auditTrail()->record($userId, 'mesh.shards.restart_plan', 'control', 'ok', [
                'plan_id' => (string) ($payload['restart_plan']['plan_id'] ?? ''),
            ]);
        }

        return $interaction->updateOriginalResponse(self::jsonMessage('Rigmesh shard coordinator', $payload));
    }

    private function handleAudit(Interaction $interaction): PromiseInterface
    {
        $summary = $this->runtime->auditTrail()->summary();
        $lines = [
            '### Rigmesh signed audit trail',
            '- **Integrity:** ' . (! empty($summary['ok']) ? '✅ verified' : '❌ failed'),
            '- **Entries Verified:** ' . (int) ($summary['entries_verified'] ?? 0),
            '- **Head Hash:** `' . (string) ($summary['head_hash_short'] ?? '') . '`',
            '- **Signer Peer ID:** `' . (string) ($summary['signer_peer_id'] ?? 'unavailable') . '`',
            '- **Provenance:** `' . (string) ($summary['provenance'] ?? 'measured') . '`',
        ];
        if (! empty($summary['error'])) {
            $lines[] = '- **Error:** ' . PrivacySanitizer::sanitizeString((string) $summary['error']);
        }

        return $interaction->updateOriginalResponse(self::textMessage(implode("\n", $lines)));
    }

    private function handleBackup(Interaction $interaction, string $userId): PromiseInterface
    {
        $result = $this->runtime->runBackup();
        $ok = ($result['ok'] ?? false) === true;
        $this->runtime->auditTrail()->record($userId, 'mesh.backup', 'storage_write', $ok ? 'ok' : 'error', [
            'checkpoint_id' => (string) ($result['checkpoint_id'] ?? ''),
            'files_count' => (int) ($result['files_count'] ?? 0),
        ]);

        return $interaction->updateOriginalResponse(self::jsonMessage('Rigmesh state backup', $result));
    }

    private function handleJob(
        Interaction $interaction,
        string $action,
        ?string $jobId,
        ?string $workloadId,
        ?string $paramsJson,
        string $userId,
    ): PromiseInterface {
        $bridge = $this->runtime->bridge();

        $promise = match ($action) {
            'status' => $bridge->jobStatus($jobId),
            'logs' => ($jobId !== null && $jobId !== '') ? $bridge->jobLogs($jobId) : null,
            'cancel' => ($jobId !== null && $jobId !== '') ? $bridge->jobCancel($jobId) : null,
            'submit' => $this->submitJob($bridge, $workloadId, $paramsJson),
            default => null,
        };

        if ($promise === null) {
            $hint = match ($action) {
                'logs', 'cancel' => 'Provide `job_id` for `/mesh job action:' . $action . '`.',
                'submit' => 'Provide `workload_id` (and optional valid JSON object `params_json`) for `/mesh job action:submit`.',
                default => 'Unknown job action.',
            };

            return $interaction->updateOriginalResponse(self::textMessage($hint));
        }

        return $promise->then(function (array $res) use ($interaction, $action, $userId): PromiseInterface {
            if ($action === 'submit' || $action === 'cancel') {
                $this->runtime->auditTrail()->record(
                    $userId,
                    'mesh.job.' . $action,
                    $action === 'submit' ? 'compute' : 'control',
                    ($res['ok'] ?? false) ? 'ok' : 'error',
                );
            }

            return $interaction->updateOriginalResponse(self::jsonMessage('Rigmesh job ' . $action, $res));
        });
    }

    private function submitJob(RigmeshBridge $bridge, ?string $workloadId, ?string $paramsJson): ?PromiseInterface
    {
        if ($workloadId === null || trim($workloadId) === '') {
            return null;
        }
        $params = [];
        if ($paramsJson !== null && trim($paramsJson) !== '') {
            $decoded = json_decode($paramsJson, true);
            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                return null;
            }
            $params = $decoded;
        }

        return $bridge->jobSubmit(trim($workloadId), $params);
    }

    private function handleSelfTest(Interaction $interaction, string $userId): PromiseInterface
    {
        return $this->runtime->runSelfTest()->then(function (array $report) use ($interaction, $userId): PromiseInterface {
            $this->runtime->auditTrail()->record($userId, 'mesh.selftest.command', 'observe', ($report['ok'] ?? false) ? 'ok' : 'error', [
                'overall' => (string) ($report['overall'] ?? 'unknown'),
            ]);

            return $interaction->updateOriginalResponse(self::textMessage(self::formatSelfTestReport($report)));
        });
    }

    private static function textMessage(string $text): MessageBuilder
    {
        return NHA::createBuilder()->addComponent(Container::new()->addComponents([TextDisplay::new($text)]));
    }

    /** @param array<string, mixed> $data */
    private static function jsonMessage(string $title, array $data): MessageBuilder
    {
        $safe = PrivacySanitizer::sanitizeArray($data);
        $json = json_encode($safe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
        if (strlen($json) > 3800) {
            $json = substr($json, 0, 3800) . "\n… (truncated)";
        }

        return self::textMessage("### {$title}\n```json\n{$json}\n```");
    }
}
