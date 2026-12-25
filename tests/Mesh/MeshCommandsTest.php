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

use NHA\Bot\MeshCommands;
use NHA\Mesh\MeshConfig;
use NHA\Mesh\MeshRuntime;
use NHAUnitTestCase;

/**
 * @covers \NHA\Bot\MeshCommands
 */
final class MeshCommandsTest extends NHAUnitTestCase
{
    private string $tmpDir;
    private MeshRuntime $runtime;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nha-mesh-cmd-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . DIRECTORY_SEPARATOR . 'var', 0o700, true);
        $this->runtime = MeshRuntime::create(
            new MeshConfig(enabled: true, ramCache: false, peerId: 'nha-test'),
            $this->tmpDir,
            ownerId: 'owner-1',
        );
    }

    protected function tearDown(): void
    {
        $this->runtime->shutdown();
        $this->removeTree($this->tmpDir);
    }

    public function testAuthorizationGateEnforcesOwnerOnlyOperations(): void
    {
        $cmds = new MeshCommands(getMockNha(), $this->runtime);

        $this->assertTrue($cmds->authorize('backup', null, false, 'owner-1', true, false)['allowed']);
        $this->assertFalse($cmds->authorize('backup', null, false, 'manager-1', true, true)['allowed']);
        $this->assertFalse($cmds->authorize('shards', null, true, 'manager-1', true, true)['allowed']);
        $this->assertTrue($cmds->authorize('shards', null, false, 'manager-1', true, true)['allowed']);
        $this->assertFalse($cmds->authorize('job', 'submit', false, 'manager-1', true, true)['allowed']);
        $this->assertFalse($cmds->authorize('job', 'cancel', false, 'manager-1', true, true)['allowed']);
        $this->assertTrue($cmds->authorize('job', 'status', false, 'manager-1', true, true)['allowed']);
        $this->assertFalse($cmds->authorize('status', null, false, 'member-1', true, false)['allowed']);
        $this->assertFalse($cmds->authorize('status', null, false, 'manager-1', false, true)['allowed']);
        $this->assertTrue($cmds->authorize('status', null, false, 'owner-1', false, false)['allowed']);
    }

    public function testInteractionIsManagerChecksRawPermissionsBitfield(): void
    {
        $admin = new class {
            public function getRawAttributes(): array
            {
                return ['member' => ['permissions' => (string) (1 << 3)]];
            }
        };
        $manager = new class {
            public function getRawAttributes(): array
            {
                return ['member' => ['permissions' => (string) (1 << 5)]];
            }
        };
        $regular = new class {
            public function getRawAttributes(): array
            {
                return ['member' => ['permissions' => '0']];
            }
        };

        $this->assertTrue(MeshCommands::interactionIsManager($admin));
        $this->assertTrue(MeshCommands::interactionIsManager($manager));
        $this->assertFalse(MeshCommands::interactionIsManager($regular));
    }

    public function testFormatSelfTestAndCacheStats(): void
    {
        $formatted = MeshCommands::formatSelfTestReport([
            'overall' => 'pass_offline_ipc',
            'checks' => [
                'signed_audit' => ['status' => 'pass', 'provenance' => 'measured', 'entries_verified' => 3],
                'local_node_ipc' => ['status' => 'offline', 'provenance' => 'untested', 'error' => 'offline'],
            ],
        ]);
        $this->assertStringContainsString('PASS_OFFLINE_IPC', $formatted);
        $this->assertStringContainsString('entries=3', $formatted);

        $cacheText = MeshCommands::formatCacheStats([
            'capacity_bytes' => 16 * 1048576,
            'used_bytes' => 1048576,
            'page_count' => 2,
            'region_count' => 1,
            'spill_enabled' => true,
            'discord_compress_flag' => false,
            'under_pressure' => false,
            'free_host_ram_percent' => 50,
            'provenance' => 'measured',
        ]);
        $this->assertStringContainsString('compress=false', $cacheText);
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
