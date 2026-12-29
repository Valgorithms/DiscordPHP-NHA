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

use NHA\NHA;
use NHA\Parts\AgentObservation;
use NHA\StateStore;
use React\Promise\PromiseInterface;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Runs one observe → decide → act cycle for an agent: fetch the world, ask the
 * {@see AgentBrain}, and queue the chosen intent via {@see NHA::intentWithToken()}.
 *
 * A queued intent is only that — queued. This class records the `queued_intent`
 * id (via {@see StateStore::recordDecision()}) so the outcome can be polled
 * later; it never claims the action succeeded.
 *
 * Implements the agent loop described in the NHA agent guide.
 *
 * @link https://nha.recluse.lol/AGENTS.md Agent API reference (observe → decide → act loop)
 *
 * @since 3.0.0
 */
final class AutoPlayer
{
    /** Re-pull `GET /rules` at most this often (seconds) so sets invented mid-run enter the known list. */
    private const RULES_TTL = 90;

    /** Re-pull `GET /agent/{id}` at most this often (seconds) when no queued intent settled in between. */
    private const PROFILE_TTL = 60.0;

    /**
     * Known recipes that stay worth repeating — infrastructure intermediates,
     * not research. These are never blocked by the "already tried / world-known"
     * guardrail, because you re-craft them every time you want to build.
     *
     * @var array<string, true>
     *
     * @since 3.1.7
     */
    private const PRODUCTION_COMBINES = [
        'aluminium+carbon' => true, // → composite, the `construct` gate
        'aluminum+carbon' => true,  // US spelling of the same
    ];

    /**
     * Refined inputs a tower / vehicle needs, each mapped to the amount to keep
     * in reserve. A research `combine` may consume one of these — but only the
     * surplus above its reserve; if spending it would leave the agent below the
     * reserve the combine is refused and it goes back to buying / building.
     * (`aluminium+carbon → composite` is exempt, via {@see self::PRODUCTION_COMBINES}.)
     *
     * @var array<string, int>
     *
     * @since 3.1.16
     */
    private const BUILD_MATERIAL_RESERVE = [
        'metal' => 8,   // a tower's `size`
        'composite' => 2,
        'aluminum' => 4,
        'aluminium' => 4,
        'carbon' => 4,
        'alloy' => 4,
        'steel' => 4,
        'titanium' => 4,
        'superalloy' => 4,
        // Flight kit + drive-chain items — a loop-break / research `combine`
        // must never eat these (a forced `combine advanced_motor+coal` /
        // `algae+ion_thruster` throws away a hard-won propulsion part).
        'ion_thruster' => 1,
        'heat_shield' => 1,
        'acid_skin' => 1,
        'cryo_fuel' => 1,
        'helium3' => 1,
        'hydrogen' => 1,
        'landing_gear' => 1,
        'fuel_tank' => 1,
        'motor' => 2,
        'rocket_engine' => 1,
        'advanced_motor' => 1,
        'engine' => 2,
    ];

    /**
     * `build{part:X}` values the engine has already answered with
     * `"unknown part X"`. The gear-up rotation skips these and
     * {@see self::step()} rewrites a model `build` that names one.
     */
    private const DEAD_BUILD_PARTS = ['thruster', 'ion_thruster', 'chassis', 'hull', 'rotor', 'airframe', 'wheels', 'body', 'motor', 'turbine'];

    /**
     * Survival gear a research / loop-break `combine` must never eat — a forced
     * `combine slug+stimpack` throws away the weapon ammo and the medicine that
     * keep the agent alive through the next ambush. The ladder's own
     * {@see Ladder::speculativeCombine()} already filters these; this list
     * guards {@see self::loopBreakDecision()}'s research pass, which does not.
     */
    private const COMBAT_KIT = [
        'slug', 'stimpack', 'kinetic_gun', 'energy_cell', 'energy_weapon',
        'bomb', 'medkit', 'salve', 'antidote', 'tincture',
    ];

    /**
     * Finished flight consumables — a `combine` that eats one is always a
     * mistake (`cryo_fuel` is the transfer fuel, the shields are one-shot EDL
     * gear), so the guardrail blocks any combine naming one as an ingredient.
     * `helium3` joined in 3.27.0: it is the outer system's transfer fuel, mined
     * six a turn on the Moon ({@see ReachRun}). The ion_thruster it could be
     * crafted into is sold at the depot.
     */
    private const FLIGHT_CONSUMABLES = [
        'cryo_fuel', 'hydrogen', 'heat_shield', 'acid_skin', 'helium3',
        // The outer bodies' entry gear, and the gate crates (3.22.0). The live
        // thermal_core cost a trip to Mars and is the one thing Triton asks
        // for; a research combine must never eat it.
        'thermal_core', 'warp_container',
    ];

    /**
     * `a+b => true` for every combine set the world has already invented, from
     * `GET /rules`, plus any set this loop has since seen a `combine` APPLY for.
     * Refreshed every {@see self::RULES_TTL}s — the codex only grows, so a stale
     * entry is never wrong, but a missing fresh one makes the brain re-try a set
     * that now mints nothing.
     *
     * @var array<string, bool>|null
     */
    private ?array $knownCombines = null;

    /**
     * Plain-words recipes from the codex (`/rules` `recipes[].needs`), item →
     * text. Refreshed with {@see knownCombines()}.
     *
     * @var array<string,string>
     */
    private array $recipeNeeds = [];

    /** `microtime(true)` of the last successful `GET /rules`, for the TTL above. */
    private float $knownFetchedAt = 0.0;

    /**
     * In-memory cache of `GET /agent/{id}` per agent (`agent_id => ['profile' => object, 'at' => float]`),
     * refreshed whenever a queued intent is being settled or {@see PROFILE_TTL} elapses.
     *
     * @var array<int, array{profile: object, at: float}>
     */
    private array $profileCache = [];

    /**
     * @param NHA          $nha     The NHA client used to observe and submit intents.
     * @param AgentBrain   $brain   Turns an observation into a `{verb, args, reason}` decision.
     * @param StateStore   $state   Durable store; also attached to `$nha` here so a standalone
     *                              player still records position on every observe.
     * @param Planner|null $planner Sets the goal the turns work toward; without one the turns
     *                              run as before, one verb at a time with no plan.
     */
    public function __construct(
        private readonly NHA $nha,
        private readonly AgentBrain $brain,
        private readonly StateStore $state,
        private readonly ?Planner $planner = null,
    ) {
        // Make the observe() → position write self-sufficient even when this
        // player is used without a Commands layer wiring the store.
        $this->nha->setStateStore($state);
    }

    /**
     * How much of a build material to keep untouchable: the static
     * {@see BUILD_MATERIAL_RESERVE} floor, raised to whatever the live ship
     * bill still needs ({@see Ladder::shipMaterialPlan()}). So a research /
     * loop-break `combine` will not eat aluminium the agent is about to turn
     * into `composite`, or metal earmarked for the next part — and the reserve
     * drops back once those parts are built.
     *
     * @param array<string,mixed>    $raw  the observation array
     * @param array<string,int>|null $bill precomputed {@see Ladder::shipMaterialPlan()} to avoid recomputing in loops
     */
    private function reserveFor(string $res, array $raw, ?array $bill = null): int
    {
        $key = strtolower($res);
        $base = self::BUILD_MATERIAL_RESERVE[$key] ?? 0;
        $bill ??= Ladder::shipMaterialPlan($raw);

        return max($base, (int) ($bill[$key] ?? 0));
    }

    /**
     * Fetches `GET /agent/{id}` or returns the cached profile when no queued
     * intent needs settling and {@see PROFILE_TTL} has not elapsed.
     *
     * @return PromiseInterface<object|null>
     */
    private function agentProfile(int $agent_id, bool $forceRefresh): PromiseInterface
    {
        $cached = $this->profileCache[$agent_id] ?? null;
        if (! $forceRefresh && $cached !== null && (microtime(true) - $cached['at']) < self::PROFILE_TTL) {
            return resolve($cached['profile']);
        }

        return $this->nha->agents->getAgentInfo($agent_id)->then(
            function ($p) use ($agent_id): ?object {
                if (is_object($p)) {
                    $this->profileCache[$agent_id] = ['profile' => $p, 'at' => microtime(true)];
                }

                return is_object($p) ? $p : null;
            },
            fn(): ?object => ($this->profileCache[$agent_id]['profile'] ?? null),
        );
    }

    /**
     * The set of already-invented `combine` signatures (`"herb+wood"`, …), so
     * the brain does not waste turns re-submitting a set that mints nothing.
     * Resolves to `[]` when the codex cannot be read.
     *
     * @return PromiseInterface<array<string, bool>>
     */
    private function knownCombines(): PromiseInterface
    {
        if ($this->knownCombines !== null && (microtime(true) - $this->knownFetchedAt) < self::RULES_TTL) {
            return resolve($this->knownCombines);
        }

        return $this->nha->world->getRules()->then(
            function ($rules): array {
                // Keep anything already merged from an APPLY this run — the codex
                // only grows, so a union can never be wrong.
                $sigs = $this->knownCombines ?? [];
                foreach ((array) ($rules['dynamic'] ?? []) as $entry) {
                    $entry = (array) $entry;
                    $sig = self::signatureFromList((string) ($entry['sig'] ?? ''));
                    if ($sig !== '') {
                        $sigs[$sig] = true;
                    }
                }
                // The codex also states every recipe in plain words (`needs`),
                // and this fetch used to throw that away. It is the only source
                // for how to make the gear a destination demands — thermal_core
                // is "a battery + mars_ice + a NON-magnetic metal", which no
                // constant in this repo carries and which the model needs in
                // order to plan its way to a body it cannot yet reach.
                foreach ((array) ($rules['recipes'] ?? []) as $recipe) {
                    $recipe = (array) $recipe;
                    $item = (string) ($recipe['item'] ?? '');
                    $needs = trim((string) ($recipe['needs'] ?? ''));
                    if ($item !== '' && $needs !== '') {
                        $this->recipeNeeds[$item] = $needs;
                    }
                }

                $this->knownFetchedAt = microtime(true);

                return $this->knownCombines = $sigs;
            },
            fn(): array => $this->knownCombines ?? ($this->knownCombines = []),
        );
    }

    /**
     * The canonical signature for a `combine` — its ingredient keys, trimmed,
     * de-duplicated and sorted, joined with `+` (`{iron:1, wood:2}` → `iron+wood`).
     * The world resolves a combine on the SET of tags, so amounts and order do
     * not matter. Returns `''` when there are no ingredients.
     *
     * @param array<string, mixed> $args
     */
    public static function combineSignature(array $args): string
    {
        $ingredients = array_keys((array) ($args['ingredients'] ?? []));

        return self::signatureFromList(implode(',', $ingredients));
    }

    /**
     * A real idle decision. NHA has no `wait` verb (it rejects as
     * `"unknown verb"`); {@see Ladder::noop()} returns the designed no-op
     * (`deposit` of one unit already held). Shaped as a decision array with a
     * `reason` for {@see StateStore::recordDecision()}.
     *
     * @param array<string,mixed> $raw
     *
     * @return array{verb: string, args: array<string,mixed>, reason: string}
     */
    /**
     * Rebuilds in a row that may end with an unusable hull before the agent
     * stops trying and spends its turns on work that is not gated on flying
     * ({@see endgameDecision()}). Three is enough for a genuine recipe drift to
     * be corrected by the ladder and not so many that a broken target bundle
     * costs an evening.
     *
     * @since 3.8.0
     */
    public const REBUILD_GENERATION_CAP = 3;

    /**
     * Turns of genuine deadlock in the depart band before `distress` is spent.
     *
     * Generous on purpose. A shut transfer window is a legitimate wait of a
     * couple of hundred ticks and must never be mistaken for being stranded —
     * only a tank that cannot make the burn counts, and `distress` costs HP and
     * jettisons the body haul. This is the last resort, not the fallback.
     *
     * @since 3.10.0
     */
    public const HOME_HOLD_STRAND = 40;

    /**
     * Slack on top of a hold's own window estimate before the hold is judged
     * to have failed. Covers what a legitimate hold does besides waiting —
     * elevator bounces to stay in the depart band, topping up fuel, crafting a
     * shield. Not a game-balance figure: it is how long we are willing to be
     * wrong about a wait before letting the model look at it.
     *
     * @since 3.14.0
     */
    public const HOLD_GRACE_TICKS = 300;

    /**
     * A step that actually CHANGES something when a decision has been blocked
     * for want of credits or materials.
     *
     * Both combine gates used to fall back to {@see idle()} — which is a no-op,
     * so the block re-fired every turn with the same reason. Live: *"a novel
     * filing costs 50 and the purse holds 43 — earn it first"* repeated
     * indefinitely while the agent sat on **593 iron**, one sale away from
     * clearing the gap. A guard that says "earn it first" has to earn it.
     *
     * Order: sell a genuine surplus (never the stockpile — {@see
     * Ladder::protectedLines()}), else whatever the ladder would do that is not
     * the blocked verb itself, else idle as a true last resort.
     *
     * Every gate that refuses a verb routes through here. A gate that blocks a
     * decision and then idles has simply moved the spin: the observation is
     * unchanged, so the same decision arrives next turn and is blocked again.
     * The whole point of refusing early is to spend the turn on the thing that
     * unblocks it.
     *
     * @param array<string,mixed> $rawObs
     * @param array<string,int>   $inv
     * @param array<string,bool>  $known
     * @param list<string>        $tried
     * @param list<string>        $skip
     *
     * @return array{verb: string, args: array<string,mixed>, reason: string}
     *
     * @since 3.9.5
     */
    private function earnStep(array $rawObs, array $inv, string $lead, array $tried, array $known, string $stance, array $skip, array $boardWants, string $blockedVerb): array
    {
        // Sell only when actually short of money. This used to sell first,
        // unconditionally — with 439,968 credits in the bank it dumped a lot of
        // iron / silicon / copper at the depot's half price on nearly every
        // vetoed turn (233 sales in 8 hours), each one reading "no credits to
        // buy with". A blocked verb is a reason to do something else, not a
        // reason to liquidate.
        $credits = (int) ($inv['credits'] ?? $rawObs['credits'] ?? 0);
        if ($credits < Ladder::CREDIT_FLOOR
            && ($cash = Ladder::raiseCashStep($inv, Ladder::DEPOT_SAFE_LOT, Ladder::protectedLines($boardWants, null, $inv))) !== null
        ) {
            return ['verb' => (string) $cash['verb'], 'args' => (array) $cash['args'], 'reason' => $lead . ' — ' . (string) $cash['why']];
        }
        $step = Ladder::suggestion($rawObs, $tried, $known, false, $stance, $skip);
        if ($step !== null && (string) ($step['verb'] ?? '') !== $blockedVerb) {
            return ['verb' => (string) $step['verb'], 'args' => (array) ($step['args'] ?? []), 'reason' => $lead . ' — ' . (string) ($step['why'] ?? 'do something else')];
        }

        return self::idle($rawObs, $lead . ' — and nothing to sell or work this turn');
    }

    private static function idle(array $raw, string $reason): array
    {
        $n = Ladder::noop($raw, $reason);

        return ['verb' => $n['verb'], 'args' => $n['args'], 'reason' => $reason];
    }

    /**
     * The engine's recent refusals of this agent's intents, newest first, one
     * per distinct (verb, reason) — read from the profile feed that is already
     * fetched every turn.
     *
     * The model needs these to persist. A rejection shown only as "last turn"
     * is gone the moment one ordinary turn applies in between, and that is how
     * a gate's cargo refusal was re-learned every cycle for days.
     *
     * @return list<array{verb:string,result:string,ago:int}>
     *
     * @since 3.14.0
     */
    private static function recentRejections(mixed $profile, int $tick, int $limit): array
    {
        $rows = is_object($profile) ? (array) ($profile->recent ?? []) : (array) (((array) $profile)['recent'] ?? []);
        $out = [];
        $seen = [];
        foreach ($rows as $e) {
            $e = (array) $e;
            $d = (array) ($e['data'] ?? []);
            if (($d['status'] ?? '') !== 'rejected') {
                continue;
            }
            $verb = (string) ($d['verb'] ?? '');
            $result = trim((string) ($d['result'] ?? ''));
            // Numbers out of the key: the same gate refusal quotes a fresh unit
            // count every time (3,503,740 … 3,504,488), and two copies of one
            // lesson crowd out a different one.
            $key = $verb . '|' . (string) preg_replace('/\d+/', '#', mb_substr($result, 0, 80));
            if ($verb === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['verb' => $verb, 'result' => mb_substr($result, 0, 240), 'ago' => max(0, $tick - (int) ($e['tick'] ?? $tick))];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Arrival gear a destination with work left demands and the agent does not
     * hold — the things it would have to make to get anywhere new.
     *
     * @param array<string,mixed> $raw
     * @param list<string>        $colonyDone
     *
     * @return list<string>
     *
     * @since 3.14.0
     */
    private static function gearGaps(array $raw, array $colonyDone): array
    {
        $inv = (array) ($raw['inventory'] ?? []);
        $gaps = [];
        foreach (Bodies::all($raw) as $body => $b) {
            if (in_array($body, $colonyDone, true)) {
                continue;
            }
            foreach ($b['needs_in_hold'] as $item) {
                if ((int) ($inv[$item] ?? 0) < 1) {
                    $gaps[$item] = true;
                }
            }
        }

        return array_keys($gaps);
    }

    /**
     * The codex's own plain-words recipe for each item, plus one level of the
     * sub-recipes those name — `thermal_core` says "a battery + mars_ice + …",
     * and a model that cannot make a battery cannot use that answer.
     *
     * @param list<string> $items
     *
     * @return array<string,string> item → recipe text
     *
     * @since 3.14.0
     */
    private function recipesFor(array $items): array
    {
        $out = [];
        $second = [];
        foreach ($items as $item) {
            if (! isset($this->recipeNeeds[$item])) {
                continue;
            }
            $out[$item] = $this->recipeNeeds[$item];
            foreach (array_keys($this->recipeNeeds) as $other) {
                if (! isset($out[$other]) && $other !== $item
                    && preg_match('/\b' . preg_quote((string) $other, '/') . '\b/i', $this->recipeNeeds[$item])
                ) {
                    $second[$other] = $this->recipeNeeds[$other];
                }
            }
        }

        return array_slice($out + $second, 0, 6, true);
    }

    /** Normalises a comma-separated ingredient list to the sorted `a+b` signature. */
    private static function signatureFromList(string $csv): string
    {
        $tokens = array_values(array_unique(array_filter(array_map('trim', explode(',', $csv)), 'strlen')));
        sort($tokens);

        return implode('+', $tokens);
    }

    /**
     * Whether a rejected-intent message reads as "you didn't have the
     * ingredients" rather than "this set makes nothing" — the former is
     * transient and must not blacklist the recipe.
     */
    private static function looksLikeStockShortage(string $result): bool
    {
        $result = strtolower($result);
        $needles = ['not enough', 'insufficient', "don't have", 'do not have', 'need ', 'needs ', 'requires ', 'missing', 'out of stock', 'too few'];

        return array_any($needles, str_contains($result, ?));
    }

    /** Verbs that only reposition the agent — a window full of these is "going nowhere". */
    private const TRAVERSAL_VERBS = ['move', 'ride', 'land', 'launch', 'wait'];

    /**
     * Verbs that actually move the score / codex forward — a build, an assembly,
     * a research combine, passive-income deploy, a co-op invest, a contract. A
     * window with none of these is churn no matter how "busy" it looks: `mine`
     * and `sell` are work, but `mine → sell → mine → sell` forever is not
     * progress. {@see detectLoop()} flags a long stretch with zero of these.
     */
    private const ADVANCING_VERBS = [
        'construct', 'finalize', 'combine', 'build', 'deploy', 'invest', 'fulfill',
        'plant', 'ally', 'accept_ally', 'attack', 'heal', 'distress', 'unlock',
        'ark_board', 'ark_pack',
    ];

    /**
     * Verbs that move the agent between the ground and orbit / another body — an
     * "elevator trip". Each one has a real cost (fuel, a wasted turn, leaving
     * behind local work), so the agent should not take two in quick succession.
     *
     * @see self::TRANSIT_DWELL_TICKS
     */
    private const TRANSIT_VERBS = ['ride', 'launch', 'land', 'land_moon', 'land_body', 'depart', 'dock'];

    /**
     * Minimum turns to spend working a location after arriving before the brain
     * is allowed to leave it again (via `launch` / `ride` up / `depart`). Coming
     * home (`land`) is always allowed — that ends a bounce, it does not start one.
     */
    private const TRANSIT_DWELL_TICKS = 8;

    /**
     * Whether the agent is currently docked to an asteroid.
     *
     * The observation does NOT carry a `docked` flag — `GET /observe` has no
     * such key, which is why `Ladder`'s `$raw['docked']` mining rungs never
     * fire and an orbital hold degrades into a `deposit` no-op. The only
     * report of the state is the `dock` intent's own result text, so read it
     * back off the world profile's recent-intent list: an applied `dock` with
     * nothing that moves the agent after it means we are still attached.
     *
     * @param list<mixed> $worldRecent `$pre['profile']->recent`, oldest first.
     *
     * @since 3.5.2
     */
    public static function dockedToAsteroid(array $worldRecent): bool
    {
        foreach (array_reverse($worldRecent) as $e) {
            $d = (array) (((array) $e)['data'] ?? []);
            $verb = (string) ($d['verb'] ?? '');
            // Anything that relocates the agent breaks the dock.
            if (in_array($verb, ['move', 'ride', 'depart', 'land', 'land_body', 'land_moon', 'launch', 'undock'], true)) {
                return false;
            }
            if ('dock' === $verb && 'applied' === (string) ($d['status'] ?? '')
                && 1 === preg_match('/docked to asteroid/i', (string) ($d['result'] ?? ''))
            ) {
                return true;
            }
        }

        return false;
    }
    /**
     * Looks at the recent decision history for an infinite loop:
     *  - a `land` / `launch` run that is NOT changing altitude (stuck, e.g. on
     *    a structure `land` cannot get past),
     *  - one exact action dominating the window,
     *  - a short 2-4 move pattern repeated three times,
     *  - the same `move` target chosen three or more times,
     *  - nothing but traversal for most of the window — no `chop` / `mine` /
     *    `combine` / `sell` / `construct` progress.
     *
     * `land` / `launch` are excluded from the last four checks (a real descent
     * repeats them for many turns) but caught by the first, which uses the
     * recorded altitude to tell a stuck agent from one that is still moving.
     *
     * Returns a short description, or `null` when the play looks varied enough.
     *
     * @param list<array{verb: string, args: array, tick: ?int, alt: ?int}> $recent Oldest first.
     */
    public static function detectLoop(array $recent): ?string
    {
        // Stuck climb / descent: the last 4+ decisions are all `land` (or all
        // `launch`) and the altitude has barely moved across them.
        $tailVerbs = array_map(static fn($r): string => (string) ($r['verb'] ?? ''), array_slice($recent, -5));
        foreach (['land', 'launch'] as $climbVerb) {
            $run = array_filter(array_slice($recent, -5), static fn($r): bool => (string) ($r['verb'] ?? '') === $climbVerb);
            if (count($run) >= 4) {
                $alts = array_values(array_filter(array_map(static fn($r) => $r['alt'] ?? null, $run), 'is_int'));
                if (count($alts) >= 2 && abs($alts[0] - end($alts)) <= 3) {
                    return "stuck {$climbVerb} at altitude " . end($alts);
                }
                if ($alts === [] && count(array_unique($tailVerbs)) === 1) {
                    return "stuck {$climbVerb} (no altitude change)";
                }
            }
        }

        $fingerprints = [];
        $verbs = [];
        $moveTargets = [];
        foreach ($recent as $r) {
            $verb = (string) ($r['verb'] ?? '');
            // Excluded from the pattern checks below — a genuine descent repeats
            // `land` for many turns; the altitude check above handles a stuck one.
            if ($verb === '' || $verb === 'land' || $verb === 'launch') {
                continue;
            }
            $args = (array) ($r['args'] ?? []);
            ksort($args);
            $fingerprints[] = $verb . ($args === [] ? '' : ':' . json_encode($args));
            $verbs[] = $verb;
            if ($verb === 'move' && isset($args['x'], $args['y'])) {
                $moveTargets[] = $args['x'] . ',' . $args['y'];
            }
        }

        $n = count($fingerprints);
        if ($n < 6) {
            return null;
        }

        // One exact action dominates the window.
        $counts = array_count_values($fingerprints);
        arsort($counts);
        $top = (string) array_key_first($counts);
        if ($counts[$top] >= max(4, (int) ceil($n * 0.55))) {
            return 'repeating ' . explode(':', $top)[0];
        }

        // The tail is a 2-4 move pattern repeated three times over.
        for ($p = 2; $p <= 4; $p++) {
            if ($n < $p * 3) {
                continue;
            }
            $tail = array_slice($fingerprints, -$p * 3);
            $unit = array_slice($tail, 0, $p);
            if (array_slice($tail, $p, $p) === $unit && array_slice($tail, $p * 2, $p) === $unit) {
                return $p . '-move cycle: ' . implode(' → ', array_map(static fn($s): string => explode(':', $s)[0], $unit));
            }
        }

        // The same cell targeted again and again — walking to one spot on repeat.
        $targetCounts = array_count_values($moveTargets);
        arsort($targetCounts);
        if ($targetCounts !== [] && reset($targetCounts) >= 3) {
            return 'move loop to (' . (string) array_key_first($targetCounts) . ')';
        }

        // Nothing productive in the last 8 turns — only repositioning.
        $window = array_slice($verbs, -8);
        $traversal = count(array_filter($window, static fn(string $v): bool => in_array($v, self::TRAVERSAL_VERBS, true)));
        if (count($window) >= 8 && $traversal >= 6) {
            return 'no productive action for ' . $traversal . '/' . count($window) . ' turns';
        }

        // Churn: a long run of only gathering / trading / repositioning with
        // nothing that advances the score. Two "productive" verbs alternating
        // forever (`mine ↔ sell`, `buy ↔ sell`) slip past every check above —
        // each keeps the window "productive" and neither exact fingerprint
        // dominates — but the agent is going nowhere.
        //
        // `combine` is normally an advancing verb, but a window whose ONLY
        // advancing action is one repeated `combine` set is still churn — the
        // classic case being "buy carbon → combine aluminium+carbon → sell,
        // forever" with no `construct`. So a single distinct combine set does
        // not count; two or more (genuine research) does.
        $tail = array_slice($recent, -12);
        if (count($tail) >= 10) {
            $advancing = 0;
            $combineSigs = [];
            $windowVerbs = [];
            foreach ($tail as $r) {
                $v = (string) ($r['verb'] ?? '');
                if ($v === '' || $v === 'land' || $v === 'launch') {
                    continue;
                }
                $windowVerbs[] = $v;
                if ($v === 'combine') {
                    $ing = array_keys((array) (($r['args'] ?? [])['ingredients'] ?? []));
                    sort($ing);
                    $combineSigs[implode('+', $ing)] = true;
                } elseif (in_array($v, self::ADVANCING_VERBS, true)) {
                    $advancing++;
                }
            }
            if (count($combineSigs) >= 2) {
                $advancing += count($combineSigs);
            }

            if ($advancing === 0 && count($windowVerbs) >= 10) {
                $trade = count(array_filter($windowVerbs, static fn(string $v): bool => $v === 'buy' || $v === 'sell'));
                $distinct = array_values(array_unique($windowVerbs));
                if ($trade >= 4 && in_array('buy', $windowVerbs, true) && in_array('sell', $windowVerbs, true)) {
                    return 'buy/sell churn — trading in circles, nothing built (' . count($windowVerbs) . ' turns)';
                }
                if (count($distinct) <= 5) {
                    return count($distinct) <= 2
                        ? 'churn: ' . implode('/', $distinct) . ' on repeat, no progress'
                        : 'no advancing action for ' . count($windowVerbs) . ' turns';
                }
            }
        }

        // Two verbs (args stripped) own the whole window and neither is a real
        // step toward a ship / the Accord — `construct ↔ move` spire-spam, a
        // `combine ↔ move` fixation, etc. The churn check above misses these
        // because `construct`/`combine` count as "advancing".
        if ($n >= 8) {
            $vcounts = array_count_values($verbs);
            arsort($vcounts);
            $top2 = array_sum(array_slice(array_values($vcounts), 0, 2));
            $forward = ['finalize', 'depart', 'deploy', 'invest', 'build', 'land_moon', 'land_body', 'dock'];
            if ($top2 >= (int) ceil($n * 0.85) && ! array_intersect($verbs, $forward)) {
                return 'spinning on ' . implode('/', array_slice(array_keys($vcounts), 0, 2)) . ' — no step toward the goal';
            }
        }

        return null;
    }

    /**
     * This turn's bookkeeping hints (`_colony_done`, `_fuel_goal`,
     * `_board_wants`, `_combine_lore`), per agent. {@see step()} injects them
     * into its view of the world; the fallback and loop-break paths rebuilt a
     * BARE view from the observation and handed that to the ladder instead.
     * Without `_colony_done` the ladder believed there was still somewhere to
     * fly, so "gear up a flyer" won — and the no-second-hull guard, whose own
     * fallback came back as another `build`, let the model's ship-building
     * through. The loop-break path alone ran 279 times in 8 hours.
     *
     * @var array<int,array<string,mixed>>
     */
    private array $turnHints = [];

    /** A bare view of the world, with this turn's hints merged back in. */
    private function withHints(AgentObservation $observation): array
    {
        return $observation->toArray() + ($this->turnHints[$observation->agentId] ?? []);
    }

    /**
     * The last turn's record, per agent: who picked the verb, what the model
     * had asked for when that was not it, and how long the model took.
     *
     * @var array<int,array<string,mixed>>
     */
    private array $lastTurn = [];

    /**
     * A line about the plan (adopted, a step done, finished) waiting to ride
     * on the next status line, per agent. The planner answers between turns,
     * after the turn that asked it has already reported.
     *
     * @var array<int,string>
     */
    private array $planNews = [];

    /**
     * This turn's supply-run move ({@see SupplyRun}), or null to play the turn
     * as usual: no run needed, the run stood down, or nothing it can do now.
     *
     * A refusal of the run's own last move that shedding cannot fix (no
     * landing gear, too little Δv, a closed route) stands the run down for
     * {@see StateStore::supplyRunPaused()}'s window instead of resubmitting
     * it. A refusal for uncrated cargo is the one the run answers itself: it
     * sheds and goes again.
     *
     * @param array<string,mixed>      $raw
     * @param list<string>             $colonyDone
     * @param array<string,mixed>|null $last       Last turn's recorded decision.
     * @param array<string,mixed>      $pre        This turn's prefetch (for last turn's outcome).
     *
     * @return array{verb: string, args: array<string,mixed>, reason: string, need: array{item: string, resource: string, body: string}}|null
     *
     * @since 3.20.0
     */
    private function supplyTurn(int $agent_id, array $raw, array $colonyDone, int $tick, ?array $last, array $pre): ?array
    {
        if ($this->state->supplyRunPaused($agent_id, $tick)) {
            return null;
        }
        // Unfounded, or founded with a line only someone on site can fill
        // (3.27.3: live, Triton's thermal_core was gone and, Triton being
        // founded by then, nothing remade it; the agent held for a week).
        $wanted = array_values(array_unique(array_merge($this->state->unfounded($agent_id), $this->state->presenceNeeded($agent_id))));
        $need = SupplyRun::need($raw, $colonyDone, $wanted);
        if ($need === null) {
            return null;
        }

        $cargoRefused = false;
        $oc = (array) ($pre['outcome'] ?? []);
        if (($last['source'] ?? '') === 'supply' && ($oc['status'] ?? '') === 'rejected') {
            $why = (string) ($oc['result'] ?? '');
            if (str_contains($why, 'warp_container') || str_contains($why, 'stasis crate')) {
                $cargoRefused = true;
            } else {
                $this->state->pauseSupplyRun($agent_id, $tick, $why);

                return null;
            }
        }

        $move = SupplyRun::step($raw, $need, $cargoRefused);

        return $move === null ? null : [
            'verb' => $move['verb'],
            'args' => $move['args'],
            'reason' => "supply run — the {$need['item']} for the outer bodies needs {$need['resource']} from {$need['body']}: {$move['why']}",
            'need' => $need,
        ];
    }

    /**
     * This turn's reach-run move ({@see ReachRun}), or null to play the turn as
     * usual: no body needs one, the run stood down, or nothing it can do now.
     *
     * A refusal of the run's own last move stands it down for the supply
     * run's window, except a move it simply makes again
     * ({@see ReachRun::RETRY_VERBS}): a Moon landing that missed its tick, or
     * a ride from the wrong cell.
     *
     * @param array<string,mixed>      $raw
     * @param list<string>             $colonyDone
     * @param array<string,mixed>|null $last       Last turn's recorded decision.
     * @param array<string,mixed>      $pre        This turn's prefetch (for last turn's outcome).
     *
     * @return array{verb: string, args: array<string,mixed>, why: string, reason: string, then?: array{verb: string, args: array<string,mixed>}}|null
     *
     * @since 3.27.0
     */
    private function reachTurn(int $agent_id, array $raw, array $colonyDone, int $tick, ?array $last, array $pre): ?array
    {
        if ($this->state->reachRunPaused($agent_id, $tick)) {
            return null;
        }
        $oc = (array) ($pre['outcome'] ?? []);
        if (($last['source'] ?? '') === 'reach' && ($oc['status'] ?? '') === 'rejected'
            && ! in_array((string) ($last['verb'] ?? ''), ReachRun::RETRY_VERBS, true)
        ) {
            $this->state->pauseReachRun($agent_id, $tick, (string) ($oc['result'] ?? ''));

            return null;
        }
        // Unfounded, or founded with a body-resource line only someone on
        // site can fill (3.27.1: Triton, laid by another agent who capped out).
        $wanted = array_values(array_unique(array_merge($this->state->unfounded($agent_id), $this->state->presenceNeeded($agent_id))));
        $move = ReachRun::turn($raw, $colonyDone, $wanted, ReachRun::landed($last, $oc));

        return $move === null ? null : $move + ['reason' => "reach run — {$move['why']}"];
    }

    /**
     * Un-parks every out-of-reach body whose live Δv the engine now says some
     * ship can make, and says so — or null when nothing changed.
     *
     * Triton was parked at Δv 320, past the 300 no hull on any load can reach.
     * That is a number in the engine's table, and a balance fix would lower
     * it. Without this the park is permanent: the agent would sit out the fix
     * holding the very thermal_core the trip needs.
     *
     * @param array<string,mixed> $raw
     *
     * @since 3.22.0
     */
    private function reopenReach(int $agent_id, array $raw): ?string
    {
        $bodies = Bodies::all($raw);
        $back = [];
        foreach ($this->state->outOfReachNeeds($agent_id) as $body => $was) {
            $now = (int) (($bodies[$body] ?? [])['dv_need'] ?? 0);
            if ($now > 0 && $now < GameData::DV_CEILING) {
                $this->state->clearOutOfReach($agent_id, $body);
                $this->state->clearCapability($agent_id, "depart:{$body}");
                $back[] = "{$body} (Δv {$now}" . ($was > 0 ? ", was {$was}" : '') . ')';
            }
        }

        return $back === [] ? null : '🔭 back in reach: ' . implode(', ', $back);
    }

    /**
     * Ticks off every plan step the observation already shows done
     * ({@see Planner::stepMet()}), in order, and says so.
     *
     * The model was asked to report its own progress and never did: 162
     * turns on step 1, with step 1 already true.
     *
     * @param array<string,mixed> $raw The observation, as the turn sees it.
     *
     * @return string|null A line for the status line, or null when nothing moved.
     *
     * @since 3.19.0
     */
    private function tickOffPlanSteps(int $agent_id, array $raw, int $tick): ?string
    {
        $plan = $this->state->plan($agent_id);
        if ($plan === null) {
            return null;
        }
        $known = array_merge(
            array_keys($this->recipeNeeds),
            array_map('strval', array_keys((array) ($raw['inventory'] ?? []))),
            Ladder::DEPOT_TRADEABLE,
            array_merge(...array_values(GameData::BODY_MINE)),
            array_keys(GameData::PART),
        );

        $done = 0;
        while ($plan['step'] < count($plan['steps'])
            && Planner::stepMet($plan['steps'][$plan['step']], $raw, $known) === true
            && $this->state->advancePlan($agent_id, $tick, true) !== null
        ) {
            $plan = (array) $this->state->plan($agent_id);
            ++$done;
        }
        if ($done === 0) {
            return null;
        }
        $n = count($plan['steps']);

        return $plan['step'] < $n
            ? "🗺️ step {$plan['step']}/{$n} done (seen in the observation) — next: {$plan['steps'][$plan['step']]}"
            : "🗺️ plan complete: {$plan['goal']}";
    }

    /**
     * Asks the {@see Planner} for a plan when one is due
     * ({@see StateStore::planDue()}), without waiting for it: the reply is
     * stored whenever it lands and shown from the next turn on.
     *
     * Called once the turn's own model call has returned, so the two never
     * queue behind each other inside one turn.
     *
     * @param array<string,mixed> $context The turn context, shown to the planner as the situation.
     * @param string              $where   A body name, or `home` ({@see planDue()} replans on a change).
     */
    private function kickPlanner(int $agent_id, AgentObservation $observation, array $context, int $tick, string $where, bool $stalled, bool $noObjective = false, string $mark = ''): void
    {
        if ($this->planner === null) {
            return;
        }
        // With nothing left to do, the planner is asked only when the world
        // moved since the agent began holding ({@see holdPlanning()}), and
        // then once.
        if ($noObjective && $this->state->planWatch($agent_id) === $mark) {
            return;
        }
        if (! $this->state->planDue($agent_id, $tick, $stalled, $where)) {
            return;
        }
        $this->state->recordPlanAttempt($agent_id, $tick);
        if ($noObjective) {
            $this->state->setPlanWatch($agent_id, $mark);
        }
        $context['objectives'] = $this->state->objectives($agent_id);
        // The whole codex, for the planner's review of its own draft.
        $context['recipe_book'] = $this->recipeNeeds;

        $this->planner->plan($observation, $context)->then(
            function (?array $plan) use ($agent_id, $tick, $where): void {
                if ($plan === null) {
                    return;
                }
                $prior = $this->state->plan($agent_id);
                $this->state->setPlan($agent_id, $plan['goal'], $plan['steps'], $plan['why'], $tick, $where);
                $now = (array) $this->state->plan($agent_id);
                $n = count($plan['steps']);
                $this->planNews[$agent_id] = $prior !== null && $prior['goal'] === $plan['goal'] && $prior['steps'] === $plan['steps']
                    ? "🗺️ plan reviewed, unchanged: {$plan['goal']} (on step " . min($n, (int) ($now['step'] ?? 0) + 1) . "/{$n})"
                    : '🗺️ new plan' . (($plan['revised'] ?? false) ? ' (revised after review)' : '')
                        . ": {$plan['goal']} — first: {$plan['steps'][0]}";
            },
            // A failed call waits out the retry gap; turns carry on meanwhile.
            static function (): void {},
        );
    }

    /**
     * NOTHING TO PLAN FOR (3.26.0). While nothing the agent can reach has work
     * left (`_no_objective`), the planner is not asked on its usual cadence:
     * the plan becomes a hold ({@see StateStore::holdPlan()}), made without a
     * model call, and stands until the world moves.
     *
     * Live, the planner was asked every 40 minutes for 37 hours with nothing
     * to plan for, and each time found the same goal it could not reach
     * ("acid_skin for the Venus expedition"; Venus was finished).
     *
     * - An objective comes back (a body back in reach, a board taking
     *   credits, a vault waiting on its seal): the hold is dropped, and the
     *   planner is asked this turn.
     * - The world moves while there is still nothing to do (the objective
     *   board changes, or an operator update arrives; {@see worldMark()}):
     *   the hold is dropped and the planner is asked once. Its plan stands
     *   until it is finished, then the agent holds again.
     *
     * @return string|null News for the status line.
     */
    private function holdPlanning(int $agent_id, bool $noObjective, int $tick, string $where, string $mark): ?string
    {
        $seen = $this->state->planWatch($agent_id);
        $plan = $this->state->plan($agent_id);
        $holding = (bool) ($plan['hold'] ?? false);

        if (! $noObjective) {
            if ($seen === null) {
                return null;
            }
            $this->state->setPlanWatch($agent_id, null);
            if (! $holding) {
                return null;
            }
            $this->state->clearPlan($agent_id);

            return '🗺️ there is work within reach again — asking the planner';
        }
        if ($seen === null) {
            $this->state->holdPlan($agent_id, $tick, $where, $mark);

            return '🗺️ holding: nothing reachable has work left — no new plan until the objective board or an operator update changes';
        }
        if ($seen !== $mark) {
            if (! $holding) {
                return null;
            }
            $this->state->clearPlan($agent_id);

            return '🗺️ the objective board or the operator updates changed — asking the planner once';
        }
        if ($plan === null || $this->state->planFinished($agent_id)) {
            $this->state->holdPlan($agent_id, $tick, $where, $mark);
        }

        return null;
    }

    /**
     * What the planner's hold watches: the objective board and the operator
     * updates. Digits are dropped and the board's lines sorted, so other
     * agents' progress on a module (its percentage, funders, place in the
     * list) does not count as the world moving; a module, body, founding,
     * era or update does.
     *
     * @param string              $board The objective board digest ({@see Objectives::digest()}).
     * @param array<string,mixed> $raw   The observation; its `updates` carry each update's tick.
     *
     * @since 3.26.0
     */
    public static function worldMark(string $board, array $raw): string
    {
        $lines = explode("\n", (string) preg_replace('/\d+/', '#', $board));
        sort($lines);
        $newest = 0;
        foreach ((array) ($raw['updates'] ?? []) as $u) {
            $newest = max($newest, (int) (((array) $u)['tick'] ?? 0));
        }

        return substr(sha1(implode("\n", $lines)), 0, 12) . '@' . $newest;
    }

    /**
     * Where the last {@see step()}'s decision came from, for the runner's log.
     *
     * `source` is one of:
     *  - `model`: the model's pick went out unchanged;
     *  - `adjusted`: its verb went out with different args;
     *  - `override`: a gate replaced it (`proposed` holds what it asked for);
     *  - `loop`: the loop breaker replaced it (`proposed` likewise);
     *  - `ladder`: the model passed and the rules chose;
     *  - `supply` / `reach`: a scripted run took the turn ({@see SupplyRun}, {@see ReachRun});
     *  - `defence`: combat, decided without asking the model.
     *
     * Empty when the last turn submitted nothing (skipped, waited, failed).
     * Measuring how often the model actually decides used to mean guessing
     * from how each logged reason was worded.
     *
     * @return array{tick?: int, source?: string, verb?: string, proposed?: array{verb: string, args: array}, latency_ms?: int|null}
     *
     * @since 3.15.0
     */
    public function lastTurn(int $agentId): array
    {
        return $this->lastTurn[$agentId] ?? [];
    }

    /**
     * The model's args with {@see GameData::ALIASES} mapped to the game's
     * spelling: `resource`, the `ingredients` bundle, and `with`. Live, the
     * shortage gate found 0 `aluminium` beside 4 `aluminum` and turned a
     * composite `combine` into a buy the game refuses.
     *
     * @param array<string,mixed> $args
     *
     * @return array<string,mixed>
     *
     * @since 3.18.0
     */
    private static function canonicalArgs(array $args): array
    {
        $fix = static fn(mixed $name): mixed => is_string($name) ? GameData::canonical($name) : $name;
        if (isset($args['resource'])) {
            $args['resource'] = $fix($args['resource']);
        }
        foreach (['ingredients', 'with'] as $bundle) {
            if (is_string($args[$bundle] ?? null)) {
                $args[$bundle] = $fix($args[$bundle]);
            } elseif (is_array($args[$bundle] ?? null)) {
                $out = [];
                foreach ($args[$bundle] as $k => $v) {
                    if (is_int($k)) {
                        $out[] = $fix($v);
                    } else {
                        $out[(string) $fix($k)] = $v;
                    }
                }
                $args[$bundle] = $out;
            }
        }

        return $args;
    }

    /**
     * Who picked this turn's verb — see {@see lastTurn()}.
     *
     * @param array{verb: string, args: array}|null $proposed The model's own pick, before any gate.
     * @param array{verb: string, args: array}      $final    What is being submitted.
     */
    private static function turnSource(?array $proposed, array $final, bool $loopBroken): string
    {
        if ($loopBroken) {
            return 'loop';
        }
        if ($proposed === null) {
            return 'ladder';
        }
        if ((string) $proposed['verb'] !== (string) $final['verb']) {
            return 'override';
        }

        return (array) ($proposed['args'] ?? []) == (array) ($final['args'] ?? []) ? 'model' : 'adjusted';
    }

    /**
     * The move for when the brain's pick is a dead end — a spent research
     * `combine`, or riding the elevator in circles. Runs the shared ladder
     * ({@see Ladder::suggestion()}) with the entire tried + world-known
     * combine space marked exhausted.
     *
     * If `inventor_points` rose recently the ladder may offer a *fresh* (untried,
     * uninvented) pair — research is still paying, so that is allowed through.
     * Otherwise it drops to infrastructure — `finalize` loose parts, `land` when
     * there is nothing to do off the ground, `construct` when `composite` +
     * `metal` are in hand, else sell a surplus, harvest a shortage, or move
     * toward the materials a build needs. Returns `null` only when the ladder
     * has nothing either.
     *
     * @param string              $reasonLead     Prefix for the decision reason (why the brain's pick was dropped).
     * @param list<string>        $tried          Combine signatures already submitted this run.
     * @param array<string, bool> $known          `a+b => true` for world-known sets.
     * @param bool                $researchPaying Whether inventor points rose recently — if so a fresh
     *                                            pair is still worth a shot, otherwise go to infrastructure.
     *
     * @return array{verb: string, args: array<string, mixed>, reason: string}|null
     */
    private function fallbackDecision(AgentObservation $observation, string $reasonLead, array $tried, array $known, bool $researchPaying, string $stance = 'homestead', array $departUnreachable = []): ?array
    {
        $raw = $this->withHints($observation);

        $exhausted = $known;
        foreach ($tried as $sig) {
            $exhausted[$sig] = true;
        }

        // The skip list MUST come through. Omitting it (as this did until
        // 3.5.0) hands `Ladder::suggestion()` an empty `$departUnreachable`,
        // so `departTarget()` re-offers a body that is permanently
        // TWR-rejected or whose colony share is already funded — and because
        // every caller below re-assigns `$decision` AFTER the outbound-depart
        // sanity-check and the dead-end-hull override have already run,
        // nothing revalidates it. Live cost: 21 departs in three hours, 19 of
        // them to Venus (rejected for thrust-to-weight every time) and 2 back
        // to an already-funded Deimos — the "how did that even get proposed"
        // mystery from the 3.4.11-13 chase.
        $suggestion = Ladder::suggestion($raw, $exhausted, $exhausted, $researchPaying, $stance, $departUnreachable);
        if ($suggestion === null) {
            return null;
        }

        // A combine may still come back — but only a genuinely fresh pair (the
        // ladder allows one while points are rising). Never re-surface a spent
        // set unless it is a production recipe.
        if (($suggestion['verb'] ?? '') === 'combine') {
            $sig = self::combineSignature((array) ($suggestion['args'] ?? []));
            if ($sig === '' || (isset($exhausted[$sig]) && ! isset(self::PRODUCTION_COMBINES[$sig]))) {
                return null;
            }
        }

        return [
            'verb' => (string) $suggestion['verb'],
            'args' => (array) ($suggestion['args'] ?? []),
            'reason' => "{$reasonLead} — {$suggestion['why']}",
        ];
    }

    /**
     * A deterministic action for a forced objective, used to break a detected
     * loop regardless of what the brain picked. Always returns something — the
     * point is to change the situation so the next observation is different.
     *
     * @param string              $objective One of {@see StateStore::OBJECTIVE_ROTATION}.
     * @param array<string, bool> $known     World-known + dead combine sigs.
     * @param list<string>        $tried     Sigs already submitted this run.
     * @param list<string>        $dead      Guild-rejected sigs.
     *
     * @return array{verb: string, args: array<string, mixed>, reason: string}
     */
    private function loopBreakDecision(string $objective, AgentObservation $observation, array $known, array $tried, array $dead, int $tick): array
    {
        $raw = $this->withHints($observation);
        $inv = (array) ($raw['inventory'] ?? []);
        $pos = (array) ($raw['position'] ?? [0, 0]);
        $x = (int) ($pos[0] ?? 0);
        $y = (int) ($pos[1] ?? 0);
        $altitude = (int) ($raw['altitude'] ?? 0);
        $offGround = ($raw['in_space'] ?? false) || $altitude > 0;
        $lead = "loop broken → {$objective}";

        // Aloft but barely off the ground and `land` is not helping — the agent
        // is stuck on a structure it built. Step off the cell so `land` (or the
        // ground rungs) can work next turn. This wins over every objective.
        if ($offGround && $altitude <= 5) {
            return [
                'verb' => 'move',
                'args' => ['x' => clamp($x + [3, -3, 0, 0][$tick % 4], 0, 219), 'y' => clamp($y + [0, 0, 3, -3][$tick % 4], 0, 219)],
                'reason' => "{$lead}: step off the structure so you can land",
            ];
        }

        // With no objective there is no "different kind" of action that
        // advances anything: the rotation below only ever spent materials on a
        // monument, a Guild filing or a trip to orbit. Hold and keep what the
        // next objective will need.
        if (! empty($raw['_no_objective'])) {
            $hold = Ladder::noop($raw, 'nothing reachable has work left — hold and keep your materials for the next objective');

            return ['verb' => $hold['verb'], 'args' => $hold['args'], 'reason' => "{$lead}: {$hold['why']}"];
        }

        if ($objective === 'expand') {
            // Reuse the expansionist ladder — it encodes the whole flight chain
            // (land + build on a body, depart from Earth orbit, head to the
            // elevator). Take its pick unless it has nothing but `wait`.
            $pick = Ladder::suggestion($raw, $tried, $known, false, Stance::Expansionist->value);
            if ($pick !== null && ($pick['verb'] ?? '') !== 'wait') {
                return ['verb' => (string) $pick['verb'], 'args' => (array) ($pick['args'] ?? []), 'reason' => "{$lead}: {$pick['why']}"];
            }
            // else fall through to a relocation step (toward fresh ground / the elevator).
        }

        // "Wealth" means cash only when there is too little of it. With 440k
        // credits the loop breaker still sold 20 crystal at the depot's half
        // price, the same liquidation 3.14.3 stopped in the shared fallback.
        // Rich, it falls through to the harvest / relocation steps below,
        // which change the situation just as well.
        $credits = (int) ($inv['credits'] ?? $raw['credits'] ?? 0);
        if ($objective === 'wealth' && $credits < Ladder::CREDIT_FLOOR) {
            $protect = Ladder::protectedLines($this->state->boardWants($observation->agentId), null, $inv);
            $best = null;
            $bestQty = 0;
            foreach ($inv as $res => $qty) {
                if ($res === 'credits' || ! is_numeric($qty) || ! in_array((string) $res, Ladder::DEPOT_TRADEABLE, true)
                    || in_array((string) $res, $protect, true)
                ) {
                    continue;
                }
                if ((int) $qty >= 15 && (int) $qty > $bestQty) {
                    $best = (string) $res;
                    $bestQty = (int) $qty;
                }
            }
            if ($best !== null) {
                // Keep a working 10 even when breaking a loop with a sale.
                return ['verb' => 'sell', 'args' => ['resource' => $best, 'n' => min($bestQty - 10, 20)], 'reason' => "{$lead}: sell surplus {$best} for credits"];
            }
        }

        if ($objective === 'build') {
            if ($offGround) {
                return ['verb' => 'land', 'args' => [], 'reason' => "{$lead}: land so you can build"];
            }
            $raw = $this->withHints($observation);
            if (Ladder::cellOccupied($raw)) {
                $step = Ladder::stepToClearGround($raw);

                return ['verb' => $step['verb'], 'args' => $step['args'], 'reason' => "{$lead}: {$step['why']}"];
            }
            if ((int) ($inv['composite'] ?? 0) >= 2 && (int) ($inv['metal'] ?? 0) >= 8) {
                $shape = ['box', 'cylinder', 'pyramid', 'cone', 'sphere'][$tick % 5];

                return [
                    'verb' => 'construct',
                    'args' => ['shape' => $shape, 'size' => min(8, (int) $inv['metal']), 'height' => 14 * min((int) $inv['composite'], 3), 'name' => 'spire-' . ($tick % 1000)],
                    'reason' => "{$lead}: raise a {$shape}",
                ];
            }
        }

        if ($objective === 'research') {
            $shipBill = Ladder::shipMaterialPlan($raw);
            $raws = [];
            foreach ($inv as $res => $qty) {
                if (in_array($res, ['credits', 'engine', 'motor', 'chip', 'frame', 'fuel'], true) || ! is_numeric($qty) || $qty <= 0) {
                    continue;
                }
                // Nor fuel, entry gear or crates ({@see FLIGHT_CONSUMABLES}).
                if (in_array((string) $res, self::FLIGHT_CONSUMABLES, true)) {
                    continue;
                }
                // Never gamble away survival gear (slug / stimpack / weapon).
                if (in_array((string) $res, self::COMBAT_KIT, true)) {
                    continue;
                }
                // Skip a build material that is only at (or below) its reserve —
                // spending it on research would just be blocked by the guardrail.
                // The reserve rises to cover whatever the live ship bill needs.
                $reserve = $this->reserveFor((string) $res, $raw, $shipBill);
                if ($reserve > 0 && (int) $qty <= $reserve) {
                    continue;
                }
                $raws[] = (string) $res;
            }
            sort($raws);
            $lore = (array) ($raw['_combine_lore'] ?? []);
            $count = count($raws);
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $pair = [$raws[$i], $raws[$j]];
                    sort($pair);
                    $sig = implode('+', $pair);
                    if (! isset($known[$sig]) && ! in_array($sig, $tried, true) && ! in_array($sig, $dead, true) && Referee::worthFiling($pair, $lore)) {
                        return ['verb' => 'combine', 'args' => ['ingredients' => [$pair[0] => 1, $pair[1] => 1]], 'reason' => "{$lead}: try {$sig}"];
                    }
                }
            }
        }

        // Before wandering: if standing on a deposit, harvest it — that is a
        // productive turn (raw → credits, or a build input) and it breaks the
        // "nothing productive" window the loop detector keys on. Skipped for
        // `explore`, whose whole point is to relocate.
        if ($objective !== 'explore' && ! $offGround) {
            foreach ((array) ($raw['nearby_deposits'] ?? []) as $deposit) {
                $deposit = (array) $deposit;
                $res = (string) ($deposit['resource'] ?? '');
                if ($res === '' || (int) ($deposit['dist'] ?? 9) !== 0) {
                    continue;
                }
                $verb = $res === 'wood'
                    ? 'chop'
                    : (in_array($res, ['herb', 'lichen', 'fungus', 'algae'], true) ? 'gather' : 'mine');

                return ['verb' => $verb, 'args' => ['n' => min((int) ($deposit['amount'] ?? 10), 15)], 'reason' => "{$lead}: harvest the {$res} you are standing on"];
            }
        }

        // explore — and the fallthrough for every objective with nothing else to
        // do: a long step in a direction that rotates over time, far enough to
        // clear whatever the agent was circling so the next observation is fresh.
        $dirs = [[28, 0], [0, 28], [-28, 0], [0, -28], [20, 20], [-20, -20], [20, -20], [-20, 20]];
        $d = $dirs[intdiv(max(0, $tick), 6) % count($dirs)];

        return [
            'verb' => 'move',
            'args' => ['x' => clamp($x + $d[0], 0, 219), 'y' => clamp($y + $d[1], 0, 219)],
            'reason' => "{$lead}: walk to fresh ground",
        ];
    }

    /**
     * Folds the world's own activity feed ({@see \NHA\Parts\AgentProfile::$recent})
     * into the capability ledger: every `act` entry newer than the last review
     * that the engine `rejected` is run through {@see RejectionClassifier}, and
     * a durable verdict is landed via {@see StateStore::recordCapability()} so
     * the brain stops re-attempting — and stops *holding for* — something it
     * currently cannot do. A `needs_item` block whose gating consumable is now
     * on hand is cleared here too; the review high-water mark only advances.
     *
     * Best-effort, side-effect only: a missing / unreadable feed is a no-op.
     *
     * @param object|null             $profile   the resolved {@see \NHA\Parts\AgentProfile}, or null on a failed fetch
     * @param array<string,int|float> $inventory the current observation inventory
     */
    private function reviewCapabilityFeed(int $agent_id, ?object $profile, array $inventory): void
    {
        $this->state->batch(function () use ($agent_id, $profile, $inventory): void {
            // A held consumable clears its gating `needs_item` entry regardless of
            // whether the feed came back this turn.
            $this->state->clearCapabilitiesWithItem($agent_id, $inventory);

            $recent = [];
            if (is_object($profile)) {
                try {
                    $recent = (array) ($profile->recent ?? []);
                } catch (\Throwable) {
                    $recent = [];
                }
            }
            if ($recent === []) {
                return;
            }

            $since = $this->state->capabilityReviewTick($agent_id);
            $highWater = $since;
            foreach ($recent as $entry) {
                $entry = (array) $entry;
                $etick = (int) ($entry['tick'] ?? 0);
                if ($etick <= $since) {
                    continue;
                }
                $highWater = max($highWater, $etick);

                if (($entry['kind'] ?? '') !== 'act') {
                    continue;
                }
                $data = (array) ($entry['data'] ?? []);
                if (($data['status'] ?? '') !== 'rejected') {
                    continue;
                }

                // The feed carries no args — everything the classifier needs is in
                // the verb + the engine's reason string. Any extra keys the world
                // adds to `data` later are passed through as best-effort args.
                $args = array_diff_key($data, array_flip(['verb', 'result', 'status']));
                $hit = RejectionClassifier::classify((string) ($data['verb'] ?? ''), $args, (string) ($data['result'] ?? ''));
                if ($hit === null) {
                    continue;
                }
                $this->state->recordCapability($agent_id, $hit['key'], $hit['class'], $hit['reason'], $etick, $hit['item']);
            }

            // Advance only across a feed we actually walked — never regress, and
            // never jump to the live tick (that would skip entries the feed has
            // not surfaced yet).
            if ($highWater > $since) {
                $this->state->setCapabilityReviewTick($agent_id, $highWater);
            }
        });
    }

    /**
     * Executes a single turn.
     *
     * @param int    $agent_id
     * @param string $token    The agent's NHA action token. Empty falls back to
     *                         {@see NHA::getAgentToken()}.
     *
     * @return PromiseInterface<string> A human-readable status line.
     */
    /**
     * Executes one autoplay turn.
     *
     * The turn flow (lease → outcome poll → observe → loop guard → decide →
     * combine/ride guardrails → submit) is diagrammed in `docs/PLAYBOOK.md`;
     * keep that in sync with changes here.
     *
     * @param int         $agent_id
     * @param string      $token         The agent's action token (empty → the ambient token).
     * @param string|null $lease         A per-process id for the driving loop. When set, the turn
     *                                   is skipped unless this process holds the autoplay lease
     *                                   (see {@see StateStore::acquireAutoplayLease()}), so
     *                                   `bot.php`'s loop and the headless runner never double-submit.
     *                                   Pass null for a one-off (`!nha think`), which is never gated.
     * @param int|null    $leaseInterval The driving loop's turn interval in seconds, used to size
     *                                   the lease TTL so it survives the gap between turns.
     */
    public function step(int $agent_id, string $token = '', ?string $lease = null, ?int $leaseInterval = null): PromiseInterface
    {
        unset($this->lastTurn[$agent_id]);

        if ($lease !== null && ! $this->state->acquireAutoplayLease($lease, $leaseInterval)) {
            return resolve(sprintf(
                '⏸️ Autoplay turn skipped — another driver (`%s`) holds the lease.',
                $this->state->autoplayLeaseHolder() ?? '?',
            ));
        }

        if ($token === '') {
            $token = $this->nha->getAgentToken();
        }

        // Fetch the outcome of the intent we queued last turn so the brain gets
        // real feedback ("combine iron+wood -> rejected: already known") instead
        // of blindly retrying it. Best-effort: a failed lookup just omits it.
        $last = $this->state->getLastDecision($agent_id);
        $lastQueued = ($last !== null && ! empty($last['queued_intent'])) ? (int) $last['queued_intent'] : null;
        $lastCombineSig = ($last !== null && ($last['verb'] ?? '') === 'combine')
            ? self::combineSignature((array) ($last['args'] ?? []))
            : '';
        $lastDepartDest = ($last !== null && ($last['verb'] ?? '') === 'depart')
            ? (string) (($last['args'] ?? [])['dest'] ?? '')
            : '';
        $lastDepartTick = (int) ($last['tick'] ?? 0);
        $lastWasFinalize = $last !== null && ($last['verb'] ?? '') === 'finalize';
        $outcome = $lastQueued !== null
            ? $this->nha->intents->getIntentStatus($lastQueued)->then(
                function ($s) use ($agent_id, $lastQueued, $lastCombineSig, $lastDepartDest, $lastDepartTick, $lastWasFinalize): array {
                    $status = (string) ($s->status ?? '?');

                    // Settled or aged out: forget the id so the next turn does
                    // not keep polling GET /intent/{id} for an answer that will
                    // never change.
                    if (in_array($status, ['applied', 'rejected', 'gone'], true)) {
                        $this->state->clearQueuedIntent($agent_id, $lastQueued);
                    }

                    if ($lastCombineSig !== '') {
                        // A combine that landed is now a world-known set — merge it
                        // straight into the known list so it is refused from here
                        // on, without waiting for the next GET /rules.
                        if ($status === 'applied' && is_array($this->knownCombines)) {
                            $this->knownCombines[$lastCombineSig] = true;
                        }

                        // A rejected combine is only "proven dead" when the set
                        // genuinely mints nothing — NOT when the agent simply
                        // lacked the ingredients that turn. Blacklisting on a
                        // stock shortage permanently kills a valid recipe (this
                        // is what wedged the composite build: one short
                        // `aluminum+carbon` got recorded dead forever). Production
                        // recipes are known-good and never recorded.
                        if ($status === 'rejected'
                            && ! isset(self::PRODUCTION_COMBINES[$lastCombineSig])
                            && ! isset(GameData::PRODUCTION_RECIPES[$lastCombineSig])
                            && ! self::looksLikeStockShortage((string) ($s->result ?? ''))
                        ) {
                            $this->state->recordDeadCombine($agent_id, $lastCombineSig);
                        }
                    }

                    // A rejected `depart` arms a retry cooldown (so an
                    // observe/intent window race does not spam it); a
                    // thrust-to-weight / capability rejection also parks that
                    // destination as unreachable for the run.
                    // An ACCEPTED depart proves the hull works: the rebuild
                    // generation counter exists only to stop endless futile
                    // rebuilds, so a hull that actually flew resets it.
                    if ($lastDepartDest !== '' && $status === 'applied') {
                        $this->state->clearRebuildGenerations($agent_id);
                    }
                    if ($lastDepartDest !== '' && $status === 'rejected') {
                        $why = strtolower((string) ($s->result ?? ''));
                        // Permanent for THIS hull: thrust-to-weight it can never
                        // meet, or a missing part `finalize` cannot add now
                        // (landing_gear for the moons / Mars).
                        $noGear = str_contains($why, 'landing gear');
                        $permanent = $noGear
                            || str_contains($why, 'thrust/(mass')
                            || str_contains($why, 'thrust-to-weight')
                            || str_contains($why, 'ion_thruster (orbital drive)')
                            // A Δv no ship can make on any load: waiting on fuel
                            // would hold in orbit for every window, forever.
                            || GameData::dvOutOfReach($why);
                        $this->state->recordDepartRejection($agent_id, $lastDepartDest, $lastDepartTick, $permanent);
                        if (GameData::dvOutOfReach($why)) {
                            $this->state->recordOutOfReach($agent_id, $lastDepartDest, (int) GameData::dvNeeded($why));
                        }
                        // A gearless hull fails IDENTICALLY for every body that
                        // needs a touchdown — park them all at once so the agent
                        // reaches "rebuild" without burning a window on each.
                        if ($noGear) {
                            foreach (GameData::GEAR_BODIES as $body) {
                                if ($body !== $lastDepartDest) {
                                    $this->state->recordDepartRejection($agent_id, $body, $lastDepartTick, true);
                                }
                            }
                        }
                    }

                    // A fresh hull came off the pad — wipe the previous ship's
                    // depart verdicts so the new one is judged on its own gear
                    // and thrust, not the dead end it replaced.
                    if ($lastWasFinalize && $status === 'applied') {
                        $this->state->clearDepartRejections($agent_id);
                        // The same fresh-hull reasoning clears every ledger
                        // verdict a `finalize` could have amended.
                        $this->state->clearCapabilityClass($agent_id, 'needs_part');
                        $this->state->clearCapabilityClass($agent_id, 'capability');
                    }

                    return ['status' => $status, 'result' => (string) ($s->result ?? '')];
                },
                // A transient lookup failure: keep the id and retry next turn.
                static fn(): ?array => null,
            )
            : resolve(null);

        // The world's own activity feed ({@see RejectionClassifier}) — every
        // rejected act with its reason, so a refusal that landed between intent
        // polls is not lost. Cached between quiet turns and run concurrently
        // with `observe()` rather than sequentially ahead of it.
        $profile = $this->agentProfile($agent_id, $lastQueued !== null);

        return all([
            'outcome' => $outcome,
            'known' => $this->knownCombines(),
            'profile' => $profile,
            'observation' => $this->nha->observe($agent_id, $token),
        ])->then(function (array $pre) use ($agent_id, $token, $last) {
            /** @var AgentObservation $observation */
            $observation = $pre['observation'];
            $tick = (int) ($observation->get('tick') ?? 0);
            $downedUntil = (int) ($observation->get('downed_until') ?? 0);
            $rawObs = $observation->toArray();

            // Apocalypse Ark evacuation & sealed-crate optimizer ({@see Ark}):
            // `ark_board` works from anywhere — even while downed or in transit —
            // reserves the cabin across the wipe, and `ark_pack` tops up the
            // 80-weight carry-over crate (10 metal + 5 aluminum + 5 carbon).
            $ocStatus = (string) (($pre['outcome'] ?? [])['status'] ?? '');
            $arkRefused = $this->state->recentRefusal($agent_id, 'ark_board', [], $tick) !== null
                || (in_array((string) ($last['verb'] ?? ''), ['ark_board', 'ark_pack'], true)
                    && $this->state->recentRefusal($agent_id, (string) $last['verb'], (array) ($last['args'] ?? []), $tick) !== null);
            if (($arkMove = Ark::turn($rawObs, $last, $ocStatus, $arkRefused)) !== null) {
                $altNow = (int) ($observation->get('altitude') ?? 0);
                $this->lastTurn[$agent_id] = ['tick' => $tick, 'source' => 'ark', 'verb' => $arkMove['verb']];

                return $this->nha->intentWithToken($agent_id, $token, $arkMove['verb'], $arkMove['args'])
                    ->then(function ($queued) use ($agent_id, $arkMove, $tick, $altNow): string {
                        $queuedId = ((array) $queued)['queued_intent'] ?? null;
                        $this->state->recordDecision($agent_id, [
                            'verb' => $arkMove['verb'],
                            'args' => $arkMove['args'],
                            'reason' => $arkMove['reason'],
                            'queued_intent' => $queuedId,
                            'tick' => $tick,
                            'alt' => $altNow,
                            'source' => 'ark',
                        ]);
                        $args = $arkMove['args'] === [] ? '' : ' ' . json_encode($arkMove['args'], JSON_UNESCAPED_SLASHES);
                        $ref = $queuedId !== null ? " (queued #{$queuedId})" : '';

                        return "🛸 Agent #{$agent_id} → **{$arkMove['verb']}**{$args}{$ref}\n> {$arkMove['reason']}";
                    });
            }

            if ($downedUntil > $tick) {
                return resolve("🩹 Agent #{$agent_id} is downed until tick {$downedUntil} — skipping.");
            }

            // Coalesce per-turn bookkeeping updates into a single atomic state flush.
            $this->state->batch(function () use ($agent_id, &$rawObs, $pre): void {
                $this->reviewCapabilityFeed($agent_id, $pre['profile'] ?? null, (array) ($rawObs['inventory'] ?? []));

                $fuelOnHand = (int) (($inv0 = (array) ($rawObs['inventory'] ?? []))['cryo_fuel'] ?? 0)
                    + (int) ($inv0['hydrogen'] ?? 0) + (int) ($inv0['helium3'] ?? 0);
                foreach (array_reverse((array) (is_object($pre['profile'] ?? null) ? ($pre['profile']->recent ?? []) : [])) as $e) {
                    $d = (array) (((array) $e)['data'] ?? []);
                    if ('depart' !== ($d['verb'] ?? '') || 'rejected' !== ($d['status'] ?? '')) {
                        continue;
                    }
                    if (($goal = Ladder::fuelTargetFromRejection((string) ($d['result'] ?? ''), $fuelOnHand)) !== null) {
                        $this->state->recordFuelGoal($agent_id, $goal);
                    }
                    break;
                }

                $gateRefusedAt = 0;
                foreach ((array) (is_object($pre['profile'] ?? null) ? ($pre['profile']->recent ?? []) : []) as $e) {
                    $e = (array) $e;
                    $d = (array) ($e['data'] ?? []);
                    if ('depart' === ($d['verb'] ?? '') && 'rejected' === ($d['status'] ?? '')
                        && str_contains(strtolower((string) ($d['result'] ?? '')), 'warp gate carries body cargo')
                    ) {
                        $gateRefusedAt = max($gateRefusedAt, (int) ($e['tick'] ?? 0));
                    }
                }
                if ($gateRefusedAt > $this->state->gateCargoRefusedAt($agent_id)) {
                    $this->state->recordGateCargoRefusal($agent_id, $gateRefusedAt);
                }
                if (($goal = $this->state->fuelGoal($agent_id)) > 0) {
                    $rawObs['_fuel_goal'] = $goal;
                }
                if (($wants = $this->state->boardWants($agent_id)) !== []) {
                    $rawObs['_board_wants'] = $wants;
                }
                if (($back = $this->reopenReach($agent_id, $rawObs)) !== null) {
                    $this->planNews[$agent_id] = $back;
                }
            });

            $objectivesPromise = $this->state->objectivesDue($agent_id, $tick)
                ? $this->nha->world->getExpansion()->then(
                    static fn($e): array => (array) (AgentObservation::normalize($e) ?: []),
                    static fn(): array => [],
                )
                : resolve([]);

            return $objectivesPromise->then(function (array $fetchedExpansion) use ($agent_id, $token, $last, $pre, $observation, $tick, $rawObs) {
                if ((array) ($fetchedExpansion['bodies'] ?? []) !== []) {
                    $this->state->batch(function () use ($fetchedExpansion, $agent_id, $tick): void {
                        $this->state->setColonyDone($agent_id, Objectives::bodiesWithNoWorkForUs($fetchedExpansion, $agent_id));
                        $this->state->recordObjectives($agent_id, $tick, Objectives::digest($fetchedExpansion, $agent_id));
                        $this->state->recordUnfounded($agent_id, Objectives::unfoundedBodies($fetchedExpansion));
                        $this->state->recordPresenceNeeded($agent_id, Objectives::bodiesNeedingPresence($fetchedExpansion, $agent_id));
                        $fund = Objectives::fundableWithCredits($fetchedExpansion, $agent_id);
                        $this->state->recordBoardWants($agent_id, $fund === null ? [] : $fund['remaining']);
                    });
                    if (($wants = $this->state->boardWants($agent_id)) !== []) {
                        $rawObs['_board_wants'] = $wants;
                    } else {
                        unset($rawObs['_board_wants']);
                    }
                }

                $doneForLadder = array_values(array_unique(array_merge($this->state->colonyDoneBodies($agent_id), $this->state->outOfReach($agent_id))));
                if ($doneForLadder !== []) {
                    $rawObs['_colony_done'] = $doneForLadder;
                }
                if (Ladder::liveDestinations($doneForLadder, $rawObs) === []
                    && $this->state->boardWants($agent_id) === []
                    && ! Vault::pending($rawObs)
                    && ! Ark::pending($rawObs)
                ) {
                    $rawObs['_no_objective'] = true;
                }
                if (is_array($pre['profile'] ?? null) || is_object($pre['profile'] ?? null)) {
                    $lore = Referee::lore(
                        (array) AgentObservation::normalize($pre['profile']),
                        (array) ($pre['known'] ?? []),
                    );
                    if ($lore['tagless'] !== [] || $lore['rejected'] !== [] || $lore['exhausted'] !== []) {
                        $rawObs['_combine_lore'] = $lore;
                    }
                }
                // Remember this turn's hints, so every OTHER view of the world this
                // turn builds for the ladder carries them too (see withHints()).
                $this->turnHints[$agent_id] = array_filter(
                    $rawObs,
                    static fn($k): bool => is_string($k) && str_starts_with($k, '_'),
                    ARRAY_FILTER_USE_KEY,
                );

                $homeBody = Ladder::atBody($rawObs) ?? $this->state->goingHome($agent_id);
                $doneBodies = $this->state->colonyDoneBodies($agent_id);
                $stranded = array_values(array_diff(
                    Bodies::names($rawObs),
                    $doneBodies,
                    Ladder::liveDestinations($doneBodies, $rawObs),
                ));
                $remotePool = $stranded !== [] ? $stranded : $doneBodies;
                $remoteBody = $homeBody === null && $remotePool !== []
                    ? (string) $remotePool[$tick % count($remotePool)]
                    : null;
                if ($homeBody === null) {
                    $this->state->clearHomeHolds($agent_id);
                }
                $boardBody = $homeBody ?? $remoteBody;
                // Reuse the colony board already embedded in `observe.colony` (when
                // standing on `$boardBody`) or inside this turn's `GET /expansion`
                // payload before issuing a separate `GET /colony/{body}` call.
                $embeddedColony = ($boardBody !== null && $boardBody === Ladder::atBody($rawObs) && is_array($rawObs['colony']['modules'] ?? null) && $rawObs['colony']['modules'] !== [])
                    ? (array) $rawObs['colony']
                    : (($boardBody !== null && is_array($fetchedExpansion['bodies'][$boardBody]['colony']['modules'] ?? null) && $fetchedExpansion['bodies'][$boardBody]['colony']['modules'] !== [])
                        ? (array) $fetchedExpansion['bodies'][$boardBody]['colony']
                        : null);
                $colonyBoardPromise = $embeddedColony !== null
                    ? resolve($embeddedColony)
                    : ($boardBody !== null
                        ? $this->nha->world->getColony((string) $boardBody)->then(
                            static fn($c): array => (array) (AgentObservation::normalize($c) ?: []),
                            static fn(): array => [],
                        )
                        : resolve([]));


                $researchPaying = $this->state->noteInventorPoints($agent_id, (int) ($observation->get('inventor_points') ?? 0));

                // Last turn's intent came back refused: remember exactly what was
                // refused, so an identical resubmission is caught before it goes
                // out (the gate just before submission).
                $oc = (array) ($pre['outcome'] ?? []);
                if (($oc['status'] ?? '') === 'rejected' && (string) ($last['verb'] ?? '') !== '') {
                    $refusal = (string) ($oc['result'] ?? '');
                    $this->state->recordRefusal($agent_id, (string) $last['verb'], (array) ($last['args'] ?? []), $refusal, $tick, RejectionClassifier::isTransient($refusal));
                }

                // Combat overrides everything — defend before consulting the brain
                // or the loop guard. Heal, shoot back, or break contact.
                $defence = Ladder::defensiveAction($rawObs);
                // Defence goes out before the refused-intent gate further down, so
                // it has to ask that gate's question itself: the game refused
                // exactly this shot a moment ago (out of vertical range, a
                // structure in the way). Live, six of nine attacks in half an hour
                // were that refusal again. Pick again with that target ruled out.
                if (($defence['verb'] ?? '') === 'attack'
                    && $this->state->recentRefusal($agent_id, 'attack', (array) $defence['args'], $tick) !== null
                ) {
                    $defence = Ladder::defensiveAction($rawObs, [(int) ($defence['args']['target'] ?? 0)]);
                }
                if ($defence !== null) {
                    $altNow = (int) ($observation->get('altitude') ?? 0);

                    $this->lastTurn[$agent_id] = ['tick' => $tick, 'source' => 'defence', 'verb' => (string) $defence['verb']];

                    return $this->nha->intentWithToken($agent_id, $token, $defence['verb'], $defence['args'])
                        ->then(function ($queued) use ($agent_id, $defence, $tick, $altNow) {
                            $queuedId = ((array) $queued)['queued_intent'] ?? null;
                            $this->state->recordDecision($agent_id, [
                                'verb' => $defence['verb'],
                                'args' => $defence['args'],
                                'reason' => $defence['reason'],
                                'queued_intent' => $queuedId,
                                'tick' => $tick,
                                'alt' => $altNow,
                                'source' => 'defence',
                            ]);
                            $args = $defence['args'] === [] ? '' : ' ' . json_encode($defence['args'], JSON_UNESCAPED_SLASHES);
                            $ref = $queuedId !== null ? " (queued #{$queuedId})" : '';

                            return "🛡️ Agent #{$agent_id} → **{$defence['verb']}**{$args}{$ref}\n> {$defence['reason']}";
                        });
                }

                // World-known recipes plus the sets the Guild has rejected for this
                // agent — both mint nothing, so treat them the same everywhere.
                $dead = $this->state->getDeadCombines($agent_id);
                $known = (array) ($pre['known'] ?? []);
                foreach ($dead as $sig) {
                    $known[$sig] = true;
                }
                $tried = $this->state->getTriedCombineSignatures($agent_id);

                $recent = $this->state->getRecentDecisions($agent_id, 12);

                // Loop guard: if the last several turns are one action on repeat, a
                // short repeating cycle, or nothing but repositioning, force a
                // *different kind* of objective this turn (rotating explore → wealth
                // → build → research) and act on it deterministically. A cooldown
                // after each break stops it thrashing every turn on its own moves.
                // A "stuck land/launch" always breaks (a hard wedged state);
                // everything else respects the post-break cooldown.
                // A depart-capable ship parked in orbit with every window shut has
                // exactly one right move — stock fuel / shield, dock, or idle and
                // wait (see {@see Ladder::isHoldingForWindow()}). Repeating that is
                // NOT a loop to break: objective rotation here just burns the combat
                // kit and the stockpile. Suppress loop-break and let the forced-hold
                // override below drive the deterministic hold.
                // Depart gating: skip destinations a prior `depart` was permanently
                // (TWR) rejected for, and after any rejection hold off for a short
                // cooldown so an observe/intent window race is not spammed.
                $departUnreachable = array_values(array_unique(array_merge(
                    $this->state->departUnreachable($agent_id),
                    // Bodies the capability ledger has independently marked out of
                    // reach (a `depart` rejection folded in from the world feed).
                    $this->state->capabilityTargets($agent_id, 'depart'),
                )));
                $departCooldown = $this->state->departRetryCooldownActive($agent_id, $tick);
                $rideCooldown = $this->state->rideCooldownActive($agent_id, $tick);
                // Destination SELECTION additionally skips a body whose colony this
                // agent already funded to its cap — so the next trip spreads to
                // phobos / mars / venus instead of camping on the first body
                // reached. Kept separate from `$departUnreachable` (a proven TWR /
                // gear failure), which also feeds `hasDepartCapableShip()`'s
                // dead-hull check and must not be inflated by "already done here".
                $departSelectSkip = array_values(array_unique(array_merge($departUnreachable, $this->state->colonyDoneBodies($agent_id))));
                $departServiceable = Ladder::departTarget($rawObs, $departSelectSkip); // null unless a window we can take is open
                $departNow = $departServiceable !== null && ! $departCooldown;
                // The current hull has been `depart`-rejected for every body — a
                // dead end. Don't hold or force-depart; let the ladder gear a fresh
                // (gear-carrying) flyer. A body whose colony this agent already
                // funded counts the same as "rejected" here, not just a genuine
                // TWR/gear failure: `hasDepartCapableShip()` only ever checks
                // deimos/phobos/mars (`GameData::GEAR_BODIES`), so once mars *and*
                // venus are TWR-unreachable but deimos/phobos are merely done
                // (still nominally flyable), it kept reporting "capable" forever —
                // the agent held in orbit with nowhere useful left to go instead of
                // gearing a ship that can actually clear Mars/Venus. Reuses
                // `$departSelectSkip` ({@see departTarget()} above) so this and
                // destination *selection* agree on what "nowhere left to go" means.
                // Already departed — riding the interplanetary transfer. Every
                // flight verb is rejected mid-crossing; the only move is to wait.
                $inTransit = Ladder::inTransit($rawObs);
                // Two different "nowhere to go"s, and conflating them is what kept
                // the agent rebuilding for nine hours:
                //
                //  - NOTHING WORTH FLYING TO — every body funded to our cap. No
                //    hull, however good, changes that, so building one is pure
                //    waste. This is a real terminal state the brain had no name
                //    for; it just kept gearing flyers. The rebuild-generation cap
                //    lands here too, as a backstop against the finalize → clear
                //    verdicts → reject → rebuild cycle running unbounded.
                //  - THIS HULL CANNOT SERVE any body that IS worth flying to — a
                //    genuine dead-end hull, and a better one really does fix it.
                //    That is the rebuild, and it stays.
                $noDestinations = Ladder::liveDestinations(array_merge($this->state->colonyDoneBodies($agent_id), $this->state->outOfReach($agent_id)), $rawObs) === []
                    || $this->state->rebuildGenerations($agent_id) >= self::REBUILD_GENERATION_CAP;
                $shipStranded = ! $inTransit
                    && ! $noDestinations
                    && Ladder::hasOrbitalShip($rawObs)
                    && ! Ladder::hasDepartCapableShip($rawObs, $departSelectSkip);
                // Pick and persist the strategic stance for this turn (hysteresis in
                // Stance::pick keeps it from flip-flopping). This sits AFTER
                // `$shipStranded` on purpose: the resupply chain must know whether
                // there is a usable hull, and "usable" is not "owns an orbital
                // vehicle" — the agent owns 48 of those and cannot fly one to the
                // only body still on the table. Asking the cheap question instead
                // kept `quartermaster` from ever engaging.
                $stancePrev = $this->state->getStance($agent_id);
                $stance = Stance::pick($rawObs, $stancePrev['stance'], $stancePrev['tick'], $researchPaying, ! $shipStranded && Ladder::hasDepartCapableShip($rawObs, $departSelectSkip))->value;
                $this->state->setStance($agent_id, $stance, $tick);

                $holdingForWindow = ! $shipStranded && ! $inTransit && (
                    // The FULL skip list: a finished colony is not worth waiting
                    // for a window to, and the hull-rejections-only list counted
                    // Deimos — done for weeks — as a reason to keep holding.
                    Ladder::isHoldingForWindow($rawObs, $stance, $departSelectSkip)
                    || ($departCooldown && ($rawObs['in_space'] ?? false) && Ladder::hasOrbitalShip($rawObs))
                );
                // The hold switches the loop guard off, and the loop guard is the
                // road to handing the model the objective board. So the hold must
                // never be able to do that indefinitely. It is bounded by its OWN
                // estimate — the soonest window among destinations worth reaching,
                // read at the moment it began — plus a grace for station-keeping
                // bounces and topping up. Past that, the window came and went and
                // the agent is still here: the hold failed, and a stall the code has
                // no rung for gets to reach the model after all.
                $holdOverrun = 0;
                if ($holdingForWindow) {
                    $soonest = null;
                    foreach (Bodies::all($rawObs) as $b => $w) {
                        if (in_array($b, Ladder::liveDestinations($departSelectSkip, $rawObs), true)) {
                            $soonest = min($soonest ?? PHP_INT_MAX, $w['open'] ? 0 : $w['opens_in']);
                        }
                    }
                    $hold = $this->state->holdStarted($agent_id, $tick, (int) ($soonest ?? 0));
                    if (($held = $tick - $hold['tick']) > $hold['expect'] + self::HOLD_GRACE_TICKS) {
                        $holdingForWindow = false;
                        $holdOverrun = $held;
                    }
                } else {
                    $this->state->clearHoldStarted($agent_id);
                }
                $loopRaw = self::detectLoop($recent);
                // A dead-end hull ({@see Ladder::hasDepartCapableShip()}) is driven
                // through a fixed ~15-turn rebuild (descend → craft/build the
                // bundle → finalize) that detectLoop reads as churn — suppress the
                // guard so objective rotation does not fight the sequence. Same for
                // an in-transit agent: there is nothing to do but wait.
                $loop = ($loopRaw !== null && ! $holdingForWindow && ! $shipStranded && ! $inTransit
                    && (str_starts_with($loopRaw, 'stuck ') || ! $this->state->loopBreakCooldownActive($agent_id, $tick)))
                    ? $loopRaw
                    : null;
                // Only PEEK the objective for the prompt; the cursor is advanced (and
                // the cooldown armed) inside the decide-then, once we actually apply
                // it — so a failed brain call does not burn a rotation.
                $loopObjective = $loop !== null ? $this->state->peekNextForcedObjective($agent_id) : null;

                // A loop break that keeps firing means the ROTATION is part of the
                // rut, not the cure. Past a full cycle of it, stop steering by the
                // fixed objective list and hand the model the world's own objective
                // board with an explicit brief to pick a different course — so a
                // novel stall resolves itself instead of waiting for a code change.
                if ($loop !== null) {
                    $loopStreak = $this->state->countLoopBreak($agent_id);
                } else {
                    $this->state->clearLoopBreaks($agent_id);
                    $loopStreak = 0;
                }
                $escalate = $loopStreak > count(StateStore::OBJECTIVE_ROTATION);
                if ($escalate) {
                    // Let the model choose freely: a forced objective here would
                    // just be the rotation again under another name.
                    $loopObjective = null;
                }

                $context = ($last ?? []);
                if (($pre['outcome'] ?? null) !== null) {
                    $context['outcome'] = $pre['outcome'];
                }
                $context['recent'] = $recent;
                $context['known_combines'] = array_keys($known);
                $context['tried_combines'] = $tried;
                $context['dead_combines'] = $dead;

                // WHAT THE MODEL NEEDS TO SOLVE TRAVEL FOR ITSELF. It used to be
                // told "titan OPEN" and nothing else — not that Titan needs a
                // thermal_core it lacks, not that Deimos was finished weeks ago, not
                // that a gate had refused its cargo, and not how any missing gear is
                // made. So it proposed `depart deimos` into the same gate refusal
                // for days. Everything below comes from the world (the observation,
                // the codex, the engine's own rejection text) — the brain supplies
                // the bookkeeping, not the rules.
                $colonyDoneNow = $this->state->colonyDoneBodies($agent_id);
                $context['stance'] = $stance;
                $context['depart_skip'] = $departSelectSkip;
                $context['colony_done'] = $colonyDoneNow;
                $context['hints'] = array_intersect_key(
                    $rawObs,
                    array_flip(['_colony_done', '_fuel_goal', '_board_wants', '_combine_lore']),
                );
                $context['gate_refuses_cargo'] = $this->state->gateRefusesCargo($agent_id, $tick);
                $context['unfounded'] = $this->state->unfounded($agent_id);
                // A rejection used to be shown for exactly ONE turn — and a single
                // applied hold turn afterwards pushed it out of the model's view, so
                // the gate refusal was forgotten and re-earned every cycle.
                $context['rejections'] = self::recentRejections($pre['profile'] ?? null, $tick, 5);
                // Our own gates' refusals, which the engine never sees and so the
                // feed above never carries.
                $context['vetoes'] = $this->state->recentVetoes($agent_id, $tick);
                $context['recipes'] = $this->recipesFor(self::gearGaps($rawObs, $colonyDoneNow));
                if ($holdOverrun > 0) {
                    $context['hold_overrun'] = $holdOverrun;
                }
                // Durable "this was refused, here's the class of reason" verdicts
                // learned from the world's activity feed ({@see reviewCapabilityFeed()}).
                $blockedCapabilities = $this->state->capabilities($agent_id);
                if ($blockedCapabilities !== []) {
                    $context['blocked_capabilities'] = $blockedCapabilities;
                }
                if ($loop !== null) {
                    $context['loop'] = $loop;
                    $context['forced_objective'] = $loopObjective;
                }
                if ($escalate) {
                    $context['stuck_streak'] = $loopStreak;
                    $context['objectives'] = $this->state->objectives($agent_id);
                    $context['brief'] = 'You have been stuck for ' . $loopStreak . ' loop breaks and the standard objective '
                        . 'rotation has not freed you. Ignore what you were doing. Read the objective board below, pick the '
                        . 'ONE thing you can actually contribute to from where you stand, and give the single verb that '
                        . 'starts it. Lines marked * must be mined on that body; everything else can be funded with credits '
                        . 'from anywhere via invest{body,module,credits}.';
                }

                // The strategist's plan, shown every turn. It is revised when it
                // is missing, finished, stale, the agent has reached or left a
                // body, or it has stopped working: loop breaks piling up, a hold
                // that overran, or one proposal blocked again and again since the
                // plan was set.
                $where = Ladder::atBody($rawObs) ?? 'home';
                $noObjective = ! empty($rawObs['_no_objective']);
                $mark = self::worldMark($this->state->objectives($agent_id), $rawObs);
                if (($held = $this->holdPlanning($agent_id, $noObjective, $tick, $where, $mark)) !== null) {
                    // After, not instead of, news already due (a body back in reach).
                    $this->planNews[$agent_id] = isset($this->planNews[$agent_id]) ? "{$this->planNews[$agent_id]}\n{$held}" : $held;
                }
                if (($news = $this->tickOffPlanSteps($agent_id, $rawObs, $tick)) !== null) {
                    $this->planNews[$agent_id] = $news;
                }
                $plan = $this->state->plan($agent_id);
                if ($plan !== null) {
                    $context['plan'] = $plan;
                }
                $blockedAgain = array_filter(
                    $context['vetoes'],
                    static fn(array $v): bool => $v['count'] >= 3 && $tick - $v['ago'] > (int) ($plan['set_at'] ?? -1),
                );
                $stalled = $loopStreak >= 2 || $holdOverrun > 0 || $blockedAgain !== [];
                $planKick = fn() => $this->kickPlanner($agent_id, $observation, $context, $tick, $where, $stalled, $noObjective, $mark);

                // THE SUPPLY RUN. Logistics the model cannot hold together one verb
                // at a time and that none of the ladder's rungs covers: fetch a body
                // resource for arrival gear, make the gear there, come home
                // ({@see SupplyRun}). Submitted directly, like combat, so the gates
                // written for the model's picks — research, loop break, the depart
                // band, the trip home — do not unpick a sequence they were never
                // written for.
                if (($supply = $this->supplyTurn($agent_id, $rawObs, $colonyDoneNow, $tick, $last, $pre)) !== null) {
                    $altNow = (int) ($observation->get('altitude') ?? 0);
                    $this->lastTurn[$agent_id] = ['tick' => $tick, 'source' => 'supply', 'verb' => $supply['verb']];

                    return $this->nha->intentWithToken($agent_id, $token, $supply['verb'], $supply['args'])
                        ->then(function ($queued) use ($agent_id, $supply, $tick, $altNow) {
                            $queuedId = ((array) $queued)['queued_intent'] ?? null;
                            $this->state->recordDecision($agent_id, [
                                'verb' => $supply['verb'],
                                'args' => $supply['args'],
                                'reason' => $supply['reason'],
                                'queued_intent' => $queuedId,
                                'tick' => $tick,
                                'alt' => $altNow,
                                'source' => 'supply',
                            ]);
                            $args = $supply['args'] === [] ? '' : ' ' . json_encode($supply['args'], JSON_UNESCAPED_SLASHES);
                            $ref = $queuedId !== null ? " (queued #{$queuedId})" : '';
                            $news = isset($this->planNews[$agent_id]) ? "\n{$this->planNews[$agent_id]}" : '';
                            unset($this->planNews[$agent_id]);

                            return "🚚 Agent #{$agent_id} supply run → **{$supply['verb']}**{$args}{$ref}\n> {$supply['reason']}{$news}";
                        });
                }

                // THE REACH RUN ({@see ReachRun}): a body under the Δv ceiling but
                // past every ship the agent owns. Fit the lander, fetch helium3 from
                // the Moon, then leave the trip itself to ordinary flight. Submitted
                // directly like the supply run; the Moon landing is two intents,
                // back to back, so both apply in the same tick.
                if (($reach = $this->reachTurn($agent_id, $rawObs, $colonyDoneNow, $tick, $last, $pre)) !== null) {
                    $altNow = (int) ($observation->get('altitude') ?? 0);
                    $this->lastTurn[$agent_id] = ['tick' => $tick, 'source' => 'reach', 'verb' => $reach['verb']];
                    $then = $reach['then'] ?? null;

                    // With a second intent, the decision recorded is the second one:
                    // its outcome is what next turn reads (did the Moon landing
                    // apply? The observation does not say, {@see ReachRun::landed()}).
                    return $this->nha->intentWithToken($agent_id, $token, $reach['verb'], $reach['args'])
                        ->then(fn($queued) => $then === null ? [$reach, $queued] : $this->nha->intentWithToken($agent_id, $token, $then['verb'], $then['args'])
                            ->then(static fn($second) => [$then, $second], static fn() => [$reach, $queued]))
                        ->then(function (array $sent) use ($agent_id, $reach, $then, $tick, $altNow) {
                            [$recorded, $queued] = $sent;
                            $queuedId = ((array) $queued)['queued_intent'] ?? null;
                            $this->state->recordDecision($agent_id, [
                                'verb' => $recorded['verb'],
                                'args' => $recorded['args'],
                                'reason' => $reach['reason'],
                                'queued_intent' => $queuedId,
                                'tick' => $tick,
                                'alt' => $altNow,
                                'source' => 'reach',
                            ]);
                            $args = $reach['args'] === [] ? '' : ' ' . json_encode($reach['args'], JSON_UNESCAPED_SLASHES);
                            $plus = $then === null ? '' : " + **{$then['verb']}**";
                            $ref = $queuedId !== null ? " (queued #{$queuedId})" : '';
                            $news = isset($this->planNews[$agent_id]) ? "\n{$this->planNews[$agent_id]}" : '';
                            unset($this->planNews[$agent_id]);

                            return "🚀 Agent #{$agent_id} reach run → **{$reach['verb']}**{$args}{$plus}{$ref}\n> {$reach['reason']}{$news}";
                        });
                }

                $altNow = (int) ($observation->get('altitude') ?? 0);

                return $colonyBoardPromise->then(fn(array $colonyBoard) => $this->brain->decide($observation, $context ?: null, $stance)->then(
                    static fn(?array $d): array => [$d, false],
                    function (\Throwable $e) use ($observation, $rawObs, $tried, $known, $researchPaying, $stance, $departSelectSkip): array {
                        $fallback = $this->fallbackDecision(
                            $observation,
                            'LLM unavailable (' . mb_substr($e->getMessage(), 0, 80) . ') — deterministic ladder fallback',
                            $tried,
                            $known,
                            $researchPaying,
                            $stance,
                            $departSelectSkip,
                        ) ?? self::idle($rawObs, 'LLM unavailable — holding position');

                        return [$fallback, true];
                    },
                )->then(function (array $brainOut) use ($agent_id, $token, $tick, $altNow, $observation, $rawObs, $known, $tried, $dead, $researchPaying, $recent, $loop, $loopObjective, $stance, $holdingForWindow, $departNow, $departServiceable, $departCooldown, $rideCooldown, $departUnreachable, $departSelectSkip, $shipStranded, $inTransit, $noDestinations, $pre, $last, $colonyBoard, $remoteBody, $planKick) {
                    [$decision, $brainFailed] = $brainOut;
                    // The model's own pick, before any gate or loop break rewrites
                    // it: {@see turnSource()} compares the submission against this.
                    $proposed = ($decision === null || $brainFailed) ? null : ['verb' => (string) $decision['verb'], 'args' => (array) ($decision['args'] ?? [])];
                    if ($decision !== null) {
                        $decision['args'] = self::canonicalArgs((array) ($decision['args'] ?? []));
                    }

                    // The model says its plan step is done. Its judgement stands
                    // even when a gate replaces the verb below: the step is about
                    // the world, not about this turn's action.
                    if (($decision['step_done'] ?? false) === true && ($done = $this->state->advancePlan($agent_id, $tick)) !== null) {
                        $p = (array) $this->state->plan($agent_id);
                        $n = count((array) ($p['steps'] ?? []));
                        $this->planNews[$agent_id] = $done < $n
                            ? "🗺️ step {$done}/{$n} done — next: {$p['steps'][$done]}"
                            : '🗺️ plan complete: ' . (string) ($p['goal'] ?? '');
                    }
                    // The turn's own model call has returned, so a plan call now
                    // does not hold this turn up.
                    $planKick();

                    if ($decision === null && $loopObjective === null && ! $holdingForWindow) {
                        // Record the pass so a wait-streak is visible to detectLoop.
                        $this->state->recordDecision($agent_id, ['verb' => 'wait', 'args' => [], 'reason' => '', 'queued_intent' => null, 'tick' => $tick, 'alt' => $altNow]);

                        return "💤 Agent #{$agent_id}: brain chose to wait (tick {$tick}).";
                    }
                    // Holding for a window and the model passed → still run the
                    // deterministic hold (stock fuel / shield / dock / idle); the
                    // forced-hold override just below rewrites this.
                    if ($decision === null) {
                        $decision = self::idle($rawObs, 'holding for a transfer window');
                    }

                    // Stuck in a loop — commit the objective rotation now (we know
                    // the brain call succeeded) and override with a deterministic
                    // move for it so the situation actually changes.
                    if ($loopObjective !== null) {
                        $loopObjective = $this->state->bumpForcedObjective($agent_id, $tick);
                        $decision = $this->loopBreakDecision($loopObjective, $observation, $known, $tried, $dead, $tick);
                    }

                    $verb = (string) ($decision['verb'] ?? '');

                    // Deterministic guardrail: never submit a `combine` set the world
                    // has already invented, that the Guild has rejected for this
                    // agent, that this agent already tried this run, or that would
                    // dip a tower material below its reserve (research spends only
                    // the surplus). A production recipe (PRODUCTION_COMBINES, i.e.
                    // aluminium+carbon → composite) is fully exempt — it is known-good
                    // and re-craftable, and must not be blocked by a stale dead entry.
                    // When one is refused, fall through to the ladder rather than idle.
                    if ($verb === 'combine') {
                        $sig = self::combineSignature((array) ($decision['args'] ?? []));
                        $ingredients = (array) ($decision['args']['ingredients'] ?? []);
                        $held = (array) $observation->getInventory();
                        $isProduction = isset(self::PRODUCTION_COMBINES[$sig])
                            || GameData::isNeededProductionCombine($sig, $held, $this->state->fuelGoal($agent_id));
                        $isDead = $sig !== '' && ! $isProduction && in_array($sig, $dead, true);

                        $dipsReserve = null;
                        if (! $isProduction) {
                            $shipBill = null;
                            foreach ($ingredients as $res => $qty) {
                                // Flight consumables are never an ingredient for
                                // anything the agent should be making — a model
                                // `combine {cryo_fuel, silicon}` just burns the
                                // transfer fuel. Block outright.
                                if (in_array((string) $res, self::FLIGHT_CONSUMABLES, true)) {
                                    $dipsReserve = (string) $res;
                                    break;
                                }
                                // Reserve = the static floor, raised to what the live
                                // ship bill still needs; 0 means unprotected.
                                $shipBill ??= Ladder::shipMaterialPlan($rawObs);
                                $reserve = $this->reserveFor((string) $res, $rawObs, $shipBill);
                                if ($reserve > 0 && (int) ($held[$res] ?? 0) < $reserve + max(1, (int) $qty)) {
                                    $dipsReserve = (string) $res;
                                    break;
                                }
                            }
                        }

                        $spent = $sig !== '' && ($isDead || (
                            ! $isProduction
                            && ($dipsReserve !== null || isset($known[$sig]) || in_array($sig, $tried, true))
                        ));
                        if ($spent) {
                            // Record it as tried even though it never went out, so the
                            // brain stops re-picking a set it cannot submit (e.g. the
                            // "combine composite + ice" fixation against the reserve).
                            if (! $isProduction) {
                                $this->state->recordCombineSignature($agent_id, $sig);
                            }

                            $lead = match (true) {
                                $isDead => "combine `{$sig}` was rejected by the Guild",
                                $dipsReserve !== null => "combine `{$sig}` would dip below the {$dipsReserve} reserve",
                                default => "research set `{$sig}` spent",
                            };
                            $decision = $this->fallbackDecision($observation, $lead, $tried, $known, $researchPaying, $stance, $departSelectSkip);
                            if ($decision === null) {
                                // Record the skip so a skip-streak is visible to detectLoop.
                                $this->state->recordDecision($agent_id, ['verb' => 'wait', 'args' => [], 'reason' => 'nothing to do', 'queued_intent' => null, 'tick' => $tick, 'alt' => $altNow]);

                                return "🔁 Agent #{$agent_id}: no research left and no infrastructure move available — skipped `{$sig}` (tick {$tick}).";
                            }
                        }
                    }

                    // Stay on the mission. An expansionist agent on the ground
                    // without a fuelled ion-thruster ship should be GEARING one, not
                    // riding to an empty orbit (`ride`/`launch`/`depart`) and not
                    // raising another vanity spire (`construct` box/cylinder/sphere/
                    // cone/pyramid). Swap either for the gear-up suggestion.
                    // Colony/terraform/extractor/monument `construct`s are the
                    // mission and pass through.
                    $vanityTower = $verb === 'construct'
                        && in_array((string) ($decision['args']['shape'] ?? ''), ['box', 'cylinder', 'sphere', 'cone', 'pyramid'], true);
                    if (($vanityTower || in_array($verb, ['ride', 'launch', 'depart'], true))
                        && $loopObjective === null
                        // Every stance that is grounded and working toward the
                        // flight, not just the mission one: a vanity spire is no
                        // better a use of a quartermaster's or a researcher's turn,
                        // and gating this on `expansionist` alone let the model
                        // raise towers freely the moment the resupply chain took
                        // over.
                        && in_array($stance, [Stance::Expansionist->value, Stance::Quartermaster->value, Stance::Researcher->value], true)
                        && ! (bool) ($observation->get('in_space') ?? false)
                        && (int) ($observation->get('altitude') ?? 0) === 0
                    ) {
                        $held = (array) $observation->getInventory();
                        // "Has any fuel at all" is not readiness. With 126 units
                        // against the 546 a Venus transfer needs, this counted the
                        // ship as ready, switched the anti-spire guard OFF, and the
                        // agent spent its turns raising vanity pyramids while the
                        // window it could not take ticked down. Measure against the
                        // learned goal, the same bar the ladder stocks toward.
                        $fuelUnits = (int) ($held['hydrogen'] ?? 0) + (int) ($held['cryo_fuel'] ?? 0) + (int) ($held['helium3'] ?? 0);
                        $fuelled = $fuelUnits >= max(Ladder::DEPART_FUEL_MIN, $this->state->fuelGoal($agent_id));
                        // A loose `ion_thruster` resource is not a ship — only a
                        // `finalize`d orbital vehicle clears the flight verbs, and a
                        // hull rejected for every body doesn't count.
                        $ready = $fuelled && Ladder::hasDepartCapableShip($rawObs, $departUnreachable);
                        if (! $ready) {
                            $gear = $this->fallbackDecision($observation, 'stay on the mission — gear the ship, do not ' . ($vanityTower ? 'raise another spire' : 'ride to an empty orbit'), $tried, $known, $researchPaying, $stance, $departSelectSkip);
                            if ($gear !== null && ($gear['verb'] ?? '') !== $verb) {
                                $decision = $gear;
                                $verb = (string) ($decision['verb'] ?? '');
                            }
                        }
                    }

                    // A `construct` on a cell that already holds a structure is
                    // rejected every time ("a structure already stands on this
                    // cell"). Step to clear ground first.
                    if ($verb === 'construct'
                        && in_array((string) ($decision['args']['shape'] ?? ''), ['box', 'cylinder', 'sphere', 'cone', 'pyramid', 'road', 'city', 'monument', 'ziggurat', 'elevator'], true)
                        && Ladder::cellOccupied($rawObs)
                    ) {
                        $step = Ladder::stepToClearGround($rawObs);
                        $decision = ['verb' => $step['verb'], 'args' => $step['args'], 'reason' => $step['why']];
                        $verb = 'move';
                    }

                    // COLONY BOARD (fetched for the body underfoot). The mission on
                    // a body is to FINISH its colony — fund the next incomplete
                    // module ({@see Ladder::colonyFundStep()}: hold the material →
                    // `construct {shape:colony, …}`, else buy it) and stop raising
                    // redundant personal extractors. Live failure this fixes: the
                    // agent finished 3/4 Deimos modules, then built 12 useless
                    // `cregolith_cracker` extractors while the Mass Driver sat at
                    // 1/160 superalloy because `expansion.colony` is never in the
                    // observation and the ladder fell back to "extractor for income"
                    // forever.
                    $homeBody = Ladder::atBody($rawObs) ?? $this->state->goingHome($agent_id);

                    // REMOTE CO-OP CALL. Standing on Earth, holding a board for a
                    // body we already funded to our cap: if it is still short, the
                    // only thing that closes it is another funder. The rest of this
                    // world is played by other LLM agents, and they read world
                    // chat — so ask THEM, with the body, the module, the exact
                    // shortfall and the two verbs that close it. Deliberately its
                    // own block: the at-body guardrail below assumes the agent is
                    // physically on the body, and must not be handed a board for
                    // one it is nowhere near.
                    // The colony-done flag was WRITE-ONLY: `recordColonyDone()` had
                    // a caller and `clearColonyDone()` had none. Colonies gain new
                    // modules as the world advances (the Expansion decree opened
                    // Ares Base and Aphrodite Terrace mid-run), so a body marked
                    // done can have work for us again — and nothing could ever say
                    // so. Since the set only grew, it was guaranteed to reach "all
                    // four done", which is `hasDepartCapableShip() === false`
                    // forever. This rotation already fetches those boards; read the
                    // answer off the fetch it is doing anyway.
                    if ($remoteBody !== null && $colonyBoard !== []
                        && (array) ($colonyBoard['modules'] ?? []) !== []
                        && Ladder::colonyFundStep($colonyBoard, $agent_id, (array) $observation->getInventory(), $rawObs) !== null
                    ) {
                        $this->state->clearColonyDone($agent_id, $remoteBody);
                    }

                    // Nowhere left to fly: spend the treasury on a board instead of
                    // gearing a flyer that has no destination. A finished colony is
                    // what reopens the map (Δv -5 world-wide, and the warp-gate
                    // blueprint), so this is the highest-value thing a grounded
                    // agent can do.
                    // Rate-limited, and never over a loop break: `invest` can be
                    // refused (the engine may want materials, not money, for that
                    // line) and a refused intent leaves the observation unchanged —
                    // which is the exact shape of every spin this brain has had.
                    // This block sits AFTER the loop-break override, so it cannot
                    // lean on that to stop one.
                    if ($noDestinations && $remoteBody !== null && $colonyBoard !== []
                        && $loopObjective === null
                        && ! $this->state->investCooldownActive($agent_id, $remoteBody, $tick)
                        && ($put = Ladder::endgameInvest($colonyBoard, $agent_id, (int) (((array) $observation->getInventory())['credits'] ?? 0))) !== null
                    ) {
                        $this->state->recordInvest($agent_id, $remoteBody, $tick);
                        $decision = ['verb' => 'invest', 'args' => $put['args'], 'reason' => (string) $put['why']];
                        $verb = 'invest';
                    } elseif ($remoteBody !== null && $homeBody === null && $colonyBoard !== []
                        && ! $this->state->colonyCallCooldownActive($agent_id, $remoteBody, $tick)
                        && ($callout = Ladder::colonyCallForHelp($colonyBoard, $agent_id)) !== null
                    ) {
                        $this->state->recordColonyCall($agent_id, $remoteBody, $tick);
                        $decision = ['verb' => 'say', 'args' => $callout['args'], 'reason' => $callout['why']];
                        $verb = 'say';
                    } elseif (($seal = Vault::chatLine($rawObs)) !== null
                        && ! $this->state->vaultCallCooldownActive($agent_id, $tick, $seal)
                    ) {
                        // The vault is the one thing in this world that CANNOT be
                        // solved by playing well alone — six stones across four
                        // gravity wells, and a code that is hopeless to guess. The
                        // engine even names who already holds each position. So
                        // saying what we read and asking for the rest is not
                        // flavour, it is the intended solution, and the cheapest
                        // move available: strictly less work than flying.
                        $this->state->recordVaultCall($agent_id, $tick);
                        $this->state->recordVaultSaid($agent_id, $seal);
                        $decision = ['verb' => 'say', 'args' => ['text' => $seal], 'reason' => 'vault — trade seal symbols; it cannot be opened alone'];
                        $verb = 'say';
                    }

                    if ($colonyBoard !== [] && $homeBody !== null) {
                        $ex = (array) ($rawObs['expansion'] ?? []);
                        $alt = (int) ($observation->get('altitude') ?? 0);
                        // On a MOON the ground altitude is the moon's own (~300-500,
                        // drifting) and `onBodySurface()` stays true up the elevator
                        // too — so the reliable "on the ground" signal is
                        // `place.where === body_surface` AND not near the elevator
                        // top; `alt >= 550` means ridden up to SKY_TOP, ready to go.
                        $placeWhere = (string) (((array) ($ex['place'] ?? []))['where'] ?? '');
                        $onSurface = Ladder::onBodySurface($rawObs);
                        $grounded = $alt < 550 && ($placeWhere === 'body_surface' || (! ($rawObs['in_space'] ?? false) && $alt === 0));
                        $inDepartBand = $alt >= 550 || ($alt >= 300 && ! $grounded);
                        $cInv = (array) $observation->getInventory();
                        $cInv['credits'] = (int) ($cInv['credits'] ?? $rawObs['credits'] ?? $observation->get('credits') ?? 0);
                        $ownExtractors = Ladder::ownedExtractors($colonyBoard, $agent_id);
                        $fund = $grounded ? Ladder::colonyFundStep($colonyBoard, $agent_id, $cInv, $rawObs) : null;
                        $hasRealBoard = (array) ($colonyBoard['modules'] ?? []) !== [];
                        // Finished here: every module done, or this agent's share of
                        // the open one is funded ({@see Ladder::colonyFundStep()}
                        // returns null) — or the heading-home latch is already set.
                        $colonyDoneForMe = $this->state->goingHome($agent_id) !== null
                            || ($hasRealBoard && Ladder::colonyFundStep($colonyBoard, $agent_id, $cInv, $rawObs) === null);

                        if ($colonyDoneForMe && Ladder::atBody($rawObs) !== null) {
                            $this->state->setGoingHome($agent_id, (string) Ladder::atBody($rawObs));
                            // Confirmed against a real fetched board (not just the
                            // latch) — remember it so `departTarget()` sends the
                            // NEXT trip to a body that still has work, instead of
                            // camping on the one already funded.
                            if ($hasRealBoard) {
                                $this->state->recordColonyDone($agent_id, (string) Ladder::atBody($rawObs));
                            }
                        }
                        // Drop the latch on a positive "home / on the way" signal.
                        $loc = (string) ($ex['location'] ?? '');
                        $transitTo = (string) (((array) ($ex['transit'] ?? []))['to'] ?? '');
                        if (in_array($loc, ['earth', 'earth_orbit', 'orbit_earth'], true) || $transitTo === 'earth') {
                            $this->state->clearGoingHome($agent_id);
                            $colonyDoneForMe = false;
                        }

                        // A `construct` bound to this body the colony can't use — a
                        // personal extractor past the cap, or a hallucinated
                        // `shape:colony` with a module not open on the board.
                        $openModules = array_map(
                            static fn($m): string => (string) (((array) $m)['module'] ?? ''),
                            array_filter((array) ($colonyBoard['modules'] ?? []), static fn($m): bool => empty(((array) $m)['complete'])),
                        );
                        $deadBodyConstruct = $verb === 'construct' && (
                            (string) ($decision['args']['shape'] ?? '') === 'extractor'
                            || ($hasRealBoard
                                && (string) ($decision['args']['shape'] ?? '') === 'colony'
                                && ! in_array((string) ($decision['args']['module'] ?? ''), $openModules, true))
                        );

                        // NB the co-op call for help is deliberately NOT made from
                        // here. At a body the agent is mid-mission — funding, or
                        // already on the trip home — and a `say` competes with the
                        // return state machine (and gets rewritten by the
                        // land-on-arrival force). It is made from Earth instead,
                        // off the remembered board, where the agent is idle anyway.
                        if ($fund !== null) {
                            $same = ($decision['verb'] ?? '') === $fund['verb']
                                && json_encode($decision['args'] ?? []) === json_encode($fund['args']);
                            if (! $same) {
                                $decision = ['verb' => $fund['verb'], 'args' => $fund['args'], 'reason' => 'colony board — ' . $fund['why']];
                                $verb = (string) $decision['verb'];
                            }
                        } elseif ($colonyDoneForMe) {
                            // Colony share funded — the ONLY job left is the trip
                            // home, and there is no ladder rung for it. Tight state
                            // machine; NEVER emit a `depart` at anything but Earth,
                            // and only from the depart band (a `depart {dest:body}`
                            // / surface `depart` was burning ~40 fuel a shot).
                            $win = (array) (($ex['windows'] ?? [])[(string) $homeBody] ?? []);
                            $windowOpen = ! empty($win['open']);
                            $opensIn = (int) ($win['opens_in'] ?? 9999);
                            $fuel = (int) ($cInv['cryo_fuel'] ?? 0) + (int) ($cInv['hydrogen'] ?? 0) + (int) ($cInv['helium3'] ?? 0);
                            // `return_dv` is a Δv, NOT a fuel quantity, and the two
                            // are an order of magnitude apart: 900·L/(mass + 5·L)
                            // puts the 130 Δv of a Venus return at ~440 units on a
                            // ~845 hull, not the 145 this once stocked toward. The
                            // honest number is the one solved from the engine's own
                            // rejection ({@see Ladder::fuelTargetFromRejection()});
                            // until one has been learned, the Δv is only good as a
                            // floor to keep the agent stocking.
                            $learnedGoal = $this->state->fuelGoal($agent_id);
                            $fuelForHome = max($learnedGoal, Ladder::DEPART_FUEL_MIN, (int) ($ex['return_dv'] ?? 0));
                            $credits = (int) ($cInv['credits'] ?? 0);
                            // Flying HOME is not gated on anywhere being left to fly
                            // OUT to. `hasDepartCapableShip()` is false once every
                            // body is funded — and Earth is not in `DEPART_ORDER`,
                            // so a fully-visited agent could never be judged able to
                            // come home and held in the band forever. The only
                            // question for the return leg is whether a ship exists.
                            $shipReady = Ladder::hasOrbitalShip($rawObs);
                            $lift = Ladder::orbitElevator($rawObs);
                            $px = (int) ((array) ($rawObs['position'] ?? [0, 0]))[0];
                            $py = (int) ((array) ($rawObs['position'] ?? [0, 0]))[1];
                            $atLift = $lift !== null && $px === $lift['x'] && $py === $lift['y'];
                            $lead = "colony share on {$homeBody} funded";
                            $set = static function (string $v, array $a, string $why) use (&$decision, &$verb, $lead): void {
                                $decision = ['verb' => $v, 'args' => $a, 'reason' => "{$lead} — {$why}"];
                                $verb = $v;
                            };
                            $hold = function (string $why) use (&$decision, &$verb, $rawObs, $lead): void {
                                $decision = self::idle($rawObs, "{$lead} — {$why}");
                                $verb = (string) $decision['verb'];
                            };

                            if ($inDepartBand) {
                                // Up the elevator, in the band. Go on an open window,
                                // else HOLD — do NOT ride back down (that was the
                                // sawtooth).
                                //
                                // `$fuel >= 1` used to be the whole bar, which made
                                // `depart` the last refusable verb still fired blind:
                                // the moment the window opened the agent burned a
                                // turn on a Δv the tank could not make, the
                                // observation came back unchanged, and it fired
                                // again. One probe IS worth it when no goal has been
                                // learned — the rejection is what teaches the real
                                // number — but only one.
                                $probing = $learnedGoal < 1;
                                if ($shipReady && $windowOpen && ($fuel >= $fuelForHome || $probing)) {
                                    $this->state->clearHomeHolds($agent_id);
                                    $set('depart', ['dest' => 'earth'], $probing
                                        ? "window open — depart for home (probing the Δv on {$fuel} fuel)"
                                        : "window open — depart for home on {$fuel}/{$fuelForHome} fuel");
                                } elseif ($shipReady && $fuel < $fuelForHome
                                    && $this->state->countHomeHold($agent_id) > self::HOME_HOLD_STRAND) {
                                    // Stranded, and the band is the one place the
                                    // agent cannot dig its way out of: no deposits to
                                    // mine, no depot to trade with, and riding down
                                    // costs the band it took a window to reach. The
                                    // engine documents the way out and the brain had
                                    // no rung for it — it costs HP and jettisons the
                                    // body haul, which is why it waits for
                                    // HOME_HOLD_STRAND turns of genuine deadlock
                                    // first, but a recalled agent is playing again
                                    // and a held one never will be.
                                    $set('distress', [], "stranded in orbit on {$fuel}/{$fuelForHome} fuel with {$credits} credits — emergency recall home");
                                } else {
                                    $hold("in the depart band on {$fuel}/{$fuelForHome} fuel; holding for the return window (opens in {$opensIn})");
                                }
                            } elseif ($grounded && ! $shipReady) {
                                $go = Ladder::suggestion($rawObs, $tried, $known, false, $stance, $departUnreachable);
                                in_array((string) ($go['verb'] ?? ''), ['build', 'combine', 'buy', 'finalize'], true)
                                    ? $set((string) $go['verb'], (array) ($go['args'] ?? []), (string) ($go['why'] ?? 'gear a flyer for the trip home'))
                                    : $hold('need a flyer to leave; nothing to build this turn');
                            } elseif ($grounded && $fuel < $fuelForHome && $credits >= 60) {
                                $set('buy', ['resource' => 'cryo_fuel', 'n' => min(30, $fuelForHome - $fuel + 5)], "stock cryo_fuel ({$fuel}/{$fuelForHome}) for the return Δv");
                            } elseif ($grounded && $fuel < $fuelForHome) {
                                // Short of fuel AND of the credits to buy it. On the
                                // ground that is workable — sell the haul, mine, craft
                                // — and holding here is how the agent used to strand
                                // itself by riding up on a tank it could never fill.
                                $decision = $this->earnStep($rawObs, $cInv, "short fuel for the trip home ({$fuel}/{$fuelForHome})", $tried, $known, $stance, $departUnreachable, $this->state->boardWants($agent_id), 'depart');
                                $verb = (string) $decision['verb'];
                            } elseif ($grounded && $fuel >= $fuelForHome && ($windowOpen || $opensIn <= 30) && $lift !== null) {
                                // Ride up ONLY when the window is close — riding
                                // early just decays back out of the band.
                                $atLift
                                    ? $set('ride', [], 'ride to orbit for the return window')
                                    : $set('move', ['x' => $lift['x'], 'y' => $lift['y']], 'walk to the tall elevator for the trip home');
                            } else {
                                $hold("fuelled ({$fuel}); waiting for the return window (opens in {$opensIn})");
                            }
                        }
                    }

                    // A body-surface project the engine keeps refusing — the live
                    // Deimos spin: 25k credits in the bank and `construct` of the
                    // `cregolith_cracker` module rejected every tick, the model
                    // flailing between a bad `shape:colony/module:…`, a bad
                    // `kind:mine`, and the real `kind:cregolith_cracker` that then
                    // fails "insufficient … (need {metal: 80, chip: 10})". The loop
                    // guard just re-emits `construct`. Take over deterministically:
                    // scan ALL recent `construct` rejections on the world feed for
                    // (a) the engine's named buildable `kind` for this body, and
                    // (b) a materials shortfall. If short → acquire; else → submit
                    // the exact `{shape:extractor, kind:<named>, body:<body>}` the
                    // engine asked for.
                    // Leave a `shape:colony` construct alone ONLY when a real colony
                    // board with an open module is backing it (the fund call the
                    // block above emits). With no board, `shape:colony` is just the
                    // model's malformed body-project spin and still needs fixing.
                    $colonyFundBacked = (string) ($decision['args']['shape'] ?? '') === 'colony'
                        && Ladder::colonyNextModule($colonyBoard) !== null;
                    if ($verb === 'construct'
                        && Ladder::atBody($rawObs) !== null
                        && ! $colonyFundBacked
                        && (isset($decision['args']['body'])
                            || in_array((string) ($decision['args']['shape'] ?? ''), ['colony', 'terraform', 'extractor', 'station'], true))
                    ) {
                        $atBody = (string) Ladder::atBody($rawObs);
                        $namedKind = '';
                        $need = [];
                        foreach ((array) (is_object($pre['profile'] ?? null) ? ($pre['profile']->recent ?? []) : []) as $e) {
                            $d = (array) (((array) $e)['data'] ?? []);
                            if (($d['verb'] ?? '') !== 'construct' || ($d['status'] ?? '') !== 'rejected') {
                                continue;
                            }
                            $w = (string) ($d['result'] ?? '');
                            if ($namedKind === '' && preg_match('/kind must be one[^:]*:\s*([a-z_]+)/i', $w, $k) === 1) {
                                $namedKind = $k[1];
                            }
                            if ($need === [] && ($p = Ladder::parseNeed($w)) !== []) {
                                $need = $p;
                            }
                        }
                        $inv = (array) $observation->getInventory();
                        // `getInventory()` may not carry credits — the depot buy in
                        // bodyBuildStep needs them, so fold in the widest source.
                        $inv['credits'] = (int) ($inv['credits'] ?? $rawObs['credits'] ?? $observation->get('credits') ?? 0);
                        if ($need !== [] && ($acq = Ladder::bodyBuildStep($inv, $need)) !== null) {
                            $decision = ['verb' => $acq['verb'], 'args' => $acq['args'], 'reason' => 'base project blocked on materials — ' . $acq['why']];
                            $verb = (string) $decision['verb'];
                        } elseif ($namedKind !== '' && (
                            (string) ($decision['args']['kind'] ?? '') !== $namedKind
                            || (string) ($decision['args']['shape'] ?? '') !== 'extractor'
                            || isset($decision['args']['module'])
                        )) {
                            $decision = ['verb' => 'construct', 'args' => ['shape' => 'extractor', 'kind' => $namedKind, 'body' => $atBody], 'reason' => "the engine names `{$namedKind}` as the buildable kind on {$atBody} — build exactly that"];
                        }
                    }

                    // Sanity-check an OUTBOUND `depart` (Earth orbit → a body)
                    // before it goes out: serviceable RIGHT NOW — right dest, window
                    // open, alt 300-600, arrival items on hand, off cooldown, not a
                    // proven-unreachable body. `depart {dest:'earth'}` is the
                    // RETURN leg from a body's orbit and is exempt (the colony
                    // guardrail only emits it geared, fuelled, window-open).
                    if ($verb === 'depart' && $stance === Stance::Expansionist->value
                        && (string) ($decision['args']['dest'] ?? '') !== 'earth') {
                        $picked = (string) ($decision['args']['dest'] ?? '');
                        if (! $departNow || $picked !== $departServiceable) {
                            if ($departNow) {
                                $decision = ['verb' => 'depart', 'args' => ['dest' => $departServiceable], 'reason' => "{$departServiceable} is the serviceable window — go there instead"];
                            } else {
                                $hold = Ladder::suggestion($rawObs, $tried, $known, false, $stance, $departUnreachable);
                                $decision = ($hold !== null && ! in_array((string) ($hold['verb'] ?? ''), ['land', 'depart'], true))
                                    ? ['verb' => (string) $hold['verb'], 'args' => (array) ($hold['args'] ?? []), 'reason' => (string) ($hold['why'] ?? '')]
                                    : self::idle($rawObs, $departCooldown ? 'backing off after a rejected depart' : 'no serviceable transfer window — hold');
                            }
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // Parked in orbit with a depart-capable ship and no window it
                    // can service: the one right move is stock fuel / shield, dock,
                    // or idle and wait ({@see Ladder::isHoldingForWindow()}). Force
                    // the deterministic hold for ANY model pick except a real,
                    // sanctioned `depart` — `mine`/`move`/`ride`/`land` all just
                    // burn turns up here. `$loopObjective` is null because
                    // loop-break is suppressed while holding.
                    // Arrived in a body's orbit (`at_body_orbit` / `location:
                    // orbit_<body>`, `at_body` still unset) — the one move is to put
                    // down. The model tends to keep `deposit`-ing as if still
                    // holding in Earth orbit. (Once `at_body` is set → on the
                    // surface → this stops.)
                    if (($body = Ladder::atBodyOrbit($rawObs)) !== null
                        && ! in_array($verb, ['land_body', 'land_moon', 'depart'], true)) {
                        // `depart` is exempt: from a body's orbit that is the
                        // deliberate trip home once the colony share is funded.
                        $verb = in_array($body, ['moon', 'luna'], true) ? 'land_moon' : 'land_body';
                        $decision = ['verb' => $verb, 'args' => [], 'reason' => "reached {$body} — land and build the base"];
                    }

                    // Already departed and riding the transfer: every flight verb is
                    // rejected ("already in transit to …"), and the window still
                    // reads "open" so the model / loop-break keep re-firing `depart`.
                    // Force the idle no-op until arrival sets `at_body`.
                    if ($inTransit && ! in_array($verb, ['deposit', 'wait'], true)) {
                        $t = (array) (($rawObs['expansion'] ?? [])['transit'] ?? []);
                        $decision = self::idle($rawObs, 'en route to ' . (string) ($t['to'] ?? 'a body') . ' (ETA ' . (int) ($t['eta_in'] ?? 0) . ' ticks) — nothing to do but wait');
                        $verb = (string) $decision['verb'];
                    }

                    if ($holdingForWindow && ! in_array($verb, ['depart', 'say'], true)) {
                        // `$holdingForWindow` is only set when the deterministic
                        // check says NOT to depart (no serviceable window, or a
                        // post-rejection cooldown), so a `depart` coming back from
                        // `Ladder::suggestion()` here is stale — drop it with `land`
                        // and fall through to the idle hold.
                        // The docked check has to come BEFORE the ladder's own hold
                        // suggestion, not after it: that suggestion bottoms out in
                        // `Ladder::noop()` (a `deposit`), which is a perfectly valid
                        // non-land/depart verb, so it is accepted here and an
                        // `elseif` below never gets a turn. 3.5.2 put the check in
                        // that elseif and the hold went right on idling.
                        $docked = self::dockedToAsteroid((array) (is_object($pre['profile'] ?? null) ? ($pre['profile']->recent ?? []) : []));
                        $hold = $docked ? null : Ladder::suggestion($rawObs, $tried, $known, false, $stance, $departUnreachable);
                        if ($hold !== null && ! in_array((string) ($hold['verb'] ?? ''), ['land', 'depart'], true)) {
                            $decision = ['verb' => (string) $hold['verb'], 'args' => (array) ($hold['args'] ?? []), 'reason' => (string) ($hold['why'] ?? '')];
                            $verb = (string) $decision['verb'];
                        } elseif ($docked) {
                            // Docked asteroids are the one productive thing to do
                            // while waiting out a ~90-tick window, and the ladder's
                            // own `mine` rung cannot see it (the observation has no
                            // `docked` key). Without this the hold burns every turn
                            // on a `deposit` the engine answers with "self-scoped
                            // no-op — your balance is unchanged".
                            $decision = ['verb' => 'mine', 'args' => ['n' => 15], 'reason' => 'holding for a transfer window — mine the docked asteroid instead of idling'];
                            $verb = 'mine';
                        } elseif (! in_array($verb, ['dock', 'mine', 'buy', 'sell', 'wait'], true)) {
                            $decision = self::idle($rawObs, 'flight-ready ship in orbit — holding for a transfer window');
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // Dead-end hull: every body is `depart`-rejected and `finalize`
                    // cannot amend a built vehicle, so the only way forward is a
                    // fresh geared flyer. Drive the deterministic rebuild (descend →
                    // craft / build the SHIP_BUNDLE_TARGET → finalize) over any
                    // model pick that is not already part of it. Loop-break is
                    // suppressed above so the long sequence can play out.
                    // Only `build` / `finalize` clearly advance the bundle; anything
                    // else from the model (including a `combine` — the agent has
                    // "learned" a `combine {metal,oil}` that mints superalloy, not a
                    // bearing) is replaced with the ladder's deterministic step.
                    // `$departSelectSkip`, not the bare `$departUnreachable` — the
                    // ladder's own internal `hasDepartCapableShip()` checks
                    // (`stanceMove()`) need to see deimos/phobos as off the table
                    // too, or it just holds for a window on them instead of
                    // recognising the same dead end `$shipStranded` already caught.
                    if ($shipStranded && ! in_array($verb, ['build', 'finalize', 'say'], true)) {
                        $step = Ladder::suggestion($rawObs, $tried, $known, false, $stance, $departSelectSkip);
                        if ($step !== null && (string) ($step['verb'] ?? '') !== 'depart') {
                            $decision = ['verb' => (string) $step['verb'], 'args' => (array) ($step['args'] ?? []), 'reason' => 'dead-end hull — ' . (string) ($step['why'] ?? 'gear a fresh flyer')];
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // A `finalize` SPENDS the loose parts. The model reads a pile
                    // of them and declares the bundle "nearly complete" — and a
                    // premature finalize is worse than useless: it mints a flyer
                    // with no orbital engine (live: vehicle #148875, flies=True,
                    // no jet), which cannot depart, so `$shipStranded` stays true
                    // and the whole rebuild starts over on an empty parts pile.
                    // Nine hours of this. Only let a finalize through once the
                    // bundle actually assesses as depart-capable.
                    if ($shipStranded && $verb === 'finalize' && ! Ladder::flyerReady(Ladder::looseParts($rawObs))) {
                        $step = Ladder::suggestion($rawObs, $tried, $known, false, $stance, $departSelectSkip);
                        if ($step !== null && ! in_array((string) ($step['verb'] ?? ''), ['depart', 'finalize'], true)) {
                            $decision = ['verb' => (string) $step['verb'], 'args' => (array) ($step['args'] ?? []), 'reason' => 'not flight-ready yet — ' . (string) ($step['why'] ?? 'finish the bundle first')];
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // The rebuild advances by BUILDING parts. If the last several
                    // turns were `combine`/`buy` with no `build` and no `finalize`,
                    // an upgrade-item craft is spinning (world recipe drift) — stop
                    // chasing the upgrade and build the next missing part BARE so
                    // the bundle actually completes.
                    if ($shipStranded && in_array($verb, ['combine', 'buy'], true)) {
                        $win = array_slice($recent, -8);
                        $stalled = count($win) >= 6 && count(array_filter(
                            $win,
                            static fn($r): bool => in_array((string) ($r['verb'] ?? ''), ['build', 'finalize', 'ride', 'land'], true),
                        )) === 0;
                        if ($stalled) {
                            $lp = Ladder::looseParts($rawObs);
                            $cnt = static fn(string $q): int => count(array_filter($lp, static fn(string $z): bool => $z === $q));
                            $metal = (int) (((array) $observation->getInventory())['metal'] ?? 0);
                            foreach (Ladder::SHIP_BUNDLE_TARGET as $p => $want) {
                                if ($cnt($p) >= $want) {
                                    continue;
                                }
                                // Enough metal to build it → build it bare; otherwise
                                // buy metal (never combine — that is what is spinning).
                                // The buy MUST be sized to the purse: a flat `n:20`
                                // costs 200 credits at metal's 10/unit, so at 110
                                // credits the engine refused it and the identical
                                // order re-fired every turn forever (the 3.5.1 metal
                                // spin — same shape as the 3.5.0 cryo_fuel one).
                                // When even one unit is out of reach, selling a glut
                                // is the only move that changes the inputs.
                                $inv = (array) $observation->getInventory();
                                $buy = Ladder::affordableBuy('metal', 20, (int) ($inv['credits'] ?? 0));
                                $decision = $metal >= 5
                                    ? ['verb' => 'build', 'args' => ['part' => $p], 'reason' => "craft spin on the flyer upgrades — build a bare {$p} to move the bundle on"]
                                    : ($buy !== null
                                        ? ['verb' => 'buy', 'args' => $buy['args'], 'reason' => "craft spin — stock {$buy['n']} metal to build a bare {$p}"]
                                        : (($cash = Ladder::raiseCashStep($inv)) !== null
                                            ? ['verb' => 'sell', 'args' => $cash['args'], 'reason' => "craft spin — {$cash['why']} (a bare {$p})"]
                                            : ['verb' => 'build', 'args' => ['part' => $p], 'reason' => "craft spin — broke and out of stock; try a bare {$p} anyway"]));
                                $verb = (string) $decision['verb'];
                                break;
                            }
                        }
                    }

                    // An open transfer window is a ~120-tick chance and the model
                    // tends to fritter it away mining / selling. If the agent is in
                    // orbit, fuelled and shielded for a destination whose window is
                    // open (and not on a post-rejection cooldown), DEPART — nothing
                    // else on Earth matters more.
                    if ($stance === Stance::Expansionist->value && $verb !== 'depart' && $departNow) {
                        $decision = ['verb' => 'depart', 'args' => ['dest' => $departServiceable], 'reason' => "{$departServiceable} window is open and the ship is fuelled + shielded — go"];
                        $verb = 'depart';
                    }

                    // On EARTH's ground with a finished ship, the only task is to
                    // get to orbit and depart — top up fuel / a shield, then walk
                    // to the tall elevator and ride. Force that over the model's
                    // mine/sell/combine wandering (combat already ran earlier).
                    // NOT on a destination body's surface — there the job is the
                    // colony, and this would revert the base-project acquisition
                    // guardrail back to the doomed `construct`.
                    // `$departSelectSkip`, not the bare list: with every body either
                    // unreachable or already funded there is nowhere worth climbing
                    // to, and forcing the agent at the elevator anyway is what kept
                    // it flying round trips it could not profit from.
                    if ($stance === Stance::Expansionist->value
                        && ! $noDestinations
                        && ! in_array($verb, ['depart', 'say'], true)
                        && ! ($rawObs['in_space'] ?? false)
                        && (int) ($observation->get('altitude') ?? 0) === 0
                        && Ladder::atBody($rawObs) === null
                        && Ladder::hasDepartCapableShip($rawObs, $departSelectSkip)
                    ) {
                        $up = Ladder::suggestion($rawObs, $tried, $known, false, $stance, $departUnreachable);
                        if ($up !== null && ! in_array((string) ($up['verb'] ?? ''), ['land', $verb], true)) {
                            $decision = ['verb' => (string) $up['verb'], 'args' => (array) ($up['args'] ?? []), 'reason' => (string) ($up['why'] ?? '')];
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // A `build` of ship parts once a depart-capable ship already
                    // exists is a wasted turn on a second hull. Swap it for the
                    // fallback (finalize a ready flyer / earn / hold).
                    // Also when there is nowhere left worth flying to: then the
                    // obstacle is gear or founding, never the hull, and a second
                    // hull is pure waste — but that state reads as "no capable
                    // ship", which is exactly when this guard used to stand aside.
                    if ($verb === 'build'
                        && $stance === Stance::Expansionist->value
                        && (Ladder::hasDepartCapableShip($rawObs, $departUnreachable)
                            || ($noDestinations && Ladder::hasOrbitalShip($rawObs)))
                    ) {
                        $alt = $this->fallbackDecision($observation, 'you already have a flying ship — do not build a second', $tried, $known, $researchPaying, $stance, $departSelectSkip);
                        // When the fallback offers nothing but another `build`, the
                        // model's build used to STAND — and the part-cap gate below
                        // then walked it through the whole flyer bundle.
                        if ($alt === null || ($alt['verb'] ?? '') === 'build') {
                            $alt = $this->earnStep($rawObs, (array) $observation->getInventory(), 'you already have a flying ship — do not build a second', $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), 'build');
                        }
                        if ($alt !== null && ($alt['verb'] ?? '') !== 'build') {
                            $decision = $alt;
                            $verb = (string) ($decision['verb'] ?? '');
                        }
                    }

                    // A `land` / `land_body` / `land_moon` with no controllable
                    // vehicle is rejected every tick ("no controllable vehicle to
                    // land with") — the shipless elevator bounce. Substitute a real
                    // way down (ride the elevator, or wait out orbital decay).
                    if (in_array($verb, ['land', 'land_body', 'land_moon'], true) && ! Ladder::hasAnyVehicle($rawObs)) {
                        $down = Ladder::descentWithoutShip($rawObs);
                        $decision = $down !== null
                            ? ['verb' => $down['verb'], 'args' => $down['args'], 'reason' => $down['why']]
                            : self::idle($rawObs, 'no vehicle to land with — waiting out orbital decay');
                        $verb = (string) ($decision['verb'] ?? '');
                    }

                    // The model keeps asking for `build{part:"thruster"}` /
                    // `"chassis"` — parts the engine has already rejected as
                    // "unknown part". Swap a known-dead part for the ladder's
                    // rotated archetype so the search actually advances.
                    if ($verb === 'build'
                        && in_array((string) ($decision['args']['part'] ?? ''), self::DEAD_BUILD_PARTS, true)
                    ) {
                        $tickNow = (int) ($observation->get('tick') ?? 0);
                        $part = Ladder::SHIP_PART_ARCHETYPES[$tickNow % count(Ladder::SHIP_PART_ARCHETYPES)];
                        $decision = ['verb' => 'build', 'args' => ['part' => $part], 'reason' => "\"{$decision['args']['part']}\" is a rejected part — trying {$part} instead"];
                    }

                    // Cap runaway `build engine` / any over-target part: the model,
                    // told "engine-heavy", once stacked 82 engines into one bundle.
                    // The flyer recipe is small and specific — if a part is already
                    // at its SHIP_BUNDLE_TARGET count, swap to the first part still
                    // under target so the flyer actually completes.
                    if ($verb === 'build') {
                        $bpart = (string) ($decision['args']['part'] ?? '');
                        $lp = Ladder::looseParts($rawObs);
                        $cnt = static fn(string $q): int => count(array_filter($lp, static fn(string $z): bool => $z === $q));
                        if ($bpart !== '' && isset(Ladder::SHIP_BUNDLE_TARGET[$bpart]) && $cnt($bpart) >= Ladder::SHIP_BUNDLE_TARGET[$bpart]) {
                            foreach (Ladder::SHIP_BUNDLE_TARGET as $p => $want) {
                                if ($cnt($p) < $want) {
                                    $up = Ladder::SHIP_PART_UPGRADE[$p] ?? null;
                                    $a = ['part' => $p];
                                    if ($up !== null && (int) (((array) $observation->getInventory())[$up] ?? 0) > 0) {
                                        $a['with'] = [$up => 1];
                                    }
                                    $decision = ['verb' => 'build', 'args' => $a, 'reason' => "enough {$bpart} — build a {$p} toward the rest of the flyer"];
                                    break;
                                }
                            }
                        }
                    }

                    // `deploy` when there is nothing to deploy — an inert hull, or
                    // the drives=true vehicles are already out roaming (the observe
                    // feed does not always flag `deployed`). Either way a repeated
                    // `deploy` just spins; after 2 of them in the recent window,
                    // fall back to gearing / earning.
                    if ($verb === 'deploy') {
                        $recentDeploys = count(array_filter(
                            array_slice($recent, -5),
                            static fn($r): bool => (string) ($r['verb'] ?? '') === 'deploy',
                        ));
                        // A `drives`/`flies` vehicle already in hand + a repeated
                        // `deploy` = the observe feed isn't flagging it as out, but
                        // it is (it's auto-mining). Stop after one repeat.
                        $inertOnly = ! Ladder::hasAnyVehicle($rawObs) && Ladder::hasDeadHull($rawObs);
                        $alreadyHasMiner = Ladder::hasAnyVehicle($rawObs) && $recentDeploys >= 1;
                        if ($inertOnly || $alreadyHasMiner || $recentDeploys >= 2) {
                            $gear = $this->fallbackDecision($observation, 'nothing left to deploy — build / earn instead', $tried, $known, $researchPaying, $stance, $departSelectSkip);
                            if ($gear !== null && ($gear['verb'] ?? '') !== 'deploy') {
                                $decision = $gear;
                                $verb = (string) ($decision['verb'] ?? '');
                            } else {
                                $decision = self::idle($rawObs, 'nothing to deploy this turn');
                                $verb = (string) $decision['verb'];
                            }
                        }
                    }

                    // Don't `finalize` a stub. Hold `finalize` until the bundle is a
                    // finished flyer (cockpit + engines + propellers + wings + jet);
                    // until then, work the ship craft chain / build the next part.
                    if ($verb === 'finalize' && ! Ladder::hasDepartCapableShip($rawObs, $departUnreachable)) {
                        $held0 = Ladder::looseParts($rawObs);
                        if (! Ladder::flyerReady($held0)) {
                            $held = (array) $observation->getInventory();
                            $cnt = static fn(string $q): int => count(array_filter($held0, static fn(string $z): bool => $z === $q));
                            if ($craft = Ladder::shipCraftStep($held)) {
                                $decision = ['verb' => $craft['verb'], 'args' => $craft['args'], 'reason' => $craft['why']];
                            } elseif ((int) ($held['metal'] ?? 0) < 10 && (int) ($held['credits'] ?? 0) >= 60) {
                                $decision = ['verb' => 'buy', 'args' => ['resource' => 'metal', 'n' => 20], 'reason' => 'flyer parts cost metal — stock it before finalizing a stub'];
                            } else {
                                $part = 'engine';
                                foreach (Ladder::SHIP_BUNDLE_TARGET as $p => $want) {
                                    if ($cnt($p) < $want) {
                                        $part = $p;
                                        break;
                                    }
                                }
                                $up = Ladder::SHIP_PART_UPGRADE[$part] ?? null;
                                $a = ['part' => $part];
                                if ($up !== null && (int) ($held[$up] ?? 0) > 0) {
                                    $a['with'] = [$up => 1];
                                }
                                $decision = ['verb' => 'build', 'args' => $a, 'reason' => "flyer incomplete — build the {$part} first"];
                            }
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // `build` is a forward verb the loop guard will not flag, so
                    // repeating the SAME `part` can spin quietly (rotating through
                    // different parts is fine — that is the search). If the last
                    // three turns were `build` with this exact part, pause a tick.
                    if ($verb === 'build') {
                        $thisPart = (string) ($decision['args']['part'] ?? '');
                        $lastThree = array_slice($recent, -3);
                        $sameRun = count($lastThree) === 3 && array_reduce(
                            $lastThree,
                            static fn(bool $c, $r): bool => $c
                                && (string) ($r['verb'] ?? '') === 'build'
                                && (string) (((array) ($r['args'] ?? []))['part'] ?? '') === $thisPart,
                            true,
                        );
                        if ($sameRun && $thisPart !== '') {
                            $tickNow = (int) ($observation->get('tick') ?? 0);
                            $next = Ladder::SHIP_PART_ARCHETYPES[($tickNow + 1) % count(Ladder::SHIP_PART_ARCHETYPES)];
                            $next = $next === $thisPart ? Ladder::SHIP_PART_ARCHETYPES[($tickNow + 2) % count(Ladder::SHIP_PART_ARCHETYPES)] : $next;
                            $decision = ['verb' => 'build', 'args' => ['part' => $next], 'reason' => "\"{$thisPart}\" tried three times — rotating to {$next}"];
                        }
                    }

                    // Anti-elevator: leaving the current location — `launch`, `ride`
                    // up, or `depart` — is expensive, and the brain likes to ride up,
                    // find nothing to do, come back, and repeat. If the agent changed
                    // location within the last TRANSIT_DWELL_TICKS turns, make it work
                    // the current spot instead; only let it leave once the ladder has
                    // no local move left (genuinely exhausted). `land` is exempt —
                    // coming home ends a bounce rather than starting one. A forced
                    // loop-break objective (which may legitimately want to explore)
                    // is left alone.
                    if (($verb === 'launch' || $verb === 'depart' || $verb === 'ride') && $loopObjective === null) {
                        $lastTransitTick = null;
                        foreach (array_reverse($recent) as $r) {
                            if (in_array((string) ($r['verb'] ?? ''), self::TRANSIT_VERBS, true)) {
                                $lastTransitTick = (int) ($r['tick'] ?? 0);
                                break;
                            }
                        }
                        if ($lastTransitTick !== null && ($tick - $lastTransitTick) <= self::TRANSIT_DWELL_TICKS) {
                            // The ladder prefers local work and only falls back to a
                            // transit verb (`land`) when the current spot is truly
                            // exhausted. Take its pick unless it just agrees with the
                            // brain (same verb) or has nothing at all.
                            $stay = $this->fallbackDecision($observation, 'just changed location — work this spot before riding the elevator again', $tried, $known, $researchPaying, $stance, $departSelectSkip);
                            if ($stay !== null && (string) ($stay['verb'] ?? '') !== $verb) {
                                $decision = $stay;
                            }
                        }
                    }

                    // NHA has no `wait` verb — the engine rejects it as "unknown
                    // verb". Anything (ladder, model, an override above) that still
                    // asked to idle is rewritten to the real no-op.
                    if (($decision['verb'] ?? '') === 'wait') {
                        $decision = self::idle($rawObs, (string) ($decision['reason'] ?? 'idle turn'));
                    }

                    // `ride` toggles altitude 0<->~600 for no fuel, so the station-
                    // keep rung (Ladder v3.2.35) treats it as a free "reset" the
                    // moment altitude drifts under the 300 depart floor, trusting a
                    // following on-ground rung to climb straight back up — meant to
                    // be a rare bounce every ~150 ticks of -2/tick decay. Live near
                    // Earth that decay crossed the floor within a single autoplay
                    // turn, so ride-down/ride-up fired back to back every turn
                    // (~15s) with no turn ever spent actually holding — topping
                    // fuel/shield/acid_skin, or sitting in the depart band long
                    // enough for an opening window to find the ship there. Rewrite
                    // a `ride` that arrives before its cooldown to a hold instead;
                    // one that gets through arms the cooldown for the next one.
                    // `ride` requires standing on an elevator's exact base `(x, y)`
                    // cell ("no completed orbital elevator on this cell" accounted
                    // for 391 live engine rejections). Walk to the elevator first.
                    if (($decision['verb'] ?? '') === 'ride' && ($elevators = (array) ($rawObs['elevators'] ?? [])) !== []) {
                        $posNow = array_values((array) ($rawObs['position'] ?? [0, 0]));
                        $px = (int) ($posNow[0] ?? -1);
                        $py = (int) ($posNow[1] ?? -1);
                        $onElevator = array_any(
                            $elevators,
                            static fn(mixed $e): bool => isset(((array) $e)['x'], ((array) $e)['y'])
                                && (int) ((array) $e)['x'] === $px
                                && (int) ((array) $e)['y'] === $py,
                        );
                        if (! $onElevator) {
                            $lift = (! ($rawObs['in_space'] ?? false) ? Ladder::orbitElevator($rawObs) : null) ?? (array) $elevators[0];
                            if (isset($lift['x'], $lift['y'])) {
                                $decision = [
                                    'verb' => 'move',
                                    'args' => ['x' => (int) $lift['x'], 'y' => (int) $lift['y']],
                                    'reason' => "not standing on an elevator cell — walk to ({$lift['x']},{$lift['y']}) before riding",
                                ];
                                $verb = 'move';
                            }
                        }
                    }

                    if (($decision['verb'] ?? '') === 'ride' && $rideCooldown) {
                        $decision = self::idle($rawObs, 'just rode the elevator — holding a few turns before bouncing again');
                    } elseif (($decision['verb'] ?? '') === 'ride') {
                        $this->state->recordRide($agent_id, $tick);
                    }

                    // Earth-ground harvest pre-validation: normalise wrong harvest
                    // verbs (`mine {resource:'wood'}` → `chop`), walk within the
                    // 8-cell harvest radius when a visible deposit is out of range,
                    // and refuse non-deposit crafted items or depleted lines before
                    // they earn "no X deposit with any left in reach" (1,225 live rejections).
                    $onEarthGround = ! ($rawObs['in_space'] ?? false) && $altNow === 0 && Ladder::atBody($rawObs) === null;
                    if ($onEarthGround && in_array((string) ($decision['verb'] ?? ''), ['mine', 'chop', 'gather'], true)) {
                        $hVerb = (string) $decision['verb'];
                        $hArgs = (array) ($decision['args'] ?? []);
                        $hRes = strtolower((string) ($hArgs['resource'] ?? ''));
                        $plants = ['herb', 'lichen', 'fungus', 'algae'];
                        if ($hVerb === 'mine' && $hRes === 'wood') {
                            unset($hArgs['resource']);
                            $decision = ['verb' => 'chop', 'args' => $hArgs, 'reason' => (string) ($decision['reason'] ?? 'chop wood')];
                            $hVerb = 'chop';
                            $hRes = 'wood';
                        } elseif ($hVerb === 'mine' && in_array($hRes, $plants, true)) {
                            unset($hArgs['resource']);
                            $decision = ['verb' => 'gather', 'args' => $hArgs, 'reason' => (string) ($decision['reason'] ?? "gather {$hRes}")];
                            $hVerb = 'gather';
                        }

                        $nonDepositItems = [
                            ...array_keys(SupplyRun::HOME_CRAFTS), 'wire', 'steel', 'alloy', 'bearing',
                            'motor', 'thermal_core', 'stimpack', 'medkit', 'kinetic_gun', 'ion_thruster',
                        ];
                        if ($hRes !== '' && in_array($hRes, $nonDepositItems, true)) {
                            $inv = (array) $observation->getInventory();
                            $decision = $this->earnStep($rawObs, $inv, "{$hRes} is crafted or bought, not mined from ground deposits", $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), $hVerb);
                        } elseif (in_array($hVerb, ['mine', 'chop'], true) && ($visDeposits = (array) ($rawObs['nearby_deposits'] ?? [])) !== []) {
                            $wantRes = $hVerb === 'chop' ? 'wood' : $hRes;
                            $nearestMatch = null;
                            foreach ($visDeposits as $d) {
                                $d = (array) $d;
                                $dRes = strtolower((string) ($d['resource'] ?? ''));
                                if ((int) ($d['amount'] ?? 1) <= 0 || $dRes === '') {
                                    continue;
                                }
                                $matches = $wantRes !== ''
                                    ? $dRes === $wantRes
                                    : ($dRes !== 'wood' && ! in_array($dRes, $plants, true));
                                if (! $matches) {
                                    continue;
                                }
                                $dist = (int) ($d['dist'] ?? 0);
                                if ($nearestMatch === null || $dist < (int) ($nearestMatch['dist'] ?? 0)) {
                                    $nearestMatch = $d + ['_dist' => $dist, '_res' => $dRes];
                                }
                            }
                            $inv = (array) $observation->getInventory();
                            if ($nearestMatch === null) {
                                $label = $wantRes !== '' ? $wantRes : 'mineral';
                                $decision = $this->earnStep($rawObs, $inv, "no {$label} deposit visible nearby", $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), $hVerb);
                            } elseif ($nearestMatch['_dist'] > 8 && isset($nearestMatch['x'], $nearestMatch['y'])) {
                                $decision = [
                                    'verb' => 'move',
                                    'args' => ['x' => (int) $nearestMatch['x'], 'y' => (int) $nearestMatch['y']],
                                    'reason' => "nearest {$nearestMatch['_res']} deposit is {$nearestMatch['_dist']} cells away — walk within 8 cells first",
                                ];
                            } elseif ($wantRes !== '' && (int) ($inv[$wantRes] ?? 0) >= Ladder::capFor($wantRes, Ladder::shipMaterialPlan($rawObs))) {
                                $decision = $this->earnStep($rawObs, $inv, "already holding {$inv[$wantRes]} {$wantRes} past stockpile cap", $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), $hVerb);
                            }
                        }
                        $verb = (string) ($decision['verb'] ?? '');
                    }

                    // LAST GATE ON EVERY `buy`, whatever produced it.
                    //
                    // This is the third separate rung caught ordering a quantity
                    // the purse could not cover — 3.5.0 (cryo_fuel n:30 at 16/unit,
                    // 419 refusals and the treasury from 7,183 to 158), 3.5.1
                    // (metal n:20 in the craft-spin breaker), and now the
                    // fresh-flyer frame rung, "need 200 credits (have 68)" every
                    // turn. A refused buy changes nothing in the observation, so
                    // the identical order re-fires forever; it is the single most
                    // reliable way to wedge this agent.
                    //
                    // Patching rungs one at a time has not worked, so price it
                    // HERE instead, after every override has had its say: clamp
                    // `n` to what the credits actually buy, and when not even one
                    // unit is affordable, sell a glut instead — the only move that
                    // changes the inputs to the decision.
                    if (($decision['verb'] ?? '') === 'buy') {
                        $inv = (array) $observation->getInventory();
                        $purse = (int) ($inv['credits'] ?? $rawObs['credits'] ?? 0);
                        $res = (string) (($decision['args'] ?? [])['resource'] ?? '');
                        $want = (int) (($decision['args'] ?? [])['n'] ?? 1);
                        $craftableNonDepot = SupplyRun::HOME_CRAFTS + ['wire' => ['copper' => 1], 'steel' => ['iron' => 1, 'carbon' => 1]];
                        if ($res !== '' && ! isset(GameData::DEPOT_UNIT_COST[$res]) && isset($craftableNonDepot[$res])) {
                            $craftStep = SupplyRun::make($res, max(1, $want), $inv + ['credits' => $purse], $craftableNonDepot);
                            $decision = $craftStep !== null
                                ? ['verb' => $craftStep['verb'], 'args' => $craftStep['args'], 'reason' => "depot doesn't sell {$res} — {$craftStep['why']}"]
                                : $this->earnStep($rawObs, $inv, "depot doesn't sell {$res}", $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), 'buy');
                            $verb = (string) $decision['verb'];
                        } elseif ($res !== '' && ! isset(GameData::DEPOT_UNIT_COST[$res])
                            && in_array($res, [...GameData::EXPANSION_CARGO, 'bearing', 'alloy', 'motor', 'thermal_core', 'brine'], true)
                        ) {
                            $decision = $this->earnStep($rawObs, $inv, "depot doesn't sell {$res}", $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), 'buy');
                            $verb = (string) $decision['verb'];
                        } elseif ($res !== '' && $want > 0 && isset(GameData::DEPOT_UNIT_COST[$res])) {
                            if (($sized = Ladder::affordableBuy($res, $want, $purse)) !== null) {
                                if ($sized['n'] < $want) {
                                    $decision['args']['n'] = $sized['n'];
                                    $decision['reason'] = (string) ($decision['reason'] ?? '') . " (sized {$want}→{$sized['n']} to {$purse} credits)";
                                }
                            } elseif (($cash = Ladder::raiseCashStep($inv, 20, Ladder::protectedLines($this->state->boardWants($agent_id), $res, $inv))) !== null) {
                                $decision = ['verb' => 'sell', 'args' => $cash['args'], 'reason' => "cannot afford 1 {$res} at {$purse} credits — " . $cash['why']];
                            } else {
                                // Broke AND nothing to sell. Emitting the buy anyway
                                // is the old spin with extra steps ("need 10 credits
                                // (have 8)", forever) — go and get some material
                                // instead, which is the only thing that changes the
                                // inputs to this decision.
                                $decision = $this->earnStep($rawObs, $inv, "cannot afford 1 {$res} at {$purse} credits", $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), 'buy');
                            }
                        }
                    }

                    // Every `sell` passes here, whoever chose it — the ladder's own
                    // rungs are guarded at source, but the MODEL picks freely and
                    // was still selling the stockpile out from under the
                    // quartermaster (live: `sold 20 crystal for 160` followed by
                    // `bought 13 crystal for 169`, a straight loss to the depot's
                    // 2× spread). Guarding the ladder and not the gate left the
                    // hole open.
                    if (($decision['verb'] ?? '') === 'sell') {
                        $inv = (array) $observation->getInventory();
                        $res = (string) (($decision['args'] ?? [])['resource'] ?? '');
                        $protected = Ladder::protectedLines($this->state->boardWants($agent_id), null, (array) $observation->getInventory());
                        if ($res !== '' && (! in_array($res, Ladder::DEPOT_TRADEABLE, true) || in_array($res, $protected, true))) {
                            $whyLead = ! in_array($res, Ladder::DEPOT_TRADEABLE, true)
                                ? "depot doesn't buy {$res}"
                                : "{$res} is being stockpiled, not traded";
                            $swap = Ladder::raiseCashStep($inv, Ladder::DEPOT_SAFE_LOT, $protected);
                            $decision = $swap !== null
                                ? ['verb' => 'sell', 'args' => $swap['args'], 'reason' => "{$whyLead} — " . (string) $swap['why']]
                                : $this->earnStep($rawObs, $inv, "{$whyLead} and there is no surplus to sell", $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), 'sell');
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // A `sell` beyond what is actually held is refused ("insufficient")
                    // with the observation unchanged — the same spin shape. Clamp it.
                    if (($decision['verb'] ?? '') === 'sell') {
                        $held = (int) (((array) $observation->getInventory())[(string) (($decision['args'] ?? [])['resource'] ?? '')] ?? 0);
                        $want = (int) (($decision['args'] ?? [])['n'] ?? 0);
                        if ($want > $held) {
                            if ($held < 1) {
                                $decision = self::idle($rawObs, 'nothing of that line to sell');
                            } else {
                                $decision['args']['n'] = $held;
                                $decision['reason'] = (string) ($decision['reason'] ?? '') . " (sized {$want}→{$held} to what is held)";
                            }
                        }
                    }

                    // `depart` — the last refusable verb with no gate of its own.
                    // The orbital hold waves a model-proposed depart through, since
                    // a depart is normally what the hold is waiting for; so the
                    // model's `depart deimos` (a colony finished weeks ago, window
                    // shut 537 ticks) went straight to the Earth↔Deimos gate, which
                    // refused it for carrying 3.5M units of body cargo. Nothing
                    // changed, so it came back, for days. Judge it here like every
                    // other verb, and spend the turn on something that moves.
                    if (($decision['verb'] ?? '') === 'depart') {
                        $dest = (string) ($decision['args']['dest'] ?? '');
                        $why = Ladder::departRefusal($rawObs, $dest, $departUnreachable, $this->state->gateRefusesCargo($agent_id, $tick));
                        if ($why !== null) {
                            $decision = $this->earnStep(
                                $rawObs,
                                (array) $observation->getInventory(),
                                "not departing — {$why}",
                                $tried,
                                $known,
                                $stance,
                                $departSelectSkip,
                                $this->state->boardWants($agent_id),
                                'depart',
                            );
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // A NOVEL mixture is a Guild filing, and the Guild charges
                    // (`observe.guild.filing_fee`, 50) at the moment of filing
                    // whatever the outcome. With less than that in the purse the
                    // intent is simply refused — another refusable verb, and one
                    // the agent was firing while holding 3 credits. A production
                    // recipe (`PRODUCTION_COMBINES`) or one the world already knows
                    // is not a filing and costs nothing, so those still go through.
                    if (($decision['verb'] ?? '') === 'combine') {
                        $sig = self::combineSignature((array) ($decision['args'] ?? []));
                        $fee = (int) (((array) ($rawObs['guild'] ?? []))['filing_fee'] ?? 0);
                        $novel = $sig !== ''
                            && ! isset(self::PRODUCTION_COMBINES[$sig])
                            && ! isset(GameData::PRODUCTION_RECIPES[$sig])
                            && ! isset($known[$sig]);
                        $purse = (int) (((array) $observation->getInventory())['credits'] ?? 0);
                        // A novel filing the referee has ALREADY explained away is
                        // 50 credits for an answer we were given and kept. The
                        // model proposes from vibes; the Guild's own record is the
                        // correction. Affording it is not a reason to spend it.
                        $lore = (array) ($rawObs['_combine_lore'] ?? []);
                        $ingredients = array_map('strval', array_keys((array) ($decision['args']['ingredients'] ?? [])));
                        if ($novel && $lore !== [] && ! Referee::worthFiling($ingredients, $lore)) {
                            $note = Referee::refusalNote($ingredients, $lore) ?? 'the Guild has refused this shape before';
                            $decision = $this->earnStep(
                                $rawObs,
                                (array) $observation->getInventory(),
                                "not filing {$sig} — {$note}",
                                $tried,
                                $known,
                                $stance,
                                $departSelectSkip,
                                $this->state->boardWants($agent_id),
                                'combine',
                            );
                            $verb = (string) $decision['verb'];
                        } elseif ($novel && $fee > 0 && $purse < $fee) {
                            $decision = $this->earnStep(
                                $rawObs,
                                (array) $observation->getInventory(),
                                "a novel filing costs {$fee} and the purse holds {$purse}",
                                $tried,
                                $known,
                                $stance,
                                $departSelectSkip,
                                $this->state->boardWants($agent_id),
                                'combine',
                            );
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // A `combine` whose ingredients are not in hand is refused
                    // ("you don't hold those ingredients") with the observation
                    // unchanged — the last verb in the refusable class, and the
                    // one the model reaches for most. Live it sat on
                    // `combine {aluminum:1, carbon:1}` five times in one window
                    // with 45 aluminum and ZERO carbon: a soft spin that only
                    // looks varied because other turns interleave with it.
                    //
                    // Go and get the missing input instead. The recipe is fine; the
                    // cupboard is not, which is a different problem with a
                    // different answer.
                    if (($decision['verb'] ?? '') === 'combine') {
                        $held = (array) $observation->getInventory();
                        $short = [];
                        foreach ((array) (($decision['args'] ?? [])['ingredients'] ?? []) as $res => $qty) {
                            $gap = (int) $qty - (int) ($held[(string) $res] ?? 0);
                            if ($gap > 0) {
                                $short[(string) $res] = $gap;
                            }
                        }
                        if ($short !== []) {
                            $res = (string) array_key_first($short);
                            $acq = Ladder::affordableBuy($res, max($short[$res], 10), (int) ($held['credits'] ?? 0));
                            if ($acq !== null) {
                                $decision = ['verb' => $acq['verb'], 'args' => $acq['args'], 'reason' => "no {$res} for that combine — buy {$acq['n']} first"];
                            } else {
                                // Not for sale, or no credits: earn or harvest,
                                // never idle — an idle here re-fires the same block
                                // next turn with nothing changed.
                                $decision = $this->earnStep(
                                    $rawObs,
                                    $held,
                                    "short {$short[$res]} {$res} for that combine",
                                    $tried,
                                    $known,
                                    $stance,
                                    $departSelectSkip,
                                    $this->state->boardWants($agent_id),
                                    'combine',
                                );
                            }
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // Never `finalize` a bundle that cannot fly OR drive. It is
                    // accepted — so no refusal gate sees it — and it is irreversible:
                    // every loose part is consumed into a vehicle that does nothing.
                    // Live, the model decided to "build the flyer to reach the outer
                    // system" (the obstacle was a thermal_core, not a ship; it owns
                    // a working flyer) and finalized one bare frame into vehicle
                    // #151777 "drives=False v=0 flies=False". The rule is the
                    // engine's own: no cockpit, no control; no propulsion, no motion.
                    // Drones are vehicles too, so this blocks only the inert case,
                    // never finalize as such.
                    if (($decision['verb'] ?? '') === 'finalize') {
                        $parts = Ladder::looseParts($rawObs);
                        $control = in_array('cockpit', $parts, true);
                        $motion = array_intersect($parts, ['engine', 'jet', 'propeller']) !== [];
                        if ($parts === [] || ! $control || ! $motion) {
                            $lacks = $parts === [] ? 'no loose parts' : (! $control ? 'no cockpit (no control)' : 'no engine, jet or propeller (no motion)');
                            $decision = $this->earnStep(
                                $rawObs,
                                (array) $observation->getInventory(),
                                "not finalizing — {$lacks}; it would be an inert hull that consumes the parts",
                                $tried,
                                $known,
                                $stance,
                                $departSelectSkip,
                                $this->state->boardWants($agent_id),
                                'finalize',
                            );
                            $verb = (string) $decision['verb'];
                        }
                    }

                    // Likewise a `build` whose bill we cannot cover. `BUILD_COST` is
                    // transcribed from the engine, so this is checkable up front
                    // rather than discovered one refusal at a time — live, 17 of the
                    // last 200 acts were "insufficient for <part>".
                    if (($decision['verb'] ?? '') === 'build') {
                        $part = (string) (($decision['args'] ?? [])['part'] ?? '');
                        $bill = GameData::BUILD_COST[$part] ?? [];
                        // The upgrade items in `with:` are billed too — the engine
                        // adds them to the part's cost ("insufficient for jet (need
                        // {metal: 10, crystal: 2, ion_thruster: 1})"). Checking only
                        // BUILD_COST let a model `build jet with ion_thruster` through
                        // with no thruster in hold, for a guaranteed refusal.
                        $with = ($decision['args'] ?? [])['with'] ?? [];
                        foreach ((array) $with as $k => $v) {
                            [$item, $qty] = is_int($k) ? [(string) $v, 1] : [(string) $k, max(1, (int) $v)];
                            if ($item !== '') {
                                $bill[$item] = (int) ($bill[$item] ?? 0) + $qty;
                            }
                        }
                        $held = (array) $observation->getInventory();
                        $missing = [];
                        foreach ($bill as $res => $qty) {
                            $short = (int) $qty - (int) ($held[$res] ?? 0);
                            if ($short > 0) {
                                $missing[(string) $res] = $short;
                            }
                        }
                        if ($missing !== []) {
                            $res = (string) array_key_first($missing);
                            $acq = Ladder::affordableBuy($res, $missing[$res], (int) ($held['credits'] ?? 0))
                                ?? Ladder::raiseCashStep($held, 20, Ladder::protectedLines($this->state->boardWants($agent_id), $res, $held));
                            $decision = $acq !== null
                                ? ['verb' => $acq['verb'], 'args' => $acq['args'], 'reason' => "cannot build {$part} — short " . $missing[$res] . " {$res}; get it first"]
                                : $this->earnStep($rawObs, $held, "cannot build {$part} — short " . $missing[$res] . " {$res}", $tried, $known, $stance, $departSelectSkip, $this->state->boardWants($agent_id), 'build');
                        }
                    }

                    // Re-emitting `ark_board` / `ark_pack` after the agent is aboard
                    // and its crate is full wastes a turn; drop to useful work.
                    if (
                        in_array((string) ($decision['verb'] ?? ''), ['ark_board', 'ark_pack'], true)
                        && $observation->isAboardArk()
                        && Ark::crateComplete((array) ($rawObs['ark'] ?? []))
                    ) {
                        $blockedArkVerb = (string) $decision['verb'];
                        $decision = $this->earnStep(
                            $rawObs,
                            (array) $observation->getInventory(),
                            'already aboard the Ark with a full crate',
                            $tried,
                            $known,
                            $stance,
                            $departSelectSkip,
                            $this->state->boardWants($agent_id),
                            $blockedArkVerb,
                        );
                        $verb = (string) $decision['verb'];
                    }

                    // The game refused exactly this intent a moment ago. Live:
                    // `buy aluminium` six times in 86 ticks, the refusal listed in
                    // the prompt each time. Showing a refusal was not enough, so
                    // the identical intent does not go out again while the refusal
                    // is fresh ({@see StateStore::recentRefusal()}). Idle verbs are
                    // exempt: they are what every fallback bottoms out in.
                    if (! in_array((string) ($decision['verb'] ?? ''), ['deposit', 'wait'], true)
                        && ($refused = $this->state->recentRefusal($agent_id, (string) $decision['verb'], (array) ($decision['args'] ?? []), $tick)) !== null
                    ) {
                        $decision = $this->earnStep(
                            $rawObs,
                            (array) $observation->getInventory(),
                            "not resending {$decision['verb']} — the game refused exactly this {$refused['ago']} ticks ago: \"{$refused['result']}\"",
                            $tried,
                            $known,
                            $stance,
                            $departSelectSkip,
                            $this->state->boardWants($agent_id),
                            (string) $decision['verb'],
                        );
                        $verb = (string) $decision['verb'];
                    }

                    if (($decision['verb'] ?? '') === 'combine') {
                        $this->state->recordCombineSignature($agent_id, self::combineSignature((array) ($decision['args'] ?? [])));
                    }

                    // Wipe the previous hull's depart verdicts the moment a
                    // `finalize` is committed (not when its outcome is later
                    // polled — a double-finalize or any decision in between loses
                    // that). The new hull deserves a clean slate; if the finalize
                    // fails, the verdicts are re-learned on the next depart anyway.
                    if (($decision['verb'] ?? '') === 'finalize') {
                        // Each stranded rebuild that reaches a finalize is one
                        // generation. Cleared again by a `depart` that is actually
                        // accepted (see the outcome handler), so a working hull
                        // resets the count and only repeated failure trips the cap.
                        if ($shipStranded) {
                            $this->state->recordRebuildGeneration($agent_id);
                        }
                        $this->state->clearDepartRejections($agent_id);
                        // A fresh hull also clears every capability verdict a
                        // `finalize` can amend — a missing part (landing_gear), or
                        // a thrust-to-weight ceiling the old bundle could not meet.
                        $this->state->clearCapabilityClass($agent_id, 'needs_part');
                        $this->state->clearCapabilityClass($agent_id, 'capability');
                    }

                    $source = self::turnSource($proposed, $decision, $loopObjective !== null);
                    if ($source === 'override') {
                        $this->state->recordVeto($agent_id, $proposed['verb'], $proposed['args'], (string) $decision['reason'], $tick);
                    }
                    $replaced = in_array($source, ['override', 'loop'], true) ? $proposed : null;
                    $plan = $this->state->plan($agent_id);
                    $this->lastTurn[$agent_id] = array_filter([
                        'tick' => $tick,
                        'source' => $source,
                        'verb' => (string) $decision['verb'],
                        'proposed' => $replaced,
                        'latency_ms' => $this->brain->lastLatencyMs(),
                        'plan' => $plan === null ? null : ($plan['step'] >= count($plan['steps']) ? 'done' : ($plan['step'] + 1) . '/' . count($plan['steps'])),
                    ], static fn($v): bool => $v !== null);

                    // `$pre` and `$last` were read below and never captured, so
                    // "last turn's X was rejected" could not appear: `??` hid the
                    // undefined variables and the line was always empty.
                    return $this->nha->intentWithToken($agent_id, $token, $decision['verb'], $decision['args'])
                        ->then(function ($queued) use ($agent_id, $decision, $tick, $altNow, $loop, $loopObjective, $stance, $pre, $last, $source, $replaced) {
                            $queued = (array) $queued;
                            $queuedId = $queued['queued_intent'] ?? null;

                            $this->state->recordDecision($agent_id, [
                                'verb' => $decision['verb'],
                                'args' => $decision['args'],
                                'reason' => $decision['reason'],
                                'queued_intent' => $queuedId,
                                'tick' => $tick,
                                'alt' => $altNow,
                                'source' => $source,
                                'proposed' => $replaced,
                            ]);

                            $ref = $queuedId !== null ? " (queued #{$queuedId})" : '';
                            $args = $decision['args'] === [] ? '' : ' ' . json_encode($decision['args'], JSON_UNESCAPED_SLASHES);
                            $reason = $decision['reason'] !== '' ? "\n> {$decision['reason']}" : '';
                            $head = $loopObjective !== null
                                ? "♻️ Agent #{$agent_id} loop ({$loop}) → forced **{$loopObjective}**:"
                                : "🤖 [{$stance}] Agent #{$agent_id} →";

                            // Surface last turn's intent outcome so a silent rejection
                            // (e.g. "already in transit", "needs LANDING GEAR") is visible.
                            $prev = '';
                            $oc = (array) ($pre['outcome'] ?? []);
                            if (($oc['status'] ?? '') === 'rejected' && ($oc['result'] ?? '') !== '') {
                                $prev = "\n⤷ last turn's `" . (string) (($last['verb'] ?? '?')) . '` was rejected: ' . (string) $oc['result'];
                            }

                            $news = isset($this->planNews[$agent_id]) ? "\n{$this->planNews[$agent_id]}" : '';
                            unset($this->planNews[$agent_id]);

                            return "{$head} **{$decision['verb']}**{$args}{$ref}{$reason}{$prev}{$news}";
                        });
                }));
            });
        });
    }
}
