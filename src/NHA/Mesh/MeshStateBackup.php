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

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Storage\CheckpointSyncService;
use Valgorithms\Rigmesh\Storage\LocalChunkStore;

/**
 * Commit-marker-gated, SHA-256 chunk-deduplicated state backup backed by rigmesh-storage.
 *
 * Strictly allowlists only `state.json` and `rigmesh-audit.jsonl` — never copies
 * `.env`, `config.json`, `rigmesh-identity.json`, `nha_token`, IPC tokens, or any symlink.
 */
final class MeshStateBackup
{
    public const string COMMIT_MARKER = 'save_complete.txt';
    public const int DEFAULT_CHUNK_CAPACITY_BYTES = 134_217_728; // 128 MiB

    /** @var list<string> */
    public const array ALLOWLIST = [
        'state.json',
        'rigmesh-audit.jsonl',
    ];

    /** @var list<string> */
    public const array DENIED_FILES = [
        '.env',
        'config.json',
        'rigmesh-identity.json',
        'nha_token',
        'ipc-token',
        'ipc.json',
    ];

    public function __construct(
        private readonly string $backupDir,
        private readonly string $peerId,
        private readonly int $chunkCapacityBytes = self::DEFAULT_CHUNK_CAPACITY_BYTES,
    ) {}

    public function backupDir(): string
    {
        return $this->backupDir;
    }

    /**
     * Create a chunk-verified backup checkpoint from allowlisted source file paths.
     *
     * @param array<string, string> $sourceMap Map of virtual filename => absolute source path.
     *
     * @return array<string, mixed>
     */
    public function backup(array $sourceMap, ?string $checkpointId = null): array
    {
        $id = $checkpointId ?? ('chk-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)));
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) !== 1 || $id === '.' || $id === '..') {
            return [
                'ok' => false,
                'committed' => false,
                'error' => 'Invalid checkpoint identifier.',
                'provenance' => Provenance::Measured->value,
            ];
        }

        $stageDir = null;

        try {
            $this->assertSafeDir($this->backupDir);
            $chunksDir = $this->join($this->backupDir, 'chunks');
            $stagingRoot = $this->join($this->backupDir, 'staging');
            $checkpointsRoot = $this->join($this->backupDir, 'checkpoints');

            foreach ([$this->backupDir, $chunksDir, $stagingRoot, $checkpointsRoot] as $dir) {
                $this->ensureDir($dir);
            }

            $stageDir = $this->join($stagingRoot, $id);
            $this->ensureDir($stageDir);

            $included = [];
            $skipped = [];

            foreach ($sourceMap as $name => $path) {
                $base = basename((string) $name);
                if (
                    $base !== (string) $name
                    || in_array(strtolower($base), self::DENIED_FILES, true)
                    || ! in_array($base, self::ALLOWLIST, true)
                ) {
                    $skipped[] = $base;
                    continue;
                }
                if (! is_string($path) || $path === '' || str_contains($path, "\0")) {
                    $skipped[] = $base;
                    continue;
                }
                clearstatcache(true, $path);
                if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
                    $skipped[] = $base;
                    continue;
                }

                $dest = $this->join($stageDir, $base);
                if (! @copy($path, $dest)) {
                    throw new RuntimeException("Failed to stage allowlisted file '{$base}'.");
                }
                $included[] = $base;
            }

            sort($included, SORT_STRING);
            $markerBody = json_encode([
                'checkpoint_id' => $id,
                'files' => $included,
                'created_at_unix' => time(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            if (file_put_contents($this->join($stageDir, self::COMMIT_MARKER), $markerBody) === false) {
                throw new RuntimeException('Failed to write checkpoint commit marker.');
            }

            $chunkStore = new LocalChunkStore(
                peerId: $this->peerId,
                rootPath: $chunksDir,
                capacityBytes: max(1_048_576, $this->chunkCapacityBytes),
                shareId: 'nha-chunks',
                displayName: 'NHA Backup Chunks',
                provenance: Provenance::Measured,
            );

            $sync = new CheckpointSyncService([], $chunkStore, true);
            $sync->registerRoot('nha-staging', $stagingRoot, $chunkStore, true);
            $sync->registerRoot('nha-backups', $checkpointsRoot, $chunkStore, true);

            $plan = $sync->syncPlan('nha-staging', $id, self::COMMIT_MARKER);
            if (! ($plan['ready'] ?? false)) {
                throw new RuntimeException('Checkpoint staging directory failed readiness verification.');
            }

            $commit = $sync->commitCheckpoint('nha-backups', $id, $id, $plan, self::COMMIT_MARKER);
            $this->removeTree($stageDir);

            return [
                'ok' => ($commit['ok'] ?? false) === true && ($commit['committed'] ?? false) === true,
                'committed' => ($commit['committed'] ?? false) === true,
                'checkpoint_id' => $id,
                'files_included' => $included,
                'files_skipped' => $skipped,
                'files_count' => $plan['files_count'],
                'total_bytes' => $plan['total_bytes'],
                'unique_chunk_count' => $plan['unique_chunk_count'],
                'dedup_chunk_hits' => $plan['dedup_chunk_hits'],
                'provenance' => Provenance::Measured->value,
            ];
        } catch (Throwable $e) {
            if ($stageDir !== null && is_dir($stageDir)) {
                $this->removeTree($stageDir);
            }

            return [
                'ok' => false,
                'committed' => false,
                'checkpoint_id' => $id,
                'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
                'provenance' => Provenance::Measured->value,
            ];
        }
    }

    /**
     * List committed checkpoint identifiers newest-first.
     *
     * @return list<string>
     */
    public function listCheckpoints(): array
    {
        $checkpointsRoot = $this->join($this->backupDir, 'checkpoints');
        clearstatcache(true, $checkpointsRoot);
        if (is_link($checkpointsRoot) || ! is_dir($checkpointsRoot)) {
            return [];
        }

        $items = @scandir($checkpointsRoot);
        if (! is_array($items)) {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || str_starts_with($item, '.')) {
                continue;
            }
            $full = $this->join($checkpointsRoot, $item);
            if (! is_link($full) && is_dir($full) && is_file($this->join($full, self::COMMIT_MARKER))) {
                $out[] = $item;
            }
        }
        rsort($out, SORT_STRING);

        return $out;
    }

    /**
     * Run a self-contained checkpoint backup verification using synthetic data inside a temp subdir.
     *
     * @return array<string, mixed>
     */
    public function selfTest(): array
    {
        $tmpRoot = $this->join($this->backupDir, '.selftest-' . bin2hex(random_bytes(4)));
        $sourceDir = $this->join($tmpRoot, 'src');
        $probeBackupDir = $this->join($tmpRoot, 'store');

        try {
            $this->ensureDir($sourceDir);
            $this->ensureDir($probeBackupDir);

            $stateFile = $this->join($sourceDir, 'state.json');
            $auditFile = $this->join($sourceDir, 'rigmesh-audit.jsonl');
            $envFile = $this->join($sourceDir, '.env');
            $configFile = $this->join($sourceDir, 'config.json');
            $identityFile = $this->join($sourceDir, 'rigmesh-identity.json');
            $tokenFile = $this->join($sourceDir, 'NHA_TOKEN');

            file_put_contents($stateFile, '{"selftest":true}');
            file_put_contents($auditFile, '{"op":"selftest"}' . "\n");
            file_put_contents($envFile, 'TOKEN=should-never-copy');
            file_put_contents($configFile, '{"secret":"should-never-copy"}');
            file_put_contents($identityFile, '{"secret_key_b64":"should-never-copy"}');
            file_put_contents($tokenFile, 'should-never-copy');

            $probe = new self($probeBackupDir, $this->peerId, 4_194_304);
            $res = $probe->backup([
                'state.json' => $stateFile,
                'rigmesh-audit.jsonl' => $auditFile,
                '.env' => $envFile,
                'config.json' => $configFile,
                'rigmesh-identity.json' => $identityFile,
                'NHA_TOKEN' => $tokenFile,
            ], 'selftest-chk');

            $chkDir = $this->join($this->join($probeBackupDir, 'checkpoints'), 'selftest-chk');
            $secretsExcluded = ! file_exists($this->join($chkDir, '.env'))
                && ! file_exists($this->join($chkDir, 'config.json'))
                && ! file_exists($this->join($chkDir, 'rigmesh-identity.json'))
                && ! file_exists($this->join($chkDir, 'NHA_TOKEN'));
            $statePresent = is_file($this->join($chkDir, 'state.json'));
            $auditPresent = is_file($this->join($chkDir, 'rigmesh-audit.jsonl'));

            $ok = ($res['ok'] ?? false) === true && $secretsExcluded && $statePresent && $auditPresent;

            return [
                'ok' => $ok,
                'status' => $ok ? 'pass' : 'fail',
                'secrets_excluded' => $secretsExcluded,
                'state_backed_up' => $statePresent,
                'audit_backed_up' => $auditPresent,
                'unique_chunk_count' => $res['unique_chunk_count'] ?? 0,
                'provenance' => Provenance::Measured->value,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'status' => 'fail',
                'secrets_excluded' => false,
                'state_backed_up' => false,
                'audit_backed_up' => false,
                'provenance' => Provenance::Measured->value,
                'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
            ];
        } finally {
            $this->removeTree($tmpRoot);
        }
    }

    private function assertSafeDir(string $path): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new RuntimeException('Backup directory path is invalid.');
        }
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Backup directory must not be a symlink.');
        }
    }

    private function ensureDir(string $dir): void
    {
        $this->assertSafeDir($dir);
        if (! is_dir($dir) && ! @mkdir($dir, 0o700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Unable to create backup directory.');
        }
    }

    private function join(string $base, string $child): string
    {
        return rtrim($base, "\\/") . DIRECTORY_SEPARATOR . $child;
    }

    private function removeTree(string $dir): void
    {
        clearstatcache(true, $dir);
        if (is_link($dir) || ! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $item */
        foreach ($it as $item) {
            if ($item->isLink() || $item->isFile()) {
                @unlink($item->getPathname());
            } elseif ($item->isDir()) {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
