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

use NHA\Mesh\MeshAuditTrail;
use NHAUnitTestCase;

/**
 * @covers \NHA\Mesh\MeshAuditTrail
 */
final class MeshAuditTrailTest extends NHAUnitTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nha-mesh-audit-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testSignedChainRecordsVerifiesAndDetectsTampering(): void
    {
        $logPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'rigmesh-audit.jsonl';
        $idPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'rigmesh-identity.json';

        $trail = MeshAuditTrail::create($logPath, $idPath);
        $this->assertTrue($trail->isAvailable());
        $this->assertNotNull($trail->peerId());
        $this->assertNotNull($trail->publicKeyB64());

        $r1 = $trail->record('12345', 'mesh.backup', 'storage_write', 'ok', ['token' => 'secret-should-sanitize']);
        $r2 = $trail->record('autoplay', 'autoplay.start', 'observe', 'ok', ['agent_id' => 42], actorPrefix: 'nha');
        $this->assertNotNull($r1);
        $this->assertNotNull($r2);

        $raw = (string) file_get_contents($logPath);
        $this->assertStringNotContainsString('secret-should-sanitize', $raw);

        $ok = $trail->verify();
        $this->assertTrue($ok['ok']);
        $this->assertSame(2, $ok['entries_verified']);

        // Tamper with the log and confirm verification rejects it.
        file_put_contents($logPath, str_replace('autoplay.start', 'autoplay.hacked', $raw));
        $tampered = $trail->verify();
        $this->assertFalse($tampered['ok']);
    }
}
