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
use NHAUnitTestCase;

/**
 * @covers \NHA\Mesh\MeshConfig
 */
final class MeshConfigTest extends NHAUnitTestCase
{
    public function testDefaultsAndSanitizedSummary(): void
    {
        $cfg = MeshConfig::fromEnv([]);

        $this->assertTrue($cfg->enabled);
        $this->assertTrue($cfg->ramCache);
        $this->assertSame(MeshConfig::DEFAULT_RAM_MB, $cfg->ramMb);
        $this->assertSame(0, $cfg->shardId);
        $this->assertSame(1, $cfg->shardCount);
        $this->assertSame(MeshConfig::DEFAULT_PEER_ID, $cfg->peerId);
        $this->assertSame(MeshConfig::DEFAULT_TIMEOUT_SECONDS, $cfg->timeoutSeconds);

        $sanitized = $cfg->toSanitizedArray();
        $this->assertArrayNotHasKey('state_dir', $sanitized);
        $this->assertArrayHasKey('state_dir_configured', $sanitized);
    }

    public function testAutoplayDefaultsDisableRamCacheAndUseAutoplayPeerId(): void
    {
        $cfg = MeshConfig::fromEnv([], MeshConfig::DEFAULT_AUTOPLAY_PEER_ID, defaultRamCache: false);

        $this->assertFalse($cfg->ramCache);
        $this->assertSame('nha-autoplay', $cfg->peerId);
    }

    public function testEnvOverridesAndClamping(): void
    {
        $cfg = MeshConfig::fromArray(
            [
                'enabled' => false,
                'ram_mb' => 64,
                'state_dir' => '/data/state',
                'peer_id' => 'from-array',
            ],
            [
                'RIGMESH_ENABLED' => 'true',
                'RIGMESH_IPC_STATE' => '/ipc/override',
                'RIGMESH_STATE_DIR' => '/ipc/ignored',
                'RIGMESH_RAM_CACHE' => '0',
                'RIGMESH_RAM_MB' => '999999',
                'RIGMESH_SHARD_COUNT' => '4',
                'RIGMESH_SHARD_ID' => '9',
                'RIGMESH_PEER_ID' => '127.0.0.1',
                'RIGMESH_TIMEOUT_SECONDS' => '0.01',
            ],
        );

        $this->assertTrue($cfg->enabled);
        $this->assertSame('/ipc/override', $cfg->stateDir);
        $this->assertFalse($cfg->ramCache);
        $this->assertSame(MeshConfig::MAX_RAM_MB, $cfg->ramMb);
        $this->assertSame(4, $cfg->shardCount);
        $this->assertSame(3, $cfg->shardId);
        $this->assertSame(MeshConfig::DEFAULT_PEER_ID, $cfg->peerId);
        $this->assertSame(MeshConfig::MIN_TIMEOUT_SECONDS, $cfg->timeoutSeconds);
    }

    public function testPeerIdRejectsPathTraversal(): void
    {
        $cfg = MeshConfig::fromEnv(['RIGMESH_PEER_ID' => '../evil']);
        $this->assertSame(MeshConfig::DEFAULT_PEER_ID, $cfg->peerId);
    }
}
