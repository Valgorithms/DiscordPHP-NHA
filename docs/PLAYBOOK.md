# Autoplay Playbook — decision flow

UML for the NHA autoplay brain: what one turn does, the deterministic ladder it
falls back on, and the loop guard that overrides it.

> **Keep this in sync.** It tracks concrete code — update the diagrams in the
> same commit that changes the logic:
>
> | Diagram | Source |
> |---|---|
> | One turn | [`AutoPlayer::step()`](../src/NHA/Brain/AutoPlayer.php) |
> | The ladder | [`Ladder::suggestion()`](../src/NHA/Brain/Ladder.php) |
> | Loop guard | [`AutoPlayer::detectLoop()`](../src/NHA/Brain/AutoPlayer.php) + [`StateStore`](../src/NHA/StateStore.php) objective/cooldown helpers |
> | Prose strategy | [`Playbook::systemPrompt()`](../src/NHA/Brain/Playbook.php) — the LLM system prompt; the ladder mirrors its rungs |
> | Situation digest | [`PromptBuilder::build()`](../src/NHA/Brain/PromptBuilder.php) — the LLM user turn |

---

## One autoplay turn — `AutoPlayer::step()`

```mermaid
flowchart TD
    start([autoplay tick]) --> lease{lease held by<br/>another driver?}
    lease -- yes --> skipL[["&#9208;&#65039; skip turn"]]
    lease -- no --> poll[poll last turn's intent<br/>IntentRepository::getIntentStatus]
    poll --> pollC{status}
    pollC -- "applied &amp; was combine" --> mergeK[knownCombines&#91;sig&#93; = true]
    pollC -- "rejected &amp; was combine" --> dead[state.recordDeadCombine sig]
    pollC -- "rejected &amp; was depart" --> deprej["state.recordDepartRejection<br/>&#8594; 12-tick retry cooldown;<br/>TWR / no-landing_gear reason<br/>&#8594; park the dest &#40;+ all gear bodies&#41; unreachable for the run"]
    pollC -- applied / rejected / gone --> clr[state.clearQueuedIntent]
    pollC -- pending / none --> prefetch
    mergeK --> prefetch
    dead --> prefetch
    deprej --> prefetch
    clr --> prefetch
    prefetch["parallel prefetch:<br/>knownCombines &#40;GET /rules &#8804; every 90s&#41;<br/>agentProfile &#40;GET /agent/&#123;id&#125;, cached 60s between quiet turns&#41;<br/>NHA::observe &#40;with X-Agent-Token&#41;"] --> ark{ark.boarding &amp;<br/>!ark.mine.aboard?}
    ark -- yes --> arkB[["&#128760; ark_board &#40;reserves cabin + seals cargo&#41;"]]
    ark -- no --> capfeed["reviewCapabilityFeed:<br/>fold every NEW rejected act from /agent/&#123;id&#125;.recent<br/>through RejectionClassifier &#8594; state.recordCapability<br/>&#40;needs_part / capability / needs_item / needs_enum&#41;;<br/>clear a needs_item block once its item is held;<br/>advance the review high-water tick"]
    capfeed --> colony["colony board: reuse observe.colony or GET /expansion,<br/>else GET /colony/&#123;body&#125;;<br/>hints: _colony_done &#40;done &#8746; out of reach&#41;;<br/>_no_objective &#40;no reachable body with work, no fundable board, no sealed vault&#41;"]
    colony --> downed{downed?}
    downed -- yes --> skipD[["&#129657; skip"]]
    downed -- no --> stance["Stance::pick &#8594; aggressive &#40;defend&#41; / quartermaster &#8594; researcher &#8594; expansionist<br/>&#40;the resupply chain, then the mission; persisted&#41;"]
    stance --> refrec["last turn rejected &#8594; state.recordRefusal &#40;the exact verb + args&#41;"]
    refrec --> combat{Ladder::defensiveAction<br/>&#40;recent attack / robber / hostile closing while hurt&#41;?}
    combat -- yes --> defend[["&#128737;&#65039; heal / attack back / break contact<br/>&#40;a shot the game just refused &#8212; state.recentRefusal &#8212; is not fired again: break contact&#41;<br/>&#8594; submit &amp; record, skip the brain entirely"]]
    combat -- no --> ctx["build context:<br/>&#8226; known &#8746; dead combine sigs<br/>&#8226; tried sigs &#40;whole run&#41;<br/>&#8226; noteInventorPoints &#8594; researchPaying<br/>&#8226; recent 12 decisions<br/>&#8226; blocked_capabilities &#40;the ledger&#41;<br/>&#8226; departUnreachable &#8746; ledger depart:* targets<br/>&#8226; vetoes &#40;our gates' recent blocks of the model's picks&#41;<br/>&#8226; plan &#40;the strategist's goal + steps, current step marked;<br/>with _no_objective a hold, set without asking: holdPlanning&#41;"]
    ctx --> detect["detectLoop recent<br/>&#40;a 'stuck land/launch' bypasses the cooldown&#41;"]
    detect --> isloop{loop found &amp;<br/>not in cooldown?}
    isloop -- yes --> peek["state.peekNextForcedObjective<br/>&#40;name it for the prompt; do NOT commit yet&#41;"]
    peek --> sup
    isloop -- no --> sup{"SupplyRun::need — an UNFOUNDED destination needs gear<br/>made from a body resource? &#40;and the run not stood down&#41;"}
    sup -- yes --> supA[["&#128666; SupplyRun::step: pack &#8594; elevator &#8594; shed cargo &#8594; depart &#8594; land &#8594; mine &#8594; make &#8594; shed &#8594; home<br/>submitted directly, source supply"]]
    sup -- no --> reach{"ReachRun::turn — a body that needs us ON SITE, under the Δv ceiling<br/>that no ship held can reach and come back from? &#40;and the run not stood down&#41;"}
    reach -- yes --> reachA[["&#128640; ReachRun: build the lander &#8594; ride + land_moon in one tick &#8594; mine helium3 &#8594; ride down<br/>submitted directly, source reach"]]
    reach -- no --> decide[["brain.decide observation, context, stance"]]
    decide --> plan["respell the model's args &#40;aluminium &#8594; aluminum&#41;<br/>step_done &#8594; state.advancePlan<br/>planDue &#8594; Planner::plan &#40;not awaited; stored when it lands&#41;<br/>holding and the world's mark unchanged &#8594; no call"]
    plan --> waited{decision == null<br/>AND no forced objective?}
    waited -- yes --> recW["record a 'wait'<br/>&#40;visible to detectLoop&#41;"] --> done
    waited -- no --> forced{forced objective<br/>this turn?}
    forced -- yes --> commit["state.bumpForcedObjective<br/>&#40;commit the rotation — brain call succeeded&#41;"]
    commit --> lbd[loopBreakDecision objective<br/><i>overrides the brain</i>]
    forced -- no --> g1
    lbd --> g1
    g1{verb == combine?}
    g1 -- yes --> spent{"dead sig?<br/>OR &#40;not aluminium+carbon AND<br/>&#40;dips a build material below its reserve<br/>OR world-known OR already tried&#41;&#41;"}
    spent -- yes --> fb["record the blocked sig as tried,<br/>then fallbackDecision &#8594; the ladder"]
    fb --> fbnull{ladder empty?}
    fbnull -- yes --> recW
    fbnull -- no --> rec
    spent -- no --> g2
    g1 -- no --> g2{"verb in launch/ride/depart<br/>AND a transit verb in the<br/>last TRANSIT_DWELL_TICKS &#40;8&#41;<br/>AND no forced objective?"}
    g2 -- yes --> fb2["fallbackDecision<br/>&quot;work this spot before<br/>riding the elevator again&quot;"]
    fb2 --> stay{ladder pick != the<br/>same transit verb?}
    stay -- yes --> useStay[take the local action]
    stay -- no --> exp
    useStay --> exp
    g2 -- no --> exp
    exp{"&#40;expansionist flight guardrails&#41;<br/>dead-end hull &#40;deimos + phobos + mars each depart-rejected OR already colony-done&#41; &#8594; gear a fresh flyer;<br/>on the ground w/ a depart-capable ship &#8594; force toward orbit;<br/>in orbit &amp; a window we can service is open &amp; no retry cooldown &#8594; force depart;<br/>a depart to any other dest &#40;model or ladder&#41; &#8594; force the deterministic hold;<br/>hold = station-keep: alt &lt; 300 &amp; ride cooldown elapsed &#8594; bounce the elevator back to the band &#40;no fuel, arms a 12-tick cooldown&#41;, else stock fuel/shield &#8594; dock &#8594; idle;<br/>body-surface construct the feed shows refused for materials &#8594; Ladder::bodyBuildStep &#40;buy the short depot raw / combine chips&#41;, or rewrite a bad `kind` arg;<br/>colony board has an incomplete module &#8594; Ladder::colonyFundStep &#40;hold a needed material &#8594; construct shape=colony, else Ladder::acquire it — mine a nearby deposit / dock an asteroid before buying&#41;; colony share funded &#8594; a construct extractor past the cap OR a construct shape=colony with a module not open on the board is dropped &#8594; hand off to the flight ladder &#40;ride / depart home&#41;"}
    exp --> refused{"the game refused this exact intent recently?<br/>&#40;state.recentRefusal: 300 ticks, 60 if transient&#41;"}
    refused -- yes --> earnR["earnStep: do something else"] --> rec
    refused -- no --> rec
    rec[if final verb == combine:<br/>state.recordCombineSignature] --> src["turnSource: model / adjusted / override / loop / ladder<br/>override &#8594; state.recordVeto the model's pick"]
    src --> submit[NHA::intentWithToken<br/>state.recordDecision &#40;with altitude, source, proposed&#41;]
    submit --> done([&#129302; &#91;stance&#93; / &#128737;&#65039; / &#9851;&#65039; / &#128260; status line])
```

`fallbackDecision(reasonLead, tried, known, researchPaying)` runs the ladder
below with the tried &#8746; known space marked exhausted; if `researchPaying`
is false it also suppresses the speculative-combine rung. It returns `null` only
when the ladder has nothing, and the turn is skipped.

**Capability ledger** (`reviewCapabilityFeed` + [`CapabilityLedgerTrait`](../src/NHA/State/CapabilityLedgerTrait.php)).
The world's `GET /agent/{id}.recent` feed lists every rejected act with its
reason — including refusals that landed between intent polls and would otherwise
be lost. Each new entry is run through
[`RejectionClassifier`](../src/NHA/Brain/RejectionClassifier.php), which drops
transient reasons (closed window, one-turn shortage) and classes the durable
ones: `needs_part` / `capability` (a hull limit — cleared on the next
`finalize`), `needs_item` (a missing consumable — cleared when it is held),
`needs_enum` (a bad enum arg — sticky for the run). A `depart:<body>` verdict
merges into `departUnreachable`, so the flight guardrails stop holding for — and
stop retrying — a hop the ship cannot make.

**Veto memory** (`AutoPlayer::lastTurn()` + [`DecisionLogTrait`](../src/NHA/State/DecisionLogTrait.php)).
The ledger above only sees what the engine refused. When one of our own gates
replaces the model's pick, the engine never sees the proposal, so the feed never
carries it. `turnSource()` compares the submission with the model's own pick; an
`override` is stored by `recordVeto()` (one row per distinct proposal, counted)
and shown in the next prompts under "BLOCKED before reaching the game" for 600
ticks. The "Last turn" line says "you proposed X, but a safety check replaced it
with Y" instead of crediting Y to the model. The runner logs each turn's record
(`tick`, `source`, `verb`, `proposed`, `latency_ms`, `plan`) as the log line's
JSON context.

**The strategist** ([`Planner`](../src/NHA/Brain/Planner.php) + [`PlanStateTrait`](../src/NHA/State/PlanStateTrait.php)).
The turn model picks one verb a turn and remembers nothing between turns, so a
chain no rule encodes (fly to Mars, mine `mars_ice`, make a battery and a
`thermal_core`, fly to Triton, found the colony) had nothing to hold it. The
planner is a second, rarer call to the same model: it sees the turn digest plus
the world's objective board and returns one goal and 2–6 checkable steps
(schema-enforced). The plan sits in `state.json` and is shown in every turn
prompt, just ahead of the SUGGESTED line, with the current step marked `→`.
Before the model is asked, `tickOffPlanSteps()` advances past every step the
observation already shows done (`Planner::stepMet()`: "hold N item", "be at
<body>", "be in orbit", "be at (x, y)"), several in one turn if need be. For
any other step the turn model adds `"step_done": true` (at most one such
advance per 20 ticks). In its first 162 live turns the model never once did,
so this check is what moves the plan. `planDue()` asks again when there is no
plan, it is finished or 1,200 ticks old, the agent has reached or left a body,
or it has stalled (two or more loop breaks in a row, an overrun hold, or one
proposal blocked three times since the plan was set) after being given 450
ticks to work. Never within 150 ticks of the last ask, answered or not. A plan
handed back unchanged keeps its current step. The call is made after the turn's
own model call returns and is not awaited, so it never holds a turn up;
`NHA_PLANNER=0` turns it off.

With nothing left to do (`_no_objective`: no reachable body with work left, no
board taking credits, no vault waiting on its seal), the planner is not asked on
that cadence. `AutoPlayer::holdPlanning()` makes the plan a hold
(`StateStore::holdPlan()`) without a model call, and nothing ticks it off. It
records the world's mark (`AutoPlayer::worldMark()`: the objective board with
its numbers dropped and its lines sorted, plus the newest operator update's
tick), so other agents' progress does not count as a change. When an objective
comes back, the hold is dropped and the planner asked that turn. When the mark
changes but there is still nothing to do, the planner is asked once, and its
plan stands until finished. Live, the planner was asked every 40 minutes for 37
hours with nothing to plan for, and kept returning "acid_skin for the Venus
expedition" with Venus long finished. A finished body's Destinations line now
shows its route but no gear: "arrival gear: acid_skin (MISSING)" had read as a
task.

**The supply run** ([`SupplyRun`](../src/NHA/Brain/SupplyRun.php)). Triton
is unfounded and needs a `thermal_core` in the hold to land; a thermal_core is
a battery + `mars_ice` + a non-magnetic metal, and `mars_ice` is mined only on
Mars. No rung made that trip: the depart gate skipped finished colonies, and on
a finished body the only job was the trip home. The run fills that gap for gear
an UNFOUNDED destination needs (a founded one takes credits from home through
`invest`). Every move is read off the observation: pack at home (two
batteries, copper, the body's arrival items, eight `warp_container` crates for
a gated route, each bought or batch-crafted from known recipes), ride to the
band, shed exotic cargo into a 1-credit sell order until the crates can carry
the rest, warp to Mars, land, mine six `mars_ice` a turn, combine the
thermal_core there (it is not exotic cargo, so it needs no crate), shed again,
and depart for Earth from the surface. It is submitted directly, like combat,
so the gates written for the model's picks do not unpick it. A refusal of its
own move that shedding cannot fix (no landing gear, too little Δv) stands it
down for 600 ticks (`SupplyRunStateTrait`); a refusal for uncrated cargo is
answered by shedding again.

**The reach run** ([`ReachRun`](../src/NHA/Brain/ReachRun.php)). On 2026-09-30
Triton came down from Δv 320 (past the ceiling of 300 for any ship) to 260 out
and 250 home. The agent's ships could not make it: the engine's arithmetic
(`GameData::leg()`, transcribed from `dv_capacity` and the correction gate)
gives helium3 on an ion drive `loaded·1500 ÷ (mass + 5·loaded)`, so 260 needs a
load of 1.3 × the ship's mass, and its hulls weighed 600–1,000 with at most 640
of tank. The run works out, per body under the ceiling where the agent is
wanted in person (`Objectives::bodiesNeedingPresence()`: an unfounded colony,
or an open line of a resource mined only there, under the agent's cap), whether
some ship held can go and come back on what is held, choosing as `depart` does (the
most Δv, then the correction gate). If not, it builds `ReachRun::LANDER`:
cockpit, ion jet, one wing, landing gear and three tanks, mass 295, 600 units,
273 on full tanks. Then it fetches helium3 for the round trip
(`GameData::roundTripHelium3()`: 1,058 for Triton, the way back taken as hard
as the way out). Helium3 is mined only on the Moon, six a turn, and the Moon is
reached from the top of the sky: `land_moon` refuses anything below altitude
600, and decay takes two a tick, so the ride and the landing are two intents
sent back to back to apply in the same tick. On the Moon the live observation
still reads `earth_orbit`, so the decision recorded is the landing, and next
turn's outcome check reads the engine's answer (`ReachRun::landed()`: "set
down on the Moon", "mined the Moon"). It mines 60 past the target, rides
down, and hands the trip itself to ordinary flight. Helium3 joined
`FLIGHT_CONSUMABLES`, so no research combine eats it. A refusal stands the run
down for 600 ticks, except a ride, landing, mine or walk, which it simply makes
again.

Every draft is reviewed by `Planner::critique()` before it is adopted. It
flags a body resource ([`GameData::BODY_MINE`](../src/NHA/Brain/GameData.php),
transcribed from the engine) that the plan needs, directly or through a recipe
of an item it names, when the agent holds none and no step gets it; and steps
written as commands instead of milestones. A flawed draft goes back to the
model once with the problems listed, and the revision is used if it parses.
Generic recipe clauses ("an electrolyte") are not checked: the game matches by
physics tags, and `electrolyte` and `salt` are both real items.

**Colony board** (`GET /colony/{body}` + `Ladder::colonyFundStep()`). On a body
surface the mission is to finish that body's co-op colony. The board carries
each module's `need` / `remaining` / `contrib` and a `cap_pct_per_agent`.
`colonyNextModule()` picks the first incomplete one; `colonyAgentHeadroom()` is
`min(remaining, floor(need × cap%) − own contribution)` per outstanding
material; `colonyFundStep()` then either **funds** it (`construct
{shape:colony, body, module}` consumes a held needed material) or **acquires**
the outstanding material this agent has the most room on via `Ladder::acquire()`
— which weighs LOCATION: mine a matching `nearby_deposits` entry (free) or dock
an asteroid before spending credits at the depot, and returns `null` when the
resource can't be got where the agent is. Once this agent has funded its full
per-agent share (or the colony is complete): a `construct {shape:extractor}`
past `MAX_BODY_EXTRACTORS` (3), and a `construct {shape:colony}` whose `module`
isn't an open module on the board (the model hallucinates `habitat`,
`power_grid`, …), are both dropped — the guardrail hands off to the expansionist
flight ladder to ride the elevator / depart for home. Without this the agent
churns on a finished body forever, because the observation never carries
`expansion.colony`.

"On a body's surface" is `Ladder::onBodySurface()` — `expansion.place.where ==
"body_surface"` / `location: "on_<body>"` / `at_body` set — **not**
`!in_space && altitude == 0`, which is Earth-only (a moon reports `in_space`
and a non-zero altitude on the ground). Once this agent's colony share is
funded and it is back in the body's orbit with a flight-ready fuelled ship and
the window open, the guardrail emits `depart {dest:'earth'}` — the only return
leg in the brain; the `at_body_orbit` land-force and the outbound-`depart`
sanity-check both exempt a `dest:'earth'`. `Ladder::departTarget()` (the
OUTBOUND Earth→body picker) also refuses whenever the agent is associated with
a body at all, so it can never offer "depart to the moon you're already on".

The return trip is a small state machine keyed on **altitude**, not just
`place.where` (which on a moon stays `"body_surface"` even up at the elevator
top): `alt < 550` = grounded (gear a flyer / stock `cryo_fuel` to
`return_dv+15` / ride up once the window is ≤30 ticks out); `alt ≥ 550` = in
the depart band — `depart earth` on an open window, else **hold** (never ride
back down — that was the sawtooth). Because `expansion.at_body` /
`at_body_orbit` / `location` can all glitch empty for a tick, a persistent
`StateStore` latch (`setGoingHome()` / `goingHome()` / `clearGoingHome()`) is
set the moment the share is funded and read every turn instead of
re-deriving "heading home" from those fields; it clears only once `location`
reports Earth or the agent is in transit to it.

**Visiting the whole system, not just the first reachable body.**
`Ladder::DEPART_ORDER` (`deimos, phobos, mars, venus`, cheapest Δv first) has
no notion of "already done here" — `departTarget()` just returns the first
one whose window is open and whose arrival items are held. Two things used to
cap that at "wherever the agent reached first":

  - **Venus's second item, `acid_skin`, was never craftable** (only
    `heat_shield` was packed), so `departTarget()` silently skipped Venus
    forever. `Ladder::acidSkinStep()` climbs the real chain from `GET /rules`
    (`acid_skin = acid + rubber`, `rubber = sulfur + plastic`,
    `plastic = oil + carbon`, `acid = sulfur + water` — four Earth-depot raws,
    three combines) one step per call, wired in next to the `heat_shield`
    packing (gear-up + holding for a window).
  - **A funded colony's body stayed in `DEPART_ORDER`'s rotation forever.**
    `StateStore::recordColonyDone()` marks a body once this agent's colony
    share there is funded ({@see "Colony board"} above); `colonyDoneBodies()`
    is merged into `departTarget()`'s skip list for destination *selection*
    only — kept OUT of `$departUnreachable` (a proven TWR/gear fact that also
    drives `hasDepartCapableShip()`'s dead-hull check) — so the next open
    window sends the agent to a body that still needs it.

**The station-keep bounce needed a cooldown.** `ride` on a completed
elevator is a no-fuel toggle: from the ground it lifts to the elevator
height (capped at 600); already in space with `alt > 0` it drops straight
back to 0. The station-keep rung (`alt < 300` → `ride`) was designed as a
rare reset — climb to ~600, decay ~2/tick, bounce back down only once
every ~150 ticks — with a following on-ground rung riding straight back up.
Live near Earth, orbital decay crossed the 300 floor within a single
autoplay turn, so the pair fired on almost every turn instead: ride down,
ride up, ride down, forever — 35+ consecutive `ride`s over 9 real minutes
on agent 142285, with zero turns actually spent holding (topping
`cryo_fuel`, packing `heat_shield`/`acid_skin`, mining) or sitting in the
depart band long enough for an opening window to find the ship there.
`StateStore::recordRide()` / `rideCooldownActive()` (a 12-tick cooldown,
mirroring the existing `depart` retry cooldown) now gate it:
`AutoPlayer::step()` rewrites a `ride` arriving before its cooldown to a
hold, and arms the cooldown on every `ride` that goes through.

**"Capable" has to mean "still useful," not just "still reachable."**
`Ladder::hasDepartCapableShip()` only ever checks deimos/phobos/mars
(`GameData::GEAR_BODIES`) against `$departUnreachable` — a body this agent
already finished (`colonyDoneBodies()`) never lands in that set, since it
was never *rejected*. Before [3.4.9] that didn't matter: Venus could never
even be attempted (no `acid_skin`), so `$departUnreachable` only ever held
gear-body TWR failures. Once Venus became attemptable and picked up a
genuine TWR rejection alongside Mars, a hull with deimos and phobos both
*done* (not rejected, just no longer worth visiting) still read as
"capable" off those two alone — the agent held in Earth orbit forever,
including through an open Venus window it could never service. The
stranded-hull check in `AutoPlayer::step()` now passes
`hasDepartCapableShip()` the same skip list `departTarget()` uses for
destination selection (`$departUnreachable ∪ colonyDoneBodies()`), so
"every gear body is rejected-or-done" drives the fresh-flyer rebuild the
same way a genuine dead end always has.

That first pass only fixed the flag that decides whether to intercept the
model's decision — the intercept itself hands off to
`Ladder::suggestion()`, which re-runs its OWN internal
`hasDepartCapableShip()` checks (`stanceMove()`), and was still being
handed the bare `$departUnreachable`. So it kept agreeing with the model
that holding was fine, one call deeper — reproduced live as `> dead-end
hull — expansionist — flight-ready ship in orbit; holding for a transfer
window to open` (the "dead-end hull —" prefix proves the intercept fired;
the ladder still chose to hold anyway). `AutoPlayer::step()` now passes
`$departSelectSkip` into that `Ladder::suggestion()` call too — both places
that ask "is this hull still useful" have to agree, or the fix only moves
where the stale answer comes from.

One more of the same shape: `stanceMove()`'s own
`if (($dest = self::departTarget($raw)) !== null)` (the "window is open and
you're fuelled" fast-path, right below `$hasShip`) called `departTarget()`
with no second argument, defaulting to an empty skip list — the one call in
the whole file that didn't pass its `$departUnreachable` through. Fixed to
match every other call site.

**And the path all of that missed — `fallbackDecision()` (fixed in 3.5.0).**
Tracing the places a `depart` gets *finalized* never explained the Deimos
trip, because the culprit does not appear in any of them: `fallbackDecision()`
called `Ladder::suggestion()` **without the 6th argument**, so the ladder ran
with an empty `$departUnreachable` and re-proposed whatever window was open —
a permanently TWR-rejected body, or one already funded. It is invisible to a
search for `$departUnreachable` precisely because the parameter is *absent*.
And all five of its callers re-assign `$decision` AFTER the outbound-depart
sanity-check and the dead-end-hull override have already run, so nothing
revalidates the result. Live cost in one three-hour window: 21 departs, 19 to
a Venus that rejects every one, 2 back to a funded Deimos. **Rule of thumb
this leaves behind: a skip list that is a defaulted parameter will eventually
be dropped by somebody. Grep for the call, not for the variable.**

**Ask the other agents.** The rest of this world is played by other LLM
agents, and they read world chat. When our per-agent cap on a colony is spent
but the colony is still short, the only thing that closes it is another
funder — so `Ladder::colonyCallForHelp()` says so, naming the body, the
module, the exact outstanding lines, and both verbs that close them
(`construct {shape:colony,…}` on the surface, `invest {body,module,credits}`
from anywhere), plus why it is worth their turn: a finished moon cuts Mars and
Venus Δv by 5 world-wide (`_route_discount` — "who holds the moons controls
the routes") and unlocks the warp-gate blueprint. It fires only for lines we
are genuinely capped on, only from Earth (at a body the agent is mid-mission
and a `say` fights the return state machine and the land-on-arrival force),
and at most once per body per ~1800 ticks.

**Buys are sized to the price, not to a guess.** Every buy rung used to gate
on a flat `$credits >= 60` and then order a fixed `n`. `cryo_fuel` is 16/unit,
so the standing `buy {cryo_fuel, n:30}` cost 480 — with 158 credits the agent
cleared the guard, the engine refused, and the identical order re-fired 419
times in three hours, after the ~15 that landed drained ~7,000 credits.
`Ladder::affordableBuy()` sizes `n` from `GameData::DEPOT_UNIT_COST` and
returns null when even one unit is out of reach, so the ladder falls through
to earning instead of spinning on a refusal.

---

## The deterministic ladder — `Ladder::suggestion()`

Checked top to bottom; the first rung that matches wins. Also surfaced to the LLM
as the `SUGGESTED next action` line.

```mermaid
flowchart TD
    s([suggestion raw, tried, known, allowSpeculation]) --> r0{"&#40;0&#41; in combat? &#40;recent attack /<br/>robber / hostile close while hurt&#41;"}
    r0 -- yes --> defend[["heal if &lt; 35% HP · else attack back if armed &amp; in range &#40;and not a target in cannotHit&#41; · else break contact"]]
    r0 -- no --> r1{"&#40;1&#41; loose_parts &gt; 0?"}
    r1 -- yes --> finalize[["finalize — assemble a vehicle"]]
    r1 -- no --> r1b{"&#40;1b&#41; a finished vehicle<br/>not out working?"}
    r1b -- yes --> deploy[["deploy — passive mining income"]]
    r1b -- no --> r1c{"&#40;1c&#41; out of combat AND<br/>no medicine / weapon / ammo?"}
    r1c -- yes --> arm[["buy stimpack &#8594; buy kinetic_gun &#8594; buy slug &#215;5"]]
    r1c -- no --> r1d{"&#40;1d&#41; a stance-specific nudge?<br/>aggressive: top ammo / close on prey<br/>quartermaster: work the deposit / sell a lot / buy metal + crystal<br/>researcher: cut a fresh combine from the surplus<br/>capitalist: fulfil a contract / bank a surplus<br/>expansionist: extractor / dock / walk to elevator &#40;only with somewhere reachable to fly&#41;"}
    r1d -- yes --> stanced[["the stance move"]]
    r1d -- no --> r2{"&#40;2&#41; allowSpeculation AND &#8805; 2 raws<br/>at 60+ each &#40;a real surplus, not the stockpile&#41;<br/>AND a fresh untried/unknown pair exists"}
    r2 -- yes --> combine[["combine &#123;a,b&#125; — inventor gamble &#40;luxury: surplus only&#41;"]]
    r2 -- no --> r2b{"&#40;2b&#41; off the ground<br/>AND no asteroid to work?"}
    r2b -- yes --> land[["land"]]
    r2b -- no --> r3{"&#40;3&#41; on ground AND<br/>composite &#8805; 2 AND metal &#8805; 8<br/>AND not _no_objective?"}
    r3 -- yes --> construct[["construct a tall tower — builder points"]]
    r3 -- no --> r3a{"&#40;3a&#41; standing on a deposit of<br/>a raw held &lt; 30 target?"}
    r3a -- yes --> harvest[["chop / gather / mine up to the 30 target<br/><i>&#40;before spending credits&#41;</i>"]]
    r3a -- no --> r3b{"&#40;3b&#41; on ground AND credits &#8805; 300 floor?"}
    r3b -- yes --> haveMetal{metal &#8805; 8?}
    haveMetal -- no --> buyMetal[["buy metal &#215;8"]]
    haveMetal -- yes --> haveFeed{aluminum &#8805; 2<br/>AND carbon &#8805; 2?}
    haveFeed -- no --> buyFeed[["buy aluminum / carbon"]]
    haveFeed -- yes --> mkComp[["combine aluminium + carbon &#8594; composite"]]
    r3b -- no --> r3c{"&#40;3c&#41; in space AND an open<br/>station module AND credits &#8805; 200?"}
    r3c -- yes --> invest[["invest credits — co-op points"]]
    r3c -- no --> r4{"&#40;4&#41; credits &lt; 300 floor<br/>OR a raw &#8805; 80 hoard cap?"}
    r4 -- yes --> sell[["sell the excess &#8212; keep 30 &#40;or 10 in a credit emergency&#41;"]]
    r4 -- no --> r5{"&#40;5&#41; a nearby deposit of<br/>a raw held &lt; 30 target?"}
    r5 -- yes --> move[["move toward the most-depleted one"]]
    r5 -- no --> nul[["null — caller decides &#40;skip / wait&#41;"]]
```

Economy targets ([`Ladder`](../src/NHA/Brain/Ladder.php) constants):
`CREDIT_FLOOR` 300 · `RESOURCE_TARGET` 30 · `HOARD_CAP` 80 · `RESEARCH_SURPLUS`
`RESOURCE_TARGET + 10` (40). `sell` fires only below the floor or above the cap.
The mission is blocked on an undocumented mechanic, so **research is the
priority**, not a luxury: a speculative `combine` fires whenever two raws sit a
margin above the stockpile (rung 2, and again inside the expansionist gear-up
before any part-building). A shipless expansionist has its own harvest rung that
tops raws toward the research bar, and **never builds towers** (the tower rung is
gated off for it, and `RESEARCH`/`WEALTH` in its prompt say so). Nobody builds
one while `_no_objective` is set: with no reachable body left to work, no board
taking credits and no sealed vault, a tower is points and nothing else, and its
metal and composite are what the next objective will ask for. Nor does a
flight-ready expansionist ride to orbit then — up there it would only be sent
straight back down.

---

## Stances — `Stance` ([`Stance.php`](../src/NHA/Brain/Stance.php))

Picked each turn by `Stance::pick()` from the observation. There is one goal —
the **Solar Accord** — so `rank()` has only two answers: **defend a live fight**
(`aggressive`) or **drive the mission** (`expansionist`). Both pre-empt the
`MIN_DWELL_TICKS` (40) hysteresis — neither a fight nor progress toward the
Accord waits. `homestead` / `capitalist` are never ranked (holding ground and
day-trading are not mission strategies); the cases survive only for a stored
value read mid-dwell and the ladder's contract tactic. Persisted in
`state.json` (`agent_stance`). The stance re-flavours the system prompt
(`Stance::briefing()`) and adds ladder rung 1d; survive / defend / arm / the
anti-patterns are stance-independent.

```mermaid
flowchart TD
    p([Stance::rank]) --> a{recent attack &amp; armed?}
    a -- yes --> AGG([aggressive — defend, then resume])
    a -- no --> EXP([expansionist — the mission, always])
```

| stance | prompt steer + rung 1d |
|---|---|
| `expansionist`| the mission stance for every non-combat turn — gear a ship, fly, `construct shape=colony/extractor/terraform` on a body, `dock` an asteroid, `invest` spare credits. When it cannot progress the flight this turn it **researches** (`combine` a fresh pair off a raw surplus) and harvests to feed that. Never builds towers. |
| `aggressive`  | defensive only — keep the magazine deep (`buy slug`), stay at weapon range and `attack` the agent who hit you, `heal` below ~35% HP; do **not** hunt passers-by or bounties. Hands back to `expansionist` once the threat is stale. |
| `homestead` / `capitalist` | not ranked. If a stale value is read mid-dwell the briefing points back at the mission (bootstrap the kit / fund the boards). |

---

## Loop guard — `detectLoop()` + forced objectives

```mermaid
flowchart TD
    d([detectLoop &#8212; last &#8804; 12 decisions]) --> c0{&#8805; 4 of last 5 are<br/>land &#40;or launch&#41; AND<br/>recorded altitude barely moved?}
    c0 -- yes --> hit0([loop: &quot;stuck land/launch at altitude N&quot;<br/><i>bypasses the cooldown</i>])
    c0 -- no --> f["drop land / launch from the window<br/>&#40;a real descent repeats them for many turns&#41;"]
    f --> n{&#8805; 6 decisions left?}
    n -- no --> ok([no loop])
    n -- yes --> c1{one exact action<br/>&#8805; max&#40;4, 55% of window&#41;?}
    c1 -- yes --> hit([loop: &quot;repeating &#60;verb&#62;&quot;])
    c1 -- no --> c2{tail is a 2&#8211;4 move<br/>pattern repeated &#215; 3?}
    c2 -- yes --> hit2([loop: &quot;N-move cycle&quot;])
    c2 -- no --> c3{same move target<br/>chosen &#8805; 3&#215;?}
    c3 -- yes --> hit3([loop: &quot;move loop to &#40;x,y&#41;&quot;])
    c3 -- no --> c4{&#8805; 6 of last 8 are<br/>move/ride/land/launch/wait?}
    c4 -- yes --> hit4([loop: &quot;no productive action&quot;])
    c4 -- no --> ok
```

Altitude is recorded on every decision (`StateStore::recordDecision`), so a
still-dropping descent is distinguished from one wedged on a structure.

On a hit (and not within the 24-tick cooldown after the previous break — a
`stuck` hit ignores the cooldown), `bumpForcedObjective` advances one step
round the ring:

```mermaid
stateDiagram-v2
    direction LR
    [*] --> explore
    explore --> wealth
    wealth --> build
    build --> research
    research --> explore
```

Each objective's deterministic action for that turn (`loopBreakDecision`):

| objective | action |
|---|---|
| _any_, aloft at altitude &#8804; 5 | step off the current cell — the agent is wedged on a structure `land` can't pass |
| _any_, with `_no_objective` | hold (`Ladder::noop`, a `deposit` that changes nothing) — no rotation advances anything then; it only spent materials on monuments, filings and trips to orbit |
| `explore` | a long step (~28 cells) in a direction that rotates over time |
| `wealth`  | sell the biggest stack (keep a working 10) |
| `build`   | `land` if aloft, else `construct` if it holds composite + metal |
| `research`| one genuinely fresh pair (untried, undead, not world-known) |
| any of the above with nothing to do, on the ground | harvest a deposit it is standing on, else fall through to an explore-move |

The forced objective is applied deterministically for that turn (overriding the
brain) and also handed to the LLM as a `LOOP DETECTED` directive. It expires
after 45 ticks (`StateStore::getForcedObjective`); no new break fires for 24
ticks after one (`StateStore::loopBreakCooldownActive`).

---

## Components

```mermaid
classDiagram
    class AutoPlayer {
        +step(agent_id, token, lease?, leaseInterval?) Promise~string~
        +static detectLoop(recent) ?string
        +static combineSignature(args) string
        -knownCombines() Promise
        -fallbackDecision(reasonLead, tried, known, researchPaying) ?array
        -loopBreakDecision(objective, obs, known, tried, dead, tick) array
        -const PRODUCTION_COMBINES
        -const BUILD_MATERIALS
        -const RULES_TTL = 90
    }
    class AgentBrain {
        +decide(observation, context?) Promise
        +static parseDecision(content) ?array
        +summarize(observation, context?) string
    }
    class Ladder {
        +static suggestion(raw, tried, known, allowSpeculation, stance) ?array
        +static defensiveAction(raw) ?array
        +const CREDIT_FLOOR / RESOURCE_TARGET / HOARD_CAP / RESEARCH_SURPLUS
    }
    class PromptBuilder {
        +static build(observation, context?) string
    }
    class Playbook {
        +const VERBS
        +static systemPrompt() string
    }
    class OllamaClient {
        +chat(messages) Promise~string~
    }
    class StateStore {
        %% accessors grouped into NHA\State\* traits
        +recordDecision(agent_id, decision)
        +getRecentDecisions(agent_id, limit) array
        +recordCombineSignature(agent_id, sig)
        +getTriedCombineSignatures(agent_id) list
        +recordDeadCombine(agent_id, sig)
        +getDeadCombines(agent_id) list
        +noteInventorPoints(agent_id, points) bool
        +bumpForcedObjective(agent_id, tick) string
        +getForcedObjective(agent_id, tick) ?string
        +loopBreakCooldownActive(agent_id, tick) bool
        +clearQueuedIntent(agent_id, only?)
        +acquireAutoplayLease(holder, interval?) bool
    }

    AutoPlayer --> AgentBrain : asks each turn
    AutoPlayer --> Ladder : defensiveAction override + suggestion fallback
    AutoPlayer --> StateStore : reads / writes durable state
    AutoPlayer --> NHA : observe / intentWithToken
    AgentBrain --> Playbook : system prompt + verb catalogue
    AgentBrain --> PromptBuilder : user turn (situation digest)
    AgentBrain --> OllamaClient : one chat per decision
    PromptBuilder ..> Ladder : surfaces suggestion() as the SUGGESTED line
    Playbook ..> Ladder : prose rungs mirror the ladder
```
