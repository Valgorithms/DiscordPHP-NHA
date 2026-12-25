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

namespace Tests\Mesh;

use NHA\Mesh\MeshConfig;
use NHA\Mesh\MeshRuntime;
use NHA\Mesh\RigmeshBridge;
use NHAUnitTestCase;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

use function React\Async\await;

/**
 * @covers \NHA\Mesh\MeshRuntime
 */
final class MeshRuntimeTest extends NHAUnitTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nha-mesh-runtime-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . DIRECTORY_SEPARATOR . 'var', 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testRunSelfTestPassesWithOfflineAndInjectedIpc(): void
    {
        $cfg = new MeshConfig(enabled: true, stateDir: '', ramCache: true, ramMb: 16, peerId: 'nha-test');
        $runtime = MeshRuntime::create($cfg, $this->tmpDir, ownerId: '111222333');

        $offlineReport = await($runtime->runSelfTest());
        $this->assertTrue($offlineReport['ok']);
        $this->assertSame('pass_offline_ipc', $offlineReport['overall']);
        $this->assertSame('pass', $offlineReport['checks']['ram_cache']['status']);
        $this->assertSame('pass', $offlineReport['checks']['signed_audit']['status']);
        $this->assertSame('pass', $offlineReport['checks']['shard_coordinator']['status']);
        $this->assertSame('pass', $offlineReport['checks']['storage_checkpoint']['status']);
        $this->assertSame('offline', $offlineReport['checks']['local_node_ipc']['status']);

        $this->assertTrue($runtime->isOwnerAuthorized('111222333', CapabilityScope::StorageWrite));
        $this->assertFalse($runtime->isOwnerAuthorized('999', CapabilityScope::StorageWrite));

        $runtime->registerLocalShard(3, 42.5, 'ready');
        $runtime->heartbeatLocalShard(4, 39.0, 'ready');
        $this->assertCount(1, $runtime->shardCoordinator()->shards());

        $runtime->shutdown();
        $runtime->shutdown(); // idempotent
        $this->assertCount(0, $runtime->shardCoordinator()->shards());
    }

    public function testHeadlessModeSelfTestPassesWithoutRamCache(): void
    {
        $cfg = new MeshConfig(enabled: true, stateDir: '', ramCache: false, peerId: 'nha-autoplay');
        $bridge = new RigmeshBridge('', transport: static fn(): array => ['ok' => true, 'peer_id' => 'local-daemon']);
        $runtime = MeshRuntime::create($cfg, $this->tmpDir, bridgeOverride: $bridge);

        $this->assertNull($runtime->cacheConfig());
        $report = await($runtime->runSelfTest());
        $this->assertTrue($report['ok']);
        $this->assertSame('pass', $report['overall']);
        $this->assertSame('untested', $report['checks']['ram_cache']['status']);
        $runtime->shutdown();
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && ! is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
