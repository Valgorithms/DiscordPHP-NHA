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

use NHA\Mesh\RigmeshBridge;
use NHAUnitTestCase;

use function React\Async\await;

/**
 * @covers \NHA\Mesh\RigmeshBridge
 */
final class RigmeshBridgeTest extends NHAUnitTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nha-mesh-bridge-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testInjectedTransportStripsTokensAndSanitizesOutput(): void
    {
        $bridge = new RigmeshBridge(
            stateDir: '',
            transport: static function (string $op, array $header): array {
                return [
                    'ok' => true,
                    'peer_id' => 'node-a',
                    'token' => 'ipc-secret-should-be-stripped',
                    'header_had_field' => array_key_exists('token', $header),
                    'echo_op' => $op,
                ];
            },
        );

        $res = await($bridge->request('status', ['token' => 'caller-token']));
        $this->assertTrue($res['ok']);
        $this->assertFalse($res['header_had_field']);
        $this->assertArrayNotHasKey('token', $res);
        $this->assertSame('node-a', $res['peer_id']);
    }

    public function testRejectsNonLoopbackIpcDiscovery(): void
    {
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc-token', 'secret-tok');
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
            'schema' => RigmeshBridge::IPC_SCHEMA,
            'host' => '0.0.0.0',
            'port' => 45678,
            'pid' => 1234,
            'token_file' => 'ipc-token',
        ]));

        $bridge = new RigmeshBridge($this->tmpDir);
        $this->assertFalse($bridge->probeAvailable());

        $res = await($bridge->status());
        $this->assertFalse($res['ok']);
        $this->assertTrue($res['offline']);
    }

    public function testRejectsPathTraversalInTokenFile(): void
    {
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
            'schema' => RigmeshBridge::IPC_SCHEMA,
            'host' => '127.0.0.1',
            'port' => 45678,
            'pid' => 1234,
            'token_file' => '../secret',
        ]));

        $bridge = new RigmeshBridge($this->tmpDir);
        $this->assertFalse($bridge->probeAvailable());
    }

    public function testScrubSecretsRedactsKnownSecrets(): void
    {
        $scrubbed = RigmeshBridge::scrubSecrets('failed using super-secret-nha-tok and ok', ['super-secret-nha-tok']);
        $this->assertStringNotContainsString('super-secret-nha-tok', $scrubbed);
        $this->assertStringContainsString('[REDACTED_TOKEN]', $scrubbed);
    }

    public function testRejectsInvalidOpName(): void
    {
        $bridge = new RigmeshBridge($this->tmpDir);
        $res = await($bridge->request('bad op!'));
        $this->assertFalse($res['ok']);
        $this->assertFalse($res['offline']);
    }
}
