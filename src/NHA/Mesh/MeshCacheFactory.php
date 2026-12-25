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

use Discord\Helpers\CacheConfig;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Ram\Cache\RigmeshRamCache;
use Valgorithms\Rigmesh\Ram\EncryptedSpillStore;
use Valgorithms\Rigmesh\Ram\LocalRamSlab;
use Valgorithms\Rigmesh\Ram\MemoryPressureMonitor;
use Valgorithms\Rigmesh\Ram\VirtualRamPool;

use function React\Promise\resolve;

/**
 * Wires rigmesh-ram (LocalRamSlab, MemoryPressureMonitor, optional EncryptedSpillStore,
 * VirtualRamPool, RigmeshRamCache) into DiscordPHP's CacheConfig with double-compression off.
 */
final class MeshCacheFactory
{
    private readonly LocalRamSlab $slab;
    private readonly ?EncryptedSpillStore $spillStore;
    private readonly VirtualRamPool $pool;
    private readonly RigmeshRamCache $cache;
    private readonly CacheConfig $cacheConfig;
    private bool $closed = false;

    private function __construct(
        LocalRamSlab $slab,
        ?EncryptedSpillStore $spillStore,
        VirtualRamPool $pool,
        RigmeshRamCache $cache,
    ) {
        $this->slab = $slab;
        $this->spillStore = $spillStore;
        $this->pool = $pool;
        $this->cache = $cache;
        // PageCodec already applies deflate-1 compression, so keep DiscordPHP's CacheConfig compress flag off.
        $this->cacheConfig = new CacheConfig(
            interface: $cache,
            compress: false,
            sweep: false,
            separator: ':',
        );
    }

    public static function create(
        MeshConfig $config,
        string $spillDir,
        ?LoggerInterface $logger = null,
        ?MemoryPressureMonitor $pressureMonitor = null,
    ): self {
        $capacityBytes = max(1, $config->ramMb) * 1024 * 1024;
        $monitor = $pressureMonitor ?? new MemoryPressureMonitor();

        $spillStore = null;
        if ($spillDir !== '' && ! str_contains($spillDir, "\0")) {
            clearstatcache(true, $spillDir);
            if (! is_link($spillDir)) {
                try {
                    $spillStore = new EncryptedSpillStore($spillDir);
                } catch (Throwable $e) {
                    $logger?->warning('[rigmesh] encrypted RAM spill disabled: ' . PrivacySanitizer::sanitizeString($e->getMessage()));
                }
            } else {
                $logger?->warning('[rigmesh] encrypted RAM spill disabled: spill directory must not be a symlink.');
            }
        }

        $slab = new LocalRamSlab(
            peerId: $config->peerId,
            slabId: 'nha-discord-cache',
            displayName: 'NHA Discord Cache',
            capacityBytes: $capacityBytes,
            pageSizeBytes: 4096,
            compressionEnabled: true,
            pressureMonitor: $monitor,
            provenance: Provenance::Measured,
        );

        $pool = new VirtualRamPool(
            poolId: 'nha-ram-pool',
            displayName: 'NHA RAM Pool',
            members: [$slab],
            pageSizeBytes: 4096,
            replicationFactor: 1,
            spillStore: $spillStore,
            lruCacheMaxPages: 32,
            compressionEnabled: true,
            provenance: Provenance::Measured,
        );

        $cache = new RigmeshRamCache(
            backend: $pool,
            namespace: 'nha',
            compressionEnabled: true,
        );

        return new self($slab, $spillStore, $pool, $cache);
    }

    public function cacheConfig(): CacheConfig
    {
        return $this->cacheConfig;
    }

    public function cache(): RigmeshRamCache
    {
        return $this->cache;
    }

    public function pool(): VirtualRamPool
    {
        return $this->pool;
    }

    public function slab(): LocalRamSlab
    {
        return $this->slab;
    }

    public function hasSpillStore(): bool
    {
        return $this->spillStore !== null;
    }

    /**
     * Return sanitized RAM pool and slab statistics for diagnostics and `/mesh cache`.
     *
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        $poolDesc = $this->pool->descriptor();
        $slabDesc = $this->slab->descriptor();
        $pressure = $this->slab->pressureSample();

        return [
            'pool_id' => $poolDesc->poolId,
            'slab_id' => $slabDesc->slabId,
            'capacity_bytes' => $poolDesc->totalCapacityBytes,
            'used_bytes' => $poolDesc->usedBytes,
            'available_bytes' => $poolDesc->availableBytes,
            'page_size_bytes' => $poolDesc->pageSizeBytes,
            'page_count' => $poolDesc->pageCount,
            'region_count' => $poolDesc->regionCount,
            'spill_enabled' => $this->spillStore !== null,
            'compression_enabled' => $slabDesc->compressionEnabled,
            'discord_compress_flag' => $this->cacheConfig->compress,
            'under_pressure' => $pressure->underPressure,
            'free_host_ram_percent' => $pressure->freeHostRamPercent,
            'pressure_provenance' => $pressure->provenance->value,
            'provenance' => $this->closed ? Provenance::Untested->value : $poolDesc->provenance->value,
            'closed' => $this->closed,
        ];
    }

    /**
     * Exercise a bounded round-trip put/has/get/delete cycle against RigmeshRamCache.
     *
     * @return PromiseInterface<array{ok: bool, status: string, roundtrip_match: bool, deleted: bool, spill_enabled: bool, provenance: string, error?: string}>
     */
    public function selfTest(): PromiseInterface
    {
        if ($this->closed) {
            return resolve([
                'ok' => false,
                'status' => 'fail',
                'roundtrip_match' => false,
                'deleted' => false,
                'spill_enabled' => $this->spillStore !== null,
                'provenance' => Provenance::Measured->value,
                'error' => 'RAM cache is already closed.',
            ]);
        }

        $key = 'selftest:' . bin2hex(random_bytes(8));
        $expected = ['probe' => 'nha-rigmesh', 'nonce' => bin2hex(random_bytes(6))];
        $roundtripMatch = false;
        $hasKey = false;

        return $this->cache->set($key, $expected, 30.0)
            ->then(fn(bool $stored): PromiseInterface => $stored ? $this->cache->has($key) : resolve(false))
            ->then(function (bool $exists) use (&$hasKey, $key): PromiseInterface {
                $hasKey = $exists;

                return $exists ? $this->cache->get($key) : resolve(null);
            })
            ->then(function (mixed $actual) use (&$roundtripMatch, $hasKey, $expected, $key): PromiseInterface {
                $roundtripMatch = $hasKey && $actual === $expected;

                return $this->cache->delete($key);
            })
            ->then(fn(bool $deleted): array => [
                'ok' => $roundtripMatch && $deleted,
                'status' => ($roundtripMatch && $deleted) ? 'pass' : 'fail',
                'roundtrip_match' => $roundtripMatch,
                'deleted' => $deleted,
                'spill_enabled' => $this->spillStore !== null,
                'provenance' => Provenance::Measured->value,
            ])
            ->then(null, fn(Throwable $e): array => [
                'ok' => false,
                'status' => 'fail',
                'roundtrip_match' => false,
                'deleted' => false,
                'spill_enabled' => $this->spillStore !== null,
                'provenance' => Provenance::Measured->value,
                'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
            ]);
    }

    /**
     * Zeroize RAM pages and close/zeroize any encrypted spill store on shutdown.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        try {
            $this->slab->zeroizeAll();
        } catch (Throwable) {
        }

        if ($this->spillStore !== null) {
            try {
                $this->spillStore->zeroizeAll();
                $this->spillStore->close();
            } catch (Throwable) {
            }
        }
    }
}
