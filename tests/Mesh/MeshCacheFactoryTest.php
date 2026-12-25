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

use NHA\Mesh\MeshCacheFactory;
use NHA\Mesh\MeshConfig;
use NHAUnitTestCase;

use function React\Async\await;

/**
 * @covers \NHA\Mesh\MeshCacheFactory
 */
final class MeshCacheFactoryTest extends NHAUnitTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nha-mesh-cache-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testCacheConfigDisablesDoubleCompressionAndRoundTrips(): void
    {
        $config = new MeshConfig(enabled: true, ramCache: true, ramMb: 16, peerId: 'test-nha');
        $factory = MeshCacheFactory::create($config, $this->tmpDir . DIRECTORY_SEPARATOR . 'spill');

        $this->assertFalse($factory->cacheConfig()->compress, 'DiscordPHP CacheConfig compress must stay false with PageCodec deflate-1');
        $this->assertSame(':', $factory->cacheConfig()->separator);
        $this->assertTrue($factory->hasSpillStore());

        $result = await($factory->selfTest());
        $this->assertTrue($result['ok']);
        $this->assertSame('pass', $result['status']);
        $this->assertTrue($result['roundtrip_match']);
        $this->assertTrue($result['deleted']);

        $stats = $factory->stats();
        $this->assertFalse($stats['discord_compress_flag']);
        $this->assertTrue($stats['compression_enabled']);
        $this->assertFalse($stats['closed']);

        $factory->close();
        $this->assertTrue($factory->stats()['closed']);
        $afterClose = await($factory->selfTest());
        $this->assertFalse($afterClose['ok']);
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
