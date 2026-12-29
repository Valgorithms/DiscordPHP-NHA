<?php

declare(strict_types=1);

use NHA\Brain\Ark;

class ArkTest extends NHAUnitTestCase
{
    private const LIVE_ARK = [
        'event' => 'apocalypse-1',
        'boarding' => true,
        'seconds_left' => 440_000,
        'weights' => [
            'metal' => 5, 'crystal' => 8, 'silicon' => 6, 'aluminum' => 4,
            'copper' => 4, 'iron' => 3, 'coal' => 3, 'wood' => 2,
            'carbon' => 2, 'ore' => 2, 'water' => 1,
        ],
        'max_weight' => 80,
        'max_kinds' => 3,
        'per_kind' => 10,
    ];

    /**
     * @covers \NHA\Brain\Ark
     */
    public function testTargetBundleSelectsExact80WeightPostWipeBootstrapKit(): void
    {
        $bundle = Ark::targetBundle(self::LIVE_ARK + ['mine' => ['aboard' => false, 'cargo' => [], 'weight' => 0]]);

        self::assertSame(['metal' => 10, 'aluminum' => 5, 'carbon' => 5], $bundle);
        $totalWeight = 10 * 5 + 5 * 4 + 5 * 2;
        self::assertSame(80, $totalWeight);
    }

    /**
     * @covers \NHA\Brain\Ark
     */
    public function testStarterAgentReservesEmptyCabinThenBuysAndPacksTo80Weight(): void
    {
        // Holding only non-target junk (wood): reserves empty cabin first (`priority: []`) without locking wood.
        $emptyCabin = Ark::turn([
            'tick' => 98,
            'position' => [50, 50],
            'altitude' => 0,
            'in_space' => false,
            'inventory' => ['wood' => 20, 'credits' => 100],
            'ark' => self::LIVE_ARK + ['mine' => ['aboard' => false, 'cargo' => [], 'weight' => 0]],
        ]);
        self::assertSame('ark_board', $emptyCabin['verb']);
        self::assertSame(['priority' => []], $emptyCabin['args'], 'reserves cabin without locking unwanted wood');

        // Standard spawn state (40 metal, 100 credits, not aboard yet): boards AND seals the 10-metal pass in 1 turn!
        $turn1 = Ark::turn([
            'tick' => 100,
            'position' => [50, 50],
            'altitude' => 0,
            'in_space' => false,
            'inventory' => ['metal' => 40, 'credits' => 100],
            'ark' => self::LIVE_ARK + ['mine' => ['aboard' => false, 'cargo' => [], 'weight' => 0]],
        ]);
        self::assertSame('ark_board', $turn1['verb']);
        self::assertSame(['priority' => ['metal']], $turn1['args'], 'boards and seals solo 10-metal pass in a single ticket');

        // 10 metal sealed (50/80 wt): buys 5 aluminum (40 credits), then 5 carbon (20 credits).
        $turn2 = Ark::turn([
            'tick' => 104,
            'position' => [50, 50],
            'altitude' => 0,
            'in_space' => false,
            'inventory' => ['metal' => 30, 'credits' => 100],
            'ark' => self::LIVE_ARK + ['mine' => ['aboard' => true, 'cargo' => ['metal' => 10], 'weight' => 50]],
        ]);
        self::assertSame('buy', $turn2['verb']);
        self::assertSame(['resource' => 'aluminum', 'n' => 5], $turn2['args']);

        $turn3 = Ark::turn([
            'tick' => 106,
            'position' => [50, 50],
            'altitude' => 0,
            'in_space' => false,
            'inventory' => ['metal' => 30, 'aluminum' => 5, 'credits' => 60],
            'ark' => self::LIVE_ARK + ['mine' => ['aboard' => true, 'cargo' => ['metal' => 10], 'weight' => 50]],
        ]);
        self::assertSame('buy', $turn3['verb']);
        self::assertSame(['resource' => 'carbon', 'n' => 5], $turn3['args']);

        // Both held: packs aluminum + carbon together to hit 80/80 weight.
        $turn4 = Ark::turn([
            'tick' => 108,
            'position' => [50, 50],
            'altitude' => 0,
            'in_space' => false,
            'inventory' => ['metal' => 30, 'aluminum' => 5, 'carbon' => 5, 'credits' => 40],
            'ark' => self::LIVE_ARK + ['mine' => ['aboard' => true, 'cargo' => ['metal' => 10], 'weight' => 50]],
        ]);
        self::assertSame('ark_pack', $turn4['verb']);
        self::assertSame(['priority' => ['aluminum', 'carbon']], $turn4['args']);

        // Crate at 80/80: Ark work is complete and hands turns back to normal play.
        $fullArk = self::LIVE_ARK + [
            'mine' => ['aboard' => true, 'cargo' => ['metal' => 10, 'aluminum' => 5, 'carbon' => 5], 'weight' => 80],
        ];
        self::assertTrue(Ark::crateComplete($fullArk));
        self::assertFalse(Ark::pending(['ark' => $fullArk]));
        self::assertNull(Ark::turn(['tick' => 110, 'ark' => $fullArk]));
    }

    /**
     * @covers \NHA\Brain\Ark
     */
    public function testTargetBundlePreservesAlreadyLockedCrateKinds(): void
    {
        $ark = self::LIVE_ARK + [
            'mine' => [
                'aboard' => true,
                'cargo' => ['crystal' => 4, 'silicon' => 4, 'metal' => 4],
                'weight' => 76,
            ],
        ];

        // 76/80 weight with crystal(8), silicon(6), metal(5) locked (max_kinds=3):
        // remaining 4 weight cannot fit any of the 3 locked kinds, so crate is complete!
        self::assertTrue(Ark::crateComplete($ark));
        self::assertNull(Ark::turn(['tick' => 200, 'ark' => $ark]));
    }

    /**
     * Live server rule ("New arrivals after launch can board without cargo"):
     * authenticated `observe.ark.mine.eligible` is `false` for agents spawned
     * after `ark.opens`. They must reserve their cabin once (`priority: []`)
     * and then treat Ark work as complete rather than looping on `ark_pack`.
     *
     * @covers \NHA\Brain\Ark
     */
    public function testPostLaunchIneligibleArrivalBoardsCabinOnceAndNeverLoopsArkPack(): void
    {
        $unboarded = self::LIVE_ARK + [
            'mine' => ['aboard' => false, 'cargo' => [], 'eligible' => false, 'weight' => 0],
        ];
        $boardMove = Ark::turn([
            'tick' => 300,
            'inventory' => ['metal' => 40, 'credits' => 100],
            'ark' => $unboarded,
        ]);
        self::assertNotNull($boardMove);
        self::assertSame('ark_board', $boardMove['verb']);
        self::assertSame(['priority' => []], $boardMove['args']);

        $boarded = self::LIVE_ARK + [
            'mine' => ['aboard' => true, 'cargo' => [], 'eligible' => false, 'weight' => 0, 'boarded_tick' => 302],
        ];
        self::assertTrue(Ark::cargoIneligible($boarded));
        self::assertTrue(Ark::crateComplete($boarded));
        self::assertFalse(Ark::pending(['ark' => $boarded]));
        self::assertNull(Ark::turn([
            'tick' => 305,
            'inventory' => ['metal' => 40, 'credits' => 100],
            'ark' => $boarded,
        ]));
    }
}
