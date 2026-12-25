#!/usr/bin/env php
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

use NHA\Mesh\MeshConfig;
use NHA\Mesh\MeshRuntime;
use React\EventLoop\Loop;

$baseDir = dirname(__DIR__);
$autoload = $baseDir . '/vendor/autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "Composer autoloader not found. Run `composer update` first.\n");
    exit(1);
}
require $autoload;

$asJson = false;
$stateDirOverride = null;
$argvCopy = array_slice($argv, 1);
for ($i = 0; $i < count($argvCopy); $i++) {
    $arg = $argvCopy[$i];
    if ($arg === '--help' || $arg === '-h') {
        echo "Usage: php bin/rigmesh-selftest.php [--state-dir <dir>] [--json]\n";
        echo "Runs DiscordPHP-NHA's Rigmesh subsystem self-tests without requiring Discord or NHA tokens.\n";
        exit(0);
    }
    if ($arg === '--json') {
        $asJson = true;
        continue;
    }
    if ($arg === '--state-dir' && isset($argvCopy[$i + 1])) {
        $stateDirOverride = $argvCopy[++$i];
        continue;
    }
    if (str_starts_with($arg, '--state-dir=')) {
        $stateDirOverride = substr($arg, 12);
    }
}

$env = $_ENV + getenv();
if ($stateDirOverride !== null && $stateDirOverride !== '') {
    $env['RIGMESH_STATE_DIR'] = $stateDirOverride;
}

$meshConfig = MeshConfig::fromEnv($env);
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nha-rigmesh-selftest-' . bin2hex(random_bytes(4));

$overrides = new MeshConfig(
    enabled: $meshConfig->enabled,
    stateDir: $meshConfig->stateDir,
    ramCache: $meshConfig->ramCache,
    ramMb: min($meshConfig->ramMb, 64),
    ramSpillDir: $tmpDir . DIRECTORY_SEPARATOR . 'spill',
    auditLogPath: $tmpDir . DIRECTORY_SEPARATOR . 'audit.jsonl',
    identityPath: $tmpDir . DIRECTORY_SEPARATOR . 'identity.json',
    backupDir: $tmpDir . DIRECTORY_SEPARATOR . 'backups',
    shardId: $meshConfig->shardId,
    shardCount: $meshConfig->shardCount,
    peerId: $meshConfig->peerId,
    timeoutSeconds: $meshConfig->timeoutSeconds,
);

$loop = Loop::get();
$runtime = MeshRuntime::create(
    config: $overrides,
    baseDir: $tmpDir,
    ownerId: null,
    logger: null,
    loop: $loop,
);

$report = null;
$runtime->runSelfTest()->then(static function (array $result) use (&$report): void {
    $report = $result;
});
$loop->run();

$runtime->shutdown();
$cleanup = static function (string $dir) use (&$cleanup): void {
    if (! is_dir($dir) || is_link($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($path) && ! is_link($path)) {
            $cleanup($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};
$cleanup($tmpDir);

if (! is_array($report)) {
    fwrite(STDERR, "Self-test did not produce a result.\n");
    exit(1);
}

if ($asJson) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} else {
    echo "=== DiscordPHP-NHA Rigmesh Self-Test ===\n";
    echo 'Overall: ' . strtoupper((string) $report['overall']) . ' | PHP ' . PHP_VERSION . "\n\n";
    foreach ($report['checks'] as $name => $check) {
        $status = strtoupper((string) ($check['status'] ?? 'unknown'));
        $prov = (string) ($check['provenance'] ?? 'untested');
        $detail = '';
        if (isset($check['error']) && is_string($check['error']) && $check['error'] !== '') {
            $detail = ' - ' . $check['error'];
        } elseif (isset($check['entries_verified'])) {
            $detail = ' (entries=' . $check['entries_verified'] . ')';
        } elseif (isset($check['unique_chunk_count'])) {
            $detail = ' (chunks=' . $check['unique_chunk_count'] . ', secrets_excluded=' . (($check['secrets_excluded'] ?? false) ? 'true' : 'false') . ')';
        }
        echo sprintf("%-20s %-10s [%-9s]%s\n", $name, $status, $prov, $detail);
    }
}

exit(($report['ok'] ?? false) === true ? 0 : 1);
