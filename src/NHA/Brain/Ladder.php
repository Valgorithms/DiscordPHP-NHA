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

namespace NHA\Brain;

/**
 * The deterministic decision ladder — "what would a sensible agent do here?"
 * computed straight from an observation, no LLM. Two entry points:
 *
 *  - {@see suggestion()} — the full ladder (defend → finish parts → arm → stance
 *    nudge → one speculative combine → build → stockpile → sell a glut →
 *    reposition). {@see PromptBuilder} shows its pick to the model as the
 *    "SUGGESTED next action" anchor, and {@see AutoPlayer} falls back to it
 *    whenever the model's pick is refused by a guardrail.
 *  - {@see defensiveAction()} — just rung 0 (combat), which {@see AutoPlayer}
 *    applies as a hard override before it ever consults the model.
 *
 * Split out of {@see AgentBrain} (which is now only the LLM round-trip) so the
 * fallback logic has one home and its callers stop reaching into that class's
 * statics. The rungs are diagrammed in `docs/PLAYBOOK.md`; keep it in sync.
 *
 * @since 3.1.34
 */
final class Ladder
{
    /**
     * Economy targets for the ladder.
     *
     * - `CREDIT_FLOOR` — keep at least this many credits; only `sell` to climb
     *   back to it, or to fund a project (buy-to-build / invest).
     * - `RESOURCE_TARGET` — stockpile each raw up to here (harvest / walk toward
     *   deposits until reached); never `sell` below it outside a credit emergency.
     * - `HOARD_CAP` — the one non-credit `sell` trigger: shed the excess above
     *   this so a "never sell" rule cannot deadlock into mining forever.
     *
     * `RESOURCE_TARGET` and `HOARD_CAP` are the *defaults*. While the agent is
     * gearing a ship, {@see floorFor()} / {@see capFor()} raise both for exactly
     * the materials the unbuilt parts still consume ({@see shipMaterialPlan()}),
     * and lower them back as the parts get built — so the agent holds what an
     * upcoming craft needs and frees it again once the craft is done.
     */
    public const CREDIT_FLOOR = 300;
    public const RESOURCE_TARGET = 30;
    public const HOARD_CAP = 80;

    /**
     * The high-water mark for a resource the agent is actively working: once
     * it commits to a deposit it stays on it until it holds this much, rather
     * than topping up to a thin {@see RESOURCE_TARGET} and wandering off.
     *
     * A deposit is a place, and walking to one costs turns; the point of going
     * is to come back full. Harvest verbs move ~15 units a turn, so this is
     * roughly 60 turns of committed work — deliberately a long stretch, and
     * deliberately below every rung that matters (combat, the flight kit, a
     * colony board), so it fills the idle time rather than competing with the
     * mission.
     */
    public const MINE_STOCK_TARGET = 1000;

    /**
     * Largest lot to put through the depot in one turn.
     *
     * The depot's price moves against volume, and hard: dumping 100 copper
     * took it from 4/unit to 1 and returned 100 credits — exactly what 25
     * units would have fetched at the intact price, while spending 75 more
     * copper to get it. Iron went 3 → 1 the same way. The 100-unit lot added
     * in 3.6.1 to speed up funding actually slowed it down, because the credits
     * per turn are capped by the price crash, not by the lot size.
     *
     * Selling the same total across several turns (or several lines) earns
     * multiples more, and the price recovers between visits.
     */
    public const DEPOT_SAFE_LOT = 25;

    /** Least worth sending to a colony board — below this the transaction is noise. */
    public const INVEST_MIN = 50;

    /** Most to send in one go, so a single turn cannot empty the treasury. */
    public const INVEST_MAX = 500;

    /**
     * The low-water mark that sends it back out. Seeking a new deposit only
     * starts once a resource has fallen THIS far, not the moment it dips below
     * the target — the gap between the two is what stops the agent
     * oscillating between "top up" and "do something else" on every turn.
     *
     * Standing on a deposit it keeps mining to {@see MINE_STOCK_TARGET}; it
     * only goes looking again below this.
     */
    public const MINE_RESEEK_FLOOR = 250;

    /**
     * How deep to stockpile a line NOTHING currently wants — no board ask, no
     * pending craft — but which the depot will still buy.
     *
     * Sits above {@see MINE_RESEEK_FLOOR} so a full pile is not instantly a
     * low pile, and far below {@see MINE_STOCK_TARGET} because filling a
     * thousand units of something nobody asked for is how the agent spent four
     * hours on wood.
     *
     * @since 3.12.0
     */
    public const MINE_IDLE_TARGET = 300;

    /**
     * Fuel units (cryo_fuel / hydrogen / helium3, counted 1:1) to have on hand
     * before a transfer is worth attempting. `dv_capacity` in the engine is
     * `dv = 900·L / (mass + 5·L)` for an ion ship (~880 mass); clearing the
     * cheapest moon gate (Δv 50–55) needs ~70–80 units, so this leaves a
     * margin. A ship that reaches Earth orbit under-fuelled just parks there
     * burning turns — stock this FIRST, on the ground or while holding.
     */
    public const DEPART_FUEL_MIN = 90;

    /**
     * Ceiling on a craft-plan-raised stockpile floor. A large bill (the full
     * flyer wants ~78 metal) must not wedge the agent into mining one resource
     * forever — it stockpiles to here, then buys / builds the rest.
     */
    public const PLAN_FLOOR_CEIL = 50;

    /**
     * Research fires when at least two raws sit this deep — the stockpile
     * target plus a small margin, so a `combine` never digs into the reserve
     * ("as resources allow"). The mission is blocked on an undocumented
     * mechanic, so inventing new items via `combine` — and the inventor points
     * it pays — is a real way forward, not a luxury.
     */
    public const RESEARCH_SURPLUS = self::RESOURCE_TARGET + 10;

    /**
     * Raw materials the Earth depot actually trades (probed from `GET /depot`).
     * `sell` of anything outside this set is rejected ("depot doesn't trade X")
     * — `brine` and the off-world body resources are the common offenders, and
     * the biggest hoard is often exactly one of them, wedging the sell rung.
     */
    /** Cells within which `dock` is accepted — from the engine's own rejection text ("out of dock range (2)"). */
    public const DOCK_RANGE = 2;

    /** Cells a single `move` covers, including in space ("drove on carbon, range 6"). */
    public const MOVE_RANGE = 6;

    public const DEPOT_TRADEABLE = [
        'ice', 'oil', 'ore', 'coal', 'herb', 'iron', 'salt', 'slug', 'wood', 'algae',
        'metal', 'water', 'carbon', 'copper', 'fungus', 'lichen', 'nickel', 'sulfur',
        'crystal', 'extract', 'iridium', 'silicon', 'aluminum', 'titanium', 'gunpowder',
        'superalloy', 'energy_cell',
    ];

    /**
     * Whether a structure already occupies the agent's own cell — every
     * `construct` there is rejected ("a structure already stands on this cell").
     * Checks `nearby_structures` for one at distance 0 / the exact position.
     *
     * @param array<string,mixed> $raw
     */
    public static function cellOccupied(array $raw): bool
    {
        $pos = (array) ($raw['position'] ?? [0, 0]);
        $x = (int) ($pos[0] ?? 0);
        $y = (int) ($pos[1] ?? 0);

        return array_any(
            (array) ($raw['nearby_structures'] ?? []),
            static function (mixed $s) use ($x, $y): bool {
                $s = (array) $s;

                return (int) ($s['dist'] ?? 9) === 0 || ((int) ($s['x'] ?? -1) === $x && (int) ($s['y'] ?? -1) === $y);
            },
        );
    }

    /** A short step to clear ground for a `construct`, biased by tick so it does not oscillate. */
    public static function stepToClearGround(array $raw): array
    {
        $pos = (array) ($raw['position'] ?? [0, 0]);
        $x = (int) ($pos[0] ?? 0);
        $y = (int) ($pos[1] ?? 0);
        [$dx, $dy] = [[4, 0], [0, 4], [-4, 0], [0, -4]][(int) ($raw['tick'] ?? 0) % 4];

        return ['verb' => 'move', 'args' => ['x' => clamp($x + $dx, 0, 219), 'y' => clamp($y + $dy, 0, 219)], 'why' => 'this cell is built on — step to clear ground before constructing'];
    }

    /**
     * The line the cash rung would sell RIGHT NOW to climb off the floor, or
     * `null` when there is nothing worth selling.
     *
     * Exists so the stockpile rung and the sell rung cannot disagree about
     * whether a glut is reachable — the stockpile rung stands down only when a
     * sale would genuinely fire, never on the mere existence of a big pile.
     *
     * @param array<string,int> $raws       holdings, sorted desc
     * @param array<string,int> $plan       pending craft needs
     * @param array<string,int> $boardWants depot-buyable lines an open board still needs
     *
     * @since 3.10.2
     */
    private static function cashGlut(array $raws, array $plan, array $boardWants): ?string
    {
        $res = self::sellableBiggest(array_diff_key($raws, array_flip(self::protectedLines($boardWants, null, $raws, $plan))));
        if (null === $res) {
            return null;
        }
        $keep = $raws[$res] > self::MINE_RESEEK_FLOOR
            ? self::MINE_RESEEK_FLOOR
            : min(10, self::floorFor($res, $plan));

        return $raws[$res] - $keep >= 1 ? $res : null;
    }

    /** The biggest hoard the depot will actually buy, or `null`. `$raws` is sorted desc. */
    private static function sellableBiggest(array $raws): ?string
    {
        $found = array_find(
            array_keys($raws),
            static fn(int|string $res): bool => in_array((string) $res, self::DEPOT_TRADEABLE, true),
        );

        return $found === null ? null : (string) $found;
    }

    /**
     * A deterministic "what would the ladder do" pick, surfaced to anchor a weak
     * model. Mirrors {@see Playbook}'s priorities: finish parts → gamble one
     * novel combine → build for reliable points → sell a glut → harvest only
     * when short → reposition. Returns `null` when nothing is obviously right
     * (the model is then on its own).
     *
     * Also reused by {@see AutoPlayer} as the infrastructure fallback when a
     * research `combine` is refused — pass the whole tried+known combine space
     * as both `$tried` and `$worldKnown` and the ladder skips its
     * speculative-combine rung and drops straight to build / wealth / harvest.
     *
     * @param array<string,mixed> $raw              The normalised observation.
     * @param array<string,bool>  $tried            `a+b => true` for combine sets submitted THIS session.
     * @param array<string,bool>  $worldKnown       `a+b => true` for sets the whole world has already invented.
     * @param bool                $allowSpeculation When false, the speculative-combine rung is skipped entirely —
     *                                              used by the infrastructure fallback, where research is finished.
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    public static function suggestion(array $raw, array $tried, array $worldKnown = [], bool $allowSpeculation = true, string $stance = 'homestead', array $departUnreachable = []): ?array
    {
        $inv = (array) ($raw['inventory'] ?? []);
        $tick = (int) ($raw['tick'] ?? 0);
        $onGround = ! ($raw['in_space'] ?? false) && (int) ($raw['altitude'] ?? 0) === 0;

        // Raw resources on hand (drop currency, craft outputs, combat kit).
        $skip = array_fill_keys([
            'credits', 'engine', 'motor', 'chip', 'frame', 'fuel',
            'slug', 'energy_cell', 'kinetic_gun', 'energy_weapon', 'bomb',
            'medkit', 'stimpack', 'salve', 'antidote', 'tincture',
        ], 1);
        $raws = [];
        foreach ($inv as $k => $qty) {
            if (! isset($skip[$k]) && is_numeric($qty) && $qty > 0) {
                $raws[(string) $k] = (int) $qty;
            }
        }
        arsort($raws);

        $has = static fn(string $k): int => (int) ($inv[$k] ?? 0);
        $credits = $has('credits');
        $x = (int) (((array) ($raw['position'] ?? [0, 0]))[0] ?? 0);
        $y = (int) (((array) ($raw['position'] ?? [0, 0]))[1] ?? 0);
        $hp = (float) ($raw['hp'] ?? $raw['health'] ?? 100);
        $hpMax = (float) ($raw['hp_max'] ?? $raw['max_hp'] ?? 100) ?: 100;

        // While the agent is gearing a ship, the stockpile floor / sell cap for
        // the materials the unbuilt parts still consume are raised to cover the
        // pending crafts ({@see shipMaterialPlan()}) and relax as parts are built.
        $gearingShip = self::isGearingShip($raw, $stance);
        // A ship in hold is not the end of the mission's claim on the agent's
        // materials. `isGearingShip()` goes false the moment a hull exists,
        // which re-opened the tower rungs below while the ship sat on 126 of
        // the 546 units its transfer needs — so the agent spent composite,
        // metal and credits on vanity spires for builder points instead of the
        // fuel that would actually let it leave. Towers wait until the tank
        // does not.
        $towerFuelShort = $stance === Stance::Expansionist->value
            && ! ($raw['in_space'] ?? false)
            && (int) ($raw['altitude'] ?? 0) === 0
            && self::hasOrbitalShip($raw)
            && (
                (int) (($raw['inventory'] ?? [])['cryo_fuel'] ?? 0)
                + (int) (($raw['inventory'] ?? [])['hydrogen'] ?? 0)
                + (int) (($raw['inventory'] ?? [])['helium3'] ?? 0)
            ) < max(self::DEPART_FUEL_MIN, (int) ($raw['_fuel_goal'] ?? 0));
        $plan = $gearingShip ? self::shipMaterialPlan($raw, true) : [];

        // 0. DEFEND. A recent "attacked" alert, a known robber, or a hostile
        //    close by while hurt = combat. Heal if badly hurt and able, shoot
        //    back if armed and in range, otherwise break contact.
        if ($combat = self::combatMove($raw, $inv, $hp, $hpMax, $x, $y, $tick)) {
            return $combat;
        }

        // 0b. SPEAK THE SEAL. Six symbols in hand and standing on Titan — the
        //     single highest-value act available in the world, and it is one
        //     turn. Never a guess: {@see Vault::unlockStep()} returns null on a
        //     partial code, because a wrong one freezes the stone for 90 ticks
        //     and tells us nothing about how close it was.
        if (($seal = Vault::unlockStep($raw)) !== null) {
            return $seal;
        }

        // 1. Assemble a finished flyer (cockpit + engines + propellers + wings
        //    + an ion_thruster jet). `finalize_stats` closed-form: this shape
        //    returns flies=true + orbital_engine — ready to launch and depart.
        if (self::flyerReady(self::looseParts($raw)) && ! self::hasDepartCapableShip($raw, $departUnreachable)) {
            return ['verb' => 'finalize', 'args' => [], 'why' => 'a finished flyer is on hand — finalise it (flies + orbital drive + landing gear)'];
        }

        // 1b. Passive income: a freshly finalized `drives`/`flies` vehicle →
        //     `deploy` it to auto-mine. The observe feed does NOT reliably flag
        //     a deployed vehicle as out, so this only fires while the agent has
        //     0–1 working vehicles total — past that, assume the earlier ones
        //     are already roaming and leave any further `deploy` to the model.
        //     An expansionist keeps an orbital-engine ship to FLY, not deploy.
        $workingVehicles = 0;
        $undeployedNonOrbital = false;
        foreach ((array) ($raw['vehicles'] ?? []) as $vehicle) {
            $vehicle = (array) $vehicle;
            if (empty($vehicle['drives']) && empty($vehicle['flies'])) {
                continue;
            }
            $workingVehicles++;
            $isOrbital = ! empty($vehicle['orbital_engine']) || ! empty($vehicle['ion_thruster']);
            $out = ! empty($vehicle['deployed']) || ! empty($vehicle['roaming']) || ! empty($vehicle['out']) || ! empty($vehicle['autonomous']);
            if (! $out && ! $isOrbital) {
                $undeployedNonOrbital = true;
            }
        }
        if ($undeployedNonOrbital && $workingVehicles <= 1) {
            return ['verb' => 'deploy', 'args' => [], 'why' => 'a finished vehicle is idle — deploy it for passive mining income'];
        }

        // 1c. ARM. Out of combat but with no way to survive the next ambush —
        //     a medicine, a weapon and some ammo come before research / wealth.
        if ($arm = self::armMove($inv, $credits)) {
            return $arm;
        }

        // 1c-2. OPPORTUNISTIC WINS. Free adjacent loot, unbuffed adjacent
        //       artifacts, and open supply contracts we already cover above our
        //       pending craft reserve cost 1 turn and yield immediate value.
        if ($opp = self::opportunisticMove($raw, $inv, $plan, $gearingShip)) {
            return $opp;
        }

        // 1d. STANCE steer. A few deterministic nudges toward the current stance
        //     before the generic ladder. The prompt carries the rest.
        if ($stanced = self::stanceMove($stance, $raw, $inv, $raws, $credits, $x, $y, $tried, $worldKnown, $allowSpeculation, $plan, $departUnreachable)) {
            return $stanced;
        }

        // 2. One speculative combine on a material surplus — research toward the
        //    goal, not a grind: it only spends raws that sit a margin above the
        //    stockpile target, and never a set already tried or invented.
        if ($allowSpeculation && ($research = self::speculativeCombine($raws, $tried, $worldKnown, $plan, (array) ($raw['_combine_lore'] ?? [])))) {
            return $research;
        }

        // 2b. Off the ground with no orbital work to do (no asteroid to dock and
        //     mine) — descend. `construct` and most harvesting need solid ground;
        //     bouncing on the elevator or idling in orbit scores nothing.
        //     EXCEPTION: an expansionist holding a fuelled orbital ship should
        //     HOLD in orbit for a transfer window, not land — dropping down
        //     just means climbing back up.
        $offGround = ($raw['in_space'] ?? false) || (int) ($raw['altitude'] ?? 0) > 0;
        $holdingForWindow = $stance === Stance::Expansionist->value
            && (int) ($raw['altitude'] ?? 0) >= 300
            && ($raw['expansion']['at_body'] ?? null) === null
            && self::hasOrbitalShip($raw);
        if ($offGround && (array) ($raw['asteroids'] ?? []) === [] && ! $holdingForWindow) {
            // `land` needs a controllable vehicle; with none it is rejected
            // every tick. Ride/decay down instead.
            if (! self::hasAnyVehicle($raw)) {
                return self::descentWithoutShip($raw)
                    ?? self::noop($raw, 'off the ground with no vehicle — wait out the decay');
            }

            return ['verb' => 'land', 'args' => [], 'why' => 'nothing to do off the ground — land and build where the materials are'];
        }

        // 3. Build for RELIABLE points — a `construct` tower costs metal (= size)
        //    plus `composite` (= ceil(height/14)); `composite` is aluminum+carbon.
        //    Skipped while the expansionist stance is gearing a ship on the
        //    ground: the mission is the Accord, not a field of spires. A ship
        //    already in hand (ion_thruster + fuel) means gearing is done, so a
        //    tower to fund the trip is fine again.
        // An expansionist with no finalized ship is still gearing — the mission
        // is the Accord, not a field of vanity spires. Only once a real ship
        // (not a loose `ion_thruster` resource) is in hold does a tower to fund
        // the trip become fair game again.
        // An expansionist with no ship is still gearing — the mission is the
        // Accord, not a field of vanity spires. (A grounded expansionist that
        // cannot yet build a working ship keeps *experimenting* with parts;
        // grinding builder points is not a substitute for the goal.)
        // Not with no objective either ({@see AutoPlayer} sets `_no_objective`):
        // then a tower is points and nothing else, and the metal and composite
        // are what the next objective's ship or colony will ask for.
        if ($onGround && ! $gearingShip && ! $towerFuelShort && empty($raw['_no_objective']) && $has('composite') >= 2 && $has('metal') >= 8) {
            if (self::cellOccupied($raw)) {
                return self::stepToClearGround($raw);
            }
            $shape = ['box', 'cylinder', 'pyramid', 'cone', 'sphere'][$tick % 5];
            $size = min(8, $has('metal'));
            $height = 14 * min($has('composite'), 3);

            return [
                'verb' => 'construct',
                'args' => ['shape' => $shape, 'size' => $size, 'height' => $height, 'name' => 'spire-' . ($tick % 1000)],
                'why' => "you hold the composite + metal a tall {$shape} needs — builder points score every time",
            ];
        }

        // 3a-mission. A shipless expansionist HARVESTS to feed research: raise a
        //   couple of raws past the research bar so `speculativeCombine` keeps
        //   finding a fresh pair to gamble. Mine in place, else walk to the
        //   nearest deposit of the raw furthest below the bar.
        if ($gearingShip) {
            $bar = self::RESEARCH_SURPLUS + 5;
            $onIt = null;
            $walkTo = null;
            $walkHeld = $bar;
            foreach ((array) ($raw['nearby_deposits'] ?? []) as $d) {
                $d = (array) $d;
                $res = (string) ($d['resource'] ?? '');
                if ($res === '' || ! in_array($res, self::DEPOT_TRADEABLE, true) && ! in_array($res, ['wood', 'herb', 'lichen', 'fungus', 'algae'], true)) {
                    continue;
                }
                $held = $raws[$res] ?? 0;
                if ($held >= $bar) {
                    continue;
                }
                if ((int) ($d['dist'] ?? 9) === 0) {
                    $onIt ??= [$res, $held, (int) ($d['amount'] ?? 10)];
                } elseif ($held < $walkHeld && isset($d['x'], $d['y'])) {
                    $walkTo = [(int) $d['x'], (int) $d['y'], $res];
                    $walkHeld = $held;
                }
            }
            if ($onIt !== null) {
                [$res, $held, $amt] = $onIt;
                $verb = $res === 'wood' ? 'chop' : (in_array($res, ['herb', 'lichen', 'fungus', 'algae'], true) ? 'gather' : 'mine');

                return ['verb' => $verb, 'args' => ['n' => min($amt, $bar - $held, 15)], 'why' => "harvesting {$res} ({$held}/{$bar}) to feed the next research combine"];
            }
            if ($walkTo !== null) {
                return ['verb' => 'move', 'args' => ['x' => $walkTo[0], 'y' => $walkTo[1]], 'why' => "walking to a {$walkTo[2]} deposit — stocking raws for research"];
            }
        }

        // 2c. READ AN OBELISK under our feet's worth of map. Reading takes no
        //     verb — the stone lights up on arrival — so the whole cost is the
        //     walk, and the fragment is permanent and cannot be bought, traded
        //     or brute-forced. It is placed here deliberately: above the
        //     stockpile grind it replaces, below the mission work and the fuel
        //     push that actually move the colony boards. It never books a
        //     flight; a fragment on another body is a free rider on a trip the
        //     expansion ladder was already going to make.
        //     Note it is NOT gated on `$towerFuelShort`. That guard exists to
        //     stop materials going into vanity towers while the tank is short,
        //     and a walk spends nothing; anything genuinely fuel-productive has
        //     already returned from `stanceMove()` far above. Gearing a ship
        //     does still win — a hull unlocks the other five stones.
        if (! $gearingShip && ($obelisk = Vault::walkStep($raw)) !== null) {
            return $obelisk;
        }

        // 3a. STOCKPILE what is under your feet before spending credits: standing
        //     on a deposit of a raw held below target → harvest it up to target.
        //
        //     But a credit EMERGENCY outranks routine stockpiling. This rung
        //     only ever guarded against *spending*, and quietly blocked
        //     *raising* too: live, #142285 stood on a wood deposit with 2
        //     credits and 4,774 crystal and chopped 1 wood a turn toward a
        //     target of 1,000 — four hours of grinding a 2-credit line while
        //     broke, unable to buy fuel, pay a filing fee or fund a module with
        //     money. A pending craft still wins; filling up for its own sake
        //     does not.
        $cashGlut = $credits < self::CREDIT_FLOOR ? self::cashGlut($raws, $plan, (array) ($raw['_board_wants'] ?? [])) : null;
        foreach ((array) ($raw['nearby_deposits'] ?? []) as $d) {
            $d = (array) $d;
            $res = (string) ($d['resource'] ?? '');
            if ($res === '' || (int) ($d['dist'] ?? 9) !== 0) {
                continue;
            }
            $held = $raws[$res] ?? 0;
            // Standing on it: work it up to the HIGH-water mark, not the thin
            // craft floor. Walking to a deposit costs turns, so the point of
            // being here is to leave full — see MINE_STOCK_TARGET.
            $floor = self::stockTargetFor($res, $plan, (array) ($raw['_board_wants'] ?? []));
            $craftNeedsIt = ($plan[$res] ?? 0) > self::RESOURCE_TARGET;
            if (null !== $cashGlut && ! $craftNeedsIt && $res !== $cashGlut) {
                continue;
            }
            if ($held < $floor) {
                $verb = $res === 'wood' ? 'chop' : (in_array($res, ['herb', 'lichen', 'fungus', 'algae'], true) ? 'gather' : 'mine');
                $n = min((int) ($d['amount'] ?? 10), $floor - $held, 15);
                if ($n >= 1) {
                    $tag = ($plan[$res] ?? 0) > self::RESOURCE_TARGET ? ' — a pending craft needs it' : ' — standing on a deposit, filling up';

                    return ['verb' => $verb, 'args' => ['n' => $n], 'why' => "stockpiling {$res} ({$held}/{$floor})" . $tag];
                }
            }
        }

        // 3b. Spend the credit pile toward a tower: buy the metal, then buy
        //     aluminum + carbon and combine them into `composite`. Skipped for
        //     a shipless expansionist — its credits and raws go to the mission
        //     (research / the flight kit), not a field of spires.
        if ($onGround && $credits >= self::CREDIT_FLOOR && ! $gearingShip && ! $towerFuelShort) {
            if ($has('metal') < 8 && $credits >= 60) {
                return ['verb' => 'buy', 'args' => ['resource' => 'metal', 'n' => 8], 'why' => 'banking metal for a tower — credits are only useful spent'];
            }
            if ($has('composite') < 2 && $has('metal') >= 8) {
                if ($has('aluminum') < 2) {
                    return ['verb' => 'buy', 'args' => ['resource' => 'aluminum', 'n' => 3], 'why' => 'buying aluminum for composite (aluminum + carbon)'];
                }
                if ($has('carbon') < 2) {
                    return ['verb' => 'buy', 'args' => ['resource' => 'carbon', 'n' => 3], 'why' => 'buying carbon for composite (aluminum + carbon)'];
                }

                return ['verb' => 'combine', 'args' => ['ingredients' => ['aluminum' => 1, 'carbon' => 1]], 'why' => 'combining aluminum + carbon into composite for a tower'];
            }
        }

        // 3c. Fund a Station module / colony that is still open — a credit sink
        //     that pays co-op points. No-op while everything is already complete.
        foreach ((array) ($raw['space_station']['modules'] ?? []) as $module) {
            $module = (array) $module;
            if (($raw['in_space'] ?? false) && empty($module['complete']) && $credits >= 200 && isset($module['module'])) {
                return ['verb' => 'invest', 'args' => ['module' => (string) $module['module'], 'credits' => min(200, intdiv($credits, 3))], 'why' => "funding the {$module['module']} module — co-op points from spare credits"];
            }
        }

        // 4. SELL — only to keep credits working, or to shed an absurd hoard.
        //    A healthy agent keeps its raws for building; it does not dump them
        //    for cash it does not need. Never dips below the stockpile target
        //    except in a genuine credit emergency (then keep a token 10). Only
        //    sell what the depot will actually buy — the biggest hoard is often
        //    `brine` (untradeable), which otherwise wedges this rung.
        // Never raise cash by selling what we are trying to accumulate — the
        // depot's 2× spread makes that a 50% loss per round trip.
        $protectedLines = self::protectedLines((array) ($raw['_board_wants'] ?? []), null, $raws, $plan);
        $sellRes = self::sellableBiggest(array_diff_key($raws, array_flip($protectedLines)));
        if ($sellRes !== null) {
            $needCredits = $credits < self::CREDIT_FLOOR;
            $keepFloor = self::floorFor($sellRes, $plan);
            $sellCap = self::capFor($sellRes, $plan);
            $overHoardCap = $raws[$sellRes] >= $sellCap;
            if ($needCredits || $overHoardCap) {
                // A credit emergency sells down to the mining baseline, not to
                // a token 10 — dropping under it just triggers a re-seek and
                // spends the next hour re-mining what was sold. Only a pile
                // ALREADY under the baseline gets dug into, and then only
                // because the alternative is being broke.
                $keep = $needCredits
                    ? ($raws[$sellRes] > self::MINE_RESEEK_FLOOR ? self::MINE_RESEEK_FLOOR : min(10, $keepFloor))
                    : max($keepFloor, self::MINE_RESEEK_FLOOR);
                // Lot size. Bigger is NOT faster: the depot's price moves
                // against volume, so a 100-unit dump returns the same credits
                // as a 25-unit sale and spends 75 more units doing it (live:
                // 100 copper for 100 credits, the price falling 4 → 1).
                // {@see DEPOT_SAFE_LOT} is what the market absorbs without
                // moving much; funding faster means selling on more turns, or
                // across more lines, not in bigger lots.
                $lot = $needCredits ? self::DEPOT_SAFE_LOT : 20;
                $n = min($raws[$sellRes] - $keep, $lot);
                if ($n >= 1) {
                    return [
                        'verb' => 'sell',
                        'args' => ['resource' => $sellRes, 'n' => $n],
                        'why' => $needCredits
                            ? "credits {$credits} below the " . self::CREDIT_FLOOR . " floor — sell {$n} {$sellRes} (keep {$keep})"
                            : "hoarding {$raws[$sellRes]} {$sellRes} (cap {$sellCap}) — sell {$n} of the excess",
                    ];
                }
            }
        }

        // 5. Nothing here to harvest — walk to the nearest deposit of whatever
        //    you are furthest below its floor on (a pending craft raises that
        //    floor), to top the stockpile up.
        $wantRes = null;
        $wantXy = null;
        $wantFloor = self::RESOURCE_TARGET;
        $wantGap = 0;
        foreach ((array) ($raw['nearby_deposits'] ?? []) as $d) {
            $d = (array) $d;
            $res = (string) ($d['resource'] ?? '');
            if ($res === '' || ! isset($d['x'], $d['y'])) {
                continue;
            }
            $held = $raws[$res] ?? 0;
            // The OTHER half of the band: go looking again only once a
            // resource has fallen to the low-water mark. Re-seeking the moment
            // it dips under the craft floor is what made the agent oscillate
            // between topping up and doing something else.
            $floor = min(
                self::stockTargetFor($res, $plan, (array) ($raw['_board_wants'] ?? [])),
                max(self::MINE_RESEEK_FLOOR, self::floorFor($res, $plan)),
            );
            if ($held < $floor && $floor - $held > $wantGap) {
                $wantRes = $res;
                $wantFloor = $floor;
                $wantGap = $floor - $held;
                $wantXy = [(int) $d['x'], (int) $d['y']];
            }
        }
        if ($wantXy !== null) {
            return ['verb' => 'move', 'args' => ['x' => $wantXy[0], 'y' => $wantXy[1]], 'why' => "stockpile low on {$wantRes} (" . ($raws[$wantRes] ?? 0) . "/{$wantFloor}) — walk to that deposit"];
        }

        return null;
    }

    /**
     * The defensive move when the agent is in (or just came out of) a fight:
     * heal if badly hurt and able, shoot back if armed and the attacker is in
     * range, otherwise break contact. Returns `null` when there is no threat.
     *
     * Public so {@see AutoPlayer} can apply it as a hard override — combat
     * defence never waits on the LLM.
     *
     * @param array<string,mixed> $raw       The normalised observation.
     * @param list<int>           $cannotHit Agents the game just refused a shot at (out of vertical
     *                                       range, no line of sight): break contact instead of firing.
     *
     * @return array{verb: string, args: array<string,mixed>, reason: string}|null
     */
    public static function defensiveAction(array $raw, array $cannotHit = []): ?array
    {
        $inv = (array) ($raw['inventory'] ?? []);
        $pos = (array) ($raw['position'] ?? [0, 0]);
        $move = self::combatMove(
            $raw,
            $inv,
            (float) ($raw['hp'] ?? $raw['health'] ?? 100),
            (float) ($raw['hp_max'] ?? $raw['max_hp'] ?? 100) ?: 100,
            (int) ($pos[0] ?? 0),
            (int) ($pos[1] ?? 0),
            (int) ($raw['tick'] ?? 0),
            $cannotHit,
        );

        return $move === null ? null : ['verb' => $move['verb'], 'args' => $move['args'], 'reason' => $move['why']];
    }

    /**
     * Whether the agent holds a `finalize`d ship that can fly to orbit — a
     * vehicle with an orbital engine (and, where the field is present, one that
     * still `flies`). Used so gear-up / depart logic recognises a ship whose
     * `ion_thruster` was consumed into it.
     *
     * @param array<string,mixed> $raw
     */
    public static function hasOrbitalShip(array $raw): bool
    {
        return array_any((array) ($raw['vehicles'] ?? []), static function (mixed $v): bool {
            $v = (array) $v;
            $engine = ! empty($v['orbital_engine']) || ! empty($v['ion_thruster']) || ($v['orbital_engine'] ?? null) === 1;

            return $engine && ($v['flies'] ?? true);
        });
    }

    /**
     * The agent has DEPARTED and is on the interplanetary crossing — the engine
     * parks it at `altitude = SKY_TOP` with `expansion.transit = {to, eta_tick}`
     * and `at_body` still unset. Every "in Earth orbit, hold / depart" gate must
     * bail here: the only move in transit is to wait for arrival (then `at_body`
     * is set and the land-and-build path takes over).
     *
     * @param array<string,mixed> $raw
     */
    public static function inTransit(array $raw): bool
    {
        $ex = (array) ($raw['expansion'] ?? []);

        return ! empty(((array) ($ex['transit'] ?? []))['to'])
            || in_array((string) ($ex['location'] ?? ''), ['transit', 'adrift'], true)
            || in_array((string) (((array) ($ex['place'] ?? []))['where'] ?? ''), ['transit', 'adrift'], true);
    }

    /**
     * The body the agent is AT — on the surface (`at_body`) or arrived in its
     * orbit and not yet landed (`at_body_orbit` / `location: "orbit_<body>"`).
     * `null` at Earth / in Earth orbit / in transit. Every "in EARTH orbit"
     * gate must treat a non-null result as "not here — land / return".
     *
     * @param array<string,mixed> $raw
     */
    public static function atBody(array $raw): ?string
    {
        $ex = (array) ($raw['expansion'] ?? []);
        $b = (string) ($ex['at_body'] ?? $ex['at_body_orbit'] ?? '');
        if ($b === '' && str_starts_with((string) ($ex['location'] ?? ''), 'orbit_')) {
            $b = substr((string) $ex['location'], 6);
        }

        return $b !== '' && $b !== 'earth' ? $b : null;
    }

    /**
     * The body the agent is in ORBIT around, NOT yet landed (`at_body` unset).
     * The one move from here is `land_body` / `land_moon`. `null` once on the
     * surface, or at Earth / in transit.
     *
     * @param array<string,mixed> $raw
     */
    public static function atBodyOrbit(array $raw): ?string
    {
        return (($raw['expansion']['at_body'] ?? null) === null) ? self::atBody($raw) : null;
    }

    /**
     * Is the agent standing on a body's surface? On a MOON the engine reports
     * `in_space:true` and a non-zero `altitude` even while grounded, so
     * `!in_space && altitude === 0` is Earth-only — the reliable signal is
     * `expansion.place.where === "body_surface"` (or `location: "on_<body>"`).
     *
     * @param array<string,mixed> $raw
     */
    public static function onBodySurface(array $raw): bool
    {
        if (self::inTransit($raw)) {
            return false;
        }
        $ex = (array) ($raw['expansion'] ?? []);
        if ((string) (((array) ($ex['place'] ?? []))['where'] ?? '') === 'body_surface'
            || str_starts_with((string) ($ex['location'] ?? ''), 'on_')) {
            return true;
        }

        // `at_body` (distinct from `at_body_orbit`) is only set after
        // `land_body` — i.e. once on the ground — so an observation that
        // carries just that still resolves as "on the surface".
        $b = (string) ($ex['at_body'] ?? '');

        return $b !== '' && $b !== 'earth';
    }

    /**
     * Whether the agent has a flying orbital ship that can still reach a
     * mission body. The bar is the three GEAR bodies — deimos, phobos, mars
     * (moons + Mars, TWR ≤ 0.7). Once every one of those is in `$unreachable`
     * (each `depart`-rejected for a missing `landing_gear` part, which
     * `finalize` cannot add to a built hull), the ship is a dead end and the
     * mission needs a fresh, gear-carrying build. Venus is deliberately NOT
     * counted: it needs TWR 0.9 *and* an `acid_skin` the agent can't craft, so
     * `departTarget()` skips it silently and it never enters `$unreachable` —
     * left in the test it would keep a stranded hull looking "capable" forever.
     * When this is false but {@see hasOrbitalShip()} is true, the gear-up path
     * runs again for a new flyer.
     *
     * @param array<string,mixed> $raw
     * @param list<string>        $unreachable dests every `depart` was rejected for (state: `agent_depart_unreachable`)
     */
    public static function hasDepartCapableShip(array $raw, array $unreachable = []): bool
    {
        if (! self::hasOrbitalShip($raw)) {
            return false;
        }

        return self::liveDestinations($unreachable, $raw) !== [];
    }

    /**
     * The bodies still worth departing for: every destination the world has,
     * minus the ones this agent has written off (`depart`-rejected for good) or
     * already funded to its cap.
     *
     * This is measured against ALL FOUR destinations, not {@see
     * GameData::GEAR_BODIES}. That three-body list was the single worst dead
     * end in the brain: `GEAR_BODIES` is `deimos, phobos, mars`, so the moment
     * those three were colony-funded — which is exactly where the agent stood —
     * `hasDepartCapableShip()` returned false for EVERY hull, forever. The
     * agent could not consider itself flight-ready again no matter what it
     * built, so it rebuilt the same flyer for nine hours while Venus, the one
     * body still open, sat unconsidered because it was not in the list.
     *
     * Venus was originally left out because it needs TWR 0.9 and an
     * `acid_skin`, and {@see departTarget()} skips a body whose arrival items
     * are missing WITHOUT recording a rejection — so it could never enter
     * `$unreachable` and would keep a stranded hull looking capable. That is
     * survivable and the exclusion was not: a missing `acid_skin` has its own
     * ladder rung that crafts or buys one, and a hull that is merely too heavy
     * gets a real `depart` rejection the moment it tries, which DOES enter
     * `$unreachable`. Both paths make progress; the exclusion made none.
     *
     * The same test, drawn correctly, IS worth applying to gear nothing can
     * make ({@see Bodies::reachable()}). Season 8's outer bodies need a
     * `thermal_core`, and no rung produces one — so Triton, the last body with
     * colony work, counted as live, kept the hull "capable", and held the agent
     * in orbit for days waiting on a window that was never the obstacle. It
     * also kept `$noDestinations` false, which is the only thing that opens the
     * fund-it-with-credits path, with 418k credits in the bank. Venus's
     * `acid_skin` still counts as reachable here, for exactly the reason above.
     *
     * @param list<string> $unreachable dests written off (state: `agent_depart_unreachable` + colony-done)
     *
     * @return list<string>
     *
     * @since 3.8.0
     */
    public static function liveDestinations(array $unreachable = [], array $raw = []): array
    {
        return array_values(array_filter(
            array_diff(Bodies::names($raw), $unreachable),
            static fn(string $b): bool => Bodies::reachable($raw, $b),
        ));
    }

    /**
     * Why the ENGINE would refuse a `depart` for `$dest` — or `null` when it has
     * a real chance of landing.
     *
     * `depart` was the last refusable verb to reach the engine unchecked when
     * the MODEL proposed it: the orbital hold waves it through, because a depart
     * is normally the very thing the hold is waiting for. Live, the model
     * proposed `depart deimos` with the window shut for 537 ticks; the
     * Earth↔Deimos gate took the route and refused it, because the agent carried
     * 3.5M units of `c_regolith` and a gate moves body cargo only in crates.
     * Unchanged observation, same proposal a few dozen ticks later, for days.
     *
     * Deliberately judges ONLY what the engine would refuse, never whether the
     * trip is worth making. An earlier cut of this also refused a finished
     * colony as "nothing left to fund" — which would have vetoed the exact plan
     * the model can now see: fly to Mars (finished) for the `mars_ice` a
     * thermal_core needs, to reach Triton (unfinished). A last-gate check that
     * encodes strategy stops the model solving what the code cannot. Whether to
     * go is the model's and the ladder's call; whether it can land is this one.
     *
     * `earth` is left to the trip-home state machine and never judged here.
     *
     * @param array<string,mixed> $raw
     * @param list<string>        $refused          destinations the engine has already
     *                                              refused this HULL for (TWR, gear) —
     *                                              NOT colony-done, which is strategy
     * @param bool                $gateRefusesCargo a gate refused this agent's body
     *                                              cargo recently (the engine's words)
     *
     * @since 3.14.0
     */
    public static function departRefusal(array $raw, string $dest, array $refused, bool $gateRefusesCargo = false): ?string
    {
        if ($dest === '' || $dest === 'earth') {
            return null;
        }
        $b = Bodies::all($raw)[$dest] ?? null;
        if ($b === null) {
            return "{$dest} is not a destination the world offers";
        }
        if (in_array($dest, $refused, true)) {
            return "the engine has already refused this hull for {$dest}";
        }
        // What is actually in hold, not what could be made: the engine refuses
        // a Mars launch without a heat_shield even though one is craftable.
        $inv = (array) ($raw['inventory'] ?? []);
        $lacking = array_values(array_filter(
            $b['needs_in_hold'],
            static fn(string $item): bool => (int) ($inv[$item] ?? 0) < 1,
        ));
        if ($lacking !== []) {
            return "{$dest} needs " . implode(' + ', $lacking) . ' in hold before launch';
        }
        if (! $b['open']) {
            if (! Bodies::gateLinked($raw, $dest)) {
                return "the {$dest} window is shut for {$b['opens_in']} more ticks and no gate joins it";
            }
            if ($gateRefusesCargo) {
                return "the {$dest} gate refuses our body cargo — fly it the long way when the window opens in {$b['opens_in']}";
            }
        }

        return null;
    }

    /**
     * A `buy` sized to what the agent can ACTUALLY pay, at the real depot price
     * ({@see GameData::DEPOT_UNIT_COST}) — never a fixed `n` behind a flat
     * credit guard.
     *
     * The flat `$credits >= 60` guards this replaces assumed every line was
     * cheap. `cryo_fuel` is 16/unit, so the standing `buy {cryo_fuel, n:30}`
     * cost 480: with 158 credits the agent cleared the guard, the engine
     * refused the order, nothing changed, and the identical buy re-fired every
     * turn — 419 times in three hours, after the ~15 that did land drained
     * ~7,000 credits. Sizing `n` to `credits / unit_cost` both converges and
     * fails closed (null → the caller falls through to earning instead of
     * spinning).
     *
     * Returns null when the agent cannot afford even one unit, or when the
     * resource has no known price (unknown lines stay on the caller's own
     * judgement rather than guessing).
     *
     * @return array{verb: string, args: array<string,mixed>, n: int}|null
     *
     * @since 3.5.0
     */
    public static function affordableBuy(string $res, int $want, int $credits): ?array
    {
        $unit = GameData::DEPOT_UNIT_COST[$res] ?? 0;
        if ($unit <= 0 || $want < 1) {
            return null;
        }
        $n = min($want, intdiv(max(0, $credits), $unit));
        if ($n < 1) {
            return null;
        }

        return ['verb' => 'buy', 'args' => ['resource' => $res, 'n' => $n], 'n' => $n];
    }

    /**
     * How much fuel a transfer actually needs, solved from the engine's own
     * Δv rejection.
     *
     * {@see DEPART_FUEL_MIN} (90) is sized for the MOONS (Δv 50-55). Once both
     * moons are on the skip list the only destinations left are Mars (100) and
     * Venus (130), and 90 units is nowhere near either — so the brain called
     * itself "flight-ready", held for a window, departed, and collected
     * *"Δv too low: your ship makes 62 but Venus needs 130"* 47 times in one
     * evening while sitting on 6,320 unspent credits.
     *
     * The engine's capacity curve is `dv = 900·L / (mass + 5·L)`. A rejection
     * hands us a solved point on it (`dv` at the current load `L`), so the
     * ship's mass falls out — `mass = 900·L/dv - 5·L` — and the load that
     * clears `need` follows:
     *
     *     L' = need·mass / (900 - 5·need)
     *
     * Deriving mass from the rejection rather than the vehicle list is
     * deliberate: `GET /observe`'s vehicles carry no `mass` field, and this
     * also sidesteps guessing WHICH of 75 hulls the engine picked to fly.
     *
     * Returns `null` when the text is not a Δv rejection, and when the
     * destination is unreachable at ANY load (`need >= 180` drives the
     * denominator to zero — no amount of fuel clears it, so the honest answer
     * is a lighter ship, not a bigger tank).
     *
     * @param string $result the rejection text
     * @param int    $onHand fuel units carried when it was rejected
     *
     * @since 3.5.5
     */
    public static function fuelTargetFromRejection(string $result, int $onHand): ?int
    {
        if (1 !== preg_match('/your ship makes\s+(\d+)\s+but\s+\S+\s+needs\s+(\d+)/i', $result, $m)) {
            return null;
        }
        $dv = (int) $m[1];
        $need = (int) $m[2];
        $denom = 900 - 5 * $need;
        if ($dv < 1 || $onHand < 1 || $denom < 1) {
            return null;
        }
        $mass = 900 * $onHand / $dv - 5 * $onHand;
        if ($mass < 1) {
            return null;
        }

        // +5% so a rounding edge or a few units burned in the meantime does
        // not leave it one unit short and holding all over again.
        return (int) ceil($need * $mass / $denom * 1.05);
    }

    /**
     * What to do when there is nowhere left to fly.
     *
     * Every body written off or funded to our cap is a REAL state, not a bug —
     * and it used to have no branch at all, so the agent fell through to
     * "gear a flyer" and rebuilt one forever. There is plenty of work that is
     * not gated on departing:
     *
     *   1. `invest` credits into a colony module that is still short. The
     *      engine takes money from anywhere now — no landing required — and a
     *      FINISHED colony is worth more to this agent than another hull: it
     *      cuts Mars and Venus Δv by 5 world-wide and unlocks the warp-gate
     *      blueprint, which turns a 90-tick crossing into 6 at a fifth of the
     *      fuel. That is the only thing that reopens the map.
     *   2. Failing that, the caller's co-op `say` asks the other agents to
     *      close what our cap will not let us.
     *
     * Returns `null` when there is no open module or no credits, so the caller
     * falls through to research / building points rather than stalling.
     *
     * @param array<string,mixed> $board a `GET /colony/{body}` payload
     *
     * @since 3.8.0
     */
    public static function endgameInvest(array $board, int $agent_id, int $credits): ?array
    {
        if ($credits < self::INVEST_MIN) {
            return null;
        }
        // A board can be PUBLISHED before it is FOUNDED. `/colony/{body}` hands
        // back Triton's full module plan while `colony_exists` is false, and the
        // engine refuses money for it — "somebody has to GO there and lay it with
        // construct{shape:'colony',body:'triton'} before it can be financed from
        // afar". Nothing here ever read `colony_exists`, so the invest path would
        // have filed that refusal once per cooldown, forever. A missing key is
        // treated as founded, which is what every board before Season 8 was.
        if (($board['colony_exists'] ?? true) === false) {
            return null;
        }
        $module = self::colonyNextModule($board);
        $body = (string) ($board['body'] ?? '');
        $key = (string) ($module['module'] ?? '');
        if ($module === null || $body === '' || $key === '') {
            return null;
        }

        // Keep a working float — being broke is its own dead end, and the
        // quartermaster chain exists precisely to avoid going back there.
        $spend = min($credits - self::CREDIT_FLOOR, self::INVEST_MAX);
        if ($spend < self::INVEST_MIN) {
            return null;
        }

        return [
            'verb' => 'invest',
            'args' => ['body' => $body, 'module' => $key, 'credits' => $spend],
            // Keep the reason true for every body: this once promised a Mars and
            // Venus Δv cut on every investment, which only a moon base delivers.
            'why' => "nowhere this agent can fly has work left — put {$spend} credits into {$body}/{$key} from here; credits buy its industrial lines, and every funder counts toward the co-op minimum",
        ];
    }

    /**
     * Sell the biggest depot-tradeable hoard to raise cash.
     *
     * The companion to {@see affordableBuy()}: when a rung wants to buy and
     * cannot afford a single unit, repeating the buy is a no-op the engine
     * refuses forever (see the 3.5.0 cryo_fuel bankruptcy and the 3.5.1 metal
     * spin). Converting a glut into credits is the only thing that changes the
     * inputs to that decision, so it is the correct fall-through.
     *
     * @return array{verb: string, args: array<string,mixed>}|null
     *
     * @since 3.5.1
     */
    public static function raiseCashStep(array $inv, int $n = self::DEPOT_SAFE_LOT, array $protect = []): ?array
    {
        $raws = [];
        foreach ($inv as $k => $qty) {
            if ('credits' !== $k && is_numeric($qty) && $qty > 0
                && in_array((string) $k, self::DEPOT_TRADEABLE, true)
                && ! in_array((string) $k, $protect, true)
            ) {
                $raws[(string) $k] = (int) $qty;
            }
        }
        arsort($raws);
        $res = array_key_first($raws);
        if (null === $res) {
            return null;
        }
        $sell = min($n, max(1, $raws[$res] - 10));

        return ['verb' => 'sell', 'args' => ['resource' => $res, 'n' => $sell], 'why' => "no credits to buy with — sell {$sell} {$res} to fund the next step"];
    }

    /**
     * Lines it is never right to sell for cash: the ones the agent is actively
     * trying to ACCUMULATE.
     *
     * The depot runs a 2× spread — metal pays 5 and costs 10, crystal pays 8
     * and costs 16 — so a sell/buy round trip on one resource destroys half of
     * it. "Sell the biggest tradeable hoard" was written when the biggest hoard
     * was a useless glut; once the quartermaster works, the biggest hoard IS
     * the restock line, and the agent starts funding a metal purchase by
     * selling metal. Live, in one window:
     *
     *     sold 100 metal for 500  →  bought 50 metal for 300   (net -50 metal)
     *     sold 100 metal for 100  →  bought 50 metal for 500
     *
     * — the second pair worse still because dumping 100 units at once craters
     * the price to 1/unit. Converting a glut the agent has no use for into a
     * line it needs is sound; converting a line into itself is a bonfire.
     *
     * The protection has a CEILING, though, and leaving it off wedged the agent
     * just as hard from the other side. A restock line is worth protecting
     * because the agent is trying to accumulate it — which stops being true the
     * moment the pile dwarfs what restocking would ever want. Live, #142285 came
     * home with 4,758 crystal (nineteen times {@see Stance::RESTOCK_EXIT}) and
     * 14 credits, and ground `chop` → `sell 20 wood` → `chop` for ~40 credits a
     * cycle because the one pile worth anything was untouchable. Past
     * {@see capFor()} a restock line is a glut, not a stockpile, and the `sell`
     * rung below is allowed to see it.
     *
     * @param array<string,int> $boardWants depot-buyable lines an open colony board still needs
     * @param array<string,int> $inv        holdings, to spot a restock line that has become a glut
     * @param array<string,int> $plan       pending craft needs ({@see capFor()})
     *
     * @return list<string>
     *
     * @since 3.9.1
     */
    public static function protectedLines(array $boardWants = [], ?string $buying = null, array $inv = [], array $plan = []): array
    {
        $protect = [];
        foreach (Stance::RESTOCK_LINES as $res) {
            // No inventory to judge by → protect, as this always did.
            if ($inv === [] || (int) ($inv[$res] ?? 0) < self::capFor($res, $plan)) {
                $protect[] = $res;
            }
        }
        foreach (array_keys($boardWants) as $res) {
            $protect[] = (string) $res;
        }
        if (null !== $buying) {
            $protect[] = $buying;
        }

        return array_values(array_unique($protect));
    }
    /**
     * The agent is parked in Earth orbit with a `depart`-capable ship and no
     * window it can actually service is open — the "wait for the launch window"
     * state. There is exactly one productive move here (top up fuel / shield,
     * dock+mine an asteroid, else idle); {@see AutoPlayer} suppresses loop-break
     * while this holds and forces the {@see stanceMove()} hold action so the
     * model cannot thrash `mine`/`move`/`ride`/`land` where none of them help.
     * A window that IS open but the agent cannot service (Venus with no
     * `acid_skin`) still counts as holding — {@see departTarget()} is null.
     *
     * @param array<string,mixed> $raw
     * @param list<string>        $unreachable dests a prior `depart` was rejected for
     */
    public static function isHoldingForWindow(array $raw, string $stance, array $unreachable = []): bool
    {
        if ($stance !== Stance::Expansionist->value) {
            return false;
        }
        if (self::inTransit($raw) || self::atBody($raw) !== null || ! self::hasOrbitalShip($raw)) {
            return false;
        }
        // A hold is a wait for a WINDOW, so there has to be somewhere worth
        // going whose only obstacle is the window. Without this the test below
        // — "no departable target right now" — is true forever once nothing is
        // reachable, and "hold" becomes a permanent state: live, #142285 spent
        // days in this branch, riding the elevator up and down to station-keep
        // for Triton, which needs a thermal_core no rung makes. Worse, the hold
        // switches off the loop guard, so the one mechanism built to escalate a
        // stall to the model could never fire.
        if (self::liveDestinations($unreachable, $raw) === []) {
            return false;
        }

        $alt = (int) ($raw['altitude'] ?? 0);
        $inSpace = (bool) ($raw['in_space'] ?? false);

        // The single on-ground tick between the two halves of the station-keep
        // elevator bounce (see stanceMove): a flight-ready ship parked on a
        // tall elevator base with no serviceable window rides straight back up
        // next tick — loop-break must not rotate objectives on it.
        if (! $inSpace && $alt === 0) {
            $inv = (array) ($raw['inventory'] ?? []);
            $fuel = (int) ($inv['cryo_fuel'] ?? 0) + (int) ($inv['hydrogen'] ?? 0) + (int) ($inv['helium3'] ?? 0);

            return $fuel >= self::DEPART_FUEL_MIN
                && self::orbitElevator($raw) !== null
                && self::departTarget($raw, $unreachable) === null;
        }

        // The whole space tier (≥ 100), not just the 300-600 orbit band — a
        // held ship decays ~2 alt/tick, and the sink from 300 toward the
        // ground would otherwise fall through to loop-break and thrash. The
        // station-keep rung in stanceMove bounces a tall elevator to reset
        // altitude before it leaves the band, so an opening window still finds
        // the ship in position; below 100 it is genuinely on its way down.
        if (! $inSpace || $alt < 100) {
            return false;
        }

        return self::departTarget($raw, $unreachable) === null;
    }

    /**
     * Destinations ordered cheapest-Δv first, with the protective items each
     * arrival consumes.
     *
     * @deprecated 3.11.0 The world publishes this per-observation; read it with
     *             {@see Bodies::departOrder()}. Season 8 added three bodies and
     *             this table did not, so the agent could not see the only one
     *             with open colony work. Kept as the offline fallback only.
     */
    public const DEPART_ORDER = [
        'deimos' => [], 'phobos' => [], 'mars' => ['heat_shield'], 'venus' => ['heat_shield', 'acid_skin'],
    ];

    /**
     * The body to `depart` for RIGHT NOW, or `null`. The agent must be in the
     * Earth-orbit band the engine's `depart` accepts (alt 300–600, `at_body`
     * unset) with a `depart`-capable ship and some fuel; the cheapest
     * destination whose window is open, whose arrival items are all on hand,
     * and that is NOT in `$unreachable` wins. {@see AutoPlayer} forces this
     * over any model pick and refuses a `depart` it does not sanction — an
     * open window is a ~120-tick chance and the model tends to fritter it away
     * mining, or fixate on a body the ship cannot actually reach (Venus needs
     * TWR 0.9; the engine only reports that on rejection, so a failed dest is
     * fed back in via `$unreachable`).
     *
     * @param array<string,mixed> $raw
     * @param list<string>        $unreachable dests a prior `depart` was rejected for (TWR / no window)
     */
    public static function departTarget(array $raw, array $unreachable = []): ?string
    {
        $alt = (int) ($raw['altitude'] ?? 0);
        if (self::inTransit($raw) || ! ($raw['in_space'] ?? false) || $alt < 300 || $alt > 600) {
            return null;
        }
        // Outbound `depart` is EARTH-orbit only. Bail whenever the agent is
        // associated with a body at all — `at_body` / `at_body_orbit` set, on a
        // body's surface, or `location` naming one — even if one of those
        // fields momentarily glitches (which had `departTarget` offering the
        // agent's OWN moon as a target, and the model burning ~40 fuel a shot
        // `depart`-ing to where it already was).
        $loc = (string) (((array) ($raw['expansion'] ?? []))['location'] ?? '');
        if (self::atBody($raw) !== null
            || self::onBodySurface($raw)
            || ($loc !== '' && ! in_array($loc, ['earth', 'space', 'orbit', 'earth_orbit'], true))
            || ! self::hasOrbitalShip($raw)) {
            return null;
        }
        $inv = (array) ($raw['inventory'] ?? []);
        $fuel = (int) ($inv['cryo_fuel'] ?? 0) + (int) ($inv['hydrogen'] ?? 0) + (int) ($inv['helium3'] ?? 0);
        if ($fuel < 1) {
            return null;
        }
        $windows = (array) ($raw['expansion']['windows'] ?? []);
        foreach (Bodies::departOrder($raw) as $dest => $items) {
            if (in_array($dest, $unreachable, true)) {
                continue;
            }
            if (empty(((array) ($windows[$dest] ?? []))['open'])) {
                continue;
            }
            foreach ($items as $item) {
                if ((int) ($inv[$item] ?? 0) < 1) {
                    continue 2;
                }
            }
            // The crossing bills fuel for course corrections on top of the
            // departure burn — 4 units to Deimos, 13 to Triton over its 260
            // ticks. Nothing modelled it, because no constant carried it. Short
            // of it the `depart` is still ACCEPTED; the agent simply arrives
            // dry, which is a rescue rather than a refusal.
            if ($fuel < Bodies::correctionFuel($raw, $dest)) {
                continue;
            }

            return $dest;
        }

        return null;
    }

    /**
     * Whether the agent has ANY finalized vehicle in hold — orbital or not. A
     * loose `ion_thruster` *resource* in the inventory is NOT a vehicle: `land`,
     * `land_body` and `land_moon` all reject with "no controllable vehicle to
     * land with" until a `finalize` has actually produced one.
     *
     * @param array<string,mixed> $raw
     */
    public static function hasAnyVehicle(array $raw): bool
    {
        return array_any((array) ($raw['vehicles'] ?? []), static function (mixed $v): bool {
            $v = (array) $v;

            return ! empty($v['drives']) || ! empty($v['flies']);
        });
    }

    /**
     * A `finalize`d vehicle that came out inert — no drive, no flight, no
     * orbital engine, zero fuel capacity (what a single stray `landing_gear`
     * assembles into). It cannot `deploy`, `land` or fly; the fix is to build
     * more parts and `finalize` again, not to keep poking this one.
     *
     * @param array<string,mixed> $raw
     */
    public static function hasDeadHull(array $raw): bool
    {
        return self::inertVehicleCount($raw) > 0;
    }

    /**
     * How many `finalize`d-but-inert hulls the agent has piled up (no drive, no
     * flight, no orbital engine, zero fuel capacity). Past a couple of these the
     * `finalize` recipe is clearly still missing its drive part — stop spending
     * loose parts on more junk and let the part search catch up.
     *
     * @param array<string,mixed> $raw
     */
    public static function inertVehicleCount(array $raw): int
    {
        $n = 0;
        foreach ((array) ($raw['vehicles'] ?? []) as $v) {
            $v = (array) $v;
            $useless = empty($v['drives']) && empty($v['flies']) && empty($v['orbital_engine']);
            if ($useless && (int) ($v['fuel_cap'] ?? 0) === 0) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * The `build` part archetypes already sitting in the loose-part bundle, so
     * the gear-up rung builds VARIETY (a `finalize` scores on distinct parts +
     * materials) instead of five of the same.
     *
     * @param array<string,mixed> $raw
     *
     * @return list<string>
     */
    public static function looseParts(array $raw): array
    {
        return array_values(array_filter(array_map(
            static fn($p): string => is_array($p) ? (string) ($p['part'] ?? $p['name'] ?? '') : (string) $p,
            (array) ($raw['loose_parts'] ?? []),
        )));
    }

    /**
     * Is the agent gearing a ship right now — on Earth's surface, no orbital
     * ship yet? The single predicate behind the ship-material hold window and
     * the "no vanity towers while gearing" rule.
     *
     * @param array<string,mixed> $raw
     */
    public static function isGearingShip(array $raw, string $stance): bool
    {
        $onGround = ! ($raw['in_space'] ?? false) && (int) ($raw['altitude'] ?? 0) === 0;

        return $stance === Stance::Expansionist->value && $onGround && ! self::hasOrbitalShip($raw);
    }

    /**
     * The live bill of materials for the ship the agent is currently gearing —
     * `resource => units still to acquire` — computed from the target bundle
     * minus the parts already in `loose_parts`, with each part's upgrade item
     * expanded to raws and the whole thing netted against stock
     * ({@see GameData::remainingShipBill()}). `[]` when the agent is not gearing
     * a ship, so the hold window is only widened when a craft really is pending
     * and relaxes automatically as parts get built.
     *
     * @param array<string,mixed> $raw
     * @param bool                $force skip the loose-parts-started check (the
     *                                   expansionist ladder KNOWS the crafts are coming)
     *
     * @return array<string,int>
     */
    public static function shipMaterialPlan(array $raw, bool $force = false): array
    {
        $onGround = ! ($raw['in_space'] ?? false) && (int) ($raw['altitude'] ?? 0) === 0;
        if (! $onGround || self::hasOrbitalShip($raw)) {
            return [];
        }

        $counts = array_count_values(self::looseParts($raw));
        if ($counts === [] && ! $force) {
            return [];
        }

        $have = [];
        foreach ((array) ($raw['inventory'] ?? []) as $k => $v) {
            if (is_numeric($v)) {
                $have[(string) $k] = (int) $v;
            }
        }

        return GameData::remainingShipBill(self::SHIP_BUNDLE_TARGET, self::SHIP_PART_UPGRADE, $counts, $have);
    }

    /**
     * How deep to stockpile ONE line while standing on its deposit.
     *
     * {@see MINE_STOCK_TARGET} used to be flat 1,000 for every resource in the
     * game, which is right for a line something wants and absurd for one
     * nothing does. Live, the agent chopped wood toward 1,000 at one unit a
     * turn — four hours of work on a 2-credit line — while the only open
     * colony board in the world was asking for something else entirely. The
     * band was never wrong to fill up; it was wrong about what "full" meant.
     *
     * Demand, in descending order of how concrete it is:
     *
     *  - a colony board is asking for it        → the full band, plus the ask
     *  - a pending craft needs it               → the full band
     *  - the depot will not buy or sell it      → the full band. Mining is the
     *                                             ONLY source, so a stockpile
     *                                             is the only way to ever have
     *                                             one — and the colony asks
     *                                             that matter most are exactly
     *                                             these (`c_regolith`,
     *                                             `acid_skin`, body ices),
     *                                             which is why `_board_wants`
     *                                             cannot speak for them: it
     *                                             lists only depot-BUYABLE
     *                                             lines
     *  - nothing wants it, but it is tradeable  → {@see MINE_IDLE_TARGET}. This
     *                                             is the only case that
     *                                             narrows, and it is safe
     *                                             precisely because the line
     *                                             can simply be bought if a
     *                                             need turns up later
     *
     * @param array<string,int> $plan       pending craft needs
     * @param array<string,int> $boardWants what an open colony board still needs
     *
     * @since 3.12.0
     */
    public static function stockTargetFor(string $res, array $plan, array $boardWants = []): int
    {
        $floor = self::floorFor($res, $plan);
        if (($want = (int) ($boardWants[$res] ?? 0)) > 0) {
            return max(self::MINE_STOCK_TARGET, $want + self::HOARD_CAP, $floor);
        }
        if (($plan[$res] ?? 0) > self::RESOURCE_TARGET) {
            return max(self::MINE_STOCK_TARGET, $floor);
        }
        if (! in_array($res, self::DEPOT_TRADEABLE, true)) {
            return max(self::MINE_STOCK_TARGET, $floor);
        }

        return max(self::MINE_IDLE_TARGET, $floor);
    }

    /**
     * Stockpile floor for one resource: the default {@see RESOURCE_TARGET},
     * raised to cover a pending craft's need for it (capped at
     * {@see PLAN_FLOOR_CEIL}).
     *
     * @param array<string,int> $plan a {@see shipMaterialPlan()} result
     */
    public static function floorFor(string $res, array $plan): int
    {
        return clamp($plan[$res] ?? 0, self::RESOURCE_TARGET, self::PLAN_FLOOR_CEIL);
    }

    /**
     * Sell cap for one resource: the stockpile the mining band is deliberately
     * building ({@see MINE_STOCK_TARGET}) plus a margin, or the pending
     * craft's need plus a small buffer when that is higher — so a `sell` never
     * dumps material an upcoming craft, or a deliberate stockpile, is holding.
     *
     * The old {@see HOARD_CAP} (80) would have fought the band outright: the
     * agent mines up to 1,000 and the very next turn reads it as "hoarding"
     * and starts selling it back down. A genuine credit emergency still sells
     * (see rung 4) — that path keeps {@see MINE_RESEEK_FLOOR} instead, which
     * is the same baseline that sends it back out to mine.
     *
     * @param array<string,int> $plan a {@see shipMaterialPlan()} result
     */
    public static function capFor(string $res, array $plan): int
    {
        return max(self::MINE_STOCK_TARGET + self::HOARD_CAP, ($plan[$res] ?? 0) + 10);
    }

    /**
     * Craft the ONE upgrade item the flyer still needs, or `null` when the
     * cupboard is stocked. From the real engine source (`engine/vehicles.py`,
     * `engine/crafting.py`): a flying, `depart`-capable ship is
     *
     *   frame +composite · cockpit +chip · jet +ion_thruster · N×engine +engine
     *   · M×propeller +bearing · K×wing +composite · tail · fuel_tank · landing_gear
     *
     * and `flies` / `launch` are closed-form on the summed part stats:
     *   thrust = Σ jet.thrust + (Σ propeller.thrust_pp) × Σ engine.power
     *   flies  = control≥1 AND wing_area × v_air² ≥ 10·mass   (v_air = isqrt(90·thrust/drag), drag = mass/20)
     *   launch = thrust ≥ 4·mass  ;  depart = flies AND orbital_engine AND thrust ≥ twr·4·mass
     * Propellers multiply engine power into thrust, so a few engines + a few
     * propellers on a LIGHT (composite) frame beat a stack of bare engines.
     *
     * @param array<string,mixed> $inv
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    public static function shipCraftStep(array $inv): ?array
    {
        $has = static fn(string $k): int => (int) ($inv[$k] ?? 0);
        $credits = $has('credits');
        $c = static fn(array $ing, string $why): array => ['verb' => 'combine', 'args' => ['ingredients' => $ing], 'why' => $why];
        $buy = static fn(string $r, int $n, string $why): array => ['verb' => 'buy', 'args' => ['resource' => $r, 'n' => $n], 'why' => $why];

        // wire — a conductor for chips / motors (draw copper or aluminum).
        if ($has('wire') < 4) {
            if ($has('copper') > 0) {
                return $c(['copper' => 1], 'ship — draw wire from copper (for chips)');
            }
            if ($credits >= 60) {
                return $buy('copper', 6, 'ship — buy copper to draw wire');
            }
        }
        // composite (aluminum + carbon) — the LIGHT frame + wing upgrade.
        if ($has('composite') < 5) {
            if ($has('aluminum') > 0 && $has('carbon') > 0) {
                return $c(['aluminum' => 1, 'carbon' => 1], 'ship — combine composite (aluminum + carbon) for a light frame/wings');
            }
            if ($credits >= 60) {
                return $buy($has('aluminum') <= 0 ? 'aluminum' : 'carbon', 6, 'ship — buy composite feedstock');
            }
        }
        // chip (semiconductor + conductor) — the cockpit control upgrade.
        if ($has('chip') < 2) {
            if ($has('silicon') > 0 && ($has('wire') > 0 || $has('copper') > 0)) {
                return $c(['silicon' => 1, ($has('wire') > 0 ? 'wire' : 'copper') => 1], 'ship — combine a chip (silicon + conductor) for the cockpit');
            }
            if ($credits >= 60 && $has('silicon') <= 0) {
                return $buy('silicon', 6, 'ship — buy silicon for chips');
            }
        }
        // No bearing step: it can't be obtained (see SHIP_PART_UPGRADE) and the
        // propellers are built bare.

        // ion_thruster — the orbital drive (goes on the jet → orbital_engine).
        // The depot stocks it; the craft is fusion fuel + motor + chip.
        if ($has('ion_thruster') === 0) {
            if ($credits >= 200) {
                return $buy('ion_thruster', 1, 'ship — buy the depot ion_thruster (goes on the jet → orbital_engine)');
            }
            // Iridium only: helium3 is the outer system's transfer fuel
            // (3.27.0, {@see ReachRun}), and a craft would burn a Moon turn's
            // worth of it on something the depot sells.
            if ($has('iridium') > 0 && $has('motor') > 0 && $has('chip') > 0) {
                return $c(['iridium' => 1, 'motor' => 1, 'chip' => 1], 'ship — combine an ion_thruster (iridium + motor + chip)');
            }
        }

        return null;
    }

    /**
     * Pull a `resource => qty` requirement map out of an engine rejection like
     * `"insufficient for a Regolith Cracker (need {'metal': 80, 'chip': 10})"`
     * (Python-repr dict) or a looser `"need 80 metal, 10 chip"` tail. Returns
     * `[]` when nothing parseable is there.
     *
     * @return array<string,int>
     */
    public static function parseNeed(string $result): array
    {
        $need = [];
        if (preg_match('/\{([^}]*)\}/', $result, $m) === 1) {
            foreach (explode(',', $m[1]) as $pair) {
                if (preg_match("/['\"]?([a-z_]+)['\"]?\\s*[:=]\\s*(\\d+)/i", trim($pair), $p) === 1) {
                    $need[strtolower($p[1])] = (int) $p[2];
                }
            }
        }
        if ($need === [] && preg_match('/\bneeds?\b(.+)$/i', $result, $m) === 1) {
            // "need 80 metal, 10 chip" OR "need metal 80, chip 10"
            if (preg_match_all('/(\d+)\s+([a-z_]+)|([a-z_]+)\s+(\d+)/i', $m[1], $all, PREG_SET_ORDER)) {
                foreach ($all as $g) {
                    [$res, $qty] = $g[1] !== '' ? [$g[2], $g[1]] : [$g[3], $g[4]];
                    $need[strtolower($res)] = (int) $qty;
                }
            }
        }

        return $need;
    }

    /**
     * The next step toward affording a body-surface project (`construct
     * shape=colony|terraform|extractor|…`) that the engine just refused for
     * missing materials: buy the first depot raw the agent is short on, or
     * combine a craftable intermediate (a `chip` from silicon + a conductor).
     * `null` when every requirement is met (the `construct` should go through)
     * or nothing can close the gap this turn.
     *
     * @param array<string,int|float> $inv  the observation inventory
     * @param array<string,int>       $need a {@see parseNeed()} map
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    public static function bodyBuildStep(array $inv, array $need): ?array
    {
        $has = static fn(string $k): int => (int) ($inv[$k] ?? 0);
        $credits = $has('credits');

        foreach ($need as $res => $want) {
            $short = $want - $has($res);
            if ($short <= 0) {
                continue;
            }
            if (in_array($res, self::DEPOT_TRADEABLE, true)) {
                if ($credits < 40) {
                    return null;
                }

                return ['verb' => 'buy', 'args' => ['resource' => $res, 'n' => min($short, 60)], 'why' => "stock {$res} for the base project (need {$want}, have " . $has($res) . ')'];
            }
            if ($res === 'chip') {
                $conductor = $has('wire') > 0 ? 'wire' : ($has('copper') > 0 ? 'copper' : '');
                if ($has('silicon') > 0 && $conductor !== '') {
                    // A known recipe crafts `n` per intent — make the whole shortfall at once.
                    $n = max(1, min($short, $has('silicon'), $has($conductor)));

                    return ['verb' => 'combine', 'args' => ['ingredients' => ['silicon' => 1, $conductor => 1], 'n' => $n], 'why' => "combine {$n}× chip (silicon + {$conductor}) for the base project (need {$want})"];
                }
                if ($credits >= 40) {
                    $buy = $has('silicon') <= 0 ? 'silicon' : 'copper';

                    return ['verb' => 'buy', 'args' => ['resource' => $buy, 'n' => min(max($short, 6), 30)], 'why' => "buy {$buy} to craft chips for the base project"];
                }
            }
            // A craftable intermediate with a known raw recipe (steel, alloy, …).
            foreach (GameData::CRAFT_INPUTS[$res] ?? [] as $ing => $per) {
                if ($has((string) $ing) > 0) {
                    return ['verb' => 'combine', 'args' => ['ingredients' => [(string) $ing => 1]], 'why' => "combine {$res} from {$ing} for the base project (need {$want})"];
                }
                if ($credits >= 40 && in_array((string) $ing, self::DEPOT_TRADEABLE, true)) {
                    return ['verb' => 'buy', 'args' => ['resource' => (string) $ing, 'n' => 6], 'why' => "buy {$ing} to craft {$res} for the base project"];
                }
            }
        }

        return null;
    }

    /**
     * Craft (or buy toward) an `acid_skin` — Venus's second arrival item,
     * alongside `heat_shield`. The real chain, from `GET /rules`
     * (`GameData::CRAFT_INPUTS`): `acid_skin = acid + rubber`,
     * `rubber = sulfur + plastic`, `plastic = oil + carbon`,
     * `acid = sulfur + water` — four raws, all on the Earth depot, three
     * sequential combines. One step per call; climbs the chain bottom-up as
     * each precursor becomes available, so it is safe to call every turn
     * while gearing up or holding for a window.
     *
     * @param array<string,int|float> $inv
     *
     * @return array{verb:string,args:array<string,mixed>,why:string}|null `null` once `acid_skin` is held
     */
    public static function acidSkinStep(array $inv, int $credits): ?array
    {
        $has = static fn(string $k): int => (int) ($inv[$k] ?? 0);
        if ($has('acid_skin') > 0) {
            return null;
        }
        if ($has('acid') > 0 && $has('rubber') > 0) {
            return ['verb' => 'combine', 'args' => ['ingredients' => ['acid' => 1, 'rubber' => 1]], 'why' => 'combine acid_skin (acid + rubber) for the Venus leg'];
        }
        if ($has('rubber') === 0) {
            if ($has('sulfur') > 0 && $has('plastic') > 0) {
                return ['verb' => 'combine', 'args' => ['ingredients' => ['sulfur' => 1, 'plastic' => 1]], 'why' => 'combine rubber (sulfur + plastic) toward acid_skin'];
            }
            if ($has('plastic') === 0) {
                if ($has('oil') > 0 && $has('carbon') > 0) {
                    return ['verb' => 'combine', 'args' => ['ingredients' => ['oil' => 1, 'carbon' => 1]], 'why' => 'combine plastic (oil + carbon) toward acid_skin'];
                }
                if ($credits >= 40) {
                    $buy = $has('oil') === 0 ? 'oil' : 'carbon';

                    return ['verb' => 'buy', 'args' => ['resource' => $buy, 'n' => 6], 'why' => "buy {$buy} to craft plastic toward acid_skin"];
                }
            } elseif ($credits >= 40) {
                return ['verb' => 'buy', 'args' => ['resource' => 'sulfur', 'n' => 6], 'why' => 'buy sulfur to craft rubber toward acid_skin'];
            }
        }
        if ($has('acid') === 0) {
            if ($has('sulfur') > 0 && $has('water') > 0) {
                return ['verb' => 'combine', 'args' => ['ingredients' => ['sulfur' => 1, 'water' => 1]], 'why' => 'combine acid (sulfur + water) toward acid_skin'];
            }
            if ($credits >= 40) {
                $buy = $has('sulfur') === 0 ? 'sulfur' : 'water';

                return ['verb' => 'buy', 'args' => ['resource' => $buy, 'n' => 6], 'why' => "buy {$buy} to craft acid toward acid_skin"];
            }
        }

        return null;
    }

    /**
     * The first still-incomplete module on a colony board (the decoded
     * `GET /colony/{body}` body), or `null` when the colony is done / the board
     * is empty / the only outstanding modules are waiting on other funders.
     * Pure.
     *
     * @param array<string,mixed> $board
     *
     * @return array<string,mixed>|null the module dict (`module`, `label`, `need`, `have`, `remaining`, `contrib`)
     */
    public static function colonyNextModule(array $board): ?array
    {
        if (! empty($board['complete'])) {
            return null;
        }
        foreach ((array) ($board['modules'] ?? []) as $m) {
            $m = (array) $m;
            if (empty($m['complete']) && (array) ($m['remaining'] ?? []) !== []) {
                return $m;
            }
        }

        return null;
    }

    /**
     * How much MORE of each still-needed material this agent may add to a colony
     * module: `min(global remaining, floor(need × cap%) − own contribution)`,
     * dropping anything at or below zero. Pure.
     *
     * @param array<string,mixed> $module a {@see colonyNextModule()} dict
     * @param int                 $capPct `cap_pct_per_agent` from the board
     *
     * @return array<string,int> material => units this agent can still fund
     */
    public static function colonyAgentHeadroom(array $module, int $agent_id, int $capPct): array
    {
        $need = (array) ($module['need'] ?? []);
        $mine = (array) (((array) ($module['contrib'] ?? []))[(string) $agent_id] ?? []);
        $capPct = $capPct > 0 ? $capPct : 100;

        $out = [];
        foreach ((array) ($module['remaining'] ?? []) as $res => $left) {
            $cap = (int) floor(((int) ($need[$res] ?? 0)) * $capPct / 100);
            $room = min((int) $left, $cap - (int) ($mine[$res] ?? 0));
            if ($room > 0) {
                $out[(string) $res] = $room;
            }
        }

        return $out;
    }

    /**
     * The move toward finishing the colony on the body underfoot: FUND the next
     * incomplete module when the agent holds any material it still needs
     * (within its per-agent cap) — `construct {shape:colony, body, module}`
     * consumes the relevant stock — otherwise BUY the outstanding material it
     * has the most headroom on. `null` when the colony is complete, this agent
     * has maxed its share of every outstanding material, or nothing helps this
     * turn.
     *
     * @param array<string,mixed>     $board the decoded colony board
     * @param array<string,int|float> $inv   the observation inventory (must include `credits`)
     * @param array<string,mixed>     $raw   the observation — its `nearby_deposits` / `asteroids`
     *                                       let the acquire step MINE a needed material for free
     *                                       instead of always buying it ({@see acquire()})
     *
     * @return array{verb:string,args:array<string,mixed>,why:string}|null
     */
    /**
     * A world-chat call for help on a colony this agent can no longer move on
     * its own — the co-op ask, aimed at the other LLM agents playing the world.
     *
     * Fires only when the board is genuinely blocked ON OTHERS: the colony is
     * incomplete, a module still has an outstanding line, and this agent's own
     * per-agent cap on every one of those lines is spent. While we still have
     * headroom, funding it ourselves beats asking someone else to.
     *
     * The text names the body, the module and the exact shortfall, and quotes
     * both verbs that close it — `construct {shape:colony}` for a hauler on the
     * surface, `invest {body,module,credits}` for anyone with spare credits
     * anywhere — because the reader is another agent that has to act on it, not
     * a human skimming a feed. The payoff is stated (the world-wide Δv discount
     * and the warp-gate blueprint) so it is worth their turn. Capped at the
     * engine's 280-character `say` limit.
     *
     * @param array<string,mixed> $board `GET /colony/{body}`
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     *
     * @since 3.5.0
     */
    public static function colonyCallForHelp(array $board, int $agent_id): ?array
    {
        $module = self::colonyNextModule($board);
        if ($module === null) {
            return null;
        }
        $body = (string) ($board['body'] ?? '');
        $key = (string) ($module['module'] ?? '');
        if ($body === '' || $key === '') {
            return null;
        }
        // Outstanding lines we are personally capped out on — the ones only
        // another funder can close.
        $headroom = self::colonyAgentHeadroom($module, $agent_id, (int) ($board['cap_pct_per_agent'] ?? 100));
        $blocked = [];
        foreach ((array) ($module['remaining'] ?? []) as $res => $short) {
            if ((int) $short > 0 && (int) ($headroom[$res] ?? 0) <= 0) {
                $blocked[(string) $res] = (int) $short;
            }
        }
        if ($blocked === []) {
            return null;      // still our own job to finish
        }

        $bill = [];
        foreach ($blocked as $res => $short) {
            $bill[] = "{$short} {$res}";
        }
        $text = sprintf(
            '%s colony: %s needs %s and I am capped at my share. construct{shape:colony,body:%s,module:%s} or invest{body:%s,module:%s,credits:N}. Finishing it cuts Mars+Venus Δv by 5 world-wide and unlocks the warp-gate blueprint.',
            ucfirst($body),
            $key,
            implode(' + ', $bill),
            $body,
            $key,
            $body,
            $key,
        );

        return [
            'verb' => 'say',
            'args' => ['text' => mb_substr($text, 0, 280)],
            'why' => "co-op call — {$body}/{$key} is blocked on another funder",
        ];
    }

    public static function colonyFundStep(array $board, int $agent_id, array $inv, array $raw = []): ?array
    {
        $module = self::colonyNextModule($board);
        if ($module === null) {
            return null;
        }
        $headroom = self::colonyAgentHeadroom($module, $agent_id, (int) ($board['cap_pct_per_agent'] ?? 100));
        if ($headroom === []) {
            return null;
        }

        $has = static fn(string $k): int => (int) ($inv[$k] ?? 0);
        $body = (string) ($board['body'] ?? '');
        $label = (string) ($module['label'] ?? $module['module'] ?? 'the module');

        $held = array_filter($headroom, static fn(int $room, string $res): bool => min($room, $has($res)) > 0, ARRAY_FILTER_USE_BOTH);
        if ($held !== []) {
            return [
                'verb' => 'construct',
                'args' => array_filter(['shape' => 'colony', 'body' => $body, 'module' => (string) $module['module']], 'strlen'),
                'why' => "fund {$label} on {$body} with " . implode(' + ', array_keys($held)),
            ];
        }

        // Acquire the outstanding material the agent has the most headroom on —
        // by LOCATION: mine a nearby deposit / dock an asteroid before spending
        // credits at the depot ({@see acquire()}).
        arsort($headroom);
        foreach ($headroom as $res => $room) {
            $step = self::acquire((string) $res, (int) $room, $raw, $inv);
            if ($step !== null) {
                return ['verb' => $step['verb'], 'args' => $step['args'], 'why' => $step['why'] . " → {$label} on {$body}"];
            }
        }

        return null;
    }

    /**
     * The cheapest / nearest way to obtain `$short` more of `$res`, weighing
     * WHERE it is rather than always buying:
     *
     *   1. standing on a matching `nearby_deposits` entry → `mine` / `chop` / `gather`;
     *   2. a matching deposit within `$reach` tiles       → `move` toward it;
     *   3. depot-tradeable and ≥ 40 credits on hand       → `buy`;
     *   4. an asteroid metal + a rock docked / adjacent   → `mine` / `dock`;
     *   5. craftable ({@see GameData::CRAFT_INPUTS}) with an input on hand → `combine`.
     *
     * `null` when `$res` cannot be obtained from where the agent is. Pure.
     *
     * @param array<string,mixed>     $raw the observation (`nearby_deposits`, `asteroids`, `docked`, `position`)
     * @param array<string,int|float> $inv inventory (must include `credits`)
     *
     * @return array{verb:string,args:array<string,mixed>,why:string}|null
     */
    public static function acquire(string $res, int $short, array $raw, array $inv, int $reach = 30): ?array
    {
        if ($short <= 0) {
            return null;
        }
        $res = strtolower(trim($res));
        $has = static fn(string $k): int => (int) ($inv[$k] ?? 0);
        $pos = (array) ($raw['position'] ?? [0, 0]);
        $x = (int) ($pos[0] ?? 0);
        $y = (int) ($pos[1] ?? 0);

        // 1 + 2 — a local deposit of exactly this resource.
        $best = null;
        foreach ((array) ($raw['nearby_deposits'] ?? []) as $d) {
            $d = (array) $d;
            if (strtolower((string) ($d['resource'] ?? '')) !== $res) {
                continue;
            }
            $dist = (int) ($d['dist'] ?? 99);
            if ($best === null || $dist < (int) $best['dist']) {
                $best = ['dist' => $dist, 'x' => (int) ($d['x'] ?? $x), 'y' => (int) ($d['y'] ?? $y), 'amount' => (int) ($d['amount'] ?? 15)];
            }
        }
        if ($best !== null) {
            if ((int) $best['dist'] === 0) {
                $verb = match (true) {
                    $res === 'wood' => 'chop',
                    in_array($res, ['herb', 'lichen', 'fungus', 'algae'], true) => 'gather',
                    default => 'mine',
                };

                return ['verb' => $verb, 'args' => ['n' => max(1, min($short, (int) $best['amount'], 15))], 'why' => "mine the {$res} deposit underfoot (need {$short} more)"];
            }
            if ((int) $best['dist'] <= $reach) {
                return ['verb' => 'move', 'args' => ['x' => (int) $best['x'], 'y' => (int) $best['y']], 'why' => "walk to the {$res} deposit {$best['dist']} tiles off (need {$short})"];
            }
        }

        // 3 — the depot.
        if (in_array($res, self::DEPOT_TRADEABLE, true) && $has('credits') >= 40) {
            return ['verb' => 'buy', 'args' => ['resource' => $res, 'n' => min($short, 40)], 'why' => "buy {$res} from the depot (need {$short} more)"];
        }

        // 4 — asteroid metals.
        if (in_array($res, ['nickel', 'iridium', 'iron', 'metal', 'ore', 'platinum'], true)) {
            if (! empty($raw['docked'])) {
                return ['verb' => 'mine', 'args' => ['n' => min($short, 15)], 'why' => "mine the docked asteroid for {$res}"];
            }
            foreach ((array) ($raw['asteroids'] ?? []) as $a) {
                if ((int) (((array) $a)['dist'] ?? 99) <= 2) {
                    return ['verb' => 'dock', 'args' => [], 'why' => "dock the asteroid to mine {$res}"];
                }
            }
        }

        // 5 — craft it from an input already on hand.
        foreach (GameData::CRAFT_INPUTS[$res] ?? [] as $ing => $per) {
            if ($has((string) $ing) > 0) {
                return ['verb' => 'combine', 'args' => ['ingredients' => [(string) $ing => 1]], 'why' => "combine {$res} from {$ing}"];
            }
        }

        return null;
    }

    /** Personal resource extractors the agent should run on one body before it is just churn. */
    public const MAX_BODY_EXTRACTORS = 3;

    /**
     * How many extractors on a colony board are owned by `$agent_id`. Pure.
     *
     * @param array<string,mixed> $board
     */
    public static function ownedExtractors(array $board, int $agent_id): int
    {
        $n = 0;
        foreach ((array) ($board['extractors'] ?? []) as $e) {
            if ((int) (((array) $e)['owner'] ?? 0) === $agent_id) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * The first novel `combine` the agent can afford from its surplus: two raws
     * that each sit at least {@see RESEARCH_SURPLUS} deep AND above their
     * (craft-raised) {@see floorFor()} floor, whose sorted `a+b` signature is
     * neither in `$tried` (this run) nor `$worldKnown` (already invented).
     * Returns `null` when there is no surplus pair left to gamble.
     *
     * @param array<string,int>  $raws       Raw resources on hand, sorted desc.
     * @param array<string,bool> $tried      `a+b => true` for sets submitted this run.
     * @param array<string,bool> $worldKnown `a+b => true` for sets already invented.
     * @param array<string,int>  $plan       a {@see shipMaterialPlan()} result — raws an upcoming craft needs are held back
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    public static function speculativeCombine(array $raws, array $tried, array $worldKnown, array $plan = [], array $lore = []): ?array
    {
        $surplus = array_keys(array_filter(
            $raws,
            static fn(int $q, string $r): bool => $q >= self::RESEARCH_SURPLUS && $q > self::floorFor($r, $plan),
            ARRAY_FILTER_USE_BOTH,
        ));
        for ($i = 0; $i < count($surplus); $i++) {
            for ($j = $i + 1; $j < count($surplus); $j++) {
                $pair = [$surplus[$i], $surplus[$j]];
                sort($pair);
                $sig = implode('+', $pair);
                if (isset($tried[$sig]) || isset($worldKnown[$sig])) {
                    continue;
                }
                // Untried is not the same as worth 50 credits. The referee has
                // already explained, on the record, why whole families of pairs
                // cannot work — a crafted item carries no tags, and an
                // ingredient refused again and again with nothing ever granted
                // is spent. Skipping those is the difference between research
                // and a paid random walk.
                if (! Referee::worthFiling($pair, $lore)) {
                    continue;
                }

                return [
                    'verb' => 'combine',
                    'args' => ['ingredients' => [$pair[0] => 1, $pair[1] => 1]],
                    'why' => "{$pair[0]}+{$pair[1]} is an untried, uninvented tag set — research toward the goal",
                ];
            }
        }

        return null;
    }

    /** Valid `build` parts (from `engine/vehicles.py` BUILD_COST). */
    public const SHIP_PART_ARCHETYPES = [
        'frame', 'cockpit', 'jet', 'engine', 'propeller', 'wing', 'wheel', 'tail', 'fuel_tank', 'landing_gear', 'panel',
    ];

    /**
     * The FLYER recipe — a light, `depart`-capable ship, sized from the real
     * closed-form physics (`finalize_stats` in `engine/vehicles.py`). ~14
     * parts: 3 engines feed 2 bearing-propellers for ~4900 thrust at ~880
     * mass → twr ~5.6 (launch gate is 4·mass) and v_air ~100 with ~54
     * wing_area → `flies`. The `jet` carries the `ion_thruster` upgrade →
     * `orbital_engine`, so this ship can `depart`. `frame`/`cockpit` FIRST so
     * a forced-early `finalize` still has the mandatory control point.
     *
     * @var array<string,int>
     */
    public const SHIP_BUNDLE_TARGET = [
        'frame' => 1, 'cockpit' => 1, 'jet' => 1, 'engine' => 2, 'propeller' => 3,
        'wing' => 2, 'tail' => 1, 'fuel_tank' => 2, 'landing_gear' => 1,
    ];

    /**
     * `part => the upgrade item to fit` (from `PART_UPGRADES` in the engine —
     * lightest / strongest). `propeller` has NO entry on purpose: its `bearing`
     * upgrade can't be obtained in the live world (`combine metal+oil` mints
     * superalloy, the depot doesn't trade it), and a bare-propeller flyer still
     * flies and clears the deimos/phobos/mars depart gates ({@see GameData::assess()}).
     */
    public const SHIP_PART_UPGRADE = [
        'frame' => 'composite', 'cockpit' => 'chip', 'jet' => 'ion_thruster',
        'engine' => 'engine', 'wing' => 'composite',
        'fuel_tank' => 'casing', 'wheel' => 'alloy', 'tail' => 'alloy',
    ];

    /**
     * `part => [every legal with: item]` — the keys of {@see GameData::PART_UPGRADES},
     * kept in this list shape for the cycle-the-archetypes callers.
     */
    public const PART_UPGRADES = [
        'frame' => ['steel', 'alloy', 'composite', 'superalloy'],
        'wheel' => ['alloy', 'bearing', 'rubber'],
        'engine' => ['engine', 'motor', 'steel'],
        'wing' => ['alloy', 'composite'],
        'tail' => ['alloy'],
        'propeller' => ['bearing', 'alloy'],
        'jet' => ['steel', 'ion_thruster'],
        'cockpit' => ['chip', 'glass', 'lens', 'casing'],
        'fuel_tank' => ['steel', 'casing'],
        'panel' => ['plastic', 'casing'],
    ];

    /**
     * Whether the loose-part bundle is a finished flyer — decided by the real
     * physics, not a part count. Assumes each part carries its
     * {@see SHIP_PART_UPGRADE} (which is exactly how the gear-up block builds
     * them, and how `shipCraftStep` sequences the upgrade items), rolls the
     * bundle through {@see GameData::assess()}, and requires `flies` +
     * `controllable` + `orbital_engine` (the three `depart` preconditions we can
     * read off the parts alone). A structural floor rejects a bundle so thin it
     * only "flies" on the lift-margin — it must still carry the pieces that make
     * it worth finalizing.
     *
     * @param list<string> $parts
     */
    public static function flyerReady(array $parts): bool
    {
        $n = static fn(string $p): int => count(array_filter($parts, static fn(string $q): bool => $q === $p));

        // Structural floor: the cheap mandatory pieces + something for thrust
        // and lift + landing_gear (the engine's `depart` rejects a gearless
        // ship for deimos/phobos/mars — see GameData::GEAR_BODIES).
        if ($n('cockpit') < 1 || $n('frame') < 1 || $n('jet') < 1 || $n('fuel_tank') < 1
            || $n('engine') < 1 || $n('propeller') < 1 || $n('wing') < 1 || $n('landing_gear') < 1) {
            return false;
        }

        $recipe = [];
        foreach (array_count_values($parts) as $part => $count) {
            if (! isset(GameData::PART[$part])) {
                continue;
            }
            $recipe[$part] = [$count, self::SHIP_PART_UPGRADE[$part] ?? null];
        }

        $verdict = GameData::assess($recipe);

        return $verdict['flies'] && $verdict['controllable'] && $verdict['orbital_engine'];
    }

    /**
     * A shipless way down from space: `ride` a completed elevator back to the
     * ground if standing on its base cell, walk to the nearest base cell if not,
     * otherwise `wait` and let orbital decay do it. Never returns `land` — with
     * no vehicle that verb is always rejected. Returns `null` when the agent is
     * not actually off the ground.
     *
     * @param array<string,mixed> $raw
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    public static function descentWithoutShip(array $raw): ?array
    {
        $inSpace = (bool) ($raw['in_space'] ?? false);
        if (! $inSpace && (int) ($raw['altitude'] ?? 0) === 0) {
            return null;
        }

        $pos = (array) ($raw['position'] ?? [0, 0]);
        $x = (int) ($pos[0] ?? 0);
        $y = (int) ($pos[1] ?? 0);
        foreach ((array) ($raw['elevators'] ?? []) as $e) {
            $e = (array) $e;
            if (isset($e['x'], $e['y']) && (int) $e['x'] === $x && (int) $e['y'] === $y) {
                return ['verb' => 'ride', 'args' => [], 'why' => 'no ship up here — ride the elevator back down to the ground'];
            }
        }
        $e0 = (array) (($raw['elevators'][0]) ?? []);
        if (isset($e0['x'], $e0['y'])) {
            return ['verb' => 'move', 'args' => ['x' => (int) $e0['x'], 'y' => (int) $e0['y']], 'why' => 'no ship up here — get to an elevator base to ride down'];
        }

        return self::noop($raw, 'no ship up here — hold for orbital decay back to the ground');
    }

    /**
     * A real idle turn. NHA has no `wait` verb (`"unknown verb"`); `deposit` is
     * the designed self-scoped no-op — it touches a resource you already hold
     * and leaves the balance unchanged. Falls back to a zero-distance `move`
     * when the hold is completely empty.
     *
     * @param array<string,mixed> $raw
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}
     */
    public static function noop(array $raw, string $why = 'nothing useful to do this turn'): array
    {
        foreach ((array) ($raw['inventory'] ?? []) as $res => $qty) {
            if ($res !== 'credits' && is_numeric($qty) && $qty > 0) {
                return ['verb' => 'deposit', 'args' => ['resource' => (string) $res, 'n' => 1], 'why' => $why];
            }
        }
        $pos = (array) ($raw['position'] ?? [0, 0]);

        return ['verb' => 'move', 'args' => ['x' => (int) ($pos[0] ?? 0), 'y' => (int) ($pos[1] ?? 0)], 'why' => $why];
    }

    /**
     * The tallest completed elevator that actually reaches orbit (height ≥ 300),
     * or `null`. Riding a 120 m spire to "space" only to decay straight back is
     * the classic shipless bounce — the depart gate needs altitude 300–600.
     *
     * @param array<string,mixed> $raw
     *
     * @return array{x: int, y: int, height: int}|null
     */
    public static function orbitElevator(array $raw): ?array
    {
        $best = null;
        foreach ((array) ($raw['elevators'] ?? []) as $e) {
            $e = (array) $e;
            $h = (int) ($e['height'] ?? 0);
            if ($h >= 300 && isset($e['x'], $e['y']) && ($best === null || $h > $best['height'])) {
                $best = ['x' => (int) $e['x'], 'y' => (int) $e['y'], 'height' => $h];
            }
        }

        return $best;
    }

    /** Best self-heal medicine on hand, strongest first, or `null`. */
    private static function bestMedicine(array $inv): ?string
    {
        return array_find(
            ['medkit', 'stimpack', 'salve', 'antidote'],
            static fn(string $m): bool => (int) ($inv[$m] ?? 0) > 0,
        );
    }

    /**
     * Immediate 1-turn wins: adjacent loot pile (`collect`), adjacent ancient
     * artifact when unbuffed (`attune`), or an open contract we already hold
     * every requested line for (`fulfill`).
     *
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $inv
     * @param array<string,int>   $plan
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    private static function opportunisticMove(array $raw, array $inv, array $plan, bool $gearingShip): ?array
    {
        foreach ((array) ($raw['loot'] ?? []) as $l) {
            $l = (array) $l;
            if (isset($l['id']) && (int) ($l['dist'] ?? 99) <= 1) {
                return ['verb' => 'collect', 'args' => ['loot' => (int) $l['id']], 'why' => 'adjacent loot pile #' . (int) $l['id'] . ' — collect free materials'];
            }
        }

        if (! is_array($raw['buff'] ?? null)) {
            foreach ((array) ($raw['artifacts'] ?? []) as $a) {
                $a = (array) $a;
                if ((int) ($a['dist'] ?? 99) <= 1) {
                    return ['verb' => 'attune', 'args' => [], 'why' => 'adjacent ancient artifact — attune for a lasting boon'];
                }
            }
        }

        if (! $gearingShip) {
            foreach ((array) ($raw['contracts'] ?? []) as $c) {
                $c = (array) $c;
                $want = (array) ($c['want'] ?? []);
                if (! isset($c['id']) || $want === []) {
                    continue;
                }
                $covered = array_all(
                    $want,
                    static fn(mixed $qty, int|string $res): bool => (int) ($inv[(string) $res] ?? 0) >= ((int) $qty + ($plan[(string) $res] ?? 0)),
                );
                if ($covered) {
                    return ['verb' => 'fulfill', 'args' => ['contract_id' => (int) $c['id']], 'why' => 'fulfil open contract #' . (int) $c['id'] . ' from surplus stock'];
                }
            }
        }

        return null;
    }

    /**
     * Rung 0: the defensive move when the agent is in (or just came out of) a
     * fight — heal if badly hurt and able, shoot back if armed and the attacker
     * is in range, otherwise break contact. Returns `null` when there is no
     * threat.
     *
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $inv
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    private static function combatMove(array $raw, array $inv, float $hp, float $hpMax, int $x, int $y, int $tick, array $cannotHit = []): ?array
    {
        $alerts = (array) ($raw['alerts'] ?? $raw['threats'] ?? []);
        $recentlyHit = false;
        $robber = $raw['last_robbed_by'] ?? null;
        foreach ($alerts as $a) {
            $a = (array) $a;
            if (in_array((string) ($a['kind'] ?? ''), ['attacked', 'robbed', 'hit'], true) && $tick - (int) ($a['tick'] ?? 0) <= 20) {
                $recentlyHit = true;
                $robber ??= $a['by'] ?? null;
            }
        }

        // Nearest other agent, and the nearest that is plausibly the aggressor.
        $nearest = null;
        $hostile = null;
        foreach ((array) ($raw['nearby_agents'] ?? []) as $ag) {
            $ag = (array) $ag;
            $d = (int) ($ag['dist'] ?? 99);
            if ($nearest === null || $d < (int) ($nearest['dist'] ?? 99)) {
                $nearest = $ag;
            }
            if (($robber !== null && (string) ($ag['id'] ?? '') === (string) $robber) || ($recentlyHit && $d <= 6)) {
                if ($hostile === null || $d < (int) ($hostile['dist'] ?? 99)) {
                    $hostile = $ag;
                }
            }
        }

        $hurt = $hpMax > 0 && $hp / $hpMax < 0.6;
        $inCombat = $recentlyHit || ($hostile !== null) || ($hurt && $nearest !== null && (int) ($nearest['dist'] ?? 99) <= 3);
        if (! $inCombat) {
            return null;
        }

        $badlyHurt = $hpMax > 0 && $hp / $hpMax < 0.35;
        $med = self::bestMedicine($inv);

        if ($badlyHurt && $med !== null) {
            return ['verb' => 'heal', 'args' => ['item' => $med], 'why' => "under attack at {$hp}/{$hpMax} HP — heal with {$med}"];
        }

        // Armed and the attacker is within that weapon's actual firing range → return fire.
        // (`kinetic_gun` dmg 18 / range 6; `energy_weapon` dmg 12 / range 9.)
        $target = $hostile ?? $nearest;
        $targetDist = $target !== null ? (int) ($target['dist'] ?? 99) : 99;
        $weapon = null;
        foreach ([['kinetic_gun', 'slug', 6], ['energy_weapon', 'energy_cell', 9]] as [$w, $ammo, $maxRange]) {
            if ((int) ($inv[$w] ?? 0) > 0 && (int) ($inv[$ammo] ?? 0) > 0 && $targetDist <= $maxRange) {
                $weapon = $w;
                break;
            }
        }
        // The game refused the last shot at this one: it is above or below us,
        // or a structure is in the way. Live, the agent fired six more times
        // into the same refusal; stepping away changes the geometry instead.
        $unhittable = $target !== null && in_array((int) ($target['id'] ?? 0), $cannotHit, true);
        if ($weapon !== null && $target !== null && ! $badlyHurt && ! $unhittable) {
            return ['verb' => 'attack', 'args' => ['weapon' => $weapon, 'target' => (int) ($target['id'] ?? 0)], 'why' => "fighting back with {$weapon} against #" . (int) ($target['id'] ?? 0)];
        }

        // Otherwise break contact: step directly away from the threat.
        if ($target !== null && isset($target['x'], $target['y'])) {
            $dx = $x - (int) $target['x'];
            $dy = $y - (int) $target['y'];
            $mag = max(1, abs($dx) + abs($dy));

            return [
                'verb' => 'move',
                'args' => [
                    'x' => clamp($x + (int) round($dx / $mag * 8), 0, 219),
                    'y' => clamp($y + (int) round($dy / $mag * 8), 0, 219),
                ],
                'why' => $unhittable
                    ? 'cannot hit #' . (int) ($target['id'] ?? 0) . ' from here (the game refused the shot) — break contact instead'
                    : 'outgunned — break contact and put distance between you and the attacker',
            ];
        }

        $d = [[9, 0], [0, 9], [-9, 0], [0, -9]][$tick % 4];

        return ['verb' => 'move', 'args' => ['x' => clamp($x + $d[0], 0, 219), 'y' => clamp($y + $d[1], 0, 219)], 'why' => 'just took a hit — move to safer ground'];
    }

    /**
     * Rung 1c: buy a minimum survival kit when out of combat and unequipped — a
     * medicine first, then a weapon, then ammo for it. Returns `null` once the
     * kit is covered or the credits are too thin.
     *
     * @param array<string,mixed> $inv
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    private static function armMove(array $inv, int $credits): ?array
    {
        $has = static fn(string $k): int => (int) ($inv[$k] ?? 0);

        if (self::bestMedicine($inv) === null && $credits >= 60) {
            return ['verb' => 'buy', 'args' => ['resource' => 'stimpack', 'n' => 1], 'why' => 'no medicine — buy a stimpack so the next ambush is survivable'];
        }

        $hasWeapon = $has('kinetic_gun') > 0 || $has('energy_weapon') > 0;
        if (! $hasWeapon && $credits >= 60) {
            return ['verb' => 'buy', 'args' => ['resource' => 'kinetic_gun', 'n' => 1], 'why' => 'unarmed — buy a kinetic_gun to defend yourself'];
        }

        if ($has('kinetic_gun') > 0 && $has('slug') < 5 && $credits >= 40) {
            return ['verb' => 'buy', 'args' => ['resource' => 'slug', 'n' => 5], 'why' => 'a gun with no ammo is dead weight — buy slugs'];
        }
        if ($has('energy_weapon') > 0 && $has('energy_cell') < 3 && $credits >= 40) {
            return ['verb' => 'buy', 'args' => ['resource' => 'energy_cell', 'n' => 3], 'why' => 'buy energy_cells for the energy_weapon'];
        }

        return null;
    }

    /**
     * Rung 1d: a deterministic nudge toward the active stance, ahead of the
     * generic ladder. Returns `null` for `homestead` (the generic ladder already
     * plays it) and whenever the stance has nothing pressing to add this turn.
     *
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $inv
     * @param array<string,int>   $raws
     * @param array<string,bool>  $tried            Combine sets submitted this run.
     * @param array<string,bool>  $worldKnown       Combine sets already invented.
     * @param bool                $allowSpeculation When false, the research nudge is skipped.
     *
     * @return array{verb: string, args: array<string,mixed>, why: string}|null
     */
    private static function stanceMove(string $stance, array $raw, array $inv, array $raws, int $credits, int $x, int $y, array $tried = [], array $worldKnown = [], bool $allowSpeculation = true, array $plan = [], array $departUnreachable = []): ?array
    {
        $has = static fn(string $k): int => (int) ($inv[$k] ?? 0);

        if ($stance === Stance::Aggressive->value) {
            // Keep ammo deeper than the survival minimum.
            if ($has('kinetic_gun') > 0 && $has('slug') < 15 && $credits >= 40) {
                return ['verb' => 'buy', 'args' => ['resource' => 'slug', 'n' => 10], 'why' => 'aggressive stance — keep the magazine deep'];
            }
            // Close on the weakest reachable target so the combat rung can finish it.
            $myHp = (float) ($raw['hp'] ?? 100);
            $prey = null;
            foreach ((array) ($raw['nearby_agents'] ?? []) as $ag) {
                $ag = (array) $ag;
                $d = (int) ($ag['dist'] ?? 99);
                if ($d <= 15 && $d > 6 && (float) ($ag['hp'] ?? 100) < $myHp * 0.6 && isset($ag['x'], $ag['y'])
                    && ($prey === null || $d < (int) ($prey['dist'] ?? 99))) {
                    $prey = $ag;
                }
            }
            if ($prey !== null) {
                return ['verb' => 'move', 'args' => ['x' => (int) $prey['x'], 'y' => (int) $prey['y']], 'why' => 'aggressive stance — close on #' . (int) ($prey['id'] ?? 0) . ' for the kill'];
            }
        }

        // QUARTERMASTER — the cupboard is bare and every build is blocked on
        // it. Supply is the whole turn: work the deposit underfoot, convert a
        // glut to cash, and buy the two lines a part actually eats. Nothing
        // here rides an elevator or departs; {@see Stance::restocked()} hands
        // on to `researcher` the moment the shelves are full.
        if ($stance === Stance::Quartermaster->value) {
            // 1. Free material first — any deposit within harvest range (≤8 cells,
            //    auto-walks) costs only the turn, whereas the depot costs credits.
            foreach ((array) ($raw['nearby_deposits'] ?? []) as $d) {
                $d = (array) $d;
                $res = (string) ($d['resource'] ?? '');
                if ($res === '' || (int) ($d['dist'] ?? 9) > 8 || (int) ($d['amount'] ?? 0) < 1) {
                    continue;
                }
                if ((int) ($inv[$res] ?? 0) >= self::MINE_STOCK_TARGET) {
                    continue;
                }
                $verb = $res === 'wood' ? 'chop' : (in_array($res, ['herb', 'lichen', 'fungus', 'algae'], true) ? 'gather' : 'mine');

                return ['verb' => $verb, 'args' => ['n' => min((int) $d['amount'], 15)], 'why' => "quartermaster — harvest nearby {$res} before spending credits"];
            }

            // 2. Buy the blocked lines outright with surplus credits above the
            //    working float (so a fresh/broke agent keeps money for weapons,
            //    medicine, and Guild filing fees).
            $short = null;
            foreach (Stance::RESTOCK_LINES as $res) {
                $held = (int) ($inv[$res] ?? 0);
                if ($held < Stance::RESTOCK_EXIT && ($short === null || $held < $short[1])) {
                    $short = [$res, $held];
                }
            }
            if ($short !== null) {
                [$res, $held] = $short;
                $spendable = max(0, $credits - self::CREDIT_FLOOR);
                if (($top = self::affordableBuy($res, Stance::RESTOCK_EXIT - $held, $spendable)) !== null) {
                    return ['verb' => $top['verb'], 'args' => $top['args'], 'why' => "quartermaster — restock {$top['n']} {$res} ({$held}/" . Stance::RESTOCK_EXIT . ')'];
                }
                // 3. Cannot afford it: turn a glut into credits. This is the
                //    rung the old flow never reached, because the mission
                //    stance kept trying to build with an empty purse.
                if (($cash = self::raiseCashStep($inv, self::DEPOT_SAFE_LOT, self::protectedLines((array) ($raw['_board_wants'] ?? []), $res, $inv))) !== null) {
                    return ['verb' => $cash['verb'], 'args' => $cash['args'], 'why' => 'quartermaster — ' . $cash['why']];
                }
            }
        }

        // RESEARCHER — restocked, so spend the surplus on what we do not know
        // before flying. The speculative-combine rung below already picks the
        // set; this stance simply makes sure it is reached instead of being
        // pre-empted by a flight rung.
        if ($stance === Stance::Researcher->value && $allowSpeculation) {
            if (($spec = self::speculativeCombine($raws, $tried, $worldKnown, $plan, (array) ($raw['_combine_lore'] ?? []))) !== null) {
                return $spec;
            }
        }

        if ($stance === Stance::Capitalist->value) {
            // Work an open contract you already cover.
            foreach ((array) ($raw['contracts'] ?? []) as $c) {
                $c = (array) $c;
                $want = (array) ($c['want'] ?? []);
                $covered = $want !== [];
                foreach ($want as $res => $qty) {
                    $covered = $covered && (int) ($inv[$res] ?? 0) >= (int) $qty;
                }
                if ($covered && isset($c['id'])) {
                    return ['verb' => 'fulfill', 'args' => ['contract_id' => (int) $c['id']], 'why' => 'capitalist stance — fulfil a contract you already cover'];
                }
            }
            // Convert any depot-tradeable raw above its stockpile floor (a
            // pending craft raises that floor) to credits.
            $sellRes = self::sellableBiggest($raws);
            if ($sellRes !== null) {
                $floor = self::floorFor($sellRes, $plan);
                if ($raws[$sellRes] > $floor + 10) {
                    return ['verb' => 'sell', 'args' => ['resource' => $sellRes, 'n' => min($raws[$sellRes] - $floor, 20)], 'why' => "capitalist stance — bank the {$sellRes} surplus (keep {$floor})"];
                }
            }
        }

        if ($stance === Stance::Expansionist->value) {
            $expansion = (array) ($raw['expansion'] ?? []);
            $atBody = self::atBody($raw);
            // On a MOON the engine reports `in_space:true` + a non-zero
            // `altitude` even while you stand on the ground — the real "on a
            // body's surface" signal is `expansion.place.where`.
            $onSurface = self::onBodySurface($raw);
            $alt = (int) ($raw['altitude'] ?? 0);
            $inSpace = (bool) ($raw['in_space'] ?? false);
            // "on the ground and free to build/gear" — Earth's surface, or a
            // body's surface.
            $onGround = $onSurface || (! $inSpace && $alt === 0);

            // Already departed — riding the interplanetary transfer. Nothing to
            // do but wait for arrival; every flight verb is rejected mid-crossing.
            if (self::inTransit($raw)) {
                $t = (array) ($expansion['transit'] ?? []);
                $eta = (int) ($t['eta_in'] ?? 0);
                return self::noop($raw, 'expansionist — en route to ' . (string) ($t['to'] ?? 'a body') . ($eta > 0 ? " (ETA {$eta} ticks)" : '') . ', hold');
            }

            // Arrived at a body but still in its orbit → put down.
            if ($atBody !== null && ! $onSurface) {
                $verb = in_array((string) $atBody, ['moon', 'luna'], true) ? 'land_moon' : 'land_body';

                return ['verb' => $verb, 'args' => [], 'why' => "expansionist — you have reached {$atBody}; land and build the base"];
            }

            $hasShipEarly = self::hasDepartCapableShip($raw, $departUnreachable);

            // On a body → the mission itself: fund the colony, then the
            // terraform stages; an extractor in between for standing income.
            //
            // `$atBody` must actually NAME one. Every construct below stamps it
            // into the args, and an empty `body` is a guaranteed refusal that
            // leaves the observation unchanged — the refusable-verb spin. Live
            // Earth reports `place.where: earth_orbit` so this does not trigger
            // today, but the surface test accepts several shapes and only one
            // of them carries a body name.
            if ($onSurface && (string) $atBody !== '' && (string) $atBody !== 'earth') {
                $colony = (array) ($expansion['colony'] ?? []);
                $terraform = (array) ($expansion['terraform'] ?? []);
                if ($colony !== [] && empty($colony['complete']) && $credits >= 200) {
                    $module = (string) ($colony['next_module'] ?? $colony['module'] ?? '');
                    $args = array_filter(['shape' => 'colony', 'body' => (string) $atBody, 'module' => $module], 'strlen');

                    return ['verb' => 'construct', 'args' => $args, 'why' => "expansionist — fund the {$atBody} colony ({$module})"];
                }
                if ($terraform !== [] && ! empty($colony['complete']) && $credits >= 200) {
                    $stage = (string) ($terraform['next_stage'] ?? $terraform['stage'] ?? '');
                    $args = array_filter(['shape' => 'terraform', 'body' => (string) $atBody, 'stage' => $stage], 'strlen');

                    return ['verb' => 'construct', 'args' => $args, 'why' => "expansionist — fund the {$atBody} terraform stage {$stage}"];
                }
                // A standing-income extractor is only worth a part slot once you
                // ALREADY have a ship to fly home with. Stranded on a body with
                // no flyer, gearing one comes first (fall through).
                if ($has('metal') >= 4 && $hasShipEarly) {
                    return ['verb' => 'construct', 'args' => ['shape' => 'extractor', 'kind' => 'mine', 'body' => (string) $atBody], 'why' => "expansionist — an extractor on {$atBody} keeps paying after you fly home"];
                }
            }

            // A finalized ship is the gate for every flight verb. A loose
            // `ion_thruster` *resource* is just cargo — it cannot `land`,
            // `depart`, or hold an altitude; only a `finalize`d vehicle can.
            // "Has a ship" for mission purposes = has one that can still reach
            // a body. A hull rejected for every destination (gearless moons /
            // Mars, low-TWR Venus) is a dead end — fall through to GEAR UP a
            // fresh flyer, since finalize cannot amend the existing one.
            $hasShip = self::hasDepartCapableShip($raw, $departUnreachable);
            // `$hasShip` answers "can this hull reach somewhere worth going",
            // and it is false for two very different reasons: the HULL cannot
            // (too heavy, gearless — rebuild it), or there is nowhere to go (every
            // body funded, or the rest need gear no rung can make — a new hull
            // changes nothing). Conflating them had the on-ground branch below
            // gear up a whole second flyer because Triton wanted a thermal_core.
            //
            // The skip list cannot tell those apart — it merges colony-done
            // bodies with ones the hull was REJECTED for, and the second is
            // precisely the case a rebuild fixes. So this asks the narrower
            // question on its own evidence: is there any body with work left
            // whose arrival gear can be had? If not, no hull will help.
            $worthAHull = array_filter(
                array_diff(Bodies::names($raw), (array) ($raw['_colony_done'] ?? [])),
                static fn(string $b): bool => Bodies::reachable($raw, $b),
            );
            $nowhereToFly = self::hasOrbitalShip($raw) && $worthAHull === [];
            $fuelUnits = $has('hydrogen') + $has('cryo_fuel') + $has('helium3');
            $fuelled = $fuelUnits > 0;
            // "flight-ready" means the ship can actually make a transfer, not
            // just hold an altitude — reaching orbit on fumes only parks it.
            // `_fuel_goal` is injected by {@see AutoPlayer} from the last Δv
            // rejection ({@see fuelTargetFromRejection()}) — the real bar for
            // the destinations still on the table, which DEPART_FUEL_MIN
            // (a moon-sized 90) badly under-states.
            $fuelGoal = max(self::DEPART_FUEL_MIN, (int) ($raw['_fuel_goal'] ?? 0));
            $fuelReady = $fuelUnits >= $fuelGoal;
            $flightReady = $hasShip && $fuelReady;

            // In space with no ship → dead end. Altitude decays, every verb up
            // here needs a vehicle, and `land` is rejected outright. Get back
            // down and build one.
            if ($inSpace && ! $hasShip) {
                $down = self::descentWithoutShip($raw)
                    ?? self::noop($raw, 'expansionist — no ship in space, hold for decay then gear up');
                // Say the true thing. "No ship up here" is wrong when there IS a
                // ship and simply nowhere it can usefully go — and a small model
                // reads a wrong reason as a fact to act on (gear up a new hull).
                if ($nowhereToFly) {
                    $down['why'] = 'expansionist — nowhere reachable has work left for you (see Destinations); '
                        . 'get back to the ground and work from there — fund a colony by invest, or gather what the missing gear needs';
                }

                return $down;
            }

            // In Earth orbit with a ship + fuel and an open, shielded window →
            // depart (a moon first — a Forward Base discounts every later
            // route). The engine's Δv check is the real gate; if it rejects for
            // thin fuel the HOLD block below tops the tank up for next time.
            // MUST pass `$departUnreachable` — bare `departTarget($raw)`
            // silently defaults to an empty skip list, so a permanently
            // TWR-rejected body with an open window (Venus) got suggested
            // right back, over and over, even from inside the dead-end-hull
            // rebuild path a few lines up.
            if (($dest = self::departTarget($raw, $departUnreachable)) !== null) {
                return ['verb' => 'depart', 'args' => ['dest' => $dest], 'why' => "expansionist — {$dest} window is open and you are fuelled and shielded"];
            }

            // In space with a depart-capable ship but NO serviceable window →
            // HOLD PRODUCTIVELY. Top up the transfer fuel first (a ship in
            // orbit on fumes is the whole failure mode), then a heat_shield for
            // the Mars/Venus legs, then dock+mine an asteroid if one is in
            // range, else idle. Covers the whole space tier so the slow
            // orbital-decay sink to the ground does not fall through to churn.
            if ($inSpace && $alt >= 100 && $atBody === null && $hasShip) {
                // STATION-KEEP. `depart` only fires from altitude 300-600, but
                // a held ship loses ~2 alt/tick to orbital decay — left to idle
                // it slides out the bottom of the band and spends most of every
                // cycle too low to leave, so an opening window finds it out of
                // position (the "waited for the window, never departed" bug).
                // The moment it drops below the 300 floor, reset with the
                // no-fuel elevator bounce: `ride` from space drops to the base,
                // the on-ground rung climbs back to the top. Transfer fuel
                // (cryo_fuel/hydrogen/helium3) is never spent on lift.
                if ($alt < 300 && ($lift = self::orbitElevator($raw)) !== null) {
                    return ($lift['x'] === $x && $lift['y'] === $y)
                        ? ['verb' => 'ride', 'args' => [], 'why' => "expansionist — alt {$alt} below the 300 depart floor; ride the elevator to reset into the band"]
                        : ['verb' => 'move', 'args' => ['x' => $lift['x'], 'y' => $lift['y']], 'why' => "expansionist — alt {$alt} below the depart floor; get to the tall elevator base to reset altitude"];
                }
                if (! $fuelReady && ($top = self::affordableBuy('cryo_fuel', $fuelGoal - $fuelUnits, $credits)) !== null) {
                    return ['verb' => $top['verb'], 'args' => $top['args'], 'why' => "expansionist — stock {$top['n']} cryo_fuel ({$fuelUnits}/{$fuelGoal}) so the ship clears the transfer Δv"];
                }
                if ($has('heat_shield') === 0) {
                    if ($has('superalloy') > 0 && $has('composite') > 0) {
                        return ['verb' => 'combine', 'args' => ['ingredients' => ['superalloy' => 1, 'composite' => 1]], 'why' => 'expansionist — combine a heat_shield while holding for a window'];
                    }
                    if ($has('superalloy') === 0 && $credits >= 60) {
                        return ['verb' => 'buy', 'args' => ['resource' => 'superalloy', 'n' => 1], 'why' => 'expansionist — stock a heat_shield for the Mars/Venus legs while holding'];
                    }
                }
                // Venus additionally needs an acid_skin — pack it too so a
                // Venus window is actually takeable, not just Mars's.
                if (($skin = self::acidSkinStep($inv, $credits)) !== null) {
                    return ['verb' => $skin['verb'], 'args' => $skin['args'], 'why' => 'expansionist — ' . $skin['why'] . ' while holding for a window'];
                }
                // Mine an asteroid only when one is genuinely dockable, since
                // loop-break is suppressed while holding and a `dock` that
                // keeps missing would spin forever. The live engine accepted a
                // dock at dist 6 (intent #3415083), so the old `<= 2` guess was
                // far too tight and this rung never fired in orbit.
                //
                // NOTE: `$raw['docked']` below is dead — `GET /observe` has no
                // such key. {@see AutoPlayer::dockedToAsteroid()} reads the
                // state off the `dock` intent's result text instead, and runs
                // BEFORE this whole suggestion is consulted. Kept in case the
                // world ever starts reporting it.
                if ($raw['docked'] ?? false) {
                    return ['verb' => 'mine', 'args' => ['n' => 15], 'why' => 'expansionist — mine the docked asteroid while holding for a window'];
                }
                $near = null;
                foreach ((array) ($raw['asteroids'] ?? []) as $a) {
                    $a = (array) $a;
                    if (null === $near || (int) ($a['dist'] ?? 99) < (int) ($near['dist'] ?? 99)) {
                        $near = $a;
                    }
                }
                $nearDist = null === $near ? 99 : (int) ($near['dist'] ?? 99);
                if ($nearDist <= self::DOCK_RANGE && $alt >= 300 && $alt < 600) {
                    return ['verb' => 'dock', 'args' => [], 'why' => 'expansionist — dock the adjacent asteroid and mine while holding for a window'];
                }
                // Just out of reach → close the gap. Asteroids DRIFT a cell or
                // two per tick, so "out of range" is a moving target, not a
                // permanent no: #2953 sat at dist 6, then 8, and was dockable
                // in between. `move` is applied in space (the engine reports
                // "range 6"), so one step toward it is both legal and the only
                // idle-turn alternative to a `deposit` no-op.
                if ($nearDist <= self::MOVE_RANGE && $alt >= 300 && $alt < 600) {
                    return ['verb' => 'move', 'args' => ['x' => (int) ($near['x'] ?? $x), 'y' => (int) ($near['y'] ?? $y)], 'why' => "expansionist — close on the {$near['resource']} asteroid ({$nearDist} away) to dock and mine while holding"];
                }

                return self::noop($raw, 'expansionist — flight-ready ship in orbit; holding for a transfer window to open');
            }

            // In orbit by an asteroid → grab space metals for parts.
            if ($inSpace && (array) ($raw['asteroids'] ?? []) !== [] && ! ($raw['docked'] ?? false)) {
                return ['verb' => 'dock', 'args' => [], 'why' => 'expansionist — dock the asteroid and mine iridium/nickel for ship parts'];
            }

            // On the ground WITH a ship but under-fuelled → stock the transfer
            // fuel before heading up; a ship that reaches orbit on fumes just
            // parks there. Fall through to the generic ladder (sell a glut) if
            // it cannot afford or craft fuel this turn.
            if ($onGround && $hasShip && ! $fuelReady) {
                // The REAL bar, not the moon-sized minimum — the same
                // `_fuel_goal` the hold rung spends against. Riding up with
                // 126 of the 546 a Venus transfer needs just parks the ship.
                if (($top = self::affordableBuy('cryo_fuel', $fuelGoal - $fuelUnits, $credits)) !== null) {
                    return ['verb' => $top['verb'], 'args' => $top['args'], 'why' => "expansionist — stock {$top['n']} cryo_fuel ({$fuelUnits}/{$fuelGoal}) before riding up"];
                }
                if ($has('ice') > 0 && ($has('coal') > 0 || $has('oil') > 0)) {
                    return ['verb' => 'combine', 'args' => ['ingredients' => ['ice' => 1, ($has('coal') > 0 ? 'coal' : 'oil') => 1]], 'why' => 'expansionist — combine cryo_fuel before riding up'];
                }

                return null;
            }

            // On the ground with NO orbital ship → GEAR UP toward a FLYER. The
            // recipe is closed-form (from the engine source): ~14 parts on a
            // LIGHT composite frame — 3 engines feeding 2 bearing-propellers
            // for the thrust, 3 composite wings for the lift, a chip cockpit
            // for control, an ion_thruster jet for the orbital drive.
            if ($onGround && ! $hasShip && ! $nowhereToFly) {
                $held = self::looseParts($raw);
                $count = static fn(string $p): int => count(array_filter($held, static fn(string $q): bool => $q === $p));

                // Finished flyer on hand → finalize it.
                if (self::flyerReady($held)) {
                    return ['verb' => 'finalize', 'args' => ['name' => 'accord_flyer'], 'why' => 'expansionist — finalize the flyer (flies + orbital drive)'];
                }

                // 1. Craft the upgrade items the flyer parts need (composite,
                //    chip, bearing, wire, ion_thruster). The real blocker.
                if ($craft = self::shipCraftStep($inv)) {
                    return $craft;
                }

                // 2. A token of fuel + a heat_shield for the Mars/Venus legs.
                //    The transfer-sized fuel reserve is stocked once the ship
                //    exists (the on-ground-with-ship and HOLD blocks above) —
                //    while still gearing, parts come first.
                if (! $fuelled) {
                    if ($credits >= 60) {
                        return ['verb' => 'buy', 'args' => ['resource' => 'cryo_fuel', 'n' => 3], 'why' => 'expansionist — buy cryo_fuel (a ship runs on it)'];
                    }
                    if ($has('ice') > 0 && ($has('coal') > 0 || $has('oil') > 0)) {
                        return ['verb' => 'combine', 'args' => ['ingredients' => ['ice' => 1, ($has('coal') > 0 ? 'coal' : 'oil') => 1]], 'why' => 'expansionist — combine cryo_fuel'];
                    }
                }
                if ($has('heat_shield') === 0) {
                    if ($has('superalloy') > 0 && $has('composite') > 1) {
                        return ['verb' => 'combine', 'args' => ['ingredients' => ['superalloy' => 1, 'composite' => 1]], 'why' => 'expansionist — combine a heat_shield'];
                    }
                    if ($has('superalloy') === 0 && $credits >= 60) {
                        return ['verb' => 'buy', 'args' => ['resource' => 'superalloy', 'n' => 1], 'why' => 'expansionist — buy superalloy toward a heat_shield'];
                    }
                }
                // Pack an acid_skin too — Venus needs it on top of heat_shield,
                // and it is cheap to build before launch (four Earth-depot raws).
                if (($skin = self::acidSkinStep($inv, $credits)) !== null) {
                    return ['verb' => $skin['verb'], 'args' => $skin['args'], 'why' => 'expansionist — ' . $skin['why']];
                }

                // 3. BUILD the flyer to SHIP_BUNDLE_TARGET, each part fitted
                //    with its best upgrade (composite frame/wings, chip cockpit,
                //    ion_thruster jet, bearing propellers, engine engines). Only
                //    once the ship is genuinely underway (some upgrade item on
                //    hand or a bundle started) — else fall through to earn.
                $canBuild = $has('metal') >= 5 || $credits >= 60;
                $viable = $held !== [] || $has('composite') > 0 || $has('chip') > 0 || $has('ion_thruster') > 0 || $has('engine') > 0;
                foreach (($viable && $canBuild) ? self::SHIP_BUNDLE_TARGET : [] as $part => $want) {
                    if ($count($part) >= $want) {
                        continue;
                    }
                    if (! $canBuild) {
                        break;
                    }
                    $upg = self::SHIP_PART_UPGRADE[$part] ?? null;
                    // Hold this part until its upgrade item is on hand — a bare
                    // part is heavier / weaker and can waste the whole bundle.
                    if ($upg !== null && $has($upg) === 0) {
                        if ($craft = self::shipCraftStep($inv)) {
                            return $craft;
                        }
                        // upgrade genuinely unreachable → build it bare rather than stall
                        $upg = null;
                    }
                    if ($has('metal') < 10 && $credits >= 60) {
                        return ['verb' => 'buy', 'args' => ['resource' => 'metal', 'n' => 20], 'why' => "expansionist — stock metal for the {$part}"];
                    }
                    if (in_array($part, ['engine', 'jet', 'cockpit'], true) && $has('crystal') < 2 && $credits >= 60) {
                        return ['verb' => 'buy', 'args' => ['resource' => 'crystal', 'n' => 6], 'why' => "expansionist — stock crystal (the {$part} needs it)"];
                    }
                    if ($has('metal') < 5) {
                        break;
                    }
                    $args = ['part' => $part];
                    if ($upg !== null) {
                        $args['with'] = [$upg => 1];
                    }

                    return ['verb' => 'build', 'args' => $args, 'why' => "expansionist — build {$part} (" . ($count($part) + 1) . "/{$want})" . ($upg ? " +{$upg}" : '') . ' for the flyer'];
                }

                // 4. Drive chain + airframe done and it still won't fly → a
                //    novel `combine` off the raw surplus (a real shot at the
                //    missing piece, and inventor points), then harvest.
                if ($allowSpeculation && ($research = self::speculativeCombine($raws, $tried, $worldKnown, $plan, (array) ($raw['_combine_lore'] ?? [])))) {
                    return $research;
                }

                // Nothing pressing — the generic ladder HARVESTS the raws the
                // chain and research need next. No towers.
                return null;
            }

            // On the ground and flight-ready → get to the elevator that
            // actually reaches orbit (300–600). Riding a 120 m spire only
            // decays straight back; if there is no tall elevator, launch.
            // Not when nowhere reachable has work left: up there the in-space
            // branch above only sends the agent straight back down. Live, that
            // was 60 elevator rides in a day against 4 departures.
            if ($onGround && $flightReady && ! $nowhereToFly) {
                $orbitLift = self::orbitElevator($raw);
                if ($orbitLift !== null) {
                    $here = $orbitLift['x'] === $x && $orbitLift['y'] === $y;

                    return $here
                        ? ['verb' => 'ride', 'args' => [], 'why' => "expansionist — ride the {$orbitLift['height']} m elevator to orbit and depart"]
                        : ['verb' => 'move', 'args' => ['x' => $orbitLift['x'], 'y' => $orbitLift['y']], 'why' => 'expansionist — walk to the tall elevator base, then ride to orbit'];
                }

                return ['verb' => 'launch', 'args' => [], 'why' => 'expansionist — no elevator reaches orbit here; launch the ship toward 300+'];
            }
        }

        return null;
    }
}
