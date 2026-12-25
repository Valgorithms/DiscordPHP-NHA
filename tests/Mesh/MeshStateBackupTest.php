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

use NHA\Mesh\MeshStateBackup;
use NHAUnitTestCase;

/**
 * @covers \NHA\Mesh\MeshStateBackup
 */
final class MeshStateBackupTest extends NHAUnitTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nha-mesh-backup-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testBackupStrictlyAllowlistsStateAndAuditAndExcludesSecrets(): void
    {
        $srcDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'src';
        $backupDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups';
        mkdir($srcDir, 0o700, true);

        $files = [
            'state.json' => '{"default_agent":42}',
            'rigmesh-audit.jsonl' => '{"op":"test"}' . "\n",
            '.env' => 'TOKEN=secret',
            'config.json' => '{"secret":"nope"}',
            'rigmesh-identity.json' => '{"secret_key_b64":"nope"}',
            'NHA_TOKEN' => 'secret-token',
            'ipc-token' => 'secret-ipc',
            'moderation.json' => '{"ignored":true}',
        ];
        $sourceMap = [];
        foreach ($files as $name => $contents) {
            $path = $srcDir . DIRECTORY_SEPARATOR . $name;
            file_put_contents($path, $contents);
            $sourceMap[$name] = $path;
        }

        $backup = new MeshStateBackup($backupDir, 'nha-bot', 4_194_304);
        $res = $backup->backup($sourceMap, 'chk-unit-01');

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['committed']);
        $this->assertSame(['rigmesh-audit.jsonl', 'state.json'], $res['files_included']);
        $this->assertSame(['chk-unit-01'], $backup->listCheckpoints());

        $chkDir = $backupDir . DIRECTORY_SEPARATOR . 'checkpoints' . DIRECTORY_SEPARATOR . 'chk-unit-01';
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'state.json');
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'rigmesh-audit.jsonl');
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . MeshStateBackup::COMMIT_MARKER);
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . '.env');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'config.json');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'rigmesh-identity.json');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'NHA_TOKEN');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'ipc-token');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'moderation.json');
    }

    public function testBackupRejectsInvalidCheckpointId(): void
    {
        $backup = new MeshStateBackup($this->tmpDir . DIRECTORY_SEPARATOR . 'backups', 'nha-bot');
        $res = $backup->backup([], '../escape');

        $this->assertFalse($res['ok']);
        $this->assertFalse($res['committed']);
    }

    public function testSelfTestPasses(): void
    {
        $backup = new MeshStateBackup($this->tmpDir . DIRECTORY_SEPARATOR . 'backups', 'nha-bot');
        $res = $backup->selfTest();

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['secrets_excluded']);
        $this->assertTrue($res['state_backed_up']);
        $this->assertTrue($res['audit_backed_up']);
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
