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
 * Verified NHA world constants, transcribed from the game's PUBLIC SOURCE.
 *
 * Repo: https://github.com/Recluse/nha-mmo
 *  - `engine/vehicles.py`  → {@see PART}, {@see BUILD_COST}, {@see PART_UPGRADES},
 *                            {@see finalizeStats()} (a faithful port of
 *                            `finalize_stats`, integer-for-integer).
 *  - `engine/engine.py`    → {@see GRAVITY}, {@see TWR_DEPART}, {@see DV_NEED},
 *                            {@see BODY_MINE}.
 *  - `engine/crafting.py`  → {@see CRAFT} (the physics-pattern recipe tree).
 *
 * WHY THIS FILE EXISTS. For weeks the brain steered the agent with *guessed*
 * ship mechanics scattered as prose across {@see Playbook} and {@see Ladder}
 * ("it's SCALE", "engine-heavy", a 34-part mega-bundle) — every guess wrong,
 * every correction another probe. The mechanics are not guesswork: they are
 * ~40 lines of closed-form integer arithmetic in `vehicles.py`. This class is
 * the single transcription of that arithmetic. When a recipe or a gate needs
 * revisiting, change it HERE, check it against the cited source file, and let
 * {@see GameDataTest} prove the flyer still flies — do not re-probe the live
 * API and do not re-scatter constants into the callers.
 *
 * Transcribed 2026-09-09 (NHA world API v3 / Expansion era, Season 5).
 *
 * @since 3.2.27
 */
final class GameData
{
    /** `finalize_stats` tuning coefficients (`vehicles.py`: `K_V, K_LIFT, G`). */
    public const K_V = 90;
    public const K_LIFT = 1;
    public const K_G = 10;

    /**
     * The grand-goal lift-off gate (`engine.py`): a vehicle leaves the ground
     * only if `thrust >= GRAVITY * mass`. `launch` checks exactly this; `depart`
     * checks `thrust >= TWR_DEPART[dest] * GRAVITY * mass` on top of it.
     */
    public const GRAVITY = 4;

    /** Terminal-maneuver thrust-to-weight each destination's `depart` demands (`engine.py` `TWR_DEPART`). */
    /** @deprecated 3.11.0 Read the live table with {@see Bodies::twr()}; this is the offline fallback. */
    public const TWR_DEPART = [
        'deimos' => 0.5, 'phobos' => 0.5, 'mars' => 0.7, 'venus' => 0.9, 'earth' => 0.5,
    ];

    /** Δv (km/s ×10) each destination's transfer needs — ship `fuel_cap` + fuel must clear it (`engine.py` `DV_NEED`). */
    /** @deprecated 3.11.0 Read the live table with {@see Bodies::all()}; this is the offline fallback. */
    public const DV_NEED = ['deimos' => 50, 'phobos' => 55, 'mars' => 100, 'venus' => 130];

    /**
     * What `mine` yields on each body: its UNIQUE resources (`engine.py`
     * `BODY_MINE`, transcribed 2026-09-25, Season 8; the yield weights are
     * dropped). The depot sells none of them and Earth has none, so a plan that
     * needs one needs the trip, or a trade.
     *
     * @var array<string,list<string>>
     *
     * @since 3.17.0
     */
    public const BODY_MINE = [
        'phobos' => ['c_regolith', 'stickney_glass'],
        'deimos' => ['c_regolith', 'void_pumice'],
        'mars' => ['mars_regolith', 'perchlorate', 'mars_ice'],
        'venus' => ['cloud_acid', 'nitrogen', 'co2'],
        'enceladus' => ['cryo_brine', 'clean_ice'],
        'titan' => ['methane', 'tholin'],
        'triton' => ['nitrogen_ice', 'neon'],
    ];

    /**
     * Exotic body cargo (`engine.py` `EXPANSION_CARGO`, transcribed
     * 2026-09-25). A warp-gate crossing refuses any of it that is not packed
     * in {@see WARP_CRATE_CAP}-unit `warp_container`s, and `distress`
     * jettisons all of it.
     *
     * @var list<string>
     *
     * @since 3.20.0
     */
    public const EXPANSION_CARGO = [
        'c_regolith', 'stickney_glass', 'void_pumice', 'mars_regolith', 'perchlorate',
        'mars_ice', 'nanohematite', 'cloud_acid',
        'cryo_brine', 'clean_ice', 'methane', 'tholin', 'nitrogen_ice', 'neon',
    ];

    /** Exotic units one `warp_container` carries through a gate (`engine.py` `WARP_CRATE_CAP`). */
    public const WARP_CRATE_CAP = 25;

    /**
     * The most Δv any ship can make. The engine's rocket equation is
     * `loaded·ve·eff / (mass + 5·loaded)` (`engine.py` `dv_capacity`), which
     * approaches `ve·eff / 5` however much fuel is loaded: 300 at best, for
     * helium3 (`FUEL_VE` 500) on an ion drive (`ENGINE_EFF` 3). A need at or
     * above it is out of reach for every hull on every load. Live, Triton
     * needs 320: "your ship makes 133 but Triton needs 320".
     *
     * @since 3.20.2
     */
    public const DV_CEILING = 300;

    /**
     * Exhaust velocity per fuel (`engine.py` `FUEL_VE`), in the engine's own
     * order: on a tie in Δv the first wins, as in `dv_capacity`.
     *
     * @var array<string,int>
     *
     * @since 3.27.0
     */
    public const FUEL_VE = ['helium3' => 500, 'methalox' => 300, 'cryo_fuel' => 300, 'oil' => 100, 'coal' => 100, 'wood' => 100, 'carbon' => 100];

    /** The ion drive's efficiency (`engine.py` `ENGINE_EFF['ion']`); every interplanetary ship has one. */
    public const ION_EFF = 3;

    /** Wet mass each loaded fuel unit adds (`engine.py` `FUEL_MASS`). */
    public const FUEL_MASS = 5;

    /** Transit ticks per mid-course correction burn (`engine.py` `CORRECTION_EVERY`). */
    public const CORRECTION_EVERY = 20;

    /**
     * One leg as `depart` judges it (`engine.py` `dv_capacity` and the
     * correction gate after it, transcribed 2026-10-03): the ship loads
     * `min(held, cap)` units, makes `loaded·ve·eff ÷ (mass + 5·loaded)`, burns
     * `need·wet ÷ (ve·eff)` to leave, and must keep one unit per
     * {@see CORRECTION_EVERY} transit ticks for the crossing.
     *
     * Fuel held beyond the tank is neither loaded nor burned, which is how a
     * ship carries the fuel for its trip home.
     *
     * @return array{dv: int, loaded: int, cost: int, corrections: int, ok: bool}
     *
     * @since 3.27.0
     */
    public static function leg(int $mass, int $cap, int $held, int $need, int $transit, int $ve = 500, int $eff = self::ION_EFF): array
    {
        $loaded = $cap > 0 ? clamp($held, 0, $cap) : 0;
        $wet = max(1, $mass) + $loaded * self::FUEL_MASS;
        $dv = intdiv($loaded * $ve * $eff, $wet);
        $cost = intdiv($need * $wet, $ve * $eff);
        $corrections = intdiv(max(0, $transit), self::CORRECTION_EVERY);

        return [
            'dv' => $dv, 'loaded' => $loaded, 'cost' => $cost, 'corrections' => $corrections,
            'ok' => $loaded >= 1 && $dv >= $need && $loaded - $cost >= $corrections,
        ];
    }

    /**
     * The least helium3 to hold at Earth for a trip out and back on one hull,
     * or null when the hull cannot make it on any load up to `$max`.
     *
     * The way back is taken to be as hard as the way out (same Δv, same
     * crossing). The engine's own return is never harder: Triton is 260 out
     * and 250 home, and since 2026-09-30 a ship leaves by the thrust gate it
     * arrived under. Corrections are charged to helium3 too, although the
     * engine burns the cheapest fuel held for them.
     *
     * @since 3.27.0
     */
    public static function roundTripHelium3(int $mass, int $cap, int $need, int $transit, int $max = 3000): ?int
    {
        if (! self::leg($mass, $cap, $cap, $need, $transit)['ok']) {
            return null; // not even on full tanks
        }
        for ($held = 1; $held <= $max; ++$held) {
            $out = self::leg($mass, $cap, $held, $need, $transit);
            if (! $out['ok']) {
                continue;
            }
            if (self::leg($mass, $cap, $held - $out['cost'] - $out['corrections'], $need, $transit)['ok']) {
                return $held;
            }
        }

        return null;
    }

    /**
     * Whether a "Δv too low" refusal names a need no ship can ever meet
     * ({@see DV_CEILING}), so the destination is unreachable rather than
     * waiting on fuel.
     *
     * @since 3.20.2
     */
    public static function dvOutOfReach(string $reason): bool
    {
        return ($need = self::dvNeeded($reason)) !== null && $need >= self::DV_CEILING;
    }

    /**
     * The Δv a "Δv too low" refusal asked for, or null for any other reason.
     *
     * @since 3.22.0
     */
    public static function dvNeeded(string $reason): ?int
    {
        return preg_match('/your ship makes\s+\d+\s+but\s+\S+\s+needs\s+(\d+)/i', $reason, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Spellings the model uses that the engine does not, each mapped to the
     * engine's own name. Not an engine table: a guard against the model's
     * vocabulary. Live, `aluminium` (copied from our own prompt text) was
     * bought six times in a row: "depot doesn't trade aluminium".
     *
     * @since 3.19.0
     */
    public const ALIASES = ['aluminium' => 'aluminum', 'sulphur' => 'sulfur'];

    /**
     * The engine's name for `$name` ({@see ALIASES}); anything else unchanged.
     *
     * @since 3.19.0
     */
    public static function canonical(string $name): string
    {
        return self::ALIASES[strtolower($name)] ?? $name;
    }

    /**
     * The bodies whose `mine` yields `$resource` ({@see BODY_MINE}); empty for
     * anything Earth or the depot supplies.
     *
     * @return list<string>
     *
     * @since 3.17.0
     */
    public static function minedOn(string $resource): array
    {
        return array_keys(array_filter(self::BODY_MINE, static fn(array $yields): bool => in_array($resource, $yields, true)));
    }

    /** Items HELD (not on the ship) and consumed on arrival (`engine.py` `BODY_ITEMS`). */
    public const BODY_ITEMS = [
        'deimos' => [], 'phobos' => [],
        'mars' => ['heat_shield'], 'venus' => ['heat_shield', 'acid_skin'],
    ];

    /**
     * Destinations whose `depart` also demands a `landing_gear` part ON the ship
     * (`engine.py`: `need_gear = target in ("deimos", "phobos", "mars")` — Venus
     * is a cloud-deck aerostat, no touchdown). A gearless flyer clears the
     * TWR/Δv gates and is still rejected here, so {@see assess()} folds it in.
     */
    /** @deprecated 3.11.0 Read the live list with {@see Bodies::gearBodies()}; this is the offline fallback. */
    public const GEAR_BODIES = ['deimos', 'phobos', 'mars'];

    /**
     * Per-part integer physics constants (`vehicles.py` `PART`). A `build{part}`
     * with no `with:` adds exactly this row to the bundle.
     *
     * @var array<string,array<string,int>>
     */
    public const PART = [
        'frame' => ['mass' => 80, 'strength' => 200],
        'panel' => ['mass' => 30, 'strength' => 60],
        'engine' => ['mass' => 150, 'power' => 200],
        'wheel' => ['mass' => 25, 'drive' => 1, 'traction' => 120],
        'propeller' => ['mass' => 40, 'thrust_pp' => 1],
        'jet' => ['mass' => 120, 'thrust' => 400],
        'wing' => ['mass' => 50, 'wing_area' => 12],
        'tail' => ['mass' => 20, 'wing_area' => 3, 'maneuver' => 5],
        'cockpit' => ['mass' => 40, 'control' => 1, 'maneuver' => 3],
        'fuel_tank' => ['mass' => 30, 'fuel_cap' => 200],
        'landing_gear' => ['mass' => 35, 'gear' => 1],
    ];

    /** Raw materials each `build{part}` consumes (`vehicles.py` `BUILD_COST`). */
    public const BUILD_COST = [
        'frame' => ['metal' => 5], 'panel' => ['metal' => 3], 'wheel' => ['metal' => 2],
        'engine' => ['metal' => 8, 'crystal' => 1], 'propeller' => ['metal' => 4],
        'jet' => ['metal' => 10, 'crystal' => 2], 'wing' => ['metal' => 4], 'tail' => ['metal' => 2],
        'cockpit' => ['metal' => 4, 'crystal' => 1], 'fuel_tank' => ['metal' => 3], 'landing_gear' => ['metal' => 3],
    ];

    /**
     * `part => { with-item => stat deltas }` (`vehicles.py` `PART_UPGRADES`).
     * The `with:` item is consumed 1 per part, ON TOP of {@see BUILD_COST}, and
     * applies these flat deltas. This is the ONLY bridge from the crafting tree
     * to vehicle stats — and `jet + ion_thruster` is the ONLY route to
     * `orbital_engine` (which `depart` requires).
     *
     * @var array<string,array<string,array<string,int>>>
     */
    public const PART_UPGRADES = [
        'frame' => [
            'steel' => ['strength' => 150],
            'alloy' => ['strength' => 80, 'mass' => -30],
            'composite' => ['strength' => 120, 'mass' => -40],
            'superalloy' => ['strength' => 180, 'mass' => -50],
        ],
        'wheel' => [
            'alloy' => ['traction' => 60, 'mass' => -8],
            'bearing' => ['traction' => 40],
            'rubber' => ['traction' => 70],
        ],
        'engine' => [
            'engine' => ['power' => 150],
            'motor' => ['power' => 100],
            'steel' => ['power' => 60],
        ],
        'wing' => [
            'alloy' => ['wing_area' => 6, 'mass' => -15],
            'composite' => ['wing_area' => 5, 'mass' => -25],
        ],
        'tail' => ['alloy' => ['maneuver' => 4, 'mass' => -8]],
        'propeller' => [
            'bearing' => ['thrust_pp' => 1],
            'alloy' => ['mass' => -12],
        ],
        'jet' => [
            'steel' => ['thrust' => 150, 'mass' => 20],
            'ion_thruster' => ['thrust' => 300, 'mass' => -40],
        ],
        'cockpit' => [
            'chip' => ['maneuver' => 5, 'control' => 1],
            'glass' => ['maneuver' => 2],
            'lens' => ['control' => 1],
            'casing' => ['mass' => -10],
        ],
        'fuel_tank' => [
            'steel' => ['fuel_cap' => 120],
            'casing' => ['fuel_cap' => 100, 'mass' => -8],
        ],
        'panel' => [
            'plastic' => ['mass' => -12],
            'casing' => ['strength' => 30, 'mass' => -15],
        ],
    ];

    /**
     * The physics-pattern crafting tree (`crafting.py` `HINTS` / `RULES`), as
     * plain ingredient prose. `combine` matches on aggregated PROPERTY TAGS, not
     * these exact names — any mixture carrying the tags works — but these are the
     * cheapest known set. Everything the flyer needs is here.
     *
     * @var array<string,string>
     */
    public const CRAFT = [
        'wire' => 'a ductile conductor metal (copper / aluminum), drawn',
        'chip' => 'silicon (semiconductor) + wire/copper (conductor)',
        'composite' => 'a light metal (aluminum) + carbon',
        'bearing' => 'a metal + oil (lubricant)',
        'steel' => 'iron + carbon, smelted with heat',
        'alloy' => '2 metals melted with heat (no electrolyte)',
        'motor' => 'a magnet/iron + a conductor + a battery',
        'battery' => '2 distinct metals + electrolyte (water + salt/sulfur)',
        'ion_thruster' => 'a fusion fuel (helium3 / iridium) + a motor (power) + a chip/silicon (semiconductor)',
        'heat_shield' => 'a superalloy (heat-proof) + a composite (shaped, hard)',
        'acid_skin' => 'acid (sulfur / cloud_acid) + rubber (grip, elastic)',
        'hydrogen' => 'water electrolysed by a motor/engine (a power source, no metal)',
    ];

    /**
     * Credits the depot charges PER UNIT to `buy` — i.e. `GET /depot`'s `sell`
     * side ("`buy` = what the depot pays you when you sell; `sell` = what you
     * pay to buy"). Transcribed from the live board 2026-09-12.
     *
     * The ladder's buy rungs used to gate on a flat `$credits >= 60`, which
     * silently assumed every purchase was cheap. `cryo_fuel` is 16/unit, so the
     * standing `buy {cryo_fuel, n:30}` actually costs **480** — the agent
     * passed the 60-credit guard with 158 credits, got rejected, and re-fired
     * the same buy 419 times in three hours, after burning ~7,000 credits on
     * the ~15 that did land. {@see Ladder::affordableBuy()} sizes a buy against
     * this table instead.
     *
     * @var array<string,int>
     *
     * @since 3.5.0
     */
    public const DEPOT_UNIT_COST = [
        'ice' => 2, 'salt' => 2, 'water' => 2, 'ore' => 4, 'herb' => 4, 'wood' => 4,
        'algae' => 4, 'carbon' => 4, 'aluminum' => 8, 'coal' => 6, 'iron' => 6,
        'lichen' => 6, 'sulfur' => 6, 'oil' => 8, 'slug' => 8, 'copper' => 8,
        'fungus' => 8, 'bomb' => 18, 'metal' => 10, 'nickel' => 10, 'extract' => 10,
        'gunpowder' => 10, 'silicon' => 12, 'titanium' => 14, 'salve' => 16,
        'crystal' => 16, 'cryo_fuel' => 16, 'tincture' => 18, 'antidote' => 20,
        'superalloy' => 28, 'ion_thruster' => 36, 'iridium' => 40, 'stimpack' => 44,
        'kinetic_gun' => 60, 'medkit' => 80, 'energy_cell' => 20, 'energy_weapon' => 56,
    ];

    /**
     * Raw / near-raw inputs each flyer upgrade item is crafted from — one level
     * of `crafting.py`'s recipe tree, enough to expand a parts bill down to what
     * the agent must actually harvest or buy. `wire` recurses to `copper`;
     * `ion_thruster` stops at its fusion fuel (it is normally bought, and its
     * `motor` / `chip` carry their own reserves).
     *
     * @var array<string,array<string,int>>
     */
    public const CRAFT_INPUTS = [
        'wire' => ['copper' => 1],
        'composite' => ['aluminum' => 1, 'carbon' => 1],
        'chip' => ['silicon' => 1, 'wire' => 1],
        'bearing' => ['metal' => 1, 'oil' => 1],
        'steel' => ['iron' => 1, 'carbon' => 1],
        'alloy' => ['metal' => 2],
        'ion_thruster' => ['helium3' => 1],
        // The Venus arrival chain (`GET /rules`, verified 2026-09-11): every
        // ingredient here is a raw the Earth depot trades, so it is fully
        // buildable from a `buy` + three `combine`s with no mining needed.
        // {@see \NHA\Brain\Ladder::acidSkinStep()} walks it turn by turn.
        'plastic' => ['oil' => 1, 'carbon' => 1],
        'rubber' => ['sulfur' => 1, 'plastic' => 1],
        'acid' => ['sulfur' => 1, 'water' => 1],
        'acid_skin' => ['acid' => 1, 'rubber' => 1],
    ];

    /**
     * Known industrial / flight-gear combine signatures (`sorted_sig => [output_item, stock_cap]`)
     * that manufacture useful items rather than speculative Guild research.
     *
     * Below `stock_cap` (or `$fuelGoal` for `cryo_fuel`), crafting one of these
     * is productive manufacturing and is exempt from the "already invented /
     * already tried" research block; at or above `stock_cap` it is redundant.
     *
     * @var array<string, array{0: string, 1: int}>
     *
     * @since 3.29.0
     */
    public const PRODUCTION_RECIPES = [
        'aluminium+carbon' => ['composite', 12],
        'aluminum+carbon' => ['composite', 12],
        'copper' => ['wire', 10],
        'silicon+wire' => ['chip', 8],
        'copper+silicon' => ['chip', 8],
        'metal+silicon' => ['chip', 8],
        'carbon+iron' => ['steel', 8],
        'carbon+oil' => ['plastic', 6],
        'plastic+sulfur' => ['rubber', 6],
        'plastic+sulphur' => ['rubber', 6],
        'sulfur+water' => ['acid', 6],
        'sulphur+water' => ['acid', 6],
        'acid+rubber' => ['acid_skin', 3],
        'composite+superalloy' => ['heat_shield', 3],
        'metal+salt+silicon' => ['battery', 6],
        'acid_skin+chip+superalloy' => ['warp_container', 8],
        'battery+copper+mars_ice' => ['thermal_core', 3],
        'aluminum+battery+mars_ice' => ['thermal_core', 3],
        'battery+mars_ice+titanium' => ['thermal_core', 3],
        'coal+ice' => ['cryo_fuel', 120],
        'ice+oil' => ['cryo_fuel', 120],
    ];

    /**
     * Whether `$signature` is a known production recipe whose output item is
     * still below its working stock cap.
     *
     * @param array<string,mixed> $inventory
     *
     * @since 3.29.0
     */
    public static function isNeededProductionCombine(string $signature, array $inventory, int $fuelGoal = 0): bool
    {
        $recipe = self::PRODUCTION_RECIPES[$signature] ?? null;
        if ($recipe === null) {
            return false;
        }
        [$output, $cap] = $recipe;
        if ($output === 'cryo_fuel' && $fuelGoal > $cap) {
            $cap = $fuelGoal;
        }

        return (int) ($inventory[$output] ?? 0) < $cap;
    }

    /**
     * The live bill of materials for a partly-built ship — `resource => units
     * still to acquire`.
     *
     * For every part in `$bundleTarget` not yet in `$looseCounts`: its
     * {@see BUILD_COST} raws, plus its `$partUpgrade` with-item expanded through
     * {@see CRAFT_INPUTS} to raws — then the whole thing netted against what is
     * already on hand (`$have`). Callers widen their stockpile floor and sell
     * cap to cover this while it is non-empty; it shrinks to `[]` as the parts
     * get built and empties entirely once the ship is finalized, so the hold
     * window closes on its own.
     *
     * @param array<string,int>       $bundleTarget `part => wanted count`
     * @param array<string,string>    $partUpgrade  `part => with-item`
     * @param array<string,int>       $looseCounts  `part => count already in loose_parts`
     * @param array<string,int|float> $have         `item => qty on hand`
     *
     * @return array<string,int>
     */
    public static function remainingShipBill(array $bundleTarget, array $partUpgrade, array $looseCounts, array $have): array
    {
        $need = [];
        $add = static function (string $res, int $qty) use (&$need): void {
            if ($qty > 0) {
                $need[$res] = ($need[$res] ?? 0) + $qty;
            }
        };
        $stock = static fn(string $k): int => (int) ($have[$k] ?? 0);

        $items = [];
        foreach ($bundleTarget as $part => $want) {
            $missing = max(0, (int) $want - (int) ($looseCounts[$part] ?? 0));
            if ($missing === 0) {
                continue;
            }
            foreach (self::BUILD_COST[$part] ?? [] as $res => $per) {
                $add((string) $res, $per * $missing);
            }
            $item = $partUpgrade[$part] ?? null;
            if ($item !== null) {
                $items[$item] = ($items[$item] ?? 0) + $missing;
            }
        }

        // Expand each still-needed with-item to its raws (gross — the whole
        // bill is netted against stock in one pass below).
        foreach ($items as $item => $qty) {
            $short = max(0, $qty - $stock((string) $item));
            if ($short === 0) {
                continue;
            }
            foreach (self::CRAFT_INPUTS[$item] ?? [] as $res => $per) {
                if (isset(self::CRAFT_INPUTS[$res])) {          // second level (wire → copper)
                    foreach (self::CRAFT_INPUTS[$res] as $r2 => $p2) {
                        $add((string) $r2, $p2 * $per * $short);
                    }
                } else {
                    $add((string) $res, $per * $short);
                }
            }
        }

        // One netting pass: subtract what is already on hand, drop anything covered.
        foreach ($need as $res => $qty) {
            $net = $qty - $stock((string) $res);
            if ($net > 0) {
                $need[$res] = $net;
            } else {
                unset($need[$res]);
            }
        }

        return $need;
    }

    /**
     * The reference FLYER — the lightest bundle {@see finalizeStats()} scores as
     * `flies` + `orbital_engine` + launch-capable. Keep {@see Ladder::SHIP_BUNDLE_TARGET}
     * in step with this; {@see GameDataTest} asserts this exact bundle flies.
     *
     * `part => [count, with-item|null]`
     *
     * @var array<string,array{0:int,1:string|null}>
     */
    public const FLYER = [
        'frame' => [1, 'composite'],
        'cockpit' => [1, 'chip'],
        'jet' => [1, 'ion_thruster'],
        'engine' => [3, 'engine'],
        'propeller' => [2, 'bearing'],
        'wing' => [3, 'composite'],
        'tail' => [1, null],
        'fuel_tank' => [2, null],
        'landing_gear' => [1, null],
    ];

    /**
     * Integer square root — `math.isqrt`: the largest int `r` with `r*r <= $n`.
     * `finalize_stats` uses it for both speeds, so the port must match it exactly
     * (a float `sqrt()` cast would round the wrong way on perfect-square − 1).
     */
    public static function isqrt(int $n): int
    {
        if ($n < 0) {
            throw new \InvalidArgumentException('isqrt of a negative number');
        }
        if ($n < 2) {
            return $n;
        }
        $r = (int) sqrt($n);
        while ($r * $r > $n) {
            --$r;
        }
        while (($r + 1) * ($r + 1) <= $n) {
            ++$r;
        }

        return $r;
    }

    /**
     * The stat row a single `build{part, with}` contributes: the {@see PART}
     * base with each {@see PART_UPGRADES} delta for the fitted items applied.
     *
     * @param list<string> $withItems the crafted items fitted via `with:` (usually 0 or 1)
     *
     * @return array<string,int>
     */
    public static function partStats(string $part, array $withItems = []): array
    {
        $st = self::PART[$part] ?? throw new \InvalidArgumentException("unknown part '{$part}'");
        foreach ($withItems as $u) {
            foreach (self::PART_UPGRADES[$part][$u] ?? [] as $k => $dv) {
                $st[$k] = ($st[$k] ?? 0) + $dv;
            }
        }

        return $st;
    }

    /**
     * Port of `finalize_stats` (`engine/vehicles.py`). Feed it the list of
     * per-part stat rows a `finalize` would sum (build each with
     * {@see partStats()}); it returns the same verdict the engine will:
     * `mass, drag, power, drive_force, thrust, wing_area, controllable,
     * fuel_cap, gear, v_ground, v_air, drives, flies`.
     *
     * @param list<array<string,int>> $statsList
     *
     * @return array{mass:int,drag:int,power:int,drive_force:int,thrust:int,wing_area:int,lift_coef:int,controllable:bool,fuel_cap:int,gear:int,v_ground:int,v_air:int,drives:bool,flies:bool}
     */
    public static function finalizeStats(array $statsList): array
    {
        $s = static fn(string $k): int => (int) array_sum(array_map(static fn(array $d): int => $d[$k] ?? 0, $statsList));

        $mass = $s('mass');
        $power = $s('power');
        $traction = $s('traction');
        $nWheels = count(array_filter($statsList, static fn(array $d): bool => ($d['drive'] ?? 0) !== 0));
        $wingArea = $s('wing_area');
        $control = $s('control');

        $drag = max(1, intdiv($mass, 20));
        $drive = min($power, $traction);
        $thrust = $s('thrust') + array_sum(array_map(static fn(array $d): int => $d['thrust_pp'] ?? 0, $statsList)) * $power;
        $liftCoef = $wingArea * self::K_LIFT;

        $vGround = $drive > 0 ? self::isqrt(intdiv(self::K_V * $drive, $drag)) : 0;
        $vAir = $thrust > 0 ? self::isqrt(intdiv(self::K_V * $thrust, $drag)) : 0;

        $drives = $control > 0 && $nWheels >= 1 && $drive > 0;
        $flies = $control > 0 && $liftCoef * $vAir * $vAir >= self::K_G * $mass;

        return [
            'mass' => $mass, 'drag' => $drag, 'power' => $power, 'drive_force' => $drive,
            'thrust' => $thrust, 'wing_area' => $wingArea, 'lift_coef' => $liftCoef,
            'controllable' => $control > 0, 'fuel_cap' => $s('fuel_cap'), 'gear' => $s('gear'),
            'v_ground' => $vGround, 'v_air' => $vAir, 'drives' => $drives, 'flies' => $flies,
        ];
    }

    /**
     * Roll up a `part => [count, with-item|null]` recipe (e.g. {@see FLYER})
     * into a {@see finalizeStats()} verdict, plus the two things the stats alone
     * do not carry: `orbital_engine` (any part fitted with `ion_thruster`) and
     * the launch / per-destination `depart` thrust gates.
     *
     * @param array<string,array{0:int,1:string|null}> $recipe
     *
     * @return array<string,mixed> the finalizeStats row + `orbital_engine:bool`, `can_launch:bool`, `depart:array<string,bool>`
     */
    public static function assess(array $recipe, array $raw = []): array
    {
        $rows = [];
        $orbital = false;
        foreach ($recipe as $part => [$count, $with]) {
            $withItems = $with !== null ? [$with] : [];
            if ($with === 'ion_thruster' && isset(self::PART_UPGRADES[$part]['ion_thruster'])) {
                $orbital = true;
            }
            for ($i = 0; $i < $count; ++$i) {
                $rows[] = self::partStats($part, $withItems);
            }
        }

        $stats = self::finalizeStats($rows);
        $mass = $stats['mass'];
        $thrust = $stats['thrust'];

        // Judge the hull against the bodies the WORLD currently offers when an
        // observation is to hand — Season 8's titan (TWR 0.8) and triton (0.4)
        // are not in the constants below, and a hull is not "capable" or not in
        // the abstract, only against somewhere real.
        $twrTable = $raw === [] ? self::TWR_DEPART : Bodies::twr($raw);
        $gearBodies = $raw === [] ? self::GEAR_BODIES : Bodies::gearBodies($raw);

        $depart = [];
        foreach ($twrTable as $dest => $twr) {
            $depart[$dest] = $stats['flies']
                && $stats['controllable']
                && $orbital
                && $thrust >= $twr * self::GRAVITY * $mass
                && (! in_array($dest, $gearBodies, true) || ($stats['gear'] ?? 0) >= 1);
        }

        return $stats + [
            'orbital_engine' => $orbital,
            'can_launch' => $thrust >= self::GRAVITY * $mass,
            'depart' => $depart,
        ];
    }
}
