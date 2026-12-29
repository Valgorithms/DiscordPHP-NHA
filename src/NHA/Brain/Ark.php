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
 * Apocalypse Ark evacuation & sealed-crate optimizer (`GET /ark`, `observe.ark`,
 * `ark_board`, and `ark_pack`).
 *
 * Only boarded agents, sealed crate materials (up to `max_kinds` = 3 kinds,
 * `per_kind` = 10 units each, `max_weight` = 80 total weight, no withdrawals),
 * and rescued geese survive the world wipe.
 *
 * Strategy:
 *  1. **Cabin first**: when not yet aboard and not holding the full target
 *     bundle (with ample time before `closes`), submit `ark_board {priority: []}`
 *     immediately so survival is guaranteed without locking low-value leftover
 *     materials into the 3 irreversible crate slots. While downed or urgent
 *     (`seconds_left <= 1800`), board and pack immediately in one ticket.
 *  2. **Exact 80/80 bootstrap crate**: target `10 metal` (50 wt) + `5 aluminum`
 *     (20 wt) + `5 carbon` (10 wt) = **80/80 weight** (20 items, unlocking
 *     instant `5 composite` + `10 metal` on tick 1 after the wipe). Adapts
 *     dynamically to any existing partial `mine.cargo` or custom server weight
 *     table.
 *  3. **Round-robin precision**: because the server packs 1 unit per kind per
 *     round, a rich agent holding thousands of `metal`, `aluminum`, and
 *     `carbon` packs `["metal"]` (10 units = 50 wt) first and `["aluminum",
 *     "carbon"]` (5 + 5 units = 30 wt) second, hitting 80/80 instead of 79/80.
 *
 * @since 3.29.0
 */
final class Ark
{
    /** Seconds before `closes` below which we pack whatever is on hand immediately. */
    public const URGENT_SECONDS = 1800;

    /** Candidate carry-over kinds ranked by post-wipe day-1 crafting utility. */
    public const PRIORITY_ORDER = [
        'metal', 'aluminum', 'carbon', 'silicon', 'copper', 'crystal',
        'iron', 'coal', 'wood', 'ore', 'water',
    ];

    /**
     * Published `GET /ark` weight table (`observe.ark` carries `boarding`,
     * `seconds_left`, and authenticated `mine`, while omitting `weights`).
     *
     * @var array<string,int>
     */
    public const DEFAULT_WEIGHTS = [
        'metal' => 5, 'crystal' => 8, 'silicon' => 6, 'aluminum' => 4,
        'copper' => 4, 'iron' => 3, 'coal' => 3, 'wood' => 2,
        'carbon' => 2, 'ore' => 2, 'water' => 1,
    ];

    /**
     * Resolves the active Ark weight table, preferring an explicit `ark.weights`
     * map when present and falling back to {@see self::DEFAULT_WEIGHTS}.
     *
     * @param array<string,mixed> $ark
     *
     * @return array<string,int>
     */
    public static function weights(array $ark): array
    {
        $raw = array_filter(
            array_map('intval', (array) ($ark['weights'] ?? [])),
            static fn(int $w): bool => $w > 0,
        );

        return $raw !== [] ? $raw : self::DEFAULT_WEIGHTS;
    }

    /**
     * Whether Ark boarding is open in this observation.
     *
     * @param array<string,mixed> $raw
     */
    public static function boardingOpen(array $raw): bool
    {
        $ark = $raw['ark'] ?? null;
        if (! is_array($ark) || empty($ark['boarding'])) {
            return false;
        }

        return ! isset($ark['seconds_left']) || (int) $ark['seconds_left'] > 0;
    }

    /**
     * Whether this agent still has actionable Ark evacuation or crate-packing
     * work remaining (requires an authenticated `observe.ark.mine` block).
     *
     * @param array<string,mixed> $raw
     */
    public static function pending(array $raw): bool
    {
        if (! self::boardingOpen($raw)) {
            return false;
        }
        $ark = (array) $raw['ark'];
        $mine = $ark['mine'] ?? null;
        if (! is_array($mine)) {
            return false;
        }
        if (empty($mine['aboard'])) {
            return true;
        }

        return ! self::crateComplete($ark);
    }

    /**
     * Whether this agent is prohibited by the server from packing an Ark cargo
     * crate (e.g. `"mine": {"eligible": false}` for agents registered after
     * `ark.opens` — "New arrivals after launch can board without cargo").
     *
     * @param array<string,mixed> $ark
     */
    public static function cargoIneligible(array $ark): bool
    {
        $mine = is_array($ark['mine'] ?? null) ? $ark['mine'] : [];

        return array_key_exists('eligible', $mine)
            && ($mine['eligible'] === false || $mine['eligible'] === [] || $mine['eligible'] === 0);
    }

    /**
     * Whether no additional unit of any legal kind can fit into the agent's
     * sealed Ark crate.
     *
     * @param array<string,mixed> $ark
     */
    public static function crateComplete(array $ark): bool
    {
        $mine = is_array($ark['mine'] ?? null) ? $ark['mine'] : [];
        if (self::cargoIneligible($ark)) {
            return ! empty($mine['aboard']);
        }
        $weights = self::weights($ark);

        $maxWeight = max(1, (int) ($ark['max_weight'] ?? 80));
        $maxKinds = max(1, (int) ($ark['max_kinds'] ?? 3));
        $perKind = max(1, (int) ($ark['per_kind'] ?? 10));
        $cargo = self::cleanCargo((array) ($mine['cargo'] ?? []));
        $usedWeight = isset($mine['weight']) ? (int) $mine['weight'] : self::cargoWeight($cargo, $weights);
        $remaining = $maxWeight - $usedWeight;
        if ($remaining <= 0) {
            return true;
        }

        $allowedKinds = count($cargo) >= $maxKinds ? array_keys($cargo) : array_keys($weights);

        return ! array_any(
            $allowedKinds,
            static fn(string $k): bool => isset($weights[$k])
                && ($cargo[$k] ?? 0) < $perKind
                && $weights[$k] <= $remaining,
        );
    }

    /**
     * Computes the target crate manifest (`resource => total_units`) respecting
     * `weights`, `max_weight`, `max_kinds`, `per_kind`, and any kinds already
     * locked in `mine.cargo`.
     *
     * @param array<string,mixed> $ark
     *
     * @return array<string,int>
     */
    public static function targetBundle(array $ark): array
    {
        $weights = self::weights($ark);

        $maxWeight = max(1, (int) ($ark['max_weight'] ?? 80));
        $maxKinds = max(1, (int) ($ark['max_kinds'] ?? 3));
        $perKind = max(1, (int) ($ark['per_kind'] ?? 10));
        $mine = is_array($ark['mine'] ?? null) ? $ark['mine'] : [];
        $cargo = self::cleanCargo((array) ($mine['cargo'] ?? []));

        // Clean slate under the standard 80-weight table: 10 metal (50) +
        // 5 aluminum (20) + 5 carbon (10) = exact 80/80 weight (5 composite + 10 metal).
        if (
            $cargo === []
            && $maxKinds >= 3
            && $perKind >= 10
            && isset($weights['metal'], $weights['aluminum'], $weights['carbon'])
            && (10 * $weights['metal'] + 5 * $weights['aluminum'] + 5 * $weights['carbon']) === $maxWeight
        ) {
            return ['metal' => 10, 'aluminum' => 5, 'carbon' => 5];
        }

        // Preserve any already-locked kinds, then add highest-utility kinds up to max_kinds.
        $bundle = $cargo;
        $usedWeight = isset($mine['weight']) ? (int) $mine['weight'] : self::cargoWeight($cargo, $weights);
        $candidates = array_values(array_unique([...array_keys($cargo), ...self::PRIORITY_ORDER, ...array_keys($weights)]));

        $selected = array_keys($bundle);
        foreach ($candidates as $kind) {
            if (count($selected) >= $maxKinds) {
                break;
            }
            if (isset($weights[$kind]) && ! in_array($kind, $selected, true) && $weights[$kind] <= ($maxWeight - $usedWeight)) {
                $selected[] = $kind;
                $bundle[$kind] = 0;
            }
        }

        // Fill selected kinds: pack the primary structural kind first, then balance the remaining kinds.
        if (count($selected) === 3 && ($bundle[$selected[1]] ?? 0) === 0 && ($bundle[$selected[2]] ?? 0) === 0) {
            $primary = $selected[0];
            $pairWeight = $weights[$selected[1]] + $weights[$selected[2]];
            while (($bundle[$primary] ?? 0) < $perKind && ($usedWeight + $weights[$primary]) <= $maxWeight) {
                $after = $maxWeight - ($usedWeight + $weights[$primary]);
                $bundle[$primary] = ($bundle[$primary] ?? 0) + 1;
                $usedWeight += $weights[$primary];
                if ($pairWeight > 0 && $after > 0 && $after % $pairWeight === 0 && intdiv($after, $pairWeight) <= $perKind) {
                    break;
                }
            }
        }

        // Round-robin fill remaining capacity across selected kinds.
        $progressed = true;
        while ($progressed && $usedWeight < $maxWeight) {
            $progressed = false;
            foreach ($selected as $kind) {
                $w = $weights[$kind] ?? PHP_INT_MAX;
                if (($bundle[$kind] ?? 0) < $perKind && ($usedWeight + $w) <= $maxWeight) {
                    $bundle[$kind] = ($bundle[$kind] ?? 0) + 1;
                    $usedWeight += $w;
                    $progressed = true;
                }
            }
        }

        return array_filter($bundle, static fn(int $q): bool => $q > 0);
    }

    /**
     * Chooses this turn's Ark boarding, cargo-stocking, or `ark_pack` move, or
     * `null` when no Ark move is needed this turn.
     *
     * @param array<string,mixed>      $raw
     * @param array<string,mixed>|null $last          Previous recorded decision.
     * @param string                   $outcomeStatus Status of `$last` (`pending`, `applied`, `rejected`, or `''`).
     * @param bool                     $refused       True if the last Ark verb was recently refused by the engine.
     *
     * @return array{verb: string, args: array<string,mixed>, reason: string}|null
     */
    public static function turn(array $raw, ?array $last = null, string $outcomeStatus = '', bool $refused = false): ?array
    {
        if ($refused || ! self::boardingOpen($raw)) {
            return null;
        }

        $ark = (array) $raw['ark'];
        $mine = $ark['mine'] ?? null;
        if (! is_array($mine)) {
            return null;
        }

        $aboard = ! empty($mine['aboard']);
        $tick = (int) ($raw['tick'] ?? 0);
        $downed = (int) ($raw['downed_until'] ?? 0) > $tick || (isset($raw['hp']) && (float) $raw['hp'] <= 0);
        $urgent = isset($ark['seconds_left']) && (int) $ark['seconds_left'] <= self::URGENT_SECONDS;
        $weights = self::weights($ark);
        $inv = (array) ($raw['inventory'] ?? []);
        $inv['credits'] = (int) ($inv['credits'] ?? $raw['credits'] ?? 0);
        $lastVerb = (string) ($last['verb'] ?? '');
        $lastPending = in_array($outcomeStatus, ['', 'pending', 'queued'], true) && ! empty($last['queued_intent']);

        // 1. Not yet aboard: guarantee cabin survival first.
        if (! $aboard) {
            if ($lastVerb === 'ark_board' && ($lastPending || $outcomeStatus === '')) {
                return null;
            }
            if ($downed) {
                return [
                    'verb' => 'ark_board',
                    'args' => [],
                    'reason' => 'Apocalypse Ark boarding is open — reserve cabin and seal cargo',
                ];
            }
            if (self::cargoIneligible($ark)) {
                return [
                    'verb' => 'ark_board',
                    'args' => ['priority' => []],
                    'reason' => 'Apocalypse Ark boarding is open — reserve cabin (post-launch arrival; cargo crate ineligible)',
                ];
            }

            $bundle = self::targetBundle($ark);
            if ($urgent) {
                $heldKinds = array_values(array_filter(
                    array_keys($bundle),
                    static fn(string $k): bool => (int) ($inv[$k] ?? 0) > 0,
                ));

                return [
                    'verb' => 'ark_board',
                    'args' => $heldKinds === [] ? [] : ['priority' => $heldKinds],
                    'reason' => 'Apocalypse Ark deadline approaching — board and pack available priority cargo immediately',
                ];
            }

            $prio = self::nextPackPass($bundle, [], $inv, (int) ($ark['per_kind'] ?? 10));
            if ($prio !== null && $prio['complete_pass']) {
                return [
                    'verb' => 'ark_board',
                    'args' => ['priority' => $prio['priority']],
                    'reason' => 'Apocalypse Ark boarding is open — board and seal ' . implode(' + ', $prio['priority']),
                ];
            }

            return [
                'verb' => 'ark_board',
                'args' => ['priority' => []],
                'reason' => 'Apocalypse Ark boarding is open — reserve cabin now before stocking optimal 80-weight crate',
            ];
        }

        // 2. Aboard: fill the sealed crate to max_weight (80/80) when possible.
        if ($downed || self::crateComplete($ark)) {
            return null;
        }
        if (Ladder::inTransit($raw)) {
            return null;
        }

        $cargo = self::cleanCargo((array) ($mine['cargo'] ?? []));
        $bundle = self::targetBundle($ark);
        $perKind = max(1, (int) ($ark['per_kind'] ?? 10));
        $maxWeight = max(1, (int) ($ark['max_weight'] ?? 80));
        $usedWeight = isset($mine['weight']) ? (int) $mine['weight'] : self::cargoWeight($cargo, $weights);

        $pass = self::nextPackPass($bundle, $cargo, $inv, $perKind);
        if ($pass !== null && ($pass['complete_pass'] || $urgent)) {
            if ($lastVerb === 'ark_pack' && ($lastPending || $outcomeStatus === '')) {
                return null;
            }

            return [
                'verb' => 'ark_pack',
                'args' => ['priority' => $pass['priority']],
                'reason' => sprintf(
                    'Ark crate %d/%d weight — seal %s into carry-over cargo',
                    $usedWeight,
                    $maxWeight,
                    implode(' + ', $pass['priority']),
                ),
            ];
        }

        // Acquire missing units for the target crate when on Earth ground.
        $onEarthGround = ! ($raw['in_space'] ?? false)
            && (int) ($raw['altitude'] ?? 0) === 0
            && Ladder::atBody($raw) === null;
        if (! $onEarthGround) {
            return null;
        }

        foreach ($bundle as $kind => $targetQty) {
            $need = $targetQty - ($cargo[$kind] ?? 0);
            $held = (int) ($inv[$kind] ?? 0);
            if ($need <= 0 || $held >= $need) {
                continue;
            }
            $short = $need - $held;
            if (($buy = Ladder::affordableBuy($kind, $short, (int) $inv['credits'])) !== null) {
                return [
                    'verb' => $buy['verb'],
                    'args' => $buy['args'],
                    'reason' => "Ark crate ({$usedWeight}/{$maxWeight} wt) — buy {$buy['n']} {$kind} for sealed carry-over cargo",
                ];
            }
            if (($acq = Ladder::acquire($kind, $short, $raw, $inv)) !== null) {
                return [
                    'verb' => $acq['verb'],
                    'args' => $acq['args'],
                    'reason' => "Ark crate ({$usedWeight}/{$maxWeight} wt) — {$acq['why']}",
                ];
            }
            $protect = array_keys($bundle);
            if (($cash = Ladder::raiseCashStep($inv, Ladder::DEPOT_SAFE_LOT, $protect)) !== null) {
                return [
                    'verb' => $cash['verb'],
                    'args' => $cash['args'],
                    'reason' => "Ark crate ({$usedWeight}/{$maxWeight} wt) — {$cash['why']} ({$kind})",
                ];
            }
        }

        // If we hold at least one needed item even if unable to complete the full pass, pack what we have.
        if ($pass !== null && (! ($lastVerb === 'ark_pack' && ($lastPending || $outcomeStatus === '')))) {
            return [
                'verb' => 'ark_pack',
                'args' => ['priority' => $pass['priority']],
                'reason' => "Ark crate ({$usedWeight}/{$maxWeight} wt) — pack available " . implode(' + ', $pass['priority']),
            ];
        }

        return null;
    }

    /**
     * Determines the next `priority` list to send to `ark_pack` / `ark_board`.
     *
     * Any kind whose target equals `per_kind` (10) is packed in its own solo
     * pass first whenever all remaining units are held, so round-robin with
     * large inventories never stops at 7+7+8 (79/80) instead of 10+5+5 (80/80).
     *
     * @param array<string,int>   $bundle
     * @param array<string,int>   $cargo
     * @param array<string,mixed> $inv
     *
     * @return array{priority: list<string>, complete_pass: bool}|null
     */
    private static function nextPackPass(array $bundle, array $cargo, array $inv, int $perKind): ?array
    {
        $missing = [];
        foreach ($bundle as $kind => $want) {
            $left = $want - ($cargo[$kind] ?? 0);
            if ($left > 0) {
                $missing[$kind] = $left;
            }
        }
        if ($missing === []) {
            return null;
        }

        // Solo pass for a full `per_kind` slot (e.g. 10 metal) so round-robin cannot under-fill it.
        foreach ($missing as $kind => $left) {
            if (($bundle[$kind] ?? 0) >= $perKind && (int) ($inv[$kind] ?? 0) >= $left) {
                return ['priority' => [$kind], 'complete_pass' => true];
            }
        }

        // If every remaining kind is held in full, pack them together in one pass.
        $remainingKinds = array_keys($missing);
        $allHeld = array_all(
            $remainingKinds,
            static fn(string $k): bool => (int) ($inv[$k] ?? 0) >= $missing[$k],
        );
        if ($allHeld) {
            // Check whether holding surplus beyond $missing[$k] on multiple kinds would skew round-robin:
            // only true if two kinds want DIFFERENT remaining counts and inventory exceeds the smaller one.
            $distinctCounts = array_unique(array_values($missing));
            if (count($distinctCounts) === 1) {
                return ['priority' => $remainingKinds, 'complete_pass' => true];
            }
            // Different remaining counts: pack the largest-need kind solo if its inventory is >= its target.
            arsort($missing);
            $top = (string) array_key_first($missing);
            if (($bundle[$top] ?? 0) >= $perKind) {
                return ['priority' => [$top], 'complete_pass' => true];
            }

            return ['priority' => $remainingKinds, 'complete_pass' => true];
        }

        $anyHeld = array_values(array_filter(
            $remainingKinds,
            static fn(string $k): bool => (int) ($inv[$k] ?? 0) > 0,
        ));

        return $anyHeld === [] ? null : ['priority' => $anyHeld, 'complete_pass' => false];
    }

    /**
     * @param array<string,mixed> $cargo
     *
     * @return array<string,int>
     */
    private static function cleanCargo(array $cargo): array
    {
        $out = [];
        foreach ($cargo as $k => $v) {
            if (is_string($k) && $k !== '' && (int) $v > 0) {
                $out[$k] = (int) $v;
            }
        }

        return $out;
    }

    /**
     * @param array<string,int> $cargo
     * @param array<string,int> $weights
     */
    private static function cargoWeight(array $cargo, array $weights): int
    {
        $total = 0;
        foreach ($cargo as $k => $qty) {
            $total += $qty * ($weights[$k] ?? 0);
        }

        return $total;
    }
}
