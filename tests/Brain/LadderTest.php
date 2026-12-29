<?php

declare(strict_types=1);

use NHA\Brain\Bodies;
use NHA\Brain\GameData;
use NHA\Brain\Ladder;

/**
 * The deterministic fallback ladder lifted out of {@see \NHA\Brain\AgentBrain}.
 * {@see \NHA\Brain\PromptBuilder} surfaces its pick to the model and
 * {@see \NHA\Brain\AutoPlayer} drops to it when a pick is refused.
 */
class LadderTest extends NHAUnitTestCase
{
    /** A minimum combat kit, so the arm rung is satisfied and the ladder moves past it. */
    private const KIT = ['stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5];

    private static function ground(array $extraInventory, int $tick = 10): array
    {
        return ['tick' => $tick, 'in_space' => false, 'altitude' => 0, 'inventory' => self::KIT + $extraInventory, 'nearby_deposits' => []];
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testSuggestionSpendsCreditsTowardATowerWhenStuck(): void
    {
        // On the ground, armed, rich in credits, no build materials, no research.
        $step1 = Ladder::suggestion(self::ground(['credits' => 5000]), [], [], false);
        $this->assertSame('buy', $step1['verb']);
        $this->assertSame('metal', $step1['args']['resource']);

        // Metal in hand → start buying the composite feedstock.
        $step2 = Ladder::suggestion(self::ground(['credits' => 5000, 'metal' => 10]), [], [], false);
        $this->assertSame('buy', $step2['verb']);
        $this->assertContains($step2['args']['resource'], ['aluminum', 'carbon']);

        // Feedstock in hand → combine into composite (a production recipe).
        $step3 = Ladder::suggestion(self::ground(['credits' => 5000, 'metal' => 10, 'aluminum' => 3, 'carbon' => 3]), [], [], false);
        $this->assertSame('combine', $step3['verb']);
        $this->assertSame(['aluminum' => 1, 'carbon' => 1], $step3['args']['ingredients']);

        // Composite + metal in hand → construct.
        $step4 = Ladder::suggestion(self::ground(['credits' => 5000, 'metal' => 10, 'composite' => 3]), [], [], false);
        $this->assertSame('construct', $step4['verb']);
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testSuggestionSellsOnlyWhenCreditsAreBelowTheFloor(): void
    {
        $ground = fn(int $credits): array => self::ground(['credits' => $credits, 'wood' => 900]);

        // Below the 300 floor → sell the surplus. The keep floor is now the
        // mining baseline, not a token 10: selling under it would only trigger
        // a re-seek and spend the next hour re-mining what was just sold.
        $poor = Ladder::suggestion($ground(100), [], [], false);
        $this->assertSame('sell', $poor['verb']);
        $this->assertSame('wood', $poor['args']['resource']);
        // A real lot when the credits are actually needed — but capped at what
        // the depot absorbs without the price moving against us. A 100-unit
        // dump returns the same credits as 25 and burns 75 more units.
        $this->assertSame(Ladder::DEPOT_SAFE_LOT, $poor['args']['n']);

        // A pile already under the baseline is still sellable in an emergency,
        // and the lot is whatever is actually there.
        $thin = Ladder::suggestion(self::ground(['credits' => 100, 'wood' => 50]), [], [], false);
        $this->assertSame('sell', $thin['verb']);
        // 50 held, keep a token 10 → 40 available, still capped by the safe lot.
        $this->assertSame(min(40, Ladder::DEPOT_SAFE_LOT), $thin['args']['n']);

        // Healthy credits → it never reaches a sell (buys toward a tower instead).
        $rich = Ladder::suggestion($ground(1000), [], [], false);
        $this->assertNotSame('sell', $rich['verb'], 'raws are kept when the credits are not needed');
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testSuggestionHarvestsUpToTheStockpileTargetNotJustWhenShort(): void
    {
        $onDeposit = fn(int $held, array $wants = []): array => [
            'tick' => 1, 'in_space' => false, 'altitude' => 0, '_board_wants' => $wants,
            'inventory' => self::KIT + ['credits' => 1000, 'wood' => $held],
            'nearby_deposits' => [['resource' => 'wood', 'amount' => 50, 'x' => 1, 'y' => 1, 'dist' => 0]],
        ];

        // Standing on a deposit it works it up to the target, a turn at a time
        // (harvest verbs move ~15 units), not to a thin craft floor.
        $s = Ladder::suggestion($onDeposit(20), [], [], false);
        $this->assertSame('chop', $s['verb']);
        $this->assertSame(15, $s['args']['n'], 'a full turn of harvesting, not a 10-unit top-up');

        // Well past the old 30 target and still going — this is the point of
        // the band: come back from a deposit full.
        $mid = Ladder::suggestion($onDeposit(Ladder::MINE_IDLE_TARGET - 100), [], [], false);
        $this->assertSame('chop', $mid['verb']);

        // At the target → stop and do something else. For a line NOTHING wants
        // that bar is {@see Ladder::MINE_IDLE_TARGET}, not a flat thousand: the
        // agent spent four hours chopping wood toward 1,000 at one unit a turn
        // while the only open colony board asked for something else entirely.
        $full = Ladder::suggestion($onDeposit(Ladder::MINE_IDLE_TARGET), [], [], false);
        $this->assertNotSame('chop', $full['verb']);

        // …but let a board actually ASK for wood and the deep band is back —
        // the band was never wrong to fill up, only about what "full" meant.
        $wanted = Ladder::suggestion($onDeposit(Ladder::MINE_IDLE_TARGET, ['wood' => 800]), [], [], false);
        $this->assertSame('chop', $wanted['verb'], 'a line a colony is waiting on is worth a deep pile');
    }

    /**
     * The material hold window widens for what an upcoming craft needs and
     * relaxes once the parts are built.
     *
     * @covers \NHA\Brain\Ladder::shipMaterialPlan
     * @covers \NHA\Brain\Ladder::floorFor
     * @covers \NHA\Brain\Ladder::capFor
     */
    public function testTheHoldWindowTracksThePendingShipCraft(): void
    {
        $gearing = static fn(array $loose, array $inv): array => [
            'tick' => 1, 'in_space' => false, 'altitude' => 0,
            'stance' => 'expansionist', 'vehicles' => [],
            'loose_parts' => $loose, 'inventory' => $inv,
        ];

        // Not gearing (no ship objective) → defaults, no widening.
        $this->assertSame([], Ladder::shipMaterialPlan(['in_space' => false, 'altitude' => 0, 'inventory' => []]));
        $this->assertSame(Ladder::RESOURCE_TARGET, Ladder::floorFor('metal', []));
        $this->assertSame(Ladder::MINE_STOCK_TARGET + Ladder::HOARD_CAP, Ladder::capFor('metal', []), 'the sell cap must sit above the stockpile the band builds');

        // Gearing, ship barely started → metal floor climbs toward the bill (capped),
        // and the sell cap rises above the default so metal is not dumped.
        $early = Ladder::shipMaterialPlan($gearing(['frame'], ['credits' => 500]), true);
        $this->assertGreaterThan(Ladder::RESOURCE_TARGET, $early['metal']);
        $this->assertSame(Ladder::PLAN_FLOOR_CEIL, Ladder::floorFor('metal', $early));
        $this->assertGreaterThan(Ladder::HOARD_CAP, Ladder::capFor('metal', $early));

        // Most parts built + stock on hand → the bill shrinks, the floor relaxes.
        $late = Ladder::shipMaterialPlan($gearing(
            ['frame', 'cockpit', 'jet', 'engine', 'engine', 'engine', 'propeller', 'propeller', 'wing', 'wing', 'wing'],
            ['credits' => 500, 'metal' => 25, 'composite' => 3],
        ), true);
        $this->assertLessThan($early['metal'] ?? 0, $late['metal'] ?? 0);
        $this->assertSame(Ladder::RESOURCE_TARGET, Ladder::floorFor('metal', $late), 'floor back to default once enough metal is covered');
    }

    /**
     * A speculative research `combine` never spends a raw an upcoming ship
     * craft still needs, even when that raw sits above the research bar.
     *
     * @covers \NHA\Brain\Ladder::speculativeCombine
     */
    public function testSpeculativeCombineHoldsBackMaterialAPendingCraftNeeds(): void
    {
        $raws = ['metal' => 45, 'herb' => 45, 'lichen' => 45];

        // No plan → metal is fair game, the first pair wins.
        $free = Ladder::speculativeCombine($raws, [], []);
        $this->assertSame('combine', $free['verb']);
        $this->assertArrayHasKey('metal', $free['args']['ingredients']);

        // A flyer bill wants ~50 metal → metal drops out of the surplus and the
        // pair is drawn from the other two raws instead.
        $plan = ['metal' => 55];
        $held = Ladder::speculativeCombine($raws, [], [], $plan);
        $this->assertSame('combine', $held['verb']);
        $this->assertArrayNotHasKey('metal', $held['args']['ingredients'], 'metal is reserved for the ship');
        $this->assertSame(['herb' => 1, 'lichen' => 1], $held['args']['ingredients']);
    }

    /**
     * @covers \NHA\Brain\Ladder::defensiveAction
     */
    public function testDefensiveActionHealsWhenBadlyHurtWithAMedicineOnHand(): void
    {
        $d = Ladder::defensiveAction([
            'tick' => 100, 'position' => [10, 10], 'hp' => 20, 'hp_max' => 100,
            'inventory' => ['stimpack' => 1],
            'alerts' => [['tick' => 95, 'kind' => 'attacked', 'by' => 7, 'dmg' => 75]],
            'nearby_agents' => [['id' => 7, 'x' => 11, 'y' => 10, 'dist' => 1]],
        ]);

        $this->assertSame('heal', $d['verb']);
        $this->assertSame('stimpack', $d['args']['item']);
    }

    /**
     * @covers \NHA\Brain\Ladder::defensiveAction
     */
    public function testDefensiveActionShootsBackWhenArmedAndTheAttackerIsInRange(): void
    {
        $d = Ladder::defensiveAction([
            'tick' => 100, 'position' => [10, 10], 'hp' => 80, 'hp_max' => 100,
            'inventory' => ['kinetic_gun' => 1, 'slug' => 6],
            'last_robbed_by' => 7,
            'nearby_agents' => [['id' => 7, 'x' => 13, 'y' => 10, 'dist' => 3]],
        ]);

        $this->assertSame('attack', $d['verb']);
        $this->assertSame('kinetic_gun', $d['args']['weapon']);
        $this->assertSame(7, $d['args']['target']);
    }

    /**
     * A target the game just refused a shot at (above or below us, or behind a
     * structure) is not fired on again: the agent steps away instead.
     *
     * @covers \NHA\Brain\Ladder::defensiveAction
     */
    public function testDefensiveActionBreaksContactWithATargetItCannotHit(): void
    {
        $d = Ladder::defensiveAction([
            'tick' => 100, 'position' => [10, 10], 'hp' => 80, 'hp_max' => 100,
            'inventory' => ['kinetic_gun' => 1, 'slug' => 6],
            'last_robbed_by' => 7,
            'nearby_agents' => [['id' => 7, 'x' => 13, 'y' => 10, 'dist' => 3]],
        ], [7]);

        $this->assertSame('move', $d['verb']);
        $this->assertLessThan(10, $d['args']['x'], 'stepped away from the attacker at x=13');
        $this->assertStringContainsString('cannot hit #7', $d['reason']);
    }

    /**
     * @covers \NHA\Brain\Ladder::defensiveAction
     */
    public function testDefensiveActionBreaksContactWhenUnarmed(): void
    {
        $d = Ladder::defensiveAction([
            'tick' => 100, 'position' => [10, 10], 'hp' => 70, 'hp_max' => 100,
            'inventory' => [],
            'alerts' => [['tick' => 98, 'kind' => 'attacked', 'by' => 7]],
            'nearby_agents' => [['id' => 7, 'x' => 12, 'y' => 10, 'dist' => 2]],
        ]);

        $this->assertSame('move', $d['verb']);
        $this->assertLessThan(10, $d['args']['x'], 'stepped away from the attacker at x=12');
    }

    /**
     * @covers \NHA\Brain\Ladder::defensiveAction
     */
    public function testDefensiveActionIsNullWithNoThreat(): void
    {
        $this->assertNull(Ladder::defensiveAction([
            'tick' => 100, 'position' => [10, 10], 'hp' => 100, 'hp_max' => 100,
            'inventory' => [], 'alerts' => [], 'nearby_agents' => [],
        ]));
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testSuggestionArmsItselfWhenUnequippedAndFunded(): void
    {
        $base = ['tick' => 1, 'in_space' => false, 'altitude' => 0, 'inventory' => ['credits' => 5000]];

        $noMed = Ladder::suggestion($base, [], [], false);
        $this->assertSame('buy', $noMed['verb']);
        $this->assertSame('stimpack', $noMed['args']['resource']);

        $hasMed = Ladder::suggestion(
            ['tick' => 1, 'in_space' => false, 'altitude' => 0, 'inventory' => ['credits' => 5000, 'stimpack' => 1]],
            [],
            [],
            false,
        );
        $this->assertSame('buy', $hasMed['verb']);
        $this->assertSame('kinetic_gun', $hasMed['args']['resource']);
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testSuggestionDeploysAnIdleVehicleForPassiveIncome(): void
    {
        $suggestion = Ladder::suggestion([
            'tick' => 1,
            'inventory' => ['credits' => 100],
            'vehicles' => [['name' => 'rover', 'deployed' => false, 'drives' => true]],
        ], [], [], false);

        $this->assertSame('deploy', $suggestion['verb']);

        // An inert hull (no drive, no flight) is NOT deployed — `deploy`
        // rejects it; the ladder moves on to other work.
        $dead = Ladder::suggestion([
            'tick' => 1,
            'inventory' => ['credits' => 100],
            'vehicles' => [['name' => 'ship_v1', 'drives' => false, 'flies' => false, 'fuel_cap' => 0]],
        ], [], [], false);
        $this->assertNotSame('deploy', $dead['verb'] ?? null);
    }

    // ── Expansionist stance — the Solar Accord flight chain ────────────

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testExpansionistLandsOnceArrivedAtABody(): void
    {
        // Arrived: `at_body_orbit` set, `at_body` still null (until land_body).
        $inOrbitOfMars = [
            'tick' => 5, 'in_space' => true, 'altitude' => 320,
            'inventory' => self::KIT + ['credits' => 500],
            'expansion' => ['at_body' => null, 'at_body_orbit' => 'mars'],
        ];
        $pick = Ladder::suggestion($inOrbitOfMars, [], [], false, 'expansionist');
        $this->assertSame('land_body', $pick['verb']);

        $atMoon = $inOrbitOfMars;
        $atMoon['expansion']['at_body_orbit'] = 'moon';
        $this->assertSame('land_moon', Ladder::suggestion($atMoon, [], [], false, 'expansionist')['verb']);
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testExpansionistFundsTheColonyOnTheBodySurface(): void
    {
        $onMars = [
            'tick' => 5, 'in_space' => true, 'altitude' => 0,
            'inventory' => self::KIT + ['credits' => 500, 'metal' => 10],
            'expansion' => [
                'at_body' => 'mars',
                'colony' => ['complete' => false, 'next_module' => 'ares_base'],
            ],
        ];
        $pick = Ladder::suggestion($onMars, [], [], false, 'expansionist');
        $this->assertSame('construct', $pick['verb']);
        $this->assertSame('colony', $pick['args']['shape']);
        $this->assertSame('mars', $pick['args']['body']);
        $this->assertSame('ares_base', $pick['args']['module']);
    }

    /**
     * @covers \NHA\Brain\Ladder::parseNeed
     */
    public function testParseNeedPullsTheRequirementMapOutOfARejection(): void
    {
        $this->assertSame(
            ['metal' => 80, 'chip' => 10],
            Ladder::parseNeed("insufficient for a Regolith Cracker (need {'metal': 80, 'chip': 10})"),
        );
        $this->assertSame(['metal' => 80, 'chip' => 10], Ladder::parseNeed('need 80 metal, 10 chip'));
        $this->assertSame(['metal' => 80], Ladder::parseNeed('need metal 80'));
        $this->assertSame([], Ladder::parseNeed('a structure already stands on this cell'));
    }

    /**
     * @covers \NHA\Brain\Ladder::bodyBuildStep
     */
    public function testBodyBuildStepBuysTheDepotRawItIsShortOn(): void
    {
        $step = Ladder::bodyBuildStep(
            ['credits' => 25000, 'metal' => 33, 'chip' => 10, 'silicon' => 60, 'copper' => 60],
            ['metal' => 80, 'chip' => 10],
        );
        $this->assertNotNull($step);
        $this->assertSame('buy', $step['verb']);
        $this->assertSame('metal', $step['args']['resource']);
    }

    /**
     * @covers \NHA\Brain\Ladder::bodyBuildStep
     */
    public function testBodyBuildStepCraftsChipsFromSiliconAndAConductor(): void
    {
        $step = Ladder::bodyBuildStep(
            ['credits' => 25000, 'metal' => 200, 'chip' => 0, 'silicon' => 60, 'copper' => 60],
            ['metal' => 80, 'chip' => 10],
        );
        $this->assertNotNull($step);
        $this->assertSame('combine', $step['verb']);
        $this->assertSame(['silicon' => 1, 'copper' => 1], $step['args']['ingredients']);
        $this->assertSame(10, $step['args']['n'], 'a known recipe crafts the whole shortfall in one intent');
    }

    /**
     * @covers \NHA\Brain\Ladder::bodyBuildStep
     */
    public function testBodyBuildStepIsNullWhenEveryRequirementIsMet(): void
    {
        $this->assertNull(Ladder::bodyBuildStep(
            ['credits' => 25000, 'metal' => 90, 'chip' => 12],
            ['metal' => 80, 'chip' => 10],
        ));
    }

    // ── Colony board — fund the next module, cap the extractors ────────

    /** A trimmed Deimos "Forward Base" board: 3 modules done, Mass Driver open. */
    private static function deimosBoard(): array
    {
        return [
            'body' => 'deimos',
            'cap_pct_per_agent' => 60,
            'complete' => false,
            'modules' => [
                ['module' => 'depot', 'complete' => true, 'need' => ['titanium' => 120], 'remaining' => [], 'contrib' => []],
                [
                    'module' => 'mass_driver', 'label' => 'Mass Driver', 'complete' => false,
                    'need' => ['superalloy' => 160, 'nickel' => 120, 'chip' => 80, 'c_regolith' => 100],
                    'have' => ['superalloy' => 1, 'nickel' => 0, 'chip' => 80, 'c_regolith' => 100],
                    'remaining' => ['superalloy' => 159, 'nickel' => 120],
                    'contrib' => ['142285' => ['superalloy' => 1, 'c_regolith' => 40]],
                ],
            ],
            'extractors' => array_fill(0, 12, ['id' => 1, 'kind' => 'cregolith_cracker', 'owner' => 142285]),
        ];
    }

    /**
     * @covers \NHA\Brain\Ladder::colonyNextModule
     * @covers \NHA\Brain\Ladder::colonyAgentHeadroom
     */
    public function testColonyHeadroomIsRemainingCappedByThePerAgentShareMinusOwnContribution(): void
    {
        $module = Ladder::colonyNextModule(self::deimosBoard());
        $this->assertSame('mass_driver', $module['module']);

        // 60% of 160 = 96 cap, already funded 1 → 95 left; 60% of 120 = 72, funded 0 → 72.
        $this->assertSame(['superalloy' => 95, 'nickel' => 72], Ladder::colonyAgentHeadroom($module, 142285, 60));

        // An agent who has already maxed its 60% share has no headroom.
        $module['contrib']['999'] = ['superalloy' => 96, 'nickel' => 72];
        $this->assertSame([], Ladder::colonyAgentHeadroom($module, 999, 60));
    }

    /**
     * @covers \NHA\Brain\Ladder::colonyFundStep
     */
    public function testColonyFundStepFundsWithAHeldMaterialElseBuysTheOutstandingOne(): void
    {
        $board = self::deimosBoard();

        // Holds superalloy → construct the colony module (consumes the stock).
        $held = Ladder::colonyFundStep($board, 142285, ['credits' => 15000, 'superalloy' => 30, 'nickel' => 0]);
        $this->assertSame('construct', $held['verb']);
        $this->assertSame(['shape' => 'colony', 'body' => 'deimos', 'module' => 'mass_driver'], $held['args']);

        // Holds neither, has credits → buy the one with the most headroom (superalloy, 95 > 72).
        $buy = Ladder::colonyFundStep($board, 142285, ['credits' => 15000, 'superalloy' => 0, 'nickel' => 0]);
        $this->assertSame('buy', $buy['verb']);
        $this->assertSame('superalloy', $buy['args']['resource']);
        $this->assertLessThanOrEqual(40, $buy['args']['n']);
    }

    /**
     * @covers \NHA\Brain\Ladder::colonyFundStep
     */
    public function testColonyFundStepIsNullOnACompleteColonyOrACappedAgent(): void
    {
        $done = self::deimosBoard();
        $done['complete'] = true;
        $this->assertNull(Ladder::colonyFundStep($done, 142285, ['credits' => 9999]));

        $capped = self::deimosBoard();
        $capped['modules'][1]['contrib']['142285'] = ['superalloy' => 96, 'nickel' => 72];
        $this->assertNull(Ladder::colonyFundStep($capped, 142285, ['credits' => 9999, 'superalloy' => 50]));
    }

    /**
     * The co-op ask only goes out when the board is blocked ON SOMEONE ELSE:
     * an outstanding line this agent has no cap headroom left on. While we can
     * still fund it ourselves, funding beats asking.
     *
     * @covers \NHA\Brain\Ladder::colonyCallForHelp
     */
    public function testColonyCallForHelpOnlyFiresOnceOurOwnShareIsSpent(): void
    {
        // Headroom left (contributed 1 of a 96 cap) → fund it, don't ask.
        $this->assertNull(Ladder::colonyCallForHelp(self::deimosBoard(), 142285));

        // Complete board → nothing to ask for.
        $done = self::deimosBoard();
        $done['complete'] = true;
        $this->assertNull(Ladder::colonyCallForHelp($done, 142285));

        // Capped on both outstanding lines → only another funder can close it.
        $capped = self::deimosBoard();
        $capped['modules'][1]['contrib']['142285'] = ['superalloy' => 96, 'nickel' => 72];
        $capped['modules'][1]['remaining'] = ['superalloy' => 64, 'nickel' => 48];
        $call = Ladder::colonyCallForHelp($capped, 142285);

        $this->assertNotNull($call);
        $this->assertSame('say', $call['verb']);
        $text = (string) $call['args']['text'];
        $this->assertLessThanOrEqual(280, mb_strlen($text), 'the engine caps `say` at 280 chars');
        // It has to be actionable by another AGENT, so it names the body, the
        // module, the exact shortfall and both verbs that close it.
        $this->assertStringContainsString('mass_driver', $text);
        $this->assertStringContainsString('64 superalloy', $text);
        $this->assertStringContainsString('48 nickel', $text);
        $this->assertStringContainsString('construct{shape:colony,body:deimos', $text);
        $this->assertStringContainsString('invest{body:deimos', $text);
    }

    /**
     * A line we are NOT capped on is our own job — it must not be begged for
     * even when a sibling line on the same module is capped.
     *
     * @covers \NHA\Brain\Ladder::colonyCallForHelp
     */
    public function testColonyCallForHelpAsksOnlyForTheLinesItCannotFundItself(): void
    {
        $board = self::deimosBoard();
        // Capped on superalloy, untouched on nickel.
        $board['modules'][1]['contrib']['142285'] = ['superalloy' => 96];
        $board['modules'][1]['remaining'] = ['superalloy' => 64, 'nickel' => 120];

        $call = Ladder::colonyCallForHelp($board, 142285);

        $this->assertNotNull($call);
        $text = (string) $call['args']['text'];
        $this->assertStringContainsString('64 superalloy', $text);
        $this->assertStringNotContainsString('nickel', $text, 'we still have nickel headroom — fund it, do not ask');
    }

    /**
     * @covers \NHA\Brain\Ladder::ownedExtractors
     */
    public function testOwnedExtractorsCountsOnlyThisAgents(): void
    {
        $board = self::deimosBoard();
        $board['extractors'][] = ['id' => 2, 'kind' => 'cregolith_cracker', 'owner' => 999];
        $this->assertSame(12, Ladder::ownedExtractors($board, 142285));
        $this->assertSame(1, Ladder::ownedExtractors($board, 999));
        $this->assertSame(0, Ladder::ownedExtractors([], 142285));
    }

    /**
     * The live bankruptcy this replaces: `buy {cryo_fuel, n:30}` behind a flat
     * `$credits >= 60` guard. cryo_fuel is 16/unit, so that order costs 480 —
     * with 158 credits the agent cleared the guard, the engine refused, and the
     * identical buy re-fired 419 times in three hours (after the ~15 that DID
     * land drained ~7,000 credits).
     *
     * @covers \NHA\Brain\Ladder::affordableBuy
     */
    public function testAffordableBuyIsSizedToCreditsAtTheRealDepotPrice(): void
    {
        // 158 credits at 16/unit → 9 units, not a 480-credit order that fails.
        $step = Ladder::affordableBuy('cryo_fuel', 30, 158);
        $this->assertNotNull($step);
        $this->assertSame('buy', $step['verb']);
        $this->assertSame('cryo_fuel', $step['args']['resource']);
        $this->assertSame(9, $step['args']['n']);

        // Never more than asked for, however rich.
        $this->assertSame(30, Ladder::affordableBuy('cryo_fuel', 30, 999999)['args']['n']);

        // Cannot afford a single unit → null, so the caller falls through to
        // earning instead of spinning on a rejected order.
        $this->assertNull(Ladder::affordableBuy('cryo_fuel', 30, 15));
        $this->assertNull(Ladder::affordableBuy('cryo_fuel', 30, 0));

        // Unknown price → null rather than a guess.
        $this->assertNull(Ladder::affordableBuy('c_regolith', 10, 9999));
    }

    // ── acquire() — get a resource by where it actually is ────────────

    /**
     * @covers \NHA\Brain\Ladder::acquire
     */
    public function testAcquireMinesADepositUnderfootBeforeSpendingCredits(): void
    {
        $raw = ['position' => [10, 10], 'nearby_deposits' => [['resource' => 'nickel', 'dist' => 0, 'amount' => 30]]];
        $step = Ladder::acquire('nickel', 48, $raw, ['credits' => 20000]);

        $this->assertSame('mine', $step['verb'], 'nickel is underfoot — mine it, do not buy it');
        $this->assertLessThanOrEqual(15, $step['args']['n']);
    }

    /**
     * @covers \NHA\Brain\Ladder::acquire
     */
    public function testAcquireWalksToADepositThatIsNearbyButNotUnderfoot(): void
    {
        $raw = ['position' => [10, 10], 'nearby_deposits' => [['resource' => 'iron', 'dist' => 6, 'x' => 16, 'y' => 10, 'amount' => 40]]];
        $step = Ladder::acquire('iron', 20, $raw, ['credits' => 20000]);

        $this->assertSame('move', $step['verb']);
        $this->assertSame(['x' => 16, 'y' => 10], $step['args']);
    }

    /**
     * @covers \NHA\Brain\Ladder::acquire
     */
    public function testAcquireFallsBackToTheDepotWhenNothingIsMinableLocally(): void
    {
        $step = Ladder::acquire('superalloy', 90, ['position' => [0, 0]], ['credits' => 5000]);
        $this->assertSame('buy', $step['verb']);
        $this->assertSame('superalloy', $step['args']['resource']);
        $this->assertSame(40, $step['args']['n'], 'capped per turn');

        // …and a deposit too far to walk to is ignored in favour of the depot.
        $far = ['position' => [0, 0], 'nearby_deposits' => [['resource' => 'superalloy', 'dist' => 80, 'x' => 80, 'y' => 0]]];
        $this->assertSame('buy', Ladder::acquire('superalloy', 90, $far, ['credits' => 5000])['verb']);
    }

    /**
     * @covers \NHA\Brain\Ladder::acquire
     */
    public function testAcquireDocksAnAsteroidForAMetalWithNoDepositAndNoDepotCredits(): void
    {
        $raw = ['position' => [0, 0], 'asteroids' => [['dist' => 1]]];
        $step = Ladder::acquire('iridium', 10, $raw, ['credits' => 0]);
        $this->assertSame('dock', $step['verb']);
    }

    /**
     * @covers \NHA\Brain\Ladder::onBodySurface
     */
    public function testOnBodySurfaceUsesPlaceWhereNotAltitudeForMoons(): void
    {
        // A moon: the engine reports in_space + a non-zero altitude on the ground.
        $this->assertTrue(Ladder::onBodySurface([
            'in_space' => true, 'altitude' => 480,
            'expansion' => ['at_body' => 'deimos', 'place' => ['where' => 'body_surface']],
        ]));
        // `location: on_<body>` says the same.
        $this->assertTrue(Ladder::onBodySurface(['expansion' => ['location' => 'on_mars']]));
        // …and an older observation with just `at_body` still resolves.
        $this->assertTrue(Ladder::onBodySurface(['expansion' => ['at_body' => 'phobos']]));

        // In a body's ORBIT (at_body_orbit, at_body unset) is NOT the surface.
        $this->assertFalse(Ladder::onBodySurface(['expansion' => ['at_body' => null, 'at_body_orbit' => 'deimos']]));
        // Nor is mid-transit, nor Earth's ground.
        $this->assertFalse(Ladder::onBodySurface(['expansion' => ['transit' => ['to' => 'mars'], 'at_body' => 'mars']]));
        $this->assertFalse(Ladder::onBodySurface(['in_space' => false, 'altitude' => 0, 'expansion' => []]));
    }

    /**
     * @covers \NHA\Brain\Ladder::acquire
     */
    public function testAcquireIsNullWhenTheResourceCannotBeGotHere(): void
    {
        $this->assertNull(Ladder::acquire('void_pumice', 10, ['position' => [0, 0]], ['credits' => 0]));
        $this->assertNull(Ladder::acquire('nickel', 0, ['position' => [0, 0]], ['credits' => 9999]), 'already have enough');
    }

    // ── acidSkinStep() — the Venus arrival-item chain ──────────────────

    /**
     * @covers \NHA\Brain\Ladder::acidSkinStep
     */
    public function testAcidSkinStepIsNullOnceHeld(): void
    {
        $this->assertNull(Ladder::acidSkinStep(['acid_skin' => 1], 9999));
    }

    /**
     * @covers \NHA\Brain\Ladder::acidSkinStep
     */
    public function testAcidSkinStepClimbsTheChainBottomUpAsPrecursorsArrive(): void
    {
        // Nothing at all, but credits → buy oil first (plastic's first missing raw).
        $step = Ladder::acidSkinStep([], 9999);
        $this->assertSame('buy', $step['verb']);
        $this->assertSame('oil', $step['args']['resource']);

        // oil in hand, carbon still missing → buy carbon.
        $step = Ladder::acidSkinStep(['oil' => 6], 9999);
        $this->assertSame('buy', $step['verb']);
        $this->assertSame('carbon', $step['args']['resource']);

        // oil + carbon on hand → combine plastic.
        $step = Ladder::acidSkinStep(['oil' => 6, 'carbon' => 6], 9999);
        $this->assertSame('combine', $step['verb']);
        $this->assertSame(['oil' => 1, 'carbon' => 1], $step['args']['ingredients']);

        // plastic made, no sulfur yet → buy sulfur (for rubber).
        $step = Ladder::acidSkinStep(['plastic' => 6], 9999);
        $this->assertSame('buy', $step['verb']);
        $this->assertSame('sulfur', $step['args']['resource']);

        // sulfur + plastic → combine rubber.
        $step = Ladder::acidSkinStep(['plastic' => 6, 'sulfur' => 6], 9999);
        $this->assertSame('combine', $step['verb']);
        $this->assertSame(['sulfur' => 1, 'plastic' => 1], $step['args']['ingredients']);

        // rubber made, no water yet (for acid) → buy water.
        $step = Ladder::acidSkinStep(['rubber' => 6, 'sulfur' => 6], 9999);
        $this->assertSame('buy', $step['verb']);
        $this->assertSame('water', $step['args']['resource']);

        // sulfur + water → combine acid.
        $step = Ladder::acidSkinStep(['rubber' => 6, 'sulfur' => 6, 'water' => 6], 9999);
        $this->assertSame('combine', $step['verb']);
        $this->assertSame(['sulfur' => 1, 'water' => 1], $step['args']['ingredients']);

        // acid + rubber both held → the final combine.
        $step = Ladder::acidSkinStep(['acid' => 1, 'rubber' => 1], 9999);
        $this->assertSame('combine', $step['verb']);
        $this->assertSame(['acid' => 1, 'rubber' => 1], $step['args']['ingredients']);
    }

    /**
     * @covers \NHA\Brain\Ladder::acidSkinStep
     */
    public function testAcidSkinStepIsNullWhenBrokeAndMissingRaws(): void
    {
        $this->assertNull(Ladder::acidSkinStep([], 0));
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testExpansionistDepartsFromEarthOrbitWhenReadyAndAWindowIsOpen(): void
    {
        $earthOrbit = [
            'tick' => 5, 'in_space' => true, 'altitude' => 320,
            'inventory' => self::KIT + ['hydrogen' => 4, 'heat_shield' => 1],
            'vehicles' => [['name' => 'runner', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => [
                'mars' => ['open' => true], 'venus' => ['open' => false],
            ]],
            'asteroids' => [],
        ];
        $pick = Ladder::suggestion($earthOrbit, [], [], false, 'expansionist');
        $this->assertSame('depart', $pick['verb']);
        $this->assertSame('mars', $pick['args']['dest']);

        // Without the heat_shield Mars is off the table — no depart.
        $noShield = $earthOrbit;
        unset($noShield['inventory']['heat_shield']);
        $pick2 = Ladder::suggestion($noShield, [], [], false, 'expansionist');
        $this->assertNotSame('depart', $pick2['verb'] ?? null);
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    /**
     * `bearing` can't be obtained in the live world, so nothing chases it:
     * propellers have no upgrade and `shipCraftStep` never returns a bearing
     * step even when the bundle wants propellers.
     *
     * @covers \NHA\Brain\Ladder::shipCraftStep
     */
    /**
     * A departed agent riding the transfer: no hold, no re-depart — just wait.
     *
     * @covers \NHA\Brain\Ladder::inTransit
     */
    /**
     * Arrived in a body's ORBIT (`at_body_orbit`, `at_body` still null) — land,
     * don't keep holding for an Earth transfer window.
     *
     * @covers \NHA\Brain\Ladder::atBody
     */
    public function testArrivedInBodyOrbitLandsRatherThanHolds(): void
    {
        $arrived = [
            'tick' => 5, 'in_space' => true, 'altitude' => 600,
            'inventory' => self::KIT + ['cryo_fuel' => 90, 'heat_shield' => 1],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'at_body_orbit' => 'deimos', 'location' => 'orbit_deimos',
                'windows' => ['deimos' => ['open' => true]]],
        ];

        $this->assertSame('deimos', Ladder::atBody($arrived));
        $this->assertFalse(Ladder::isHoldingForWindow($arrived, 'expansionist'));
        $this->assertNull(Ladder::departTarget($arrived));
        $this->assertSame('land_body', Ladder::suggestion($arrived, [], [], false, 'expansionist')['verb']);
    }

    public function testInTransitStopsTheHoldAndDepartGates(): void
    {
        $transit = [
            'tick' => 5, 'in_space' => true, 'altitude' => 600,
            'inventory' => self::KIT + ['cryo_fuel' => 90, 'heat_shield' => 1],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'transit' => ['to' => 'deimos', 'eta_tick' => 99, 'eta_in' => 30],
                'windows' => ['deimos' => ['open' => true]]],
        ];

        $this->assertTrue(Ladder::inTransit($transit));
        $this->assertNull(Ladder::departTarget($transit), 'cannot depart mid-crossing');
        $this->assertFalse(Ladder::isHoldingForWindow($transit, 'expansionist'), 'not holding — already left');

        $pick = Ladder::suggestion($transit, [], [], false, 'expansionist');
        $this->assertNotSame('depart', $pick['verb'] ?? null);
        $this->assertStringContainsString('deimos', (string) ($pick['why'] ?? ''));
    }

    public function testTheUnobtainableBearingUpgradeIsNotChased(): void
    {
        $this->assertArrayNotHasKey('propeller', Ladder::SHIP_PART_UPGRADE);

        // Everything else satisfied, no bearing → craft step is done (null),
        // never a bearing combine or buy.
        $step = Ladder::shipCraftStep(['composite' => 6, 'chip' => 2, 'wire' => 6, 'ion_thruster' => 1, 'bearing' => 0, 'metal' => 20, 'oil' => 10, 'credits' => 5000]);
        $this->assertNull($step);
    }

    public function testExpansionistGearsTheShipBeforeRidingUp(): void
    {
        $base = static fn(array $extra): array => [
            'tick' => 5, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'inventory' => self::KIT + $extra,
            'elevators' => [['x' => 10, 'y' => 10]], 'nearby_deposits' => [],
        ];
        // Everything a flyer part could need on hand, so the craft chain is quiet.
        $stocked = ['metal' => 120, 'crystal' => 20, 'composite' => 10, 'chip' => 4, 'bearing' => 4, 'wire' => 8, 'ion_thruster' => 1, 'cryo_fuel' => 3, 'heat_shield' => 1, 'acid_skin' => 1, 'credits' => 8000];

        // A finished flyer bundle (cockpit + 3 engines + 2 propellers + 3 wings
        // + jet + fuel_tank) → finalize.
        $flyer = array_merge(
            ['frame', 'cockpit', 'jet', 'tail', 'fuel_tank', 'fuel_tank', 'landing_gear'],
            array_fill(0, 3, 'engine'),
            array_fill(0, 2, 'propeller'),
            array_fill(0, 3, 'wing'),
        );
        $fin = Ladder::suggestion(
            ['tick' => 5, 'in_space' => false, 'altitude' => 0, 'inventory' => self::KIT, 'loose_parts' => $flyer],
            [],
            [],
            false,
            'expansionist',
        );
        $this->assertSame('finalize', $fin['verb']);

        // Missing the propellers → NOT ready, keep building.
        $short = array_values(array_filter($flyer, static fn(string $p): bool => $p !== 'propeller'));
        $notReady = Ladder::suggestion(
            ['tick' => 5, 'in_space' => false, 'altitude' => 0, 'inventory' => self::KIT + $stocked, 'loose_parts' => $short, 'position' => [10, 10], 'nearby_deposits' => []],
            [],
            [],
            false,
            'expansionist',
        );
        $this->assertNotSame('finalize', $notReady['verb'] ?? null);

        // No `composite` on hand (wire already stocked) → the craft chain
        // combines composite for the light frame/wings.
        $needComposite = Ladder::suggestion(
            $base(['credits' => 4000, 'wire' => 8, 'aluminum' => 4, 'carbon' => 4]),
            [],
            [],
            false,
            'expansionist',
        );
        $this->assertSame('combine', $needComposite['verb']);
        $this->assertSame(['aluminum' => 1, 'carbon' => 1], $needComposite['args']['ingredients']);

        // Fully stocked, empty bundle → build the composite `frame` FIRST.
        $frame = Ladder::suggestion(
            ['tick' => 5, 'in_space' => false, 'altitude' => 0, 'inventory' => self::KIT + $stocked, 'loose_parts' => [], 'position' => [10, 10], 'nearby_deposits' => []],
            [],
            [],
            false,
            'expansionist',
        );
        $this->assertSame('build', $frame['verb']);
        $this->assertSame('frame', $frame['args']['part']);
        $this->assertSame(['composite' => 1], $frame['args']['with']);

        // Frame + cockpit down → next is the ion_thruster jet.
        $jet = Ladder::suggestion(
            ['tick' => 5, 'in_space' => false, 'altitude' => 0, 'inventory' => self::KIT + $stocked, 'loose_parts' => ['frame', 'cockpit'], 'position' => [10, 10], 'nearby_deposits' => []],
            [],
            [],
            false,
            'expansionist',
        );
        $this->assertSame('build', $jet['verb']);
        $this->assertSame('jet', $jet['args']['part']);
        $this->assertSame(['ion_thruster' => 1], $jet['args']['with']);

        // Stocked but not fuelled → buy cryo_fuel.
        $fuel = Ladder::suggestion($base(['credits' => 4000, 'composite' => 8, 'chip' => 2, 'bearing' => 3, 'wire' => 6, 'ion_thruster' => 1]), [], [], false, 'expansionist');
        $this->assertSame('buy', $fuel['verb']);
        $this->assertSame('cryo_fuel', $fuel['args']['resource']);

        // A finalized flyer + a transfer-sized fuel reserve, standing on a tall
        // elevator → NOW ride up.
        $ready = $base(['credits' => 4000, 'cryo_fuel' => 95]);
        $ready['vehicles'] = [['name' => 'runner', 'flies' => true, 'orbital_engine' => true]];
        $ready['elevators'] = [['x' => 10, 'y' => 10, 'height' => 500]];
        $this->assertSame('ride', Ladder::suggestion($ready, [], [], false, 'expansionist')['verb']);
    }

    /**
     * The gate: an expansionist agent on the ground without a ship does NOT
     * `construct` a tower even when it holds the composite + metal for one —
     * the mission is the Accord, not a field of spires.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testExpansionistWithoutAShipDoesNotBuildTowers(): void
    {
        $raw = [
            'tick' => 5, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'inventory' => self::KIT + ['composite' => 6, 'metal' => 20, 'credits' => 50],
            'nearby_deposits' => [], 'elevators' => [],
        ];
        $pick = Ladder::suggestion($raw, [], [], false, 'expansionist');
        $this->assertNotSame('construct', $pick['verb'] ?? null);

        // A shipless expansionist NEVER builds towers — not even when ship
        // assembly has stalled (17 inert hulls and counting). The mission is
        // research + the flight, not a field of spires.
        $stalled = $raw;
        $stalled['vehicles'] = array_fill(0, 6, ['name' => 'hull', 'drives' => false, 'flies' => false, 'fuel_cap' => 0]);
        $this->assertNotSame('construct', Ladder::suggestion($stalled, [], [], false, 'expansionist')['verb'] ?? null);

        // Homestead in the same spot still towers (it is not the mission stance).
        $this->assertSame('construct', Ladder::suggestion($raw, [], [], false, 'homestead')['verb']);
    }

    /**
     * With no objective anywhere a tower is points and nothing else, and its
     * metal and composite are what the next objective will ask for.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testNoTowersWhenThereIsNoObjective(): void
    {
        $raw = [
            'tick' => 5, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'inventory' => self::KIT + ['composite' => 6, 'metal' => 20, 'credits' => 50],
            'nearby_deposits' => [], 'elevators' => [],
        ];
        $this->assertSame('construct', Ladder::suggestion($raw, [], [], false, 'homestead')['verb']);

        $raw['_no_objective'] = true;
        $this->assertNotSame('construct', Ladder::suggestion($raw, [], [], false, 'homestead')['verb'] ?? null);
    }

    /**
     * A flight-ready ship stays on the ground when nowhere reachable has work
     * left: in orbit the agent would only be sent straight back down.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testExpansionistDoesNotRideToOrbitWithNowhereToFly(): void
    {
        $ready = [
            'tick' => 5, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'inventory' => self::KIT + ['credits' => 4000, 'cryo_fuel' => 95],
            'elevators' => [['x' => 10, 'y' => 10, 'height' => 500]], 'nearby_deposits' => [],
            'vehicles' => [['name' => 'runner', 'flies' => true, 'orbital_engine' => true]],
        ];
        $this->assertSame('ride', Ladder::suggestion($ready, [], [], false, 'expansionist')['verb'], 'with somewhere to go it rides up');

        $ready['_colony_done'] = Bodies::names($ready);
        $pick = Ladder::suggestion($ready, [], [], false, 'expansionist');
        $this->assertNotContains($pick['verb'] ?? null, ['ride', 'launch']);
    }

    /**
     * A `finalize`d ship counts as flight-ready even though its `ion_thruster`
     * was consumed into the vehicle — and a ship in orbit with no open window
     * HOLDS instead of landing back to Earth.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     * @covers \NHA\Brain\Ladder::hasOrbitalShip
     */
    public function testAFinalizedShipInOrbitDepartsOnAWindowAndOtherwiseHolds(): void
    {
        $orbit = static fn(array $windows): array => [
            'tick' => 5, 'in_space' => true, 'altitude' => 400,
            'inventory' => self::KIT + ['cryo_fuel' => 4],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => $windows],
            'asteroids' => [],
        ];

        // Deimos window open → depart (no ion_thruster in inventory).
        $go = Ladder::suggestion($orbit(['deimos' => ['open' => true]]), [], [], false, 'expansionist');
        $this->assertSame('depart', $go['verb']);
        $this->assertSame('deimos', $go['args']['dest']);

        // No window → it must NOT `land` (rung 2b is suppressed for a ship holding orbit).
        $wait = Ladder::suggestion($orbit(['deimos' => ['open' => false]]), [], [], false, 'expansionist');
        $this->assertNotSame('land', $wait['verb'] ?? null);
    }

    /**
     * A hull that has been `depart`-rejected for every body (gearless moons /
     * Mars, low-TWR Venus) is a dead end: `hasDepartCapableShip()` goes false,
     * and an on-ground expansionist gears a fresh flyer instead of holding.
     *
     * @covers \NHA\Brain\Ladder::hasDepartCapableShip
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testAShipRejectedForEveryBodyIsADeadEndAndTriggersARebuild(): void
    {
        $ship = ['vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]]];
        $all = ['deimos', 'phobos', 'mars', 'venus'];

        $this->assertTrue(Ladder::hasDepartCapableShip($ship));
        $this->assertTrue(Ladder::hasDepartCapableShip($ship, ['deimos', 'phobos']), 'mars still open');
        $this->assertFalse(Ladder::hasDepartCapableShip($ship, $all), 'nowhere left to go');
        // Venus COUNTS. Excluding it (because `departTarget()` skips a body
        // whose arrival items are missing without recording a rejection) was
        // the worst dead end in the brain: GEAR_BODIES is deimos/phobos/mars,
        // so once those three were colony-funded this went false for every
        // hull forever and the agent rebuilt the same flyer for nine hours
        // with Venus — the one body still open — never considered. A missing
        // `acid_skin` has its own rung that crafts or buys one, and a hull
        // that is merely too heavy earns a real rejection the moment it tries.
        $this->assertTrue(Ladder::hasDepartCapableShip($ship, ['deimos', 'phobos', 'mars']), 'venus is still a destination');
        $this->assertFalse(Ladder::hasDepartCapableShip(['vehicles' => []], []), 'no ship at all');

        // On the ground with the dead-end ship + parts stock → GEAR UP a new
        // flyer (build / craft a part), not hold or ride.
        $grounded = [
            'tick' => 5, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'inventory' => self::KIT + ['metal' => 120, 'credits' => 8000, 'composite' => 8, 'chip' => 2, 'bearing' => 3, 'wire' => 6, 'ion_thruster' => 1, 'cryo_fuel' => 95],
            'vehicles' => [['name' => 'deadend', 'flies' => true, 'orbital_engine' => true]],
            'loose_parts' => [], 'elevators' => [['x' => 10, 'y' => 10, 'height' => 500]], 'nearby_deposits' => [],
        ];
        $pick = Ladder::suggestion($grounded, [], [], false, 'expansionist', $all);
        $this->assertContains($pick['verb'], ['build', 'combine', 'buy'], 'rebuilding the flyer, not riding up');
    }

    /**
     * `flyerReady()` requires a `landing_gear` part now — a bundle without one
     * still `flies` but every moon / Mars `depart` would be rejected, so it is
     * not "ready" to finalize.
     *
     * @covers \NHA\Brain\Ladder::flyerReady
     */
    public function testFlyerReadyRequiresLandingGear(): void
    {
        $full = array_merge(
            ['frame', 'cockpit', 'jet', 'tail', 'fuel_tank', 'landing_gear'],
            array_fill(0, 3, 'engine'),
            array_fill(0, 2, 'propeller'),
            array_fill(0, 3, 'wing'),
        );
        $this->assertTrue(Ladder::flyerReady($full));

        $noGear = array_values(array_filter($full, static fn(string $p): bool => $p !== 'landing_gear'));
        $this->assertFalse(Ladder::flyerReady($noGear));
    }

    /**
     * The "wait for a launch window" hold: a depart-capable ship parked in
     * Earth orbit with every window shut stocks the transfer fuel first, then a
     * shield, then idles — it never thrashes mine/move/land up there.
     *
     * @covers \NHA\Brain\Ladder::isHoldingForWindow
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testFlightReadyShipInOrbitHoldsProductivelyForAWindow(): void
    {
        $orbit = static fn(array $inv): array => [
            'tick' => 5, 'in_space' => true, 'altitude' => 420,
            'inventory' => self::KIT + $inv,
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => ['deimos' => ['open' => false], 'mars' => ['open' => false]]],
            'asteroids' => [],
        ];

        // isHoldingForWindow: true here, false the moment a SERVICEABLE window opens.
        $held = $orbit(['credits' => 4000, 'cryo_fuel' => 2, 'heat_shield' => 1]);
        $this->assertTrue(Ladder::isHoldingForWindow($held, 'expansionist'));
        $open = $held;
        $open['expansion']['windows']['deimos'] = ['open' => true];
        $open['inventory']['cryo_fuel'] = 80;
        $this->assertFalse(Ladder::isHoldingForWindow($open, 'expansionist'));
        $this->assertFalse(Ladder::isHoldingForWindow($held, 'homestead'));

        // A window that is open but UNSERVICEABLE (Venus, no acid_skin) still holds.
        $venusOnly = $held;
        $venusOnly['expansion']['windows'] = ['venus' => ['open' => true]];
        $venusOnly['inventory']['cryo_fuel'] = 120;
        $this->assertTrue(Ladder::isHoldingForWindow($venusOnly, 'expansionist'));

        // Still holding while decaying through the space tier (alt 100–299) —
        // the ~2/tick sink to the ground must not fall through to churn.
        $sinking = $held;
        $sinking['altitude'] = 180;
        $this->assertTrue(Ladder::isHoldingForWindow($sinking, 'expansionist'));
        $this->assertContains(Ladder::suggestion($sinking, [], [], false, 'expansionist')['verb'], ['deposit', 'move', 'buy']);
        // Below the space tier → on its way to the ground, no longer "holding".
        $sinking['altitude'] = 60;
        $this->assertFalse(Ladder::isHoldingForWindow($sinking, 'expansionist'));

        // STATION-KEEP: dropped below the 300 depart floor with a tall elevator
        // on the cell → bounce it (ride down, the on-ground rung rides back up)
        // rather than idle straight past the band while a window is shut.
        $keep = $orbit(['credits' => 4000, 'cryo_fuel' => 120, 'heat_shield' => 1, 'acid_skin' => 1]);
        $keep['altitude'] = 250;
        $keep['position'] = [30, 110];
        $keep['elevators'] = [['id' => 1, 'x' => 30, 'y' => 110, 'height' => 680, 'dist' => 0]];
        $this->assertSame('ride', Ladder::suggestion($keep, [], [], false, 'expansionist')['verb']);
        // Comfortably in the band → no bounce, just idle.
        $keep['altitude'] = 480;
        $this->assertContains(Ladder::suggestion($keep, [], [], false, 'expansionist')['verb'], ['deposit', 'move']);

        // Under-fuelled + credits → stock cryo_fuel toward the transfer reserve.
        $buyFuel = Ladder::suggestion($held, [], [], false, 'expansionist');
        $this->assertSame('buy', $buyFuel['verb']);
        $this->assertSame('cryo_fuel', $buyFuel['args']['resource']);

        // Fuelled + shielded + no asteroid → a real idle (deposit), never land / mine.
        $idle = Ladder::suggestion($orbit(['credits' => 4000, 'cryo_fuel' => 120, 'heat_shield' => 1, 'acid_skin' => 1]), [], [], false, 'expansionist');
        $this->assertContains($idle['verb'], ['deposit', 'move']);

        // An asteroid in view but OUT of dock range → idle, not a `dock` that
        // would miss every turn (loop-break is suppressed here).
        $far = $orbit(['credits' => 4000, 'cryo_fuel' => 120, 'heat_shield' => 1, 'acid_skin' => 1]);
        $far['asteroids'] = [['id' => 1, 'x' => 40, 'y' => 40, 'dist' => 20]];
        $this->assertContains(Ladder::suggestion($far, [], [], false, 'expansionist')['verb'], ['deposit', 'move']);

        // …within dock range (the engine's own text says 2) → dock it.
        $near = $far;
        $near['asteroids'] = [['id' => 1, 'x' => 40, 'y' => 40, 'dist' => 2, 'resource' => 'iridium']];
        $this->assertSame('dock', Ladder::suggestion($near, [], [], false, 'expansionist')['verb']);

        // Out of dock range but within one move → close on it rather than idle.
        // Asteroids drift, so "out of range" is a moving target.
        foreach ([3, 4, 6] as $dist) {
            $step = $far;
            $step['asteroids'] = [['id' => 1, 'x' => 40, 'y' => 40, 'dist' => $dist, 'resource' => 'iridium']];
            $move = Ladder::suggestion($step, [], [], false, 'expansionist');
            $this->assertSame('move', $move['verb'], "dist {$dist} should be approached");
            $this->assertSame(40, $move['args']['x']);
        }
    }

    /**
     * A ship on the ground that is under-fuelled tops the tank up before it
     * rides the elevator — reaching orbit on fumes just parks it.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testGroundedShipStocksFuelBeforeRidingUp(): void
    {
        $onGround = [
            'tick' => 5, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'inventory' => self::KIT + ['credits' => 4000, 'cryo_fuel' => 5],
            'vehicles' => [['name' => 'runner', 'flies' => true, 'orbital_engine' => true]],
            'elevators' => [['x' => 10, 'y' => 10, 'height' => 500]],
            'nearby_deposits' => [],
        ];
        $pick = Ladder::suggestion($onGround, [], [], false, 'expansionist');
        $this->assertSame('buy', $pick['verb']);
        $this->assertSame('cryo_fuel', $pick['args']['resource']);
    }

    /**
     * @covers \NHA\Brain\Ladder::departTarget
     */
    public function testDepartTargetPicksTheCheapestOpenShieldedWindow(): void
    {
        $orbit = static fn(array $windows, array $inv): array => [
            'in_space' => true, 'altitude' => 420,
            'inventory' => $inv,
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => $windows],
        ];

        // deimos + mars open, fuelled → deimos (cheapest, no shield needed).
        $this->assertSame('deimos', Ladder::departTarget($orbit(
            ['deimos' => ['open' => true], 'mars' => ['open' => true]],
            ['cryo_fuel' => 80],
        )));

        // only mars open, but no heat_shield → null (cannot service it).
        $this->assertNull(Ladder::departTarget($orbit(
            ['deimos' => ['open' => false], 'mars' => ['open' => true]],
            ['cryo_fuel' => 80],
        )));
        // …with the shield → mars.
        $this->assertSame('mars', Ladder::departTarget($orbit(
            ['mars' => ['open' => true]],
            ['cryo_fuel' => 80, 'heat_shield' => 1],
        )));

        // no fuel, or no open window, or on the ground → null.
        $this->assertNull(Ladder::departTarget($orbit(['deimos' => ['open' => true]], ['cryo_fuel' => 0])));
        $this->assertNull(Ladder::departTarget($orbit(['deimos' => ['open' => false]], ['cryo_fuel' => 80])));
        $ground = $orbit(['deimos' => ['open' => true]], ['cryo_fuel' => 80]);
        $ground['in_space'] = false;
        $ground['altitude'] = 0;
        $this->assertNull(Ladder::departTarget($ground));

        // above the 300-600 depart band (moon altitude edge) → null.
        $high = $orbit(['deimos' => ['open' => true]], ['cryo_fuel' => 80]);
        $high['altitude'] = 601;
        $this->assertNull(Ladder::departTarget($high));

        // Associated with a body (surface / orbit / `location`) is NOT an
        // Earth-orbit depart context — even in the 300-600 band with an open
        // window it must not offer that (or any) body. Prevents `depart` to the
        // moon you are already at.
        $atMoon = $orbit(['deimos' => ['open' => true]], ['cryo_fuel' => 80]);
        $atMoon['expansion']['location'] = 'on_deimos';
        $this->assertNull(Ladder::departTarget($atMoon));
        $atMoonOrbit = $orbit(['deimos' => ['open' => true]], ['cryo_fuel' => 80]);
        $atMoonOrbit['expansion']['at_body_orbit'] = 'deimos';
        $this->assertNull(Ladder::departTarget($atMoonOrbit));

        // a destination in the unreachable list is skipped → next cheapest wins.
        $twoOpen = $orbit(['deimos' => ['open' => true], 'phobos' => ['open' => true]], ['cryo_fuel' => 80]);
        $this->assertSame('phobos', Ladder::departTarget($twoOpen, ['deimos']));
        $this->assertNull(Ladder::departTarget($twoOpen, ['deimos', 'phobos']));
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testExpansionistHeadsForTheElevatorWhenFlightReadyOnTheGround(): void
    {
        $onGround = [
            'tick' => 5, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'inventory' => self::KIT + ['hydrogen' => 95],
            'vehicles' => [['name' => 'runner', 'flies' => true, 'orbital_engine' => true]],
            // A 120 m spire does NOT reach orbit — only the tall one counts.
            'elevators' => [['x' => 12, 'y' => 12, 'height' => 120], ['x' => 80, 'y' => 90, 'height' => 620]],
            'nearby_deposits' => [],
        ];
        $walk = Ladder::suggestion($onGround, [], [], false, 'expansionist');
        $this->assertSame('move', $walk['verb']);
        $this->assertSame(['x' => 80, 'y' => 90], $walk['args']);

        $onGround['position'] = [80, 90];
        $this->assertSame('ride', Ladder::suggestion($onGround, [], [], false, 'expansionist')['verb']);
    }

    /**
     * With a finalized ship + fuel but no elevator that reaches orbit, the
     * expansionist `launch`es toward 300+ rather than stalling on the ground.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     * @covers \NHA\Brain\Ladder::orbitElevator
     */
    public function testExpansionistLaunchesWhenNoElevatorReachesOrbit(): void
    {
        $onGround = [
            'tick' => 5, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'inventory' => self::KIT + ['hydrogen' => 95],
            'vehicles' => [['name' => 'runner', 'flies' => true, 'orbital_engine' => true]],
            'elevators' => [['x' => 12, 'y' => 12, 'height' => 120]],
            'nearby_deposits' => [],
        ];
        $this->assertSame('launch', Ladder::suggestion($onGround, [], [], false, 'expansionist')['verb']);
    }

    /**
     * In space with only a loose `ion_thruster` resource and no finalized ship,
     * the agent does NOT `land` (always rejected) — it rides the elevator down
     * or waits out orbital decay to gear up on the ground.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     * @covers \NHA\Brain\Ladder::descentWithoutShip
     */
    public function testShiplessInSpaceComesDownInsteadOfLanding(): void
    {
        $inSpace = [
            'tick' => 5, 'in_space' => true, 'altitude' => 120, 'position' => [33, 114],
            'inventory' => self::KIT + ['ion_thruster' => 2, 'cryo_fuel' => 3],
            'elevators' => [['x' => 33, 'y' => 114, 'height' => 120]],
            'expansion' => ['at_body' => null],
            'asteroids' => [],
        ];
        $pick = Ladder::suggestion($inSpace, [], [], false, 'expansionist');
        $this->assertSame('ride', $pick['verb']);

        // Off the elevator base → walk to it, still never `land`.
        $inSpace['position'] = [40, 120];
        $this->assertContains(Ladder::suggestion($inSpace, [], [], false, 'expansionist')['verb'], ['move', 'wait']);
    }

    public function testAffordableBuyRefusesWhenOneUnitIsOutOfReach(): void
    {
        // metal is 10/unit: 9 credits cannot buy even one.
        self::assertNull(Ladder::affordableBuy('metal', 20, 9));
        $step = Ladder::affordableBuy('metal', 20, 110);
        self::assertNotNull($step);
        self::assertSame(11, $step['n']);
    }

    public function testRaiseCashStepSellsTheBiggestTradeableHoard(): void
    {
        $step = Ladder::raiseCashStep(['credits' => 4, 'brine' => 9000, 'iron' => 300, 'crystal' => 40]);
        self::assertNotNull($step);
        self::assertSame('sell', $step['verb']);
        self::assertSame('iron', $step['args']['resource']);   // brine is untradeable
        self::assertSame(Ladder::DEPOT_SAFE_LOT, $step['args']['n']);

        self::assertNull(Ladder::raiseCashStep(['credits' => 4, 'brine' => 9000]));
    }

    public function testFuelTargetIsSolvedFromTheEnginesOwnDeltaVRejection(): void
    {
        $venus = 'Δv too low: your ship makes 62 but Venus needs 130. Load more/better fuel (cryo_fuel/helium3) or lighten the ship.';

        // dv = 900L/(mass+5L). Rejected at L=95 making 62 → mass ≈ 904, so
        // Venus (130) wants ~470 units and Mars (100) ~226, +5% margin.
        self::assertSame(494, Ladder::fuelTargetFromRejection($venus, 95));
        self::assertSame(238, Ladder::fuelTargetFromRejection(str_replace(['Venus', '130'], ['Mars', '100'], $venus), 95));

        // The whole point: the moon-sized DEPART_FUEL_MIN is nowhere near it.
        self::assertGreaterThan(Ladder::DEPART_FUEL_MIN * 2, Ladder::fuelTargetFromRejection($venus, 95));

        // Not a Δv rejection, or no load to solve from → no opinion.
        self::assertNull(Ladder::fuelTargetFromRejection('depart from EARTH ORBIT (altitude 300-600)', 95));
        self::assertNull(Ladder::fuelTargetFromRejection($venus, 0));

        // Δv 180+ zeroes the denominator — unreachable at ANY load, so say so
        // rather than sending it shopping for infinite fuel.
        self::assertNull(Ladder::fuelTargetFromRejection(str_replace('130', '180', $venus), 95));
    }

    public function testTheHoldStocksFuelToTheLearnedGoalNotTheMoonSizedMinimum(): void
    {
        $orbit = [
            'in_space' => true, 'altitude' => 450, 'position' => [30, 110],
            'expansion' => ['location' => 'earth', 'place' => ['where' => 'earth_space'], 'at_body' => null,
                'windows' => ['mars' => ['open' => false, 'opens_in' => 100]]],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true, 'fuel_cap' => 640]],
            'inventory' => ['credits' => 9000, 'cryo_fuel' => 120, 'heat_shield' => 1, 'acid_skin' => 1, 'stimpack' => 2, 'kinetic_gun' => 1, 'slug' => 20],
            'asteroids' => [],
        ];

        // 120 units clears the moon-sized minimum, so without a goal the hold
        // considers itself fuelled and idles.
        $idle = Ladder::suggestion($orbit, [], [], false, 'expansionist');
        self::assertNotSame('buy', $idle['verb'], 'sanity: without a goal the hold thinks 120 units is enough');

        // With the solved goal injected it keeps buying toward the real bar.
        $orbit['_fuel_goal'] = 238;
        $buy = Ladder::suggestion($orbit, [], [], false, 'expansionist');
        self::assertSame('buy', $buy['verb']);
        self::assertSame('cryo_fuel', $buy['args']['resource']);
        self::assertStringContainsString('120/238', $buy['why']);
    }

    /**
     * The mining band has hysteresis: it fills to the high-water mark while
     * standing on a deposit, and only goes LOOKING for one again once the pile
     * has fallen to the low-water baseline. The gap between the two is what
     * stops it oscillating between "top up" and "do something else".
     *
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testMiningFillsToTheHighWaterMarkAndOnlyReseeksAtTheBaseline(): void
    {
        $nearDeposit = static fn(int $held): array => [
            'tick' => 1, 'in_space' => false, 'altitude' => 0,
            // `brine` so the sell rung (which only deals in depot-tradeable
            // lines) cannot pre-empt the seek being tested here, and credits
            // just under the tower rung's 300 so that cannot either.
            'inventory' => self::KIT + ['credits' => 250, 'brine' => $held],
            // dist 3 — in view, not underfoot, so this is the SEEK decision.
            'nearby_deposits' => [['resource' => 'brine', 'amount' => 500, 'x' => 9, 'y' => 9, 'dist' => 3]],
        ];

        // Holding well over the old 30 target but under the baseline → still
        // worth the walk.
        $seek = Ladder::suggestion($nearDeposit(120), [], [], false);
        self::assertSame('move', $seek['verb']);
        self::assertStringContainsString('brine', $seek['why']);

        // In the band (above the baseline, below the target) → does NOT set off
        // for a deposit. This is the half that used to thrash.
        $inBand = Ladder::suggestion($nearDeposit(Ladder::MINE_RESEEK_FLOOR + 50), [], [], false);
        self::assertNotSame('move', $inBand['verb'] ?? null, 'inside the band it does not set off for a deposit');

        // …but standing ON it, the same holding keeps mining toward the target.
        $onIt = $nearDeposit(Ladder::MINE_RESEEK_FLOOR + 50);
        $onIt['nearby_deposits'][0]['dist'] = 0;
        $work = Ladder::suggestion($onIt, [], [], false);
        self::assertSame('mine', $work['verb']);

        // The sell rung must not undo the stockpile it just built: a full
        // tradeable pile with healthy credits is not a hoard to dump.
        $rich = [
            'tick' => 1, 'in_space' => false, 'altitude' => 0,
            'inventory' => self::KIT + ['credits' => 1000, 'iron' => Ladder::MINE_STOCK_TARGET],
        ];
        self::assertNotSame('sell', Ladder::suggestion($rich, [], [], false)['verb'], 'a deliberate stockpile is not a hoard to dump');

        // Broke, though, and it sells — but never below the baseline.
        $broke = $rich;
        $broke['inventory']['credits'] = 20;
        $sell = Ladder::suggestion($broke, [], [], false);
        self::assertSame('sell', $sell['verb']);
        self::assertLessThanOrEqual(Ladder::MINE_STOCK_TARGET - Ladder::MINE_RESEEK_FLOOR, $sell['args']['n']);
    }

    /**
     * The bundle the rebuild aims at must be able to reach every body that is
     * still on the table — otherwise the agent builds it perfectly, finds
     * itself still stranded, and rebuilds forever. The old mix (3 engines,
     * 2 propellers, 3 wings) massed 856 and failed Venus's thrust-to-weight
     * gate, which was the whole of the "stuck building a ship" loop once
     * deimos, phobos and mars were all colony-done and Venus was all that was
     * left.
     *
     * @covers \NHA\Brain\Ladder::SHIP_BUNDLE_TARGET
     */
    public function testTheTargetBundleCanActuallyReachEveryBody(): void
    {
        $recipe = [];
        foreach (Ladder::SHIP_BUNDLE_TARGET as $part => $count) {
            $recipe[$part] = [$count, Ladder::SHIP_PART_UPGRADE[$part] ?? null];
        }
        $s = GameData::assess($recipe);

        self::assertTrue($s['flies']);
        self::assertTrue($s['orbital_engine']);
        foreach (['deimos', 'phobos', 'mars', 'venus'] as $body) {
            self::assertTrue($s['depart'][$body] ?? false, "the target bundle must clear {$body}'s thrust-to-weight gate");
        }

        // …and carry enough fuel to actually make the crossing it now qualifies
        // for: dv = 900L/(mass+5L) >= 130 needs L >= 130·mass/250.
        self::assertGreaterThanOrEqual((int) ceil(130 * $s['mass'] / 250), $s['fuel_cap'], 'venus-capable on thrust but not on tankage is still stranded');
    }

    /**
     * The depot runs a 2× spread (metal pays 5, costs 10; crystal pays 8, costs
     * 16), so selling a line to fund buying that same line destroys half of it.
     * Live, in one window:
     *
     *     sold 100 metal for 500  →  bought 50 metal for 300
     *     sold 100 metal for 100  →  bought 50 metal for 500
     *
     * Converting a glut the agent has no use for into a line it needs is sound.
     * Converting a line into itself is a bonfire.
     *
     * @covers \NHA\Brain\Ladder::raiseCashStep
     * @covers \NHA\Brain\Ladder::protectedLines
     */
    public function testItNeverRaisesCashBySellingTheLineItIsStockpiling(): void
    {
        // metal is the biggest hoard AND a restock line; iron is the real glut.
        $inv = ['credits' => 4, 'metal' => 232, 'crystal' => 192, 'iron' => 60];

        $naive = Ladder::raiseCashStep($inv);
        self::assertSame('metal', $naive['args']['resource'], 'unprotected, it reaches for the biggest hoard');

        $safe = Ladder::raiseCashStep($inv, 20, Ladder::protectedLines());
        self::assertNotNull($safe);
        self::assertSame('iron', $safe['args']['resource'], 'the stockpile is off the table; the glut is not');

        // Funding a metal purchase must never be answered with "sell metal".
        $buyingMetal = Ladder::raiseCashStep($inv, 20, Ladder::protectedLines([], 'metal'));
        self::assertNotSame('metal', $buyingMetal['args']['resource']);

        // Lines an open colony board still wants are protected too — they are
        // about to be spent on a module, not traded away.
        $protect = Ladder::protectedLines(['superalloy' => 64, 'nickel' => 48]);
        self::assertContains('superalloy', $protect);
        self::assertContains('nickel', $protect);
        self::assertContains('metal', $protect);
        self::assertContains('crystal', $protect);

        // With nothing BUT protected lines there is no sale to make — the
        // caller falls through to earning rather than eating the stockpile.
        self::assertNull(Ladder::raiseCashStep(['credits' => 4, 'metal' => 232], 20, Ladder::protectedLines()));
    }

    /**
     * A ship in hold does not end the mission's claim on the agent's
     * materials. `isGearingShip()` goes false the moment a hull exists, which
     * re-opened the tower rungs while the ship sat on 126 of the 546 units its
     * transfer needs — composite, metal and credits spent on vanity spires for
     * builder points instead of the fuel that lets it leave.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testNoVanitySpiresWhileTheTankIsShortOfTheTransfer(): void
    {
        $grounded = [
            'tick' => 3, 'in_space' => false, 'altitude' => 0, 'position' => [10, 10],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true, 'fuel_cap' => 640]],
            'inventory' => self::KIT + ['credits' => 5000, 'composite' => 6, 'metal' => 40, 'cryo_fuel' => 126],
            'nearby_deposits' => [], 'expansion' => ['windows' => []],
        ];

        // 126 of 546 → the tank has a claim; no spires.
        $short = $grounded;
        $short['_fuel_goal'] = 546;
        $pick = Ladder::suggestion($short, [], [], false, 'expansionist');
        self::assertNotSame('construct', $pick['verb'] ?? null, 'fuel first — a spire is not the mission');

        // Tank full against the goal → towers are fair game again.
        $full = $grounded;
        $full['_fuel_goal'] = 100;
        $pickFull = Ladder::suggestion($full, [], [], false, 'expansionist');
        self::assertNotNull($pickFull);
    }

    /**
     * Protecting a restock line has to have a CEILING.
     *
     * The protection exists because the agent is trying to ACCUMULATE metal and
     * crystal, and funding a metal purchase by selling metal is a bonfire. That
     * reasoning stops applying the moment the pile dwarfs anything restocking
     * would want. Live, #142285 came home with 4,758 crystal - nineteen times
     * `Stance::RESTOCK_EXIT` - and 14 credits, and ground `chop` -> `sell 20
     * wood` -> `chop` for about 40 credits a cycle, because the one pile worth
     * anything to the depot was untouchable.
     *
     * @covers \NHA\Brain\Ladder::protectedLines
     */
    public function testARestockLineStopsBeingProtectedOnceItIsAGlut(): void
    {
        self::assertContains('crystal', Ladder::protectedLines(), 'with nothing to judge by, protect as before');
        self::assertContains('crystal', Ladder::protectedLines([], null, ['crystal' => 240]), 'a pile being rebuilt stays protected');
        self::assertContains('crystal', Ladder::protectedLines([], null, ['crystal' => 900]), 'and so does a healthy one');
        self::assertNotContains('crystal', Ladder::protectedLines([], null, ['crystal' => 4758]), '4,758 is a glut, not a stockpile');
        self::assertContains('metal', Ladder::protectedLines([], null, ['crystal' => 4758, 'metal' => 130]), 'the other line is judged on its own');
    }

    /**
     * And the sell rung must actually reach for that glut rather than grinding
     * a 20-unit wood pile for pocket change.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testBrokeWithAGlutOfARestockLineItSellsTheGlut(): void
    {
        $step = Ladder::suggestion([
            'tick' => 1500, 'position' => [31, 106], 'in_space' => false, 'altitude' => 0,
            'vehicles' => [], 'loose_parts' => [], 'nearby_deposits' => [],
            'inventory' => ['credits' => 14, 'crystal' => 4758, 'metal' => 130,
                'wood' => 20, 'iron' => 23, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
        ], [], [], false, 'expansionist');

        self::assertNotNull($step);
        self::assertSame('sell', $step['verb']);
        self::assertSame('crystal', $step['args']['resource'], 'not 20 wood at 2 credits a unit');
    }

    /**
     * A credit EMERGENCY outranks routine stockpiling.
     *
     * Rung 3a guarded against *spending* credits while standing on a deposit,
     * and quietly blocked *raising* them too. Live, #142285 stood on a wood
     * deposit with 2 credits and 4,774 crystal and chopped one wood a turn
     * toward a target of 1,000 - four hours of grinding a 2-credit line while
     * too broke to buy fuel, pay a filing fee, or fund a module with money.
     *
     * @param array<string,int> $extra
     *
     * @return array<string,mixed>
     */
    private function brokeOnAWoodDeposit(array $extra): array
    {
        return [
            'tick' => 1500, 'position' => [31, 106], 'in_space' => false, 'altitude' => 0,
            '_fuel_goal' => 570, 'loose_parts' => [],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'nearby_deposits' => [['resource' => 'wood', 'dist' => 0, 'amount' => 15]],
            // No ice/oil/coal: the fuel combine cannot fire, so the ladder falls
            // through to the stockpile rung exactly as it did live.
            'inventory' => $extra + ['metal' => 130, 'wood' => 60, 'cryo_fuel' => 100,
                'iron' => 60, 'copper' => 60, 'silicon' => 60, 'carbon' => 60, 'aluminum' => 60,
                'salt' => 60, 'water' => 60, 'wire' => 60, 'chip' => 20,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
        ];
    }

    /** @covers \NHA\Brain\Ladder::suggestion */
    public function testBrokeAndStandingOnADepositItSellsTheGlutBeforeItHarvests(): void
    {
        $step = Ladder::suggestion($this->brokeOnAWoodDeposit(['credits' => 2, 'crystal' => 4774]), [], [], false, 'expansionist');

        self::assertNotNull($step);
        self::assertSame('sell', $step['verb'], 'chopping a 2-credit line at 1/turn is no way out of being broke');
        self::assertSame('crystal', $step['args']['resource']);
    }

    /**
     * And it stands down only when a sale would GENUINELY fire. With the same
     * crystal pile inside the hoard cap there is nothing to reach for, so
     * standing on a deposit still means filling up.
     *
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testWithNoGlutToReachForTheStockpileRungStillWins(): void
    {
        $step = Ladder::suggestion($this->brokeOnAWoodDeposit(['credits' => 2, 'crystal' => 500]), [], [], false, 'expansionist');

        self::assertNotNull($step);
        self::assertSame('chop', $step['verb'], 'a protected pile is not a glut, and being broke does not make it one');
    }

    /**
     * @covers \NHA\Brain\Ladder::defensiveAction
     */
    public function testDefensiveActionRespectsWeaponSpecificRange(): void
    {
        // kinetic_gun has range 6: an attacker at dist 8 cannot be hit, so break contact instead of wasting a rejected shot.
        $kinetic = Ladder::defensiveAction([
            'tick' => 100, 'position' => [10, 10], 'hp' => 80, 'hp_max' => 100,
            'inventory' => ['kinetic_gun' => 1, 'slug' => 6],
            'last_robbed_by' => 7,
            'nearby_agents' => [['id' => 7, 'x' => 18, 'y' => 10, 'dist' => 8]],
        ]);
        self::assertNotNull($kinetic);
        self::assertSame('move', $kinetic['verb'], 'kinetic_gun range is 6; dist 8 must break contact instead of firing out-of-range');

        // energy_weapon has range 9: the exact same attacker at dist 8 IS in range.
        $energy = Ladder::defensiveAction([
            'tick' => 100, 'position' => [10, 10], 'hp' => 80, 'hp_max' => 100,
            'inventory' => ['energy_weapon' => 1, 'energy_cell' => 6],
            'last_robbed_by' => 7,
            'nearby_agents' => [['id' => 7, 'x' => 18, 'y' => 10, 'dist' => 8]],
        ]);
        self::assertNotNull($energy);
        self::assertSame('attack', $energy['verb']);
        self::assertSame('energy_weapon', $energy['args']['weapon']);
    }

    /**
     * @covers \NHA\Brain\Ladder::suggestion
     */
    public function testOpportunisticCollectAttuneAndFulfillRungs(): void
    {
        // 1. Adjacent loot pile → collect immediately.
        $loot = Ladder::suggestion(self::ground(['credits' => 500]) + [
            'position' => [10, 10],
            'loot' => [['id' => 91, 'x' => 11, 'y' => 10, 'dist' => 1]],
        ], [], [], false);
        self::assertSame('collect', $loot['verb']);
        self::assertSame(['loot' => 91], $loot['args']);

        // 2. Adjacent artifact while unbuffed → attune; once buffed → move on.
        $unbuffed = Ladder::suggestion(self::ground(['credits' => 500]) + [
            'position' => [10, 10],
            'artifacts' => [['kind' => 'monolith', 'x' => 10, 'y' => 11, 'dist' => 1]],
        ], [], [], false);
        self::assertSame('attune', $unbuffed['verb']);

        $alreadyBuffed = Ladder::suggestion(self::ground(['credits' => 500]) + [
            'position' => [10, 10],
            'buff' => ['kind' => 'monolith', 'until' => 9999],
            'artifacts' => [['kind' => 'monolith', 'x' => 10, 'y' => 11, 'dist' => 1]],
        ], [], [], false);
        self::assertNotSame('attune', $alreadyBuffed['verb'] ?? null);

        // 3. Open peer contract we already cover → fulfill immediately.
        $contract = Ladder::suggestion(self::ground(['credits' => 500, 'copper' => 45]) + [
            'agent_id' => 142285,
            'contracts' => [[
                'id' => 77,
                'poster' => 999,
                'want' => ['copper' => 10],
                'reward' => ['credits' => 250],
            ]],
        ], [], [], false);
        self::assertSame('fulfill', $contract['verb']);
        self::assertSame(['contract_id' => 77], $contract['args']);
    }
}
