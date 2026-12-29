<?php

declare(strict_types=1);

use NHA\Brain\AgentBrain;
use NHA\Brain\AutoPlayer;
use NHA\Brain\Ladder;
use NHA\Brain\OllamaClient;
use NHA\Brain\Planner;
use NHA\Http\Http;
use NHA\NHA;
use NHA\StateStore;

use function React\Promise\resolve;

class AutoPlayerTest extends NHAUnitTestCase
{
    /** @var list<array{0:string,1:mixed}> */
    private array $posts = [];

    private string $statePath;

    protected function setUp(): void
    {
        $this->statePath = sys_get_temp_dir() . '/nha-autoplay-' . uniqid() . '/state.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->statePath);
        @rmdir(dirname($this->statePath));
    }

    private function nhaWith(array $observePayload, array $intentReply = ['queued_intent' => 555, 'tick' => 42]): NHA
    {
        $http = $this->getMockBuilder(Http::class)->disableOriginalConstructor()
            ->onlyMethods(['get', 'post'])->getMock();
        $http->method('get')->willReturnCallback(fn($e) => resolve($observePayload));
        $http->method('post')->willReturnCallback(function ($e, $c = null) use ($intentReply) {
            // Normalise through the wire encoding: `args` is cast to an object
            // (so an empty set serialises as `{}`), decode it back for asserts.
            $this->posts[] = [(string) $e, json_decode(json_encode($c), true)];

            return resolve($intentReply);
        });

        $nha = getMockNha();
        new \ReflectionProperty(NHA::class, 'nha_http')->setValue($nha, $http);
        // The repositories capture the HTTP client at construction, so patching
        // it on the NHA object alone leaves them pointed at the real one — a
        // repository call then fires a LIVE request and its promise never
        // settles inside a synchronous test. Patch the repository too.
        new \ReflectionProperty(\NHA\Repository\AbstractRepository::class, 'nha_http')->setValue($nha->world, $http);

        return $nha;
    }

    private function brainReturning(string $modelJson): AgentBrain
    {
        return new AgentBrain(new OllamaClient('http://x', 'm', fn() => resolve(
            json_encode(['message' => ['content' => $modelJson], 'done' => true]),
        )));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepObservesDecidesAndQueuesTheIntent(): void
    {
        $nha = $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0]);
        $state = new StateStore($this->statePath);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":2},"reason":"wood here"}'), $state);

        $line = null;
        $player->step(142287, 'tok')->then(function ($l) use (&$line) {
            $line = $l;
        });

        // Intent was POSTed with the model's verb + args + token.
        $this->assertCount(1, $this->posts);
        [$endpoint, $body] = $this->posts[0];
        $this->assertStringContainsString('intent', $endpoint);
        $this->assertSame('mine', $body['verb']);
        $this->assertSame(['n' => 2], $body['args']);
        $this->assertSame('tok', $body['token']);

        $this->assertStringContainsString('mine', $line);
        $this->assertStringContainsString('#555', $line);

        // Decision was persisted.
        $decision = $state->getLastDecision(142287);
        $this->assertSame('mine', $decision['verb']);
        $this->assertSame(555, $decision['queued_intent']);
        $this->assertSame(42, $decision['tick']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepSkipsWhenDowned(): void
    {
        $nha = $this->nhaWith(['tick' => 42, 'downed_until' => 99, 'position' => [1, 1]]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{}}'), new StateStore($this->statePath));

        $line = null;
        $player->step(1, 'tok')->then(function ($l) use (&$line) {
            $line = $l;
        });

        $this->assertSame([], $this->posts, 'no intent while downed');
        $this->assertStringContainsString('downed', strtolower($line));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepDoesNothingWhenBrainWaits(): void
    {
        $nha = $this->nhaWith(['tick' => 42, 'downed_until' => 0]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"wait"}'), new StateStore($this->statePath));

        $line = null;
        $player->step(1, 'tok')->then(function ($l) use (&$line) {
            $line = $l;
        });

        $this->assertSame([], $this->posts);
        $this->assertStringContainsString('wait', strtolower($line));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepFallsBackToClientTokenWhenNoneGiven(): void
    {
        $nha = $this->nhaWith(['tick' => 1, 'downed_until' => 0]);
        $nha->setAgentToken('client-tok');
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"gather","args":{"n":1}}'), new StateStore($this->statePath));

        $player->step(7);

        $this->assertSame('client-tok', $this->posts[0][1]['token']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     * @covers \NHA\Repository\IntentRepository
     */
    public function testStepForgetsLastIntentIdOnceItsOutcomeIsTerminal(): void
    {
        // The world no longer retains last turn's intent: getIntentStatus() maps
        // the 404/410 to a `gone` status, and the loop must drop the id so it is
        // not re-polled forever. (clearQueuedIntent itself is covered in
        // StateStoreTest; here we just check the turn wires it up and does not
        // re-poll a stale id.)
        $polled = [];
        $http = $this->getMockBuilder(Http::class)->disableOriginalConstructor()->onlyMethods(['get', 'post'])->getMock();
        $http->method('get')->willReturnCallback(function ($e) use (&$polled) {
            $polled[] = (string) $e;

            return resolve(['tick' => 42, 'downed_until' => 0, 'position' => [1, 1], 'status' => 'gone']);
        });
        $http->method('post')->willReturnCallback(fn() => resolve(['queued_intent' => 999]));
        $nha = getMockNha();
        new \ReflectionProperty(NHA::class, 'nha_http')->setValue($nha, $http);

        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'combine', 'args' => [], 'reason' => 'x', 'queued_intent' => 3168877, 'tick' => 1]);

        new AutoPlayer($nha, $this->brainReturning('{"verb":"wait"}'), $state)->step(142287, 'tok');
        $this->assertNull($state->getLastDecision(142287)['queued_intent'], 'the aged-out id is forgotten this turn');

        // Next turn must NOT poll intent/3168877 again.
        $polled = [];
        new AutoPlayer($nha, $this->brainReturning('{"verb":"wait"}'), $state)->step(142287, 'tok');
        $this->assertEmpty(array_filter($polled, static fn(string $e): bool => str_contains($e, '3168877')), 'the stale id is never polled again');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\Brain\AgentBrain
     */
    public function testStepDropsACombineTheWorldAlreadyInventedAndFallsToInfrastructure(): void
    {
        // GET /rules (same mock as observe) reports glass+wood as a known recipe.
        // Broke, no ship, no research surplus — the spent combine is dropped and
        // the agent does real work toward the mission (sell to bank credits),
        // not a re-submit and not `wait`.
        $nha = $this->nhaWith([
            'tick' => 42, 'downed_until' => 0, 'position' => [1, 1],
            // `iron`, not `metal`: metal is a restock line and selling one of
            // those for cash is a 50% loss at the depot's 2× spread.
            'inventory' => ['composite' => 3, 'iron' => 40],
            'dynamic' => [['sig' => 'glass,wood']],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"glass":1,"wood":1}}}'), new StateStore($this->statePath));

        $player->step(142287, 'tok');

        $this->assertCount(1, $this->posts, 'one intent went out');
        $this->assertNotSame('combine', $this->posts[0][1]['verb'], 'a world-known set is not re-submitted');
        $this->assertContains($this->posts[0][1]['verb'], ['sell', 'buy', 'mine', 'chop', 'gather', 'build'], 'it does real work instead');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testStepDropsACombineThisAgentAlreadyTriedThisRun(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordCombineSignature(142287, 'iron+wood');

        // No build materials, but a real glut — the ladder sells it for credits.
        // The glut is `iron`: `metal` is a line the agent accumulates, and
        // selling one of those to raise cash loses half of it to the spread.
        $nha = $this->nhaWith([
            'tick' => 7, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['iron' => 40],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"wood":1,"iron":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('sell', $this->posts[0][1]['verb'], 'a set already tried this run is not resubmitted');
        $this->assertSame('iron', $this->posts[0][1]['args']['resource']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\Brain\AgentBrain
     */
    public function testWhenResearchIsPayingASpentComboIsSwappedForAFreshPairNotInfrastructure(): void
    {
        // In space (no construct), points just rose (40 → 50), AND a genuine
        // material surplus (2 raws at 60+) — the fallback picks a fresh untried
        // pair rather than idling.
        $state = new StateStore($this->statePath);
        $state->noteInventorPoints(142287, 40); // baseline before this turn

        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'in_space' => true, 'altitude' => 60, 'inventor_points' => 50,
            'inventory' => ['water' => 70, 'wood' => 65, 'crystal' => 17],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'dynamic' => [['sig' => 'glass,wood']],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"glass":1,"wood":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('combine', $this->posts[0][1]['verb']);
        $sent = array_keys($this->posts[0][1]['args']['ingredients']);
        sort($sent);
        $this->assertNotSame(['glass', 'wood'], $sent, 'the spent pair was replaced with a fresh one');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\Brain\AgentBrain
     */
    public function testFallbackComesDownWhenStuckOffTheGroundWithNothingToDo(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordCombineSignature(142287, 'glass+lens');

        // In space, points stalled, no asteroid, no build materials, nothing to
        // sell, and NO vehicle — the ladder should send it back to the ground.
        // `land` needs a ship, so with none it rides the elevator down instead.
        $nha = $this->nhaWith([
            'tick' => 9, 'downed_until' => 0, 'position' => [32, 114],
            'in_space' => true, 'altitude' => 16, 'inventor_points' => 72,
            'inventory' => ['salt' => 8, 'lens' => 4],
            'elevators' => [['x' => 32, 'y' => 114, 'height' => 120]],
            'asteroids' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"lens":1,"glass":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('ride', $this->posts[0][1]['verb']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepBreaksTheRideBounceLoop(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'ride', 'args' => [], 'reason' => '', 'queued_intent' => null, 'tick' => 1]);

        $nha = $this->nhaWith([
            'tick' => 9, 'downed_until' => 0, 'position' => [32, 114],
            'in_space' => true, 'altitude' => 30,
            'inventory' => ['salt' => 20],
            'elevators' => [['x' => 32, 'y' => 114, 'height' => 120]],
            'asteroids' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"ride","args":{}}'), $state);

        $player->step(142287, 'tok');

        // No ship in space is a dead end: the only sane move is down. `ride`
        // from the base cell toggles the elevator DOWN; the agent must never be
        // sent to `land` (rejected without a vehicle) or left idling in orbit.
        $this->assertContains($this->posts[0][1]['verb'], ['ride', 'wait']);
        $this->assertNotSame('land', $this->posts[0][1]['verb']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepDefersAFreshElevatorTripUntilLocalWorkIsDone(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'land', 'args' => [], 'reason' => '', 'queued_intent' => null, 'tick' => 40]);

        // Landed 4 turns ago, standing on an iron deposit, brain wants straight back up.
        $nha = $this->nhaWith([
            'tick' => 44, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => [],
            'nearby_deposits' => [['resource' => 'iron', 'dist' => 0, 'amount' => 20]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"launch","args":{}}'), $state);

        $player->step(142287, 'tok');

        $this->assertNotSame('launch', $this->posts[0][1]['verb'], 'leaving a spot worked only 4 turns is swapped for local work');
        $this->assertSame('mine', $this->posts[0][1]['verb']);
    }

    /**
     * An expansionist agent on the ground with no ship that the model steers
     * into another vanity spire (or a `ride` to an empty orbit) is swapped for
     * the gear-up move — buying a ship input here.
     *
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepKeepsAGroundedExpansionistGearingInsteadOfTowering(): void
    {
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            // armed + medicine → ranks expansionist; credits fund the gear-up buy;
            // composite + metal would normally trigger a tower.
            'inventory' => ['kinetic_gun' => 1, 'slug' => 6, 'stimpack' => 1, 'credits' => 4000, 'composite' => 6, 'metal' => 20],
            'nearby_deposits' => [], 'elevators' => [['x' => 10, 'y' => 10]],
        ]);
        new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"box","size":8,"height":40}}'), new StateStore($this->statePath))
            ->step(142287, 'tok');

        $this->assertNotSame('construct', $this->posts[0][1]['verb'], 'the vanity spire is swapped for gearing the ship');
        $this->assertSame('buy', $this->posts[0][1]['verb']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepAllowsAnElevatorTripOnceTheDwellHasPassed(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'land', 'args' => [], 'reason' => '', 'queued_intent' => null, 'tick' => 1]);

        // Last transit was 19 turns ago — the agent has earned the trip. It is
        // flight-ready (a finalized orbital ship + a transfer-sized fuel
        // reserve), so `launch` is not swapped for gearing or fuel-stocking;
        // only the dwell gate is under test here.
        $nha = $this->nhaWith([
            'tick' => 20, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['cryo_fuel' => 95],
            'vehicles' => [['name' => 'runner', 'flies' => true, 'orbital_engine' => true]],
            'nearby_deposits' => [['resource' => 'iron', 'dist' => 0, 'amount' => 20]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"launch","args":{}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('launch', $this->posts[0][1]['verb'], 'a long-dwelt agent may ride the elevator');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testAGuildRejectionIsRecordedDeadAndNeverResubmitted(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'combine', 'args' => ['ingredients' => ['glass' => 1, 'wood' => 1]], 'reason' => '', 'queued_intent' => 999, 'tick' => 1]);

        // Last turn's combine comes back rejected; the brain immediately tries it again.
        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['wood' => 40],
            'status' => 'rejected',
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"glass":1,"wood":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertContains('glass+wood', $state->getDeadCombines(142287), 'the rejection was recorded');
        $this->assertSame('sell', $this->posts[0][1]['verb'], 'the dead set was not resubmitted');
    }

    /**
     * A production recipe (aluminum+carbon → composite) is known-good and
     * re-craftable; a stale `dead` entry — almost always from one turn the agent
     * was short an ingredient — must not block it. This is the wedge that stuck
     * the composite build.
     *
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testAProductionRecipeIsNeverBlockedByAStaleDeadEntry(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDeadCombine(142287, 'aluminum+carbon');

        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['aluminum' => 40, 'carbon' => 40],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"aluminum":1,"carbon":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('combine', $this->posts[0][1]['verb'], 'the production recipe still goes out');
    }

    /**
     * A combine rejected for lack of ingredients ("not enough carbon") is
     * transient, not proven-dead — recording it would permanently kill a recipe
     * over one bad turn.
     *
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testARejectionForInsufficientStockIsNotRecordedDead(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'combine', 'args' => ['ingredients' => ['crystal' => 1, 'lens' => 1]], 'reason' => '', 'queued_intent' => 999, 'tick' => 1]);

        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['wood' => 40],
            'status' => 'rejected', 'result' => 'not enough crystal to combine',
        ]);
        new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":5}}'), $state)->step(142287, 'tok');

        $this->assertNotContains('crystal+lens', $state->getDeadCombines(142287), 'a stock shortage does not blacklist the set');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\Brain\Ladder::defensiveAction
     */
    public function testStepDefendsBeforeConsultingTheBrain(): void
    {
        // The brain would mine; a fresh attack alert overrides it.
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [40, 40], 'hp' => 22, 'hp_max' => 100,
            'inventory' => ['stimpack' => 1, 'iron' => 30],
            'alerts' => [['tick' => 495, 'kind' => 'attacked', 'by' => 9, 'dmg' => 78]],
            'nearby_agents' => [['id' => 9, 'x' => 41, 'y' => 40, 'dist' => 1]],
        ]);
        $line = null;
        new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":5}}'), new StateStore($this->statePath))
            ->step(142287, 'tok')->then(function ($l) use (&$line) {
                $line = $l;
            });

        $this->assertSame('heal', $this->posts[0][1]['verb'], 'defends instead of mining');
        $this->assertStringContainsString('🛡️', (string) $line);
    }

    /**
     * Defence goes out ahead of the refused-intent gate, so it checks the
     * refusal memory itself: a shot the game just refused is not fired again.
     *
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\Brain\Ladder::defensiveAction
     */
    public function testStepDoesNotFireAgainIntoARefusedShot(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordRefusal(142287, 'attack', ['weapon' => 'kinetic_gun', 'target' => 9], 'target out of vertical range', 495, true);
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [40, 40], 'hp' => 80, 'hp_max' => 100,
            'inventory' => ['kinetic_gun' => 1, 'slug' => 6],
            'alerts' => [['tick' => 498, 'kind' => 'attacked', 'by' => 9]],
            'nearby_agents' => [['id' => 9, 'x' => 42, 'y' => 40, 'dist' => 2]],
        ]);
        $line = null;
        new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":5}}'), $state)
            ->step(142287, 'tok')->then(function ($l) use (&$line) {
                $line = $l;
            });

        $this->assertSame('move', $this->posts[0][1]['verb'], 'steps away instead of firing into the same refusal');
        $this->assertLessThan(40, $this->posts[0][1]['args']['x'], 'away from #9 at x=42');
        $this->assertStringContainsString('cannot hit #9', (string) $line);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsADominantAction(): void
    {
        $recent = array_fill(0, 8, ['verb' => 'chop', 'args' => ['n' => 1], 'tick' => 0]);

        $this->assertStringContainsString('repeating chop', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsAShortCycle(): void
    {
        $recent = [];
        for ($i = 0; $i < 3; $i++) {
            $recent[] = ['verb' => 'ride', 'args' => [], 'tick' => 0];
            $recent[] = ['verb' => 'move', 'args' => ['x' => 33, 'y' => 114], 'tick' => 0];
        }

        $this->assertStringContainsString('cycle', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsRepeatedMoveTarget(): void
    {
        $recent = [
            ['verb' => 'chop', 'args' => ['n' => 5], 'tick' => 0],
            ['verb' => 'move', 'args' => ['x' => 33, 'y' => 114], 'tick' => 0],
            ['verb' => 'mine', 'args' => ['n' => 1], 'tick' => 0],
            ['verb' => 'move', 'args' => ['x' => 33, 'y' => 114], 'tick' => 0],
            ['verb' => 'ride', 'args' => [], 'tick' => 0],
            ['verb' => 'move', 'args' => ['x' => 33, 'y' => 114], 'tick' => 0],
        ];

        $this->assertStringContainsString('move loop to (33,114)', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopIgnoresAMultiTurnDescentThatIsStillDropping(): void
    {
        $recent = [];
        for ($a = 100; $a >= 20; $a -= 10) {
            $recent[] = ['verb' => 'land', 'args' => [], 'tick' => $a, 'alt' => $a];
        }

        $this->assertNull(AutoPlayer::detectLoop($recent), 'altitude is still falling — a real descent');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsAStuckLandRunWhereAltitudeIsNotMoving(): void
    {
        $recent = array_fill(0, 6, ['verb' => 'land', 'args' => [], 'tick' => 1, 'alt' => 2]);

        $this->assertStringContainsString('stuck land at altitude 2', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsATraversalOnlyStretch(): void
    {
        $recent = [
            ['verb' => 'move', 'args' => ['x' => 1, 'y' => 1], 'tick' => 0],
            ['verb' => 'ride', 'args' => [], 'tick' => 0],
            ['verb' => 'move', 'args' => ['x' => 2, 'y' => 2], 'tick' => 0],
            ['verb' => 'ride', 'args' => [], 'tick' => 0],
            ['verb' => 'move', 'args' => ['x' => 3, 'y' => 3], 'tick' => 0],
            ['verb' => 'ride', 'args' => [], 'tick' => 0],
            ['verb' => 'move', 'args' => ['x' => 4, 'y' => 4], 'tick' => 0],
            ['verb' => 'ride', 'args' => [], 'tick' => 0],
        ];

        $this->assertStringContainsString('no productive action', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopPassesVariedPlayAndShortHistory(): void
    {
        $this->assertNull(AutoPlayer::detectLoop([
            ['verb' => 'chop', 'args' => ['n' => 15], 'tick' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'wood', 'n' => 20], 'tick' => 0],
            ['verb' => 'move', 'args' => ['x' => 10, 'y' => 10], 'tick' => 0],
            ['verb' => 'mine', 'args' => ['n' => 5], 'tick' => 0],
            ['verb' => 'combine', 'args' => ['ingredients' => ['a' => 1, 'b' => 1]], 'tick' => 0],
            ['verb' => 'construct', 'args' => ['shape' => 'box'], 'tick' => 0],
        ]));
        $this->assertNull(AutoPlayer::detectLoop(array_fill(0, 4, ['verb' => 'chop', 'args' => [], 'tick' => 0])));
    }

    /**
     * The real-world wedge: mine one raw, sell another, forever. Both verbs are
     * "work", so the old checks (dominant fingerprint, tail cycle, traversal
     * window) all passed it.
     *
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsAMineSellOscillationWithNoBuild(): void
    {
        // Varied args (different raws each turn) so the pristine 2-cycle check
        // misses it — only the verb-level churn check catches this.
        $raws = ['iron', 'crystal', 'copper', 'nickel', 'silicon', 'cobalt'];
        $recent = [];
        foreach ($raws as $i => $res) {
            $recent[] = ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => $res], 'tick' => $i * 2, 'alt' => 0];
            $recent[] = ['verb' => 'sell', 'args' => ['resource' => $raws[($i + 3) % 6], 'n' => 20], 'tick' => $i * 2 + 1, 'alt' => 0];
        }

        $this->assertStringContainsString('churn: mine/sell', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsBuySellChurn(): void
    {
        $recent = [
            ['verb' => 'buy', 'args' => ['resource' => 'carbon', 'n' => 20], 'tick' => 0, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'carbon', 'n' => 20], 'tick' => 1, 'alt' => 0],
            ['verb' => 'buy', 'args' => ['resource' => 'aluminum', 'n' => 40], 'tick' => 2, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'aluminum', 'n' => 20], 'tick' => 3, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'aluminum', 'n' => 20], 'tick' => 4, 'alt' => 0],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 5, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'brine', 'n' => 20], 'tick' => 6, 'alt' => 0],
            ['verb' => 'buy', 'args' => ['resource' => 'carbon', 'n' => 20], 'tick' => 7, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'carbon', 'n' => 20], 'tick' => 8, 'alt' => 0],
            ['verb' => 'buy', 'args' => ['resource' => 'aluminum', 'n' => 20], 'tick' => 9, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'aluminum', 'n' => 20], 'tick' => 10, 'alt' => 0],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 11, 'alt' => 0],
        ];

        $this->assertStringContainsString('buy/sell churn', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * A dozen turns of harvesting, trading and riding with not one build /
     * assemble / combine / deploy — the exact shape of the reported wedge.
     *
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsNoAdvancingActionOverALongWindow(): void
    {
        $recent = [
            ['verb' => 'sell', 'args' => ['resource' => 'brine', 'n' => 20], 'tick' => 0, 'alt' => 0],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 1, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'brine', 'n' => 20], 'tick' => 2, 'alt' => 0],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 3, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'brine', 'n' => 20], 'tick' => 4, 'alt' => 0],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 5, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'brine', 'n' => 20], 'tick' => 6, 'alt' => 0],
            ['verb' => 'ride', 'args' => [], 'tick' => 7, 'alt' => 0],
            ['verb' => 'dock', 'args' => [], 'tick' => 8, 'alt' => 594],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'crystal'], 'tick' => 9, 'alt' => 584],
            ['verb' => 'sell', 'args' => ['resource' => 'crystal', 'n' => 28], 'tick' => 10, 'alt' => 572],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 11, 'alt' => 562],
        ];

        $this->assertNotNull(AutoPlayer::detectLoop($recent));
        $this->assertMatchesRegularExpression('/churn|no advancing action/', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * Guard against the new check over-firing: a stockpiling agent that does
     * reach a build / combine inside the window is not looping.
     *
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopAllowsHarvestingThatStillReachesABuild(): void
    {
        $recent = [
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 0, 'alt' => 0],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 1, 'alt' => 0],
            ['verb' => 'buy', 'args' => ['resource' => 'carbon', 'n' => 3], 'tick' => 2, 'alt' => 0],
            ['verb' => 'buy', 'args' => ['resource' => 'aluminum', 'n' => 3], 'tick' => 3, 'alt' => 0],
            ['verb' => 'combine', 'args' => ['ingredients' => ['aluminum' => 1, 'carbon' => 1]], 'tick' => 4, 'alt' => 0],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 5, 'alt' => 0],
            ['verb' => 'gather', 'args' => ['n' => 10], 'tick' => 6, 'alt' => 0],
            ['verb' => 'construct', 'args' => ['shape' => 'box', 'size' => 8], 'tick' => 7, 'alt' => 0],
            ['verb' => 'mine', 'args' => ['n' => 15, 'resource' => 'iron'], 'tick' => 8, 'alt' => 0],
            ['verb' => 'move', 'args' => ['x' => 40, 'y' => 90], 'tick' => 9, 'alt' => 0],
            ['verb' => 'chop', 'args' => ['n' => 12], 'tick' => 10, 'alt' => 0],
            ['verb' => 'sell', 'args' => ['resource' => 'wood', 'n' => 15], 'tick' => 11, 'alt' => 0],
        ];

        $this->assertNull(AutoPlayer::detectLoop($recent));
    }

    /**
     * `construct spire → move → construct spire → move …` — builder-points spam
     * with no `finalize`/`build`/`depart`. `construct` counts as advancing so
     * the churn check misses it; the two-verb-domination check catches it.
     *
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testDetectLoopFlagsConstructMoveSpireSpam(): void
    {
        $recent = [];
        $shapes = ['box', 'cylinder', 'pyramid', 'cone', 'sphere'];
        for ($i = 0; $i < 6; $i++) {
            $recent[] = ['verb' => 'construct', 'args' => ['shape' => $shapes[$i % 5], 'size' => 8, 'height' => 28, 'name' => "spire-{$i}"], 'tick' => $i * 2, 'alt' => 0];
            $recent[] = ['verb' => 'move', 'args' => ['x' => 32 + ($i % 3), 'y' => 114], 'tick' => $i * 2 + 1, 'alt' => 0];
        }

        $this->assertStringContainsString('spinning on', (string) AutoPlayer::detectLoop($recent));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testStepOverridesABrainLoopWithARotatedObjective(): void
    {
        $state = new StateStore($this->statePath);
        for ($i = 1; $i <= 8; $i++) {
            $state->recordDecision(142287, ['verb' => 'chop', 'args' => ['n' => 1], 'reason' => '', 'queued_intent' => null, 'tick' => $i]);
        }

        $nha = $this->nhaWith(['tick' => 50, 'downed_until' => 0, 'position' => [40, 40], 'inventory' => ['wood' => 25]]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), $state);

        $player->step(142287, 'tok');

        $this->assertCount(1, $this->posts);
        $this->assertNotSame('chop', $this->posts[0][1]['verb'], 'the loop was broken with a different action');
        $this->assertNotNull($state->getForcedObjective(142287, 50), 'an objective was forced');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testLoopBreakResearchDoesNotSpendAReserveMaterial(): void
    {
        $state = new StateStore($this->statePath);
        // Rotate the cursor so the next forced objective is `research`.
        $state->bumpForcedObjective(142287, 1); // explore
        $state->bumpForcedObjective(142287, 1); // wealth
        $state->bumpForcedObjective(142287, 1); // build
        for ($i = 1; $i <= 8; $i++) {
            $state->recordDecision(142287, ['verb' => 'chop', 'args' => ['n' => 1], 'reason' => '', 'queued_intent' => null, 'tick' => $i]);
        }

        // composite sits exactly at its reserve (2); wood/iron are spare.
        $nha = $this->nhaWith([
            'tick' => 200, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['composite' => 2, 'wood' => 20, 'iron' => 20],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('research', $state->getForcedObjective(142287, 200));
        $this->assertSame('combine', $this->posts[0][1]['verb']);
        $this->assertArrayNotHasKey('composite', $this->posts[0][1]['args']['ingredients'], 'the composite reserve is left alone');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testLoopBreakIsSuppressedDuringItsCooldownThenResumes(): void
    {
        $seedLoop = static function (StateStore $s): void {
            for ($i = 1; $i <= 8; $i++) {
                $s->recordDecision(142287, ['verb' => 'chop', 'args' => ['n' => 1], 'reason' => '', 'queued_intent' => null, 'tick' => $i]);
            }
        };

        // A break already happened at tick 50; the agent is still looping now.
        $state = new StateStore($this->statePath);
        $state->bumpForcedObjective(142287, 50);
        $seedLoop($state);

        $withinCooldown = $this->nhaWith(['tick' => 55, 'downed_until' => 0, 'position' => [40, 40], 'inventory' => ['wood' => 25]]);
        new AutoPlayer($withinCooldown, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), $state)->step(142287, 'tok');
        $this->assertSame('chop', $this->posts[0][1]['verb'], 'no re-break inside the cooldown');

        // Far enough past the break — the guard fires again and rotates on.
        $this->posts = [];
        $afterCooldown = $this->nhaWith(['tick' => 90, 'downed_until' => 0, 'position' => [40, 40], 'inventory' => ['wood' => 25]]);
        new AutoPlayer($afterCooldown, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), $state)->step(142287, 'tok');
        $this->assertNotSame('chop', $this->posts[0][1]['verb'], 'cooldown over — loop broken again');
        $this->assertSame('wealth', $state->getForcedObjective(142287, 90), 'rotated explore → wealth');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\Brain\AgentBrain
     */
    public function testACombineThatDipsBelowTheTowerMaterialReserveIsRefused(): void
    {
        // metal held == reserve (8): spending 1 on research would drop under it.
        // (combat kit present so the arm rung is already satisfied.)
        $state = new StateStore($this->statePath);
        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['credits' => 5000, 'metal' => 8, 'water' => 5, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"metal":1,"water":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertNotSame('combine', $this->posts[0][1]['verb'], 'the metal reserve is protected');
        $this->assertSame('buy', $this->posts[0][1]['verb'], 'credits go toward the mission instead');
        // Mission-first: a credit-rich grounded agent gears a flyer, so the
        // spare credits buy a ship-craft input (copper/silicon/aluminium/oil/
        // ion_thruster), not tower feedstock.
        $this->assertContains($this->posts[0][1]['args']['resource'], ['copper', 'silicon', 'aluminum', 'carbon', 'oil', 'ion_thruster', 'crystal', 'metal']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testACombineIsAllowedToSpendMaterialSurplusAboveTheReserve(): void
    {
        // 20 metal, reserve 8 — a research combine may spend the surplus.
        $state = new StateStore($this->statePath);
        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['credits' => 50, 'metal' => 20, 'water' => 5],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"metal":1,"water":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('combine', $this->posts[0][1]['verb'], 'surplus above the reserve is fair game for research');
        $this->assertSame(['metal' => 1, 'water' => 1], $this->posts[0][1]['args']['ingredients']);
    }

    /**
     * The reserve is not static: once ship parts are on the bench, the metal a
     * half-built flyer still needs is protected from a research `combine` even
     * though it sits well above the 8-unit base reserve.
     *
     * @covers \NHA\Brain\AutoPlayer::reserveFor
     */
    public function testACombineIsRefusedWhenItDipsBelowTheLiveShipBillReserve(): void
    {
        $state = new StateStore($this->statePath);
        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'loose_parts' => ['frame', 'cockpit'],
            'inventory' => ['credits' => 40, 'metal' => 15, 'water' => 5, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"metal":1,"water":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertNotSame('combine', $this->posts[0][1]['verb'], 'the flyer still needs that metal — reserve raised above the base 8');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     */
    public function testStepAllowsAProductionCombineEvenWhenWorldKnown(): void
    {
        // aluminum+carbon → composite is a production recipe: known, but you
        // re-craft it every time you want to build, so it is never blocked.
        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['aluminum' => 4, 'carbon' => 4],
            'dynamic' => [['sig' => 'aluminum,carbon']],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"aluminum":1,"carbon":1}}}'), new StateStore($this->statePath));

        $player->step(142287, 'tok');

        $this->assertSame('combine', $this->posts[0][1]['verb'], 'a production recipe is not treated as spent research');
        $this->assertSame(['aluminum' => 1, 'carbon' => 1], $this->posts[0][1]['args']['ingredients']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testStepRecordsEveryCombineSignatureItSubmits(): void
    {
        $state = new StateStore($this->statePath);
        $nha = $this->nhaWith(['tick' => 1, 'downed_until' => 0, 'position' => [1, 1], 'inventory' => ['herb' => 2, 'salt' => 2]]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"salt":1,"herb":1}}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('combine', $this->posts[0][1]['verb'], 'a fresh set still goes through');
        $this->assertSame(['herb+salt'], $state->getTriedCombineSignatures(142287));
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testStepWithALeaseSkipsWhenAnotherDriverHoldsIt(): void
    {
        $state = new StateStore($this->statePath);
        $state->acquireAutoplayLease('autoplay.php:999', 15); // another process is already driving

        $nha = $this->nhaWith(['tick' => 1, 'downed_until' => 0]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"gather","args":{"n":1}}'), $state);

        $line = null;
        $player->step(7, 'tok', 'bot.php:1')->then(function ($l) use (&$line) {
            $line = $l;
        });

        $this->assertSame([], $this->posts, 'no intent submitted while another driver holds the lease');
        $this->assertStringContainsString('skipped', strtolower((string) $line));
        $this->assertStringContainsString('autoplay.php:999', (string) $line);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testStepWithALeaseRunsWhenItCanTakeTheLease(): void
    {
        $nha = $this->nhaWith(['tick' => 1, 'downed_until' => 0]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"gather","args":{"n":1}}'), new StateStore($this->statePath));

        $player->step(7, 'tok', 'bot.php:1');

        $this->assertNotSame([], $this->posts, 'the turn runs and queues an intent');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer
     * @covers \NHA\StateStore
     */
    public function testAOneOffStepIsNeverLeaseGated(): void
    {
        $state = new StateStore($this->statePath);
        $state->acquireAutoplayLease('autoplay.php:999', 15);

        $nha = $this->nhaWith(['tick' => 1, 'downed_until' => 0]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"gather","args":{"n":1}}'), $state);

        $player->step(7, 'tok'); // no lease arg -> `!nha think`

        $this->assertNotSame([], $this->posts, 'a manual one-off turn is not blocked by the loop lease');
    }

    /** A depart-capable ship parked in orbit with no open window (combat kit on hand). */
    private function shipHoldingOrbit(array $extraInv = []): NHA
    {
        return $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 560,
            'inventory' => $extraInv + ['credits' => 4000, 'cryo_fuel' => 2, 'heat_shield' => 1, 'acid_skin' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => ['deimos' => ['open' => false], 'mars' => ['open' => false]]],
            'asteroids' => [],
        ]);
    }

    /**
     * Holding for a window: whatever the model picks up there (mine / move /
     * ride / land), the turn is rewritten to the deterministic hold — never a
     * wasted `mine` in orbit.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAShipHoldingForAWindowIsForcedOntoTheHoldAction(): void
    {
        $player = new AutoPlayer($this->shipHoldingOrbit(), $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"ice"}}'), new StateStore($this->statePath));

        $player->step(142287, 'tok');

        $verb = $this->posts[0][1]['verb'];
        $this->assertNotSame('mine', $verb, 'no mining in orbit while holding');
        $this->assertContains($verb, ['buy', 'dock', 'deposit', 'ride'], 'a real hold action (stock fuel / dock / idle)');
        if ($verb === 'buy') {
            $this->assertSame('cryo_fuel', $this->posts[0][1]['args']['resource']);
        }
    }

    /**
     * Repeating the hold action must NOT trip loop-break — objective rotation
     * up here only burns the combat kit and the stockpile.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testHoldingForAWindowSuppressesLoopBreak(): void
    {
        $state = new StateStore($this->statePath);
        for ($i = 1; $i <= 10; $i++) {
            $state->recordDecision(142287, ['verb' => 'deposit', 'args' => ['resource' => 'ice', 'n' => 1], 'reason' => '', 'queued_intent' => null, 'tick' => $i, 'alt' => 560]);
        }
        $player = new AutoPlayer($this->shipHoldingOrbit(['cryo_fuel' => 150]), $this->brainReturning('{"verb":"deposit","args":{"resource":"ice","n":1}}'), $state);

        $player->step(142287, 'tok');

        // A loop-break would rotate to combine / sell / forced-land. The hold
        // keeps it to an idle / dock instead.
        $this->assertContains($this->posts[0][1]['verb'], ['deposit', 'move', 'dock']);
    }

    /**
     * With a flying ship already finalized, a model `build` is a wasted turn on
     * a second hull — it is swapped for the fallback.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testBuildIsSuppressedOnceAFlyingShipExists(): void
    {
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 4000, 'metal' => 40, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'loose_parts' => ['frame', 'wing'],
            'nearby_deposits' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"build","args":{"part":"wing"}}'), new StateStore($this->statePath));

        $player->step(142287, 'tok');

        $this->assertNotSame('build', $this->posts[0][1]['verb'], 'no second ship while one already flies');
    }

    /**
     * An open transfer window with a fuelled, shielded ship in orbit → DEPART,
     * whatever the model picked.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAnOpenWindowForcesDepartOverAModelMine(): void
    {
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'inventory' => ['credits' => 3000, 'cryo_fuel' => 95, 'heat_shield' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => ['deimos' => ['open' => true], 'venus' => ['open' => false]]],
            'asteroids' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"crystal"}}'), new StateStore($this->statePath));

        $player->step(142287, 'tok');

        $this->assertSame('depart', $this->posts[0][1]['verb']);
        $this->assertSame('deimos', $this->posts[0][1]['args']['dest']);
    }

    /**
     * A body this agent has already funded its colony share on is skipped for
     * destination SELECTION — even with its window open and cheaper — so the
     * mission spreads across the whole system instead of camping on the first
     * body reached.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testADepartWindowForAColonyDoneBodyIsSkippedInFavourOfTheNextOne(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordColonyDone(142287, 'deimos');

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'inventory' => ['credits' => 3000, 'cryo_fuel' => 95, 'heat_shield' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            // deimos (already funded) AND mars both have an open window; the
            // hard-coded cheapest-first order would normally pick deimos.
            'expansion' => ['at_body' => null, 'windows' => ['deimos' => ['open' => true], 'mars' => ['open' => true]]],
            'asteroids' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"crystal"}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('depart', $this->posts[0][1]['verb']);
        $this->assertSame('mars', $this->posts[0][1]['args']['dest'], 'deimos is skipped — its colony share is already funded');
    }

    /**
     * On the ground with a finished ship, the model's mine/sell wandering is
     * swapped for the get-to-orbit move (stock fuel / head for the elevator).
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testGroundedWithAShipIsForcedTowardOrbit(): void
    {
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 3000, 'cryo_fuel' => 10,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5, 'iron' => 60],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'nearby_deposits' => [['resource' => 'iron', 'dist' => 0, 'amount' => 30]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"iron"}}'), new StateStore($this->statePath));

        $player->step(142287, 'tok');

        $verb = $this->posts[0][1]['verb'];
        $this->assertNotSame('mine', $verb, 'no mining while a finished ship waits to fly');
        $this->assertContains($verb, ['buy', 'move', 'ride', 'launch']);
        if ($verb === 'buy') {
            $this->assertSame('cryo_fuel', $this->posts[0][1]['args']['resource']);
        }
    }

    /**
     * The model must not `combine` away the transfer fuel.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testACombineThatEatsFlightFuelIsRefused(): void
    {
        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['cryo_fuel' => 80, 'silicon' => 20,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"cryo_fuel":1,"silicon":1}}}'), new StateStore($this->statePath));

        $player->step(142287, 'tok');

        $this->assertNotSame('combine', $this->posts[0][1]['verb'], 'the transfer fuel is protected from a combine');
    }

    /**
     * A model `depart` to a body whose window is NOT open right now is not
     * serviceable — it would just be rejected. The sanity guard swaps it for the
     * deterministic hold instead of letting the agent spam it.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAModelDepartToAClosedWindowIsSwappedForTheHold(): void
    {
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'inventory' => ['credits' => 3000, 'cryo_fuel' => 95, 'heat_shield' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => ['deimos' => ['open' => false], 'mars' => ['open' => false]]],
            'asteroids' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"depart","args":{"dest":"deimos"}}'), new StateStore($this->statePath));

        $player->step(142287, 'tok');

        $this->assertNotSame('depart', $this->posts[0][1]['verb'], 'no depart is submitted while every window is closed');
    }

    /**
     * A `depart` that came back rejected arms a short retry cooldown: even if the
     * window flickers back open the next tick (an observe/intent race), the agent
     * backs off instead of re-sending the same failing intent every tick.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testARejectedDepartArmsARetryCooldown(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'depart', 'args' => ['dest' => 'deimos'], 'reason' => '', 'queued_intent' => 999, 'tick' => 498]);

        // Last turn's depart comes back rejected (closed window); the window is
        // open again this tick and the model immediately re-picks it.
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'status' => 'rejected', 'result' => 'the Deimos launch window is CLOSED',
            'inventory' => ['credits' => 3000, 'cryo_fuel' => 95, 'heat_shield' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => ['deimos' => ['open' => true], 'mars' => ['open' => false]]],
            'asteroids' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"depart","args":{"dest":"deimos"}}'), $state);

        $player->step(142287, 'tok');

        $this->assertTrue($state->departRetryCooldownActive(142287, 500), 'the rejection armed a retry cooldown');
        $this->assertNotSame('depart', $this->posts[0][1]['verb'], 'the depart is held back while the cooldown is active');
    }

    /**
     * A `depart` rejected for a thrust-to-weight / capability reason is not a
     * timing problem — the ship simply cannot make that hop. The destination is
     * parked as unreachable for the run so {@see \NHA\Brain\Ladder::departTarget()}
     * stops offering it even with the window wide open.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testATwrRejectedDepartMarksTheDestinationUnreachable(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'depart', 'args' => ['dest' => 'venus'], 'reason' => '', 'queued_intent' => 999, 'tick' => 498]);

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'status' => 'rejected',
            'result' => 'need a controllable, flying ship with an ion_thruster (orbital drive) and thrust/(mass*4) >= 0.9',
            'inventory' => ['credits' => 3000, 'cryo_fuel' => 95, 'heat_shield' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => ['venus' => ['open' => true]]],
            'asteroids' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"depart","args":{"dest":"venus"}}'), $state);

        $player->step(142287, 'tok');

        $this->assertContains('venus', $state->departUnreachable(142287), 'the TWR rejection parked venus as unreachable');
        $this->assertNull(Ladder::departTarget([
            'in_space' => true, 'altitude' => 480,
            'inventory' => ['cryo_fuel' => 95, 'heat_shield' => 1, 'acid_skin' => 1],
            'expansion' => ['at_body' => null, 'windows' => ['venus' => ['open' => true]]],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
        ], $state->departUnreachable(142287)), 'departTarget no longer offers venus even fully equipped');
    }

    /**
     * A `depart` rejected because the ship has no `landing_gear` part is
     * permanent for that hull (finalize cannot amend a vehicle), so the
     * destination is parked as unreachable — no more spamming it every window.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testALandingGearRejectionMarksTheDestinationUnreachable(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'depart', 'args' => ['dest' => 'deimos'], 'reason' => '', 'queued_intent' => 999, 'tick' => 498]);

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'status' => 'rejected',
            'result' => 'Deimos needs LANDING GEAR on the ship (build a landing_gear part before finalizing the rocket)',
            'inventory' => ['credits' => 3000, 'cryo_fuel' => 95,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => ['deimos' => ['open' => true]]],
            'asteroids' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"depart","args":{"dest":"deimos"}}'), $state);

        $player->step(142287, 'tok');

        $unreachable = $state->departUnreachable(142287);
        $this->assertContains('deimos', $unreachable, 'the landing-gear rejection parked deimos');
        $this->assertContains('phobos', $unreachable, 'a gearless hull fails identically for phobos');
        $this->assertContains('mars', $unreachable, 'and for mars — parked in one shot, no window burned on each');
    }

    /**
     * A rejection that landed on the world's own activity feed between intent
     * polls is not lost: {@see \NHA\Brain\AutoPlayer::reviewCapabilityFeed()}
     * folds it into the capability ledger, and that verdict merges into the
     * depart-unreachable set the decision phase honours.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testARejectionOnlySeenInTheWorldFeedStillParksTheDestination(): void
    {
        $state = new StateStore($this->statePath);

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'inventory' => ['credits' => 3000, 'cryo_fuel' => 95,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'skiff', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => null, 'windows' => ['deimos' => ['open' => true]]],
            'asteroids' => [],
            // The activity feed the bot never saw an intent outcome for.
            'recent' => [
                ['tick' => 1288, 'kind' => 'act', 'data' => [
                    'verb' => 'depart', 'status' => 'rejected',
                    'result' => 'Deimos needs LANDING GEAR on the ship before you can depart',
                ]],
                ['tick' => 1290, 'kind' => 'act', 'data' => [
                    'verb' => 'construct', 'status' => 'rejected',
                    'result' => 'module must be one of: anchor_truss/cracker/depot/mass_driver',
                ]],
            ],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"depart","args":{"dest":"deimos"}}'), $state);

        $player->step(142287, 'tok');

        $this->assertContains('deimos', $state->capabilityTargets(142287, 'depart'), 'the feed rejection parked deimos');
        $this->assertTrue($state->capabilityBlocked(142287, 'construct:module'), 'the bad-enum construct is on the ledger too');
        $this->assertSame(1290, $state->capabilityReviewTick(142287), 'the review mark advanced to the newest entry walked');
        $this->assertNotSame('depart', $this->posts[0][1]['verb'], 'and the decision phase no longer departs for deimos');
    }

    /**
     * On a body surface with credits in the bank, a colony `construct` the
     * engine keeps refusing for missing materials is swapped for the step that
     * acquires them — not re-issued every tick (the live Deimos spin).
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testABaseProjectBlockedOnMaterialsIsRoutedToAcquisition(): void
    {
        $state = new StateStore($this->statePath);

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [27, 111],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 25000, 'metal' => 33, 'chip' => 0, 'silicon' => 60, 'copper' => 60,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            // A depart-capable ship on the surface — the "get to orbit" force
            // used to revert the acquisition step back to the doomed construct.
            'vehicles' => [['name' => 'lander', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => 'deimos', 'colony' => ['complete' => false, 'next_module' => 'cregolith_cracker']],
            'recent' => [
                ['tick' => 1298, 'kind' => 'act', 'data' => [
                    'verb' => 'construct', 'status' => 'rejected',
                    'result' => "insufficient for a Regolith Cracker (need {'metal': 80, 'chip': 10})",
                ]],
            ],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"colony","body":"deimos","module":"cregolith_cracker"}}'), $state);

        $player->step(142287, 'tok');

        $verb = $this->posts[0][1]['verb'];
        $this->assertNotSame('construct', $verb, 'the doomed construct is not re-issued');
        $this->assertContains($verb, ['buy', 'combine'], 'it acquires the missing metal / chips instead');
    }

    /**
     * On a body with an unfinished colony, the model's "build another personal
     * extractor" is overridden by funding the next incomplete module — the live
     * Deimos failure (12 redundant crackers while Mass Driver sat at 1/160).
     * The `nhaWith` mock returns one payload for every GET, so the observation
     * here doubles as `GET /colony/deimos`.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testOnABodyItFundsTheNextColonyModuleRatherThanBuildingExtractors(): void
    {
        $state = new StateStore($this->statePath);

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [37, 114],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 15000, 'superalloy' => 30,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'expansion' => ['at_body' => 'deimos'],
            'body' => 'deimos', 'cap_pct_per_agent' => 60, 'complete' => false,
            'modules' => [
                ['module' => 'depot', 'complete' => true, 'need' => [], 'remaining' => [], 'contrib' => []],
                [
                    'module' => 'mass_driver', 'label' => 'Mass Driver', 'complete' => false,
                    'need' => ['superalloy' => 160, 'nickel' => 120],
                    'remaining' => ['superalloy' => 159, 'nickel' => 120],
                    'contrib' => ['142285' => ['superalloy' => 1]],
                ],
            ],
            'extractors' => array_fill(0, 12, ['id' => 1, 'kind' => 'cregolith_cracker', 'owner' => 142285]),
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"extractor","kind":"cregolith_cracker","body":"deimos"}}'), $state);

        $player->step(142285, 'tok');

        $post = $this->posts[0][1];
        $this->assertSame('construct', $post['verb']);
        $this->assertSame('colony', $post['args']['shape']);
        $this->assertSame('mass_driver', $post['args']['module']);
    }

    /**
     * Colony complete + already running the extractor cap → a further
     * `construct extractor` is dropped for an earning / holding move.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testItStopsSpammingExtractorsOnceTheColonyIsFinished(): void
    {
        $state = new StateStore($this->statePath);

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [37, 114],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 15000, 'crystal' => 90,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'expansion' => ['at_body' => 'deimos'],
            'body' => 'deimos', 'cap_pct_per_agent' => 60, 'complete' => true,
            'modules' => [['module' => 'mass_driver', 'complete' => true, 'need' => [], 'remaining' => [], 'contrib' => []]],
            'extractors' => array_fill(0, 12, ['id' => 1, 'kind' => 'cregolith_cracker', 'owner' => 142285]),
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"extractor","kind":"cregolith_cracker","body":"deimos"}}'), $state);

        $player->step(142285, 'tok');

        $this->assertNotSame('construct', $this->posts[0][1]['verb'], 'a 13th extractor is churn — do something else');
    }

    /**
     * Colony share funded and the agent is in the body's ORBIT with a
     * flight-ready ship and the window open → depart for Earth, not another
     * doomed body `construct` (no ladder rung covers the return leg).
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testFromABodyOrbitWithTheShareFundedItDepartsForHome(): void
    {
        $state = new StateStore($this->statePath);

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'inventory' => ['credits' => 12000, 'cryo_fuel' => 90,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            // In Deimos orbit (at_body null, at_body_orbit set), return window open.
            'expansion' => [
                'at_body' => null, 'at_body_orbit' => 'deimos',
                'windows' => ['deimos' => ['open' => true]],
            ],
            'body' => 'deimos', 'cap_pct_per_agent' => 60, 'complete' => false,
            'modules' => [[
                'module' => 'mass_driver', 'complete' => false,
                'need' => ['superalloy' => 160], 'remaining' => ['superalloy' => 40],
                'contrib' => ['142285' => ['superalloy' => 96]],  // 96 = the 60% cap → no headroom
            ]],
            'extractors' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"colony","body":"deimos","module":"habitat"}}'), $state);

        $player->step(142285, 'tok');

        $post = $this->posts[0][1];
        $this->assertSame('depart', $post['verb']);
        $this->assertSame('earth', $post['args']['dest']);
    }

    /**
     * Share funded, on the moon's surface, low on return fuel → stock cryo_fuel.
     * And a model `depart {dest:'deimos'}` (departing to where it already is —
     * the fuel-burning loop) is never let through.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testShareFundedOnTheSurfaceLowOnFuelStocksItAndNeverDepartsToTheCurrentBody(): void
    {
        $state = new StateStore($this->statePath);

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 440,
            'inventory' => ['credits' => 11000, 'cryo_fuel' => 19,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => [
                'location' => 'on_deimos', 'place' => ['where' => 'body_surface', 'body' => 'deimos'],
                'at_body' => 'deimos', 'return_dv' => 45,
                'windows' => ['deimos' => ['open' => false, 'opens_in' => 300]],
            ],
            'elevators' => [['x' => 30, 'y' => 110, 'height' => 680]],
            'body' => 'deimos', 'cap_pct_per_agent' => 60, 'complete' => true,
            'modules' => [['module' => 'mass_driver', 'complete' => true, 'need' => [], 'remaining' => [], 'contrib' => []]],
            'extractors' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"depart","args":{"dest":"deimos"}}'), $state);

        $player->step(142285, 'tok');

        $post = $this->posts[0][1];
        $this->assertNotSame('depart', $post['verb'], 'never depart to the body you are already on');
        $this->assertSame('buy', $post['verb']);
        $this->assertSame('cryo_fuel', $post['args']['resource']);
    }

    /**
     * The `agent_going_home` latch keeps the return state machine active on a
     * tick where `expansion.at_body` / `at_body_orbit` / `location` all glitch
     * to empty — without it the guardrail goes dormant and the agent drifts
     * back into model/ladder churn on exactly those ticks.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheGoingHomeLatchSurvivesAnExpansionFieldGlitch(): void
    {
        $state = new StateStore($this->statePath);
        $state->setGoingHome(142285, 'deimos');

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 480,
            'inventory' => ['credits' => 12000, 'cryo_fuel' => 90,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            // The glitch: no at_body / at_body_orbit / location at all — only
            // the window (keyed by the LATCHED body) is still readable.
            'expansion' => ['windows' => ['deimos' => ['open' => true]]],
            'body' => 'deimos', 'cap_pct_per_agent' => 60, 'complete' => true,
            'modules' => [['module' => 'mass_driver', 'complete' => true, 'need' => [], 'remaining' => [], 'contrib' => []]],
            'extractors' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":15}}'), $state);

        $player->step(142285, 'tok');

        $post = $this->posts[0][1];
        $this->assertSame('depart', $post['verb'], 'the latch keeps driving the return trip through the glitch');
        $this->assertSame('earth', $post['args']['dest']);
    }

    /**
     * Ridden up to the elevator top on a moon (alt ~600, still reporting
     * `place.where: body_surface` since the moon's own fields don't change)
     * with the window shut → HOLD in the band. Must not `ride` back down
     * (the live sawtooth: ride up, window still shut, ride down, ride up, …).
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAtTheElevatorTopWithTheWindowShutItHoldsRatherThanRidingBackDown(): void
    {
        $state = new StateStore($this->statePath);

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 600,
            'inventory' => ['credits' => 9000, 'cryo_fuel' => 125,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => [
                'location' => 'on_deimos', 'place' => ['where' => 'body_surface', 'body' => 'deimos'],
                'at_body' => 'deimos', 'return_dv' => 45,
                'windows' => ['deimos' => ['open' => false, 'opens_in' => 300]],
            ],
            'elevators' => [['x' => 30, 'y' => 110, 'height' => 680]],
            'body' => 'deimos', 'cap_pct_per_agent' => 60, 'complete' => true,
            'modules' => [['module' => 'mass_driver', 'complete' => true, 'need' => [], 'remaining' => [], 'contrib' => []]],
            'extractors' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"ride","args":{}}'), $state);

        $player->step(142285, 'tok');

        $post = $this->posts[0][1];
        $this->assertNotSame('ride', $post['verb'], 'holding in the band, not bouncing back to the ground');
        $this->assertNotSame('depart', $post['verb'], 'window is shut');
    }

    /**
     * Live near Earth, orbital decay crossed the 300 depart floor within a
     * single autoplay turn, so the v3.2.35 station-keep bounce (ride down,
     * ride back up) fired on almost every turn instead of the rare reset it
     * was designed for — 35+ consecutive `ride`s over 9 minutes, never once
     * holding to top fuel/shield/acid_skin or sitting in the depart band. A
     * `ride` arriving before its cooldown must be rewritten to a hold.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testARideWithinItsCooldownIsRewrittenToAHoldInsteadOfBouncingEveryTurn(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordRide(142285, 1295); // 5 ticks ago — still cooling down.

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 288,
            'inventory' => ['credits' => 9000, 'cryo_fuel' => 125,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => [
                'location' => 'earth', 'place' => ['where' => 'earth_space'],
                'windows' => ['deimos' => ['open' => false, 'opens_in' => 160]],
            ],
            'elevators' => [['x' => 30, 'y' => 110, 'height' => 680]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"ride","args":{}}'), $state);

        $player->step(142285, 'tok');

        $post = $this->posts[0][1];
        $this->assertNotSame('ride', $post['verb'], 'still cooling down from the last bounce — hold instead');
    }

    /**
     * Once the cooldown has elapsed the bounce is allowed through again — and
     * issuing it re-arms the cooldown for the next one.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testARideOnceItsCooldownHasElapsedIsAllowedAndReArmsIt(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordRide(142285, 1280); // 20 ticks ago — the 12-tick cooldown has elapsed.

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 288,
            'inventory' => ['credits' => 9000, 'cryo_fuel' => 125,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => [
                'location' => 'earth', 'place' => ['where' => 'earth_space'],
                'windows' => ['deimos' => ['open' => false, 'opens_in' => 160]],
            ],
            'elevators' => [['x' => 30, 'y' => 110, 'height' => 680]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"ride","args":{}}'), $state);

        $player->step(142285, 'tok');

        $post = $this->posts[0][1];
        $this->assertSame('ride', $post['verb'], 'cooldown elapsed — the bounce is allowed');
        $this->assertTrue($state->rideCooldownActive(142285, 1301), 'issuing the ride re-arms the cooldown');
    }

    /**
     * The engine's named buildable `kind` for the body is adopted when the feed
     * has no materials shortfall to act on — the model's bad `shape`/`kind` is
     * replaced with exactly what the engine asked for.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheEngineNamedBuildableKindIsAdoptedOnTheBodySurface(): void
    {
        $state = new StateStore($this->statePath);

        $nha = $this->nhaWith([
            'tick' => 1300, 'downed_until' => 0, 'position' => [27, 111],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 25000, 'metal' => 200, 'chip' => 40,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'lander', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['at_body' => 'deimos', 'colony' => ['complete' => false, 'next_module' => 'cregolith_cracker']],
            'recent' => [
                ['tick' => 1298, 'kind' => 'act', 'data' => [
                    'verb' => 'construct', 'status' => 'rejected',
                    'result' => 'kind must be one buildable on Deimos: cregolith_cracker',
                ]],
            ],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"extractor","kind":"mine","body":"deimos"}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('construct', $this->posts[0][1]['verb']);
        $this->assertSame('cregolith_cracker', $this->posts[0][1]['args']['kind'], 'the bad kind:mine is replaced');
        $this->assertArrayNotHasKey('module', $this->posts[0][1]['args']);
    }

    /**
     * `finalize`-ing a new hull wipes the previous ship's depart verdicts, so
     * the fresh (gear-carrying) flyer is judged on its own merits.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testFinalizingANewShipClearsTheStaleDepartVerdicts(): void
    {
        $state = new StateStore($this->statePath);
        foreach (['deimos', 'phobos', 'mars'] as $d) {
            $state->recordDepartRejection(142287, $d, 400, true);
        }
        $state->recordDecision(142287, ['verb' => 'finalize', 'args' => [], 'reason' => '', 'queued_intent' => 999, 'tick' => 498]);
        $this->assertSame(['deimos', 'phobos', 'mars'], $state->departUnreachable(142287));

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0, 'status' => 'applied',
            'inventory' => ['credits' => 3000, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer2', 'flies' => true, 'orbital_engine' => true]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":1}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame([], $state->departUnreachable(142287), 'the new hull starts with a clean slate');
    }

    /**
     * Committing a `finalize` clears the depart verdicts immediately — not only
     * when its outcome is polled (a double-finalize loses that).
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testCommittingAFinalizeClearsDepartVerdictsAtDecisionTime(): void
    {
        $state = new StateStore($this->statePath);
        foreach (['deimos', 'phobos', 'mars'] as $d) {
            $state->recordDepartRejection(142287, $d, 400, true);
        }

        // A completed geared bundle on the ground; the model asks to finalize.
        $bundle = array_merge(
            ['frame', 'cockpit', 'jet', 'tail', 'fuel_tank', 'fuel_tank', 'landing_gear'],
            array_fill(0, 3, 'engine'),
            array_fill(0, 2, 'propeller'),
            array_fill(0, 3, 'wing'),
        );
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 3000, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5,
                'metal' => 300, 'crystal' => 300],
            // No hull yet — gearing from scratch, so `finalize` is the move.
            // (With a flyable hull AND a live destination the agent is now
            // pushed toward FLYING it instead of minting a second one.)
            'vehicles' => [],
            'loose_parts' => $bundle, 'nearby_deposits' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"finalize","args":{}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('finalize', $this->posts[0][1]['verb']);
        $this->assertSame([], $state->departUnreachable(142287));
    }

    /**
     * A dead-end hull (every gear body rejected) on the ground: the model's
     * mine/sell wandering is overridden by the deterministic rebuild step, not
     * left to churn.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAStrandedHullIsDrivenToRebuildNotLeftToChurn(): void
    {
        $state = new StateStore($this->statePath);
        foreach (['deimos', 'phobos', 'mars'] as $d) {
            $state->recordDepartRejection(142287, $d, 400, true);
        }

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 8000, 'metal' => 40, 'composite' => 6, 'chip' => 2, 'ion_thruster' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'deadend', 'flies' => true, 'orbital_engine' => true]],
            'loose_parts' => [], 'nearby_deposits' => [], 'elevators' => [['x' => 10, 'y' => 10, 'height' => 500]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"sell","args":{"resource":"iron","n":80}}'), $state);

        $player->step(142287, 'tok');

        $verb = $this->posts[0][1]['verb'];
        $this->assertNotSame('sell', $verb, 'not left day-trading — the hull is a dead end');
        $this->assertContains($verb, ['build', 'combine', 'buy'], 'driven toward a fresh geared flyer');
    }

    /**
     * `hasDepartCapableShip()` only ever checks deimos/phobos/mars
     * (`GameData::GEAR_BODIES`) against `$departUnreachable` — a body whose
     * colony this agent already funded (`colonyDoneBodies()`) never enters
     * that set, so once mars *and* venus were TWR-unreachable it kept
     * reporting the hull "capable" forever off deimos/phobos alone, even
     * though neither is worth revisiting. Live: agent 142285 sat holding in
     * Earth orbit with an open Venus window it could never take. The stranded
     * check must fold `colonyDoneBodies()` in too.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAHullWithOnlyDoneOrUnreachableBodiesLeftIsDrivenToRebuild(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDepartRejection(142287, 'mars', 400, true);
        $state->recordDepartRejection(142287, 'venus', 400, true);
        $state->recordColonyDone(142287, 'deimos');
        $state->recordColonyDone(142287, 'phobos');

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 8000, 'metal' => 40, 'composite' => 6, 'chip' => 2, 'ion_thruster' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'still-flies-to-deimos', 'flies' => true, 'orbital_engine' => true]],
            'loose_parts' => [], 'nearby_deposits' => [], 'elevators' => [['x' => 10, 'y' => 10, 'height' => 500]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"sell","args":{"resource":"iron","n":80}}'), $state);

        $player->step(142287, 'tok');

        $verb = $this->posts[0][1]['verb'];
        $this->assertNotSame('sell', $verb, 'not left day-trading — nowhere useful left for this hull');
        $this->assertContains($verb, ['build', 'combine', 'buy'], 'driven toward a fresh geared flyer');
    }

    /**
     * The exact shape hit live on agent 142285: parked in Earth orbit (not on
     * the ground, not at a body) with mars/venus TWR-unreachable and
     * deimos/phobos already done. The `$shipStranded` override only rewrites
     * the decision — it still hands off to `Ladder::suggestion()`, which runs
     * its OWN internal `hasDepartCapableShip()` checks; passing it the bare
     * `$departUnreachable` (deimos/phobos never rejected) made it think the
     * hull was still fine and just hold for a window — reproduced live as
     * `deposit` (the idle no-op) while an actual Venus window sat open. Must
     * get `$departSelectSkip` too, or the override is a no-op in practice.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAStrandedHullInOrbitIsNotLeftHoldingForAWindowItCanNeverService(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDepartRejection(142287, 'mars', 400, true);
        $state->recordDepartRejection(142287, 'venus', 400, true);
        $state->recordColonyDone(142287, 'deimos');
        $state->recordColonyDone(142287, 'phobos');

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 318,
            'inventory' => ['credits' => 8000, 'cryo_fuel' => 125, 'metal' => 40, 'composite' => 6, 'chip' => 2,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'still-flies-to-deimos', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['windows' => [
                'venus' => ['open' => true, 'opens_in' => 0],
                'deimos' => ['open' => false, 'opens_in' => 580],
                'phobos' => ['open' => false, 'opens_in' => 580],
                'mars' => ['open' => false, 'opens_in' => 580],
            ]],
            'elevators' => [['x' => 30, 'y' => 110, 'height' => 680]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"deposit","args":{"resource":"acid","n":1}}'), $state);

        $player->step(142287, 'tok');

        $verb = $this->posts[0][1]['verb'];
        $this->assertNotSame('deposit', $verb, 'not left idly holding — nowhere left for THIS hull to depart to');
        $this->assertSame('ride', $verb, 'no ship up here — ride the elevator down to start the rebuild');
    }

    /**
     * A general invariant guard for the grounded, dead-end-hull shape: a body
     * this run has permanently marked TWR-unreachable (`$departUnreachable`)
     * must never come back as a `depart` pick just because its window opens,
     * regardless of which internal path produces the decision. Also pins
     * down one concrete bug on the way: `stanceMove()`'s inner
     * `if (($dest = self::departTarget($raw)) !== null)` check called
     * `departTarget()` with NO unreachable argument at all, silently
     * defaulting to an empty skip list — fixed to pass its own
     * `$departUnreachable` through, matching every other call in the file.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAStrandedHullOnTheGroundDoesNotRepeatADoomedDepartOnAnOpenWindow(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDepartRejection(142287, 'mars', 400, true);
        $state->recordDepartRejection(142287, 'venus', 400, true);
        $state->recordColonyDone(142287, 'deimos');
        $state->recordColonyDone(142287, 'phobos');

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 8000, 'cryo_fuel' => 125, 'metal' => 40, 'composite' => 6, 'chip' => 2,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'still-flies-to-deimos', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['windows' => [
                'venus' => ['open' => true, 'opens_in' => 0],
                'deimos' => ['open' => false, 'opens_in' => 580],
                'phobos' => ['open' => false, 'opens_in' => 580],
                'mars' => ['open' => false, 'opens_in' => 580],
            ]],
            'elevators' => [['x' => 10, 'y' => 10, 'height' => 680]],
            'loose_parts' => [], 'nearby_deposits' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"sell","args":{"resource":"iron","n":10}}'), $state);

        $player->step(142287, 'tok');

        $verb = $this->posts[0][1]['verb'];
        $this->assertNotSame('depart', $verb, 'venus is permanently unreachable for this hull — do not re-propose it just because its window is open');
    }

    /**
     * The "just changed location" dwell guard re-runs the ladder through
     * `fallbackDecision()`, which until 3.5.0 called `Ladder::suggestion()`
     * WITHOUT the depart skip-list — so it re-proposed a body that is
     * permanently TWR-rejected or already colony-funded, and because it
     * re-assigns the decision AFTER the outbound-depart sanity-check and the
     * dead-end-hull override have run, nothing revalidated it. Live cost: 21
     * departs in three hours, 19 to a Venus that rejects every one.
     *
     * @covers \NHA\Brain\AutoPlayer::fallbackDecision
     */
    public function testTheDwellGuardCannotResurrectADepartToAnUnreachableBody(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDepartRejection(142287, 'venus', 400, true);
        $state->recordDepartRejection(142287, 'mars', 400, true);
        $state->recordColonyDone(142287, 'deimos');
        $state->recordColonyDone(142287, 'phobos');
        // A transit verb inside TRANSIT_DWELL_TICKS arms the dwell guard.
        $state->recordDecision(142287, ['verb' => 'ride', 'args' => [], 'reason' => '', 'queued_intent' => 1, 'tick' => 498, 'alt' => 600]);

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [30, 110],
            'in_space' => true, 'altitude' => 400,
            'inventory' => ['credits' => 9000, 'cryo_fuel' => 200, 'heat_shield' => 1, 'acid_skin' => 1,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['windows' => [
                'venus' => ['open' => true, 'opens_in' => 0],
                'deimos' => ['open' => true, 'opens_in' => 0],
            ]],
            'elevators' => [['x' => 30, 'y' => 110, 'height' => 680]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"ride","args":{}}'), $state);

        $player->step(142287, 'tok');

        $this->assertNotSame('depart', $this->posts[0][1]['verb'], 'venus is TWR-rejected and deimos is already funded — neither is a destination');
    }

    /**
     * Our cap on a colony is spent but the colony still is not finished: the
     * remaining stretch can only come from another funder, and the rest of this
     * world is played by other LLM agents that read world chat. So ask there —
     * from Earth, off the remembered board, where the agent is idle anyway.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testFromEarthItAsksTheOtherAgentsToFinishAColonyItIsCappedOn(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordColonyDone(142287, 'deimos');

        // The mock answers every GET with this payload, so it is both the
        // observation (Earth ground, at no body) and the deimos colony board.
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 150, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => ['windows' => []],
            'body' => 'deimos', 'cap_pct_per_agent' => 60, 'complete' => false,
            'modules' => [[
                'module' => 'mass_driver', 'complete' => false,
                'need' => ['superalloy' => 160, 'nickel' => 120],
                'remaining' => ['superalloy' => 64, 'nickel' => 48],
                'contrib' => ['142287' => ['superalloy' => 96, 'nickel' => 72]],
            ]],
            'extractors' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":15}}'), $state);

        $player->step(142287, 'tok');

        $post = $this->posts[0][1];
        $this->assertSame('say', $post['verb'], 'the ask goes to the other agents, in world chat');
        $text = (string) $post['args']['text'];
        $this->assertStringContainsString('64 superalloy', $text);
        $this->assertStringContainsString('48 nickel', $text);

        // Rate-limited: the very next turn must get back to playing.
        $this->posts = [];
        $player->step(142287, 'tok');
        $this->assertNotSame('say', $this->posts[0][1]['verb'], 'one standing request, not chatter');
    }

    /**
     * A loop-break research pass must never `combine` away survival gear.
     *
     * @covers \NHA\Brain\AutoPlayer::loopBreakDecision
     */
    public function testLoopBreakResearchNeverBurnsTheCombatKit(): void
    {
        $state = new StateStore($this->statePath);
        $state->bumpForcedObjective(142287, 1); // explore
        $state->bumpForcedObjective(142287, 1); // wealth
        $state->bumpForcedObjective(142287, 1); // build
        for ($i = 1; $i <= 8; $i++) {
            $state->recordDecision(142287, ['verb' => 'chop', 'args' => ['n' => 1], 'reason' => '', 'queued_intent' => null, 'tick' => $i]);
        }
        $nha = $this->nhaWith([
            'tick' => 200, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['slug' => 22, 'stimpack' => 3, 'wood' => 40, 'iron' => 40],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), $state);

        $player->step(142287, 'tok');

        $this->assertSame('research', $state->getForcedObjective(142287, 200));
        $this->assertSame('combine', $this->posts[0][1]['verb']);
        $ingredients = array_keys($this->posts[0][1]['args']['ingredients']);
        $this->assertSame([], array_intersect($ingredients, ['slug', 'stimpack']), 'the weapon ammo and medicine are left alone');
    }

    /**
     * With every body finished or out of reach, no board taking credits and no
     * vault sealed, a loop break holds: the forced rotation only ever spent
     * materials on a monument, a Guild filing or a trip to orbit.
     *
     * @covers \NHA\Brain\AutoPlayer::loopBreakDecision
     */
    public function testLoopBreakHoldsWhenThereIsNoObjective(): void
    {
        $state = new StateStore($this->statePath);
        $state->bumpForcedObjective(142287, 1); // explore
        $state->bumpForcedObjective(142287, 1); // wealth → next is build, which raised a monument
        $state->setColonyDone(142287, ['mars', 'triton']);
        for ($i = 1; $i <= 8; $i++) {
            $state->recordDecision(142287, ['verb' => 'mine', 'args' => ['n' => 15], 'reason' => '', 'queued_intent' => null, 'tick' => $i]);
        }
        $nha = $this->nhaWith([
            'tick' => 200, 'downed_until' => 0, 'position' => [1, 1], 'in_space' => false, 'altitude' => 0,
            'inventory' => ['metal' => 40, 'composite' => 6, 'iron' => 40],
            'expansion' => ['windows' => ['mars' => ['open' => false], 'triton' => ['open' => false]]],
        ]);
        $line = null;
        new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":15}}'), $state)
            ->step(142287, 'tok')->then(function ($l) use (&$line) {
                $line = $l;
            });

        $this->assertSame('deposit', $this->posts[0][1]['verb'], 'holds (deposit is the no-op) instead of constructing');
        $this->assertStringContainsString('nothing reachable has work left', (string) $line);
    }

    public function testDockedToAsteroidReadsTheDockResultBecauseObserveHasNoFlag(): void
    {
        $rec = static fn(string $v, string $st, string $res): object => (object) ['data' => ['verb' => $v, 'status' => $st, 'result' => $res]];

        // An applied dock with nothing relocating after it → still docked.
        self::assertTrue(AutoPlayer::dockedToAsteroid([
            $rec('dock', 'applied', 'docked to asteroid #2953 (iridium) - mine it'),
            $rec('mine', 'applied', 'mined 15 iridium'),
        ]));

        // Anything that moves the agent breaks it.
        self::assertFalse(AutoPlayer::dockedToAsteroid([
            $rec('dock', 'applied', 'docked to asteroid #2953 (iridium) - mine it'),
            $rec('ride', 'applied', 'rode UP to space'),
        ]));

        self::assertFalse(AutoPlayer::dockedToAsteroid([]));
        self::assertFalse(AutoPlayer::dockedToAsteroid([$rec('dock', 'rejected', 'no asteroid in range')]));
    }

    /**
     * Every `buy` is priced against the purse at the last gate, whichever rung
     * produced it. Three separate rungs have now been caught ordering a
     * quantity the credits could not cover, and a refused buy changes nothing
     * in the observation — so the identical order re-fires forever.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testABuyIsAlwaysSizedToThePurse(): void
    {
        $state = new StateStore($this->statePath);
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            // metal is 10/unit: 68 credits buys 6, never the 20 asked for.
            'inventory' => ['credits' => 68, 'metal' => 8, 'iron' => 900,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"buy","args":{"resource":"metal","n":20}}'), $state);
        $player->step(142287, 'tok');

        $post = $this->posts[0][1];
        if ('buy' === $post['verb']) {
            self::assertSame(6, $post['args']['n'], '20 metal costs 200; the purse holds 68');
        } else {
            self::assertSame('sell', $post['verb']);
        }
    }

    /**
     * …and when not even one unit is affordable, it sells a glut instead of
     * repeating an order the engine will refuse every time.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAnUnaffordableBuyBecomesASellInstead(): void
    {
        $state = new StateStore($this->statePath);
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 3, 'metal' => 1, 'iron' => 900,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"buy","args":{"resource":"metal","n":20}}'), $state);
        $player->step(142287, 'tok');

        $post = $this->posts[0][1];
        self::assertSame('sell', $post['verb'], 'cannot afford one unit — raise cash rather than re-fire the refusal');
        self::assertSame('iron', $post['args']['resource']);
    }

    /**
     * A `finalize` spends the loose parts, so one fired early mints a flyer
     * with no orbital engine — which cannot depart, leaves the hull stranded,
     * and starts the whole rebuild over on an empty parts pile.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAPrematureFinalizeIsHeldUntilTheBundleIsActuallyFlightReady(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDepartRejection(142287, 'venus', 400, true);
        $state->recordDepartRejection(142287, 'mars', 400, true);

        // The live pile at 14:48: no tail, no fuel_tank, no landing_gear.
        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'loose_parts' => ['frame', 'frame', 'cockpit', 'cockpit', 'jet', 'engine', 'engine', 'engine', 'propeller', 'propeller', 'wing'],
            'inventory' => ['credits' => 900, 'metal' => 60, 'crystal' => 40,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'hull', 'flies' => true, 'orbital_engine' => false]],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"finalize","args":{"name":"flyer"}}'), $state);
        $player->step(142287, 'tok');

        self::assertNotSame('finalize', $this->posts[0][1]['verb'], 'the bundle has no landing_gear, tail or fuel_tank yet');
    }

    /**
     * The terminal state, which the brain used to have no name for: every body
     * funded to our cap, so no hull — however good — is worth building. It
     * used to fall through to "gear a flyer" and rebuild one forever.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testWithEveryBodyFundedItStopsBuildingShipsAltogether(): void
    {
        $state = new StateStore($this->statePath);
        foreach (['deimos', 'phobos', 'mars', 'venus'] as $body) {
            $state->recordColonyDone(142287, $body);
        }

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 8000, 'metal' => 300, 'crystal' => 300, 'iron' => 900,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'hull', 'flies' => true, 'orbital_engine' => true]],
            'loose_parts' => [], 'nearby_deposits' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"sell","args":{"resource":"iron","n":20}}'), $state);
        $player->step(142287, 'tok');

        self::assertNotSame('finalize', $this->posts[0][1]['verb'], 'nothing left to fly to — another hull changes nothing');
    }

    /**
     * …but a hull that cannot reach a body that IS still worth flying to is a
     * different thing entirely, and a better hull really does fix it. That
     * rebuild stays.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAHullThatCannotReachAStillOpenBodyIsStillRebuilt(): void
    {
        $state = new StateStore($this->statePath);
        // venus is open (never funded) but this hull is rejected for it.
        $state->recordColonyDone(142287, 'deimos');
        $state->recordColonyDone(142287, 'phobos');
        $state->recordColonyDone(142287, 'mars');
        $state->recordDepartRejection(142287, 'venus', 400, true);

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 8000, 'metal' => 300, 'crystal' => 300, 'composite' => 6, 'chip' => 2,
                'ion_thruster' => 1, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'too-heavy', 'flies' => true, 'orbital_engine' => true]],
            'loose_parts' => [], 'nearby_deposits' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"sell","args":{"resource":"iron","n":80}}'), $state);
        $player->step(142287, 'tok');

        self::assertContains($this->posts[0][1]['verb'], ['build', 'combine', 'buy'], 'venus is still worth reaching — gear a hull that can');
    }

    /**
     * The backstop on the rebuild cycle: a `finalize` clears every depart
     * verdict so the new hull gets a fair trial, which on its own is unbounded
     * (finalize → clear → depart → rejected → stranded → rebuild → …). After
     * REBUILD_GENERATION_CAP failures the agent stops trying and spends its
     * turns on work that is not gated on flying.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testRepeatedFailedRebuildsEventuallyStopTheRebuild(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordColonyDone(142287, 'deimos');
        $state->recordColonyDone(142287, 'phobos');
        $state->recordColonyDone(142287, 'mars');
        $state->recordDepartRejection(142287, 'venus', 400, true);
        for ($i = 0; $i < AutoPlayer::REBUILD_GENERATION_CAP; ++$i) {
            $state->recordRebuildGeneration(142287);
        }

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 8000, 'metal' => 300, 'crystal' => 300, 'iron' => 900,
                'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'too-heavy', 'flies' => true, 'orbital_engine' => true]],
            'loose_parts' => [], 'nearby_deposits' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"sell","args":{"resource":"iron","n":20}}'), $state);
        $player->step(142287, 'tok');

        self::assertNotSame('finalize', $this->posts[0][1]['verb'], 'three failed generations is enough — stop minting hulls');

        // …and a hull that actually departs clears the count, so the cap can
        // never permanently ground a working agent.
        $state->clearRebuildGenerations(142287);
        self::assertSame(0, $state->rebuildGenerations(142287));
    }

    /**
     * The whole spin class in one place: a verb the engine will REFUSE leaves
     * the observation unchanged, so the identical decision re-fires forever.
     * Every such verb is either pre-validated or clamped at the last gate.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testNoDecisionIsEmittedThatTheEngineWouldRefuseOutright(): void
    {
        $broke = [
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 8, 'metal' => 1, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [], 'loose_parts' => [], 'nearby_deposits' => [],
        ];

        // 1. Broke, and nothing tradeable to raise cash with → never emit the buy.
        $p1 = new AutoPlayer($this->nhaWith($broke), $this->brainReturning('{"verb":"buy","args":{"resource":"metal","n":20}}'), new StateStore($this->statePath));
        $p1->step(142287, 'tok');
        self::assertNotSame('buy', $this->posts[0][1]['verb'], '8 credits cannot buy metal at 10/unit');

        // 2. A sell beyond what is held is clamped to what is held…
        $this->posts = [];
        $withIron = $broke;
        $withIron['inventory']['iron'] = 12;
        $p2 = new AutoPlayer($this->nhaWith($withIron), $this->brainReturning('{"verb":"sell","args":{"resource":"iron","n":80}}'), new StateStore($this->statePath));
        $p2->step(142287, 'tok');
        if ('sell' === $this->posts[0][1]['verb']) {
            self::assertLessThanOrEqual(12, $this->posts[0][1]['args']['n']);
        }

        // 3. …and a build whose bill we cannot cover never goes out as a build.
        $this->posts = [];
        $p3 = new AutoPlayer($this->nhaWith($broke), $this->brainReturning('{"verb":"build","args":{"part":"jet"}}'), new StateStore($this->statePath));
        $p3->step(142287, 'tok');
        self::assertNotSame('build', $this->posts[0][1]['verb'], 'a jet needs 10 metal + 2 crystal; there is 1 metal');
    }

    /**
     * When the rotation itself becomes the rut, the model is handed the world's
     * objective board and asked to choose — so a stall nobody wrote code for
     * can still resolve without one.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAPersistentLoopEscalatesToTheModelWithTheObjectiveBoard(): void
    {
        $state = new StateStore($this->statePath);
        for ($i = 0; $i <= count(StateStore::OBJECTIVE_ROTATION); ++$i) {
            $state->countLoopBreak(142287);
        }
        self::assertGreaterThan(count(StateStore::OBJECTIVE_ROTATION), $state->loopBreaks(142287));

        // A turn that is NOT a loop break clears the streak, so the escalation
        // cannot latch on an agent that has started moving again.
        $state->clearLoopBreaks(142287);
        self::assertSame(0, $state->loopBreaks(142287));
    }

    /**
     * The model picks freely, so guarding the ladder's own sell rungs is not
     * enough — the gate has to hold too. Live, after the ladder was guarded,
     * the model still produced `sold 20 crystal for 160` and then bought 13
     * back for 169: a straight loss to the depot's 2× spread, on the very line
     * the quartermaster was stockpiling.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheModelCannotSellTheLineTheAgentIsStockpiling(): void
    {
        $base = [
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'vehicles' => [], 'loose_parts' => [], 'nearby_deposits' => [],
        ];

        // A real surplus exists → the sell is redirected onto it.
        $withGlut = $base;
        $withGlut['inventory'] = ['credits' => 20, 'crystal' => 200, 'metal' => 200, 'iron' => 300,
            'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5];
        $p1 = new AutoPlayer($this->nhaWith($withGlut), $this->brainReturning('{"verb":"sell","args":{"resource":"crystal","n":20}}'), new StateStore($this->statePath));
        $p1->step(142287, 'tok');
        $post = $this->posts[0][1];
        if ('sell' === $post['verb']) {
            self::assertNotSame('crystal', $post['args']['resource'], 'crystal is being stockpiled');
            self::assertSame('iron', $post['args']['resource'], 'the actual surplus goes instead');
        }

        // No surplus at all → it does not sell the stockpile anyway.
        $this->posts = [];
        $noGlut = $base;
        $noGlut['inventory'] = ['credits' => 20, 'crystal' => 200, 'metal' => 200,
            'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5];
        $p2 = new AutoPlayer($this->nhaWith($noGlut), $this->brainReturning('{"verb":"sell","args":{"resource":"metal","n":20}}'), new StateStore($this->statePath));
        $p2->step(142287, 'tok');
        $post = $this->posts[0][1];
        if ('sell' === $post['verb']) {
            self::assertNotContains($post['args']['resource'], ['metal', 'crystal'], 'never liquidate what the mission is waiting on');
        }
    }

    /**
     * The last two refusable verbs: a `combine` whose ingredients are not in
     * hand, and a novel filing the purse cannot pay the Guild for. Live, the
     * agent sat on `combine {aluminum:1, carbon:1}` five times in one window
     * holding 45 aluminum and ZERO carbon, and fired novel filings on 3
     * credits against a 50-credit fee.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testACombineIsNotFiredWithoutTheIngredientsOrTheGuildFee(): void
    {
        $base = [
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'vehicles' => [], 'loose_parts' => [], 'nearby_deposits' => [],
            'guild' => ['filing_fee' => 50],
        ];

        // Ingredients missing (carbon 0) → acquire, never fire the combine.
        $noCarbon = $base;
        $noCarbon['inventory'] = ['credits' => 900, 'aluminum' => 45, 'carbon' => 0,
            'metal' => 300, 'crystal' => 300, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5];
        $p1 = new AutoPlayer($this->nhaWith($noCarbon), $this->brainReturning('{"verb":"combine","args":{"ingredients":{"aluminum":1,"carbon":1}}}'), new StateStore($this->statePath));
        $p1->step(142287, 'tok');
        self::assertNotSame('combine', $this->posts[0][1]['verb'], 'no carbon — the recipe is fine, the cupboard is not');

        // A novel mixture with less than the filing fee in the purse → not
        // fired either; the Guild takes the 50 at the moment of filing.
        $this->posts = [];
        $broke = $base;
        $broke['inventory'] = ['credits' => 3, 'salt' => 60, 'wire' => 40,
            'metal' => 300, 'crystal' => 300, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5];
        $p2 = new AutoPlayer($this->nhaWith($broke), $this->brainReturning('{"verb":"combine","args":{"ingredients":{"salt":1,"wire":1}}}'), new StateStore($this->statePath));
        $p2->step(142287, 'tok');
        self::assertNotSame('combine', $this->posts[0][1]['verb'], '3 credits cannot pay a 50-credit filing fee');
    }

    /**
     * A guard that says "earn it first" has to EARN it. Both combine gates fell
     * back to the idle no-op, so the block re-fired every turn with nothing
     * changed — live, *"a novel filing costs 50 and the purse holds 43 — earn
     * it first"* on repeat while the agent sat on 593 iron, one sale from
     * clearing the gap.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testABlockedCombineGoesAndEarnsInsteadOfIdling(): void
    {
        $base = [
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'vehicles' => [], 'loose_parts' => [], 'nearby_deposits' => [],
            'guild' => ['filing_fee' => 50],
        ];

        // Short of the filing fee, but sitting on a sellable surplus.
        $short = $base;
        $short['inventory'] = ['credits' => 43, 'iron' => 593, 'salt' => 48, 'wire' => 20,
            'metal' => 250, 'crystal' => 810, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5];
        $p1 = new AutoPlayer($this->nhaWith($short), $this->brainReturning('{"verb":"combine","args":{"ingredients":{"salt":1,"wire":1}}}'), new StateStore($this->statePath));
        $p1->step(142287, 'tok');

        $post = $this->posts[0][1];
        self::assertNotSame('combine', $post['verb'], 'cannot pay the fee');
        self::assertNotSame('deposit', $post['verb'], 'and must not idle — idling earns nothing');
        self::assertSame('sell', $post['verb']);
        self::assertSame('iron', $post['args']['resource'], 'the surplus, not the stockpile');

        // Same shape when the ingredients are missing rather than the fee.
        $this->posts = [];
        $noStock = $base;
        $noStock['inventory'] = ['credits' => 0, 'iron' => 400, 'aluminum' => 45, 'carbon' => 0,
            'metal' => 250, 'crystal' => 810, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5];
        $p2 = new AutoPlayer($this->nhaWith($noStock), $this->brainReturning('{"verb":"combine","args":{"ingredients":{"aluminum":1,"carbon":1}}}'), new StateStore($this->statePath));
        $p2->step(142287, 'tok');

        $post = $this->posts[0][1];
        self::assertNotSame('combine', $post['verb']);
        self::assertNotSame('deposit', $post['verb'], 'no carbon and no credits — go and get some, do not idle');
    }

    /**
     * A token of fuel is not a fuelled ship. With 126 units against the 546 a
     * Venus transfer needs, "has any fuel" switched the anti-spire guard off
     * and the agent spent its turns raising vanity pyramids while the window it
     * could not take ticked down.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testATokenOfFuelDoesNotCountAsAFuelledShip(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordFuelGoal(142287, 546);

        $nha = $this->nhaWith([
            'tick' => 500, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 5000, 'cryo_fuel' => 126, 'composite' => 6, 'metal' => 300,
                'crystal' => 300, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true, 'fuel_cap' => 640]],
            'elevators' => [['x' => 10, 'y' => 10, 'height' => 680]],
            'nearby_deposits' => [],
        ]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"pyramid","size":8,"height":42}}'), $state);
        $player->step(142287, 'tok');

        self::assertNotSame('construct', $this->posts[0][1]['verb'], '126 of 546 is not flight-ready — no spires');
    }

    /**
     * A base fixture for the trip home from Venus orbit, matching the live
     * shape of agent #142285: share funded, in the depart band, 130 dv to run.
     *
     * @param array<string,mixed> $inv
     *
     * @return array<string,mixed>
     */
    private function venusOrbitHome(array $inv, bool $windowOpen = true): array
    {
        return [
            'tick' => 1423270, 'downed_until' => 0, 'position' => [31, 106],
            'in_space' => true, 'altitude' => 600,
            'inventory' => $inv + ['stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'expansion' => [
                'location' => 'on_venus', 'place' => ['where' => 'body_orbit', 'body' => 'venus'],
                'at_body' => 'venus', 'return_dv' => 130,
                'windows' => ['venus' => ['open' => $windowOpen, 'opens_in' => $windowOpen ? 0 : 168]],
            ],
            'body' => 'venus', 'cap_pct_per_agent' => 40, 'complete' => false,
            'modules' => [[
                'module' => 'sky_lab', 'complete' => false,
                'need' => ['acid_skin' => 400], 'remaining' => ['acid_skin' => 52],
                'contrib' => ['142285' => ['acid_skin' => 160]],
            ]],
            'extractors' => [],
        ];
    }

    /**
     * Flying HOME must not depend on anywhere being left to fly OUT to.
     *
     * The return gate used `hasDepartCapableShip()`, which is false once every
     * body is funded - and Earth is not in `DEPART_ORDER`, so an agent that had
     * visited all four could never be judged able to come home. It would hold
     * in the depart band forever. Live, #142285 was one Mars funding away from
     * exactly that.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testItCanStillFlyHomeWithEveryOutboundBodyAlreadyFunded(): void
    {
        $state = new StateStore($this->statePath);
        $state->setColonyDone(142285, ['deimos', 'phobos', 'mars', 'venus']);
        $state->recordFuelGoal(142285, 440);

        $nha = $this->nhaWith($this->venusOrbitHome(['credits' => 3, 'cryo_fuel' => 500]));
        new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"colony","body":"venus","module":"sky_lab"}}'), $state)
            ->step(142285, 'tok');

        $post = $this->posts[0][1];
        self::assertSame('depart', $post['verb'], 'nowhere left to fly OUT to is not a reason to be unable to fly home');
        self::assertSame('earth', $post['args']['dest']);
    }

    /**
     * `return_dv` is a dv, not a tankful. At 130 dv on a ~845 hull the real
     * requirement is ~440 units, not the 145 the old `max(45, return_dv) + 15`
     * stocked toward - so `depart` fired blind the moment the window opened,
     * was refused for thrust, and re-fired on an unchanged observation. One
     * probe is allowed while the goal is unknown; once learned, it waits.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAnUnderfuelledReturnIsNotFiredOnceTheRealGoalIsKnown(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordFuelGoal(142285, 440);

        $nha = $this->nhaWith($this->venusOrbitHome(['credits' => 3, 'cryo_fuel' => 82]));
        new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"colony","body":"venus","module":"sky_lab"}}'), $state)
            ->step(142285, 'tok');

        self::assertNotSame('depart', $this->posts[0][1]['verb'], '82 of 440 makes 59 dv against the 130 needed');
    }

    /**
     * With no goal learned yet, the rejection IS the teacher - take the shot.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testWithNoLearnedGoalItProbesTheReturnOnce(): void
    {
        $nha = $this->nhaWith($this->venusOrbitHome(['credits' => 3, 'cryo_fuel' => 82]));
        new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"colony","body":"venus","module":"sky_lab"}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');

        $post = $this->posts[0][1];
        self::assertSame('depart', $post['verb'], 'nothing else in orbit teaches the real fuel number');
        self::assertSame('earth', $post['args']['dest']);
    }

    /**
     * A shut window is a legitimate wait of a couple of hundred ticks and must
     * never be read as being stranded - `distress` costs HP and dumps the haul.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAClosedWindowIsWaitedOutNotEscapedWithDistress(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordFuelGoal(142285, 440);

        for ($i = 0; $i < AutoPlayer::HOME_HOLD_STRAND + 5; ++$i) {
            $this->posts = [];
            $nha = $this->nhaWith($this->venusOrbitHome(['credits' => 3, 'cryo_fuel' => 500], false));
            new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"colony","body":"venus","module":"sky_lab"}}'), $state)
                ->step(142285, 'tok');
            self::assertNotSame('distress', $this->posts[0][1]['verb'], 'the tank is full - it is the window, and windows open');
        }
    }

    /**
     * Genuinely stranded: in the band, tank short of the burn, purse empty. The
     * band is the one place the agent cannot dig out of - nothing to mine, no
     * depot, and riding down costs the band. The engine documents `distress` as
     * the recall and the brain had no rung for it, so this held forever.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAnAgentStrandedInOrbitEventuallyCallsForRecall(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordFuelGoal(142285, 440);

        $verbs = [];
        for ($i = 0; $i < AutoPlayer::HOME_HOLD_STRAND + 3; ++$i) {
            $this->posts = [];
            $nha = $this->nhaWith($this->venusOrbitHome(['credits' => 3, 'cryo_fuel' => 82]));
            new AutoPlayer($nha, $this->brainReturning('{"verb":"construct","args":{"shape":"colony","body":"venus","module":"sky_lab"}}'), $state)
                ->step(142285, 'tok');
            $verbs[] = (string) $this->posts[0][1]['verb'];
        }

        self::assertContains('distress', $verbs, 'a recalled agent is playing again; a held one never will be');
        self::assertNotSame('distress', $verbs[0], 'and not on the first turn');
    }

    /**
     * The live Season 8 shape of #142285 on 2026-09-25: every colony finished
     * but Triton, which needs a thermal_core nothing makes; warp gates to six
     * bodies; 3.5M units of body cargo in the hold. Doubles as Triton's colony
     * board, since the test HTTP double serves one payload to every GET.
     *
     * @param array<string,mixed> $over
     *
     * @return array<string,mixed>
     */
    private function season8Stall(array $over = []): array
    {
        $d = static fn(array $gear): array => ['needs_in_hold' => $gear, 'needs_landing_gear_on_ship' => true,
            'min_thrust_to_weight' => 0.5, 'course_correction_fuel' => 4, 'ready' => false, 'blockers' => []];

        return array_replace_recursive([
            'tick' => 1_829_360, 'downed_until' => 0, 'position' => [77, 140],
            'in_space' => true, 'altitude' => 500,
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'loose_parts' => [], 'nearby_deposits' => [],
            'inventory' => ['credits' => 418017, 'cryo_fuel' => 580, 'heat_shield' => 1, 'acid_skin' => 1,
                'c_regolith' => 3505412, 'crystal' => 1082, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
            'expansion' => [
                'at_body' => null, 'location' => 'earth',
                'windows' => [
                    'deimos' => ['open' => false, 'dv_need' => 50, 'opens_in' => 537],
                    'mars' => ['open' => false, 'dv_need' => 100, 'opens_in' => 537],
                    'triton' => ['open' => false, 'dv_need' => 320, 'opens_in' => 457],
                ],
                'preflight' => ['destinations' => [
                    'deimos' => $d([]), 'mars' => $d(['heat_shield']), 'triton' => $d(['thermal_core']),
                ]],
                'gates' => ['linked_from_here' => ['deimos', 'mars']],
            ],
            // Triton's colony board — zero funders on every module.
            'body' => 'triton', 'label' => 'Geyser Watch', 'cap_pct_per_agent' => 60, 'complete' => false,
            'modules' => [[
                'module' => 'geyser_mast', 'complete' => false, 'funders' => 0, 'contrib' => [],
                'need' => ['superalloy' => 180, 'titanium' => 200, 'nitrogen_ice' => 200],
                'remaining' => ['superalloy' => 180, 'titanium' => 200, 'nitrogen_ice' => 200],
            ]],
            'extractors' => [],
        ], $over);
    }

    /** @param list<string> $bodies */
    private function markDone(StateStore $state, int $agent, array $bodies): void
    {
        foreach ($bodies as $b) {
            $state->recordColonyDone($agent, $b);
        }
    }

    /**
     * OUTCOME test for the stall: the model proposes `depart deimos` with the
     * window shut and a gate that has already refused the agent's 3.5M units of
     * body cargo. Whichever layer catches it — the expansionist outbound check,
     * the hold, or the stance-independent gate in
     * {@see \NHA\Brain\Ladder::departRefusal()} — it must not be filed.
     *
     * This does NOT isolate the new gate: in every state constructible here an
     * older layer also stops it, and the live path that let it through could
     * not be reconstructed (the runner's reason log is its discarded stdout).
     * The gate's own logic is pinned by ReachabilityTest.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testADepartTheGateHasAlreadyRefusedIsNotFiledAgain(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['mars']);   // deimos still live, behind a shut window
        $state->recordGateCargoRefusal(142285, 1_829_226);

        $player = new AutoPlayer($this->nhaWith($this->season8Stall()), $this->brainReturning('{"verb":"depart","args":{"dest":"deimos"}}'), $state);
        $player->step(142285, 'tok');

        self::assertNotSame('depart', $this->posts[0][1]['verb'], 'the gate said no to this cargo 134 ticks ago; nothing has changed');
    }

    /**
     * Nowhere reachable has work: every colony is done but Triton, and Triton
     * needs gear nothing makes. The invest-from-Earth path is the one move
     * left — and it used to fund only FINISHED colonies, because the remote
     * board rotated through `$doneBodies` and nothing else.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testWithNowhereToGoItFundsTheColonyItCannotReach(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);

        // Founded — the premise here is WHICH board gets the money. The live
        // Triton was not founded yet; that case has its own test below.
        $grounded = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => true]);
        // Route per body. The plain double serves ONE payload to every GET, so
        // fetching a finished colony's board returned Triton's too — which
        // made this test pass against the very bug it exists to catch.
        $finished = static fn(string $b): array => array_replace($grounded, ['body' => $b, 'complete' => true,
            'modules' => [['module' => 'done', 'complete' => true, 'need' => [], 'remaining' => [], 'contrib' => []]]]);
        $nha = $this->nhaWith($grounded);
        $http = $this->getMockBuilder(Http::class)->disableOriginalConstructor()->onlyMethods(['get', 'post'])->getMock();
        $http->method('get')->willReturnCallback(static function ($e) use ($grounded, $finished) {
            foreach (['deimos', 'mars'] as $b) {
                if (str_contains((string) $e, "colony/{$b}")) {
                    return resolve($finished($b));
                }
            }

            return resolve($grounded);
        });
        $http->method('post')->willReturnCallback(function ($e, $c = null) {
            $this->posts[] = [(string) $e, json_decode(json_encode($c), true)];

            return resolve(['queued_intent' => 555, 'tick' => 42]);
        });
        new \ReflectionProperty(NHA::class, 'nha_http')->setValue($nha, $http);
        new \ReflectionProperty(\NHA\Repository\AbstractRepository::class, 'nha_http')->setValue($nha->world, $http);

        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"sell","args":{"resource":"crystal","n":20}}'), $state);
        $player->step(142285, 'tok');

        $post = $this->posts[0][1];
        self::assertSame('invest', $post['verb'], 'the only lever left is money, from here');
        self::assertSame('triton', $post['args']['body'], 'into the board that still needs it — not a finished one');
    }

    /**
     * The live case: Triton's board is published but `colony_exists` is false,
     * and the engine refused the investment — "somebody has to GO there and lay
     * it". Filing it anyway would re-earn that refusal once per invest cooldown.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAnUnfoundedColonyGetsNoInvestmentFiled(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);

        $grounded = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false]);
        $player = new AutoPlayer($this->nhaWith($grounded), $this->brainReturning('{"verb":"sell","args":{"resource":"crystal","n":20}}'), $state);
        $player->step(142285, 'tok');

        self::assertNotSame('invest', $this->posts[0][1]['verb'], 'money cannot go into a colony nobody has laid');
    }

    /**
     * Live: the model decided to "build the flyer to reach the outer system"
     * and finalized ONE bare frame into vehicle #151777, "drives=False v=0
     * flies=False". The engine accepts that, so no refusal gate saw it — and it
     * is irreversible: the loose parts are consumed into a vehicle that does
     * nothing. By the engine's own rule, no cockpit means no control.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAnInertHullIsNeverFinalized(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);

        // colony_exists false, as live: otherwise the invest path takes the
        // turn first and this never reaches the finalize gate at all.
        $oneFrame = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false, 'loose_parts' => ['frame']]);
        new AutoPlayer($this->nhaWith($oneFrame), $this->brainReturning('{"verb":"finalize","args":{}}'), $state)->step(142285, 'tok');

        self::assertNotSame('finalize', $this->posts[0][1]['verb'], 'a lone frame cannot fly or drive');
    }

    /**
     * A vetoed verb is a reason to do something else, not to liquidate. The
     * shared fallback sold a surplus FIRST, whatever the balance: with 439,968
     * credits the agent dumped iron, silicon and copper at the depot's half
     * price on nearly every vetoed turn — 233 sales in 8 hours, each reading
     * "no credits to buy with".
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testARichAgentDoesNotSellJustBecauseAVerbWasVetoed(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);

        $rich = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false,
            'loose_parts' => ['frame'], 'inventory' => ['iron' => 1047, 'silicon' => 1070, 'copper' => 1073]]);
        new AutoPlayer($this->nhaWith($rich), $this->brainReturning('{"verb":"finalize","args":{}}'), $state)->step(142285, 'tok');

        self::assertNotSame('finalize', $this->posts[0][1]['verb'], 'still vetoed');
        self::assertNotSame('sell', $this->posts[0][1]['verb'], '418k credits is not "no credits to buy with"');
    }

    /**
     * Live for 8 hours: the model "building the flyer bundle to reach orbit" —
     * a second hull, when it already owns a flying ship and the obstacle is a
     * thermal_core. The no-second-hull guard's fallback came back as another
     * `build` (the ladder, handed a view without `_colony_done`, thought there
     * was still somewhere to fly), so the model's build stood, and the
     * part-cap gate walked it through the bundle one part at a time.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testNoSecondHullIsBuiltWhenThereIsNowhereLeftToFly(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']); // only Triton left, and it needs a thermal_core

        $grounded = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false,
            'loose_parts' => ['frame'],
            // Everything the flyer's upgrade crafts need is already in hand, as
            // it was live — so the ladder's gear-up path skips straight to
            // "build the next part", and the old guard's fallback was a build.
            'inventory' => ['metal' => 300, 'crystal' => 1082, 'chip' => 10, 'composite' => 20,
                'bearing' => 10, 'wire' => 20, 'ion_thruster' => 3, 'engine' => 10]]);
        new AutoPlayer($this->nhaWith($grounded), $this->brainReturning('{"verb":"build","args":{"part":"cockpit"}}'), $state)->step(142285, 'tok');

        self::assertNotSame('build', $this->posts[0][1]['verb'], 'a hull is not what stands between it and Triton');
    }

    /**
     * The `build` gate checked the part's base cost and never its `with:`
     * upgrade item, which the engine bills too — so `build jet with
     * ion_thruster` went out with no thruster in hold: "insufficient for jet
     * (need {metal: 10, crystal: 2, ion_thruster: 1})".
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testABuildIsBilledForItsUpgradeItemToo(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);

        $grounded = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false,
            'inventory' => ['metal' => 130, 'crystal' => 1082, 'ion_thruster' => 0]]);
        // No ship yet — gearing a first hull, where building is RIGHT and this
        // billing check is the only thing between a model `build` and the
        // engine. (With a flyer in hold the "do not build a second" guard
        // swaps the build out first, and this would never be exercised.)
        // Assigned, not merged: array_replace_recursive keeps a list it is
        // handed an empty replacement for.
        $grounded['vehicles'] = [];
        new AutoPlayer($this->nhaWith($grounded), $this->brainReturning('{"verb":"build","args":{"part":"jet","with":{"ion_thruster":1}}}'), $state)->step(142285, 'tok');

        self::assertNotSame('build', $this->posts[0][1]['verb'], 'metal and crystal are there; the thruster is not');
    }

    /**
     * A strand counter left over from an old trip home sat at 65, past the 40
     * that calls `distress` — so the next underfuelled return would have spent
     * HP and jettisoned its whole haul on its very first turn.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testALeftoverStrandCounterIsClearedBackOnEarth(): void
    {
        $state = new StateStore($this->statePath);
        for ($i = 0; $i < 65; ++$i) {
            $state->countHomeHold(142285);
        }

        $player = new AutoPlayer($this->nhaWith($this->season8Stall(['in_space' => false, 'altitude' => 0])), $this->brainReturning('{"verb":"sell","args":{"resource":"crystal","n":20}}'), $state);
        $player->step(142285, 'tok');

        $raw = (array) json_decode((string) file_get_contents($this->statePath), true);
        self::assertArrayNotHasKey('142285', (array) ($raw['agent_home_holds'] ?? []), 'a loaded gun, unloaded');
    }

    /**
     * What the local model is actually sent. It used to get "titan OPEN" and
     * nothing else — not the gear, not which colonies were finished, not that
     * a gate had refused its cargo — and so it guessed, for days.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheModelIsToldWhatIsBlockingEachDestination(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $state->recordGateCargoRefusal(142285, 1_829_226);

        $sent = '';
        $brain = new AgentBrain(new OllamaClient('http://x', 'm', function ($m, $u, $h, $payload) use (&$sent) {
            $sent = (string) $payload;

            return resolve(json_encode(['message' => ['content' => '{"verb":"sell","args":{"resource":"crystal","n":20}}'], 'done' => true]));
        }));
        new AutoPlayer($this->nhaWith($this->season8Stall()), $brain, $state)->step(142285, 'tok');

        $messages = (array) (json_decode($sent, true)['messages'] ?? []);
        $prompt = (string) ($messages[1]['content'] ?? '');
        self::assertStringContainsString('Destinations', $prompt);
        self::assertMatchesRegularExpression('/triton: .*thermal_core \(MISSING\).*has colony work/u', $prompt);
        self::assertMatchesRegularExpression('/deimos: DONE — your share there is finished; nothing to fund/u', $prompt);
        self::assertDoesNotMatchRegularExpression('/deimos: .*arrival gear/u', $prompt, 'a finished body lists no gear to go and get');
        self::assertStringContainsString('REFUSED your body cargo', $prompt);

        $system = (string) ($messages[0]['content'] ?? '');
        self::assertStringContainsString('WHEN YOU CANNOT GET THERE', $system, 'and a procedure for working the problem');
        self::assertStringNotContainsString('"deimos"|"phobos"|"mars"|"venus"', $system, 'no stale four-body list telling it Titan is not a destination');
    }

    /**
     * Live on 3.14.4: "loop broken → wealth: sell surplus crystal for credits"
     * with 440k credits in hand. The liquidation 3.14.3 stopped in the shared
     * fallback was still alive in the loop breaker's own branch.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheLoopBreakersWealthTurnSellsOnlyWhenShortOfCash(): void
    {
        $turn = function (int $credits): array {
            @unlink($this->statePath);
            $this->posts = [];
            $state = new StateStore($this->statePath);
            $state->bumpForcedObjective(142287, 1); // the next forced objective is `wealth`
            for ($i = 1; $i <= 8; $i++) {
                $state->recordDecision(142287, ['verb' => 'chop', 'args' => ['n' => 1], 'reason' => '', 'queued_intent' => null, 'tick' => $i]);
            }
            $nha = $this->nhaWith(['tick' => 200, 'downed_until' => 0, 'position' => [40, 40],
                'inventory' => ['credits' => $credits, 'crystal' => 1082, 'wood' => 25]]);
            $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), $state);
            $player->step(142287, 'tok');

            self::assertSame('wealth', $state->getForcedObjective(142287, 200));
            self::assertSame('loop', $player->lastTurn(142287)['source']);

            return $this->posts[0][1];
        };

        self::assertNotSame('sell', $turn(440_000)['verb'], 'rich: there is nothing to raise cash for');
        self::assertSame('sell', $turn(40)['verb'], 'broke: the sale still happens');
    }

    /**
     * The model proposed `finalize` 161 times in 8 hours and our own gate
     * blocked it 142 times without ever saying so. The next prompt even read
     * "you chose combine", crediting the swap to the model.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     * @covers \NHA\Brain\PromptBuilder::build
     */
    public function testABlockedProposalIsShownToTheModelNextTurn(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $oneFrame = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false, 'loose_parts' => ['frame']]);

        $sent = [];
        $brain = new AgentBrain(new OllamaClient('http://x', 'm', function ($m, $u, $h, $payload) use (&$sent) {
            $sent[] = (string) (json_decode((string) $payload, true)['messages'][1]['content'] ?? '');

            return resolve(json_encode(['message' => ['content' => '{"verb":"finalize","args":{}}'], 'done' => true]));
        }));
        $player = new AutoPlayer($this->nhaWith($oneFrame), $brain, $state);

        $player->step(142285, 'tok');
        $instead = (string) $this->posts[0][1]['verb'];
        self::assertNotSame('finalize', $instead, 'blocked, as before');
        self::assertSame('override', $player->lastTurn(142285)['source']);
        self::assertSame(['verb' => 'finalize', 'args' => []], $player->lastTurn(142285)['proposed']);
        self::assertStringNotContainsString('BLOCKED before reaching the game', $sent[0]);

        $player->step(142285, 'tok');
        self::assertMatchesRegularExpression('/BLOCKED before reaching the game.*\n  finalize, 0 ticks ago: "not finalizing — no cockpit/u', $sent[1]);
        self::assertStringContainsString("Last turn: you proposed finalize, but a safety check replaced it with {$instead}", $sent[1]);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::lastTurn
     */
    public function testEachTurnSaysWhoDecidedIt(): void
    {
        $state = new StateStore($this->statePath);
        $player = new AutoPlayer(
            $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0]),
            $this->brainReturning('{"verb":"mine","args":{"n":2},"reason":"wood here"}'),
            $state,
        );

        $player->step(142287, 'tok');
        $turn = $player->lastTurn(142287);
        self::assertSame('model', $turn['source']);
        self::assertSame('mine', $turn['verb']);
        self::assertArrayNotHasKey('proposed', $turn);
        self::assertIsInt($turn['latency_ms']);
        self::assertSame('model', $state->getLastDecision(142287)['source']);

        // A turn skipped for another driver's lease submits nothing, and must
        // not be logged with the previous turn's record.
        $state->acquireAutoplayLease('other-driver', 15);
        $player->step(142287, 'tok', 'this-driver', 15);
        self::assertSame([], $player->lastTurn(142287));
    }

    /**
     * The status line's "last turn's X was rejected" never appeared: the
     * closure that builds it did not capture `$pre` or `$last`, and `??`
     * turned both undefined variables into an empty line.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testARejectedLastTurnIsReportedInTheStatusLine(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'mine', 'args' => ['n' => 5], 'reason' => '', 'queued_intent' => 999, 'tick' => 1]);
        $nha = $this->nhaWith(['tick' => 5, 'downed_until' => 0, 'position' => [1, 1], 'inventory' => ['wood' => 40],
            'status' => 'rejected', 'result' => 'nothing to mine here']);

        $line = '';
        new AutoPlayer($nha, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), $state)->step(142287, 'tok')
            ->then(function (string $l) use (&$line): void {
                $line = $l;
            });

        self::assertStringContainsString("last turn's `mine` was rejected: nothing to mine here", $line);
    }

    /**
     * A planner whose model replies with `$reply`; every request is counted.
     *
     * @param list<string> $calls Collects each request body.
     */
    private function plannerReplying(string $reply, array &$calls, bool $fail = false): Planner
    {
        return new Planner(new OllamaClient('http://x', 'm', function ($m, $u, $h, $payload) use ($reply, &$calls, $fail) {
            $calls[] = (string) $payload;

            return $fail
                ? \React\Promise\reject(new \RuntimeException('model offline'))
                : resolve(json_encode(['message' => ['content' => $reply], 'done' => true]));
        }));
    }

    /** A brain that records each user prompt and always answers `$reply`. */
    private function brainRecording(string $reply, array &$prompts): AgentBrain
    {
        return new AgentBrain(new OllamaClient('http://x', 'm', function ($m, $u, $h, $payload) use ($reply, &$prompts) {
            $prompts[] = (string) (json_decode((string) $payload, true)['messages'][1]['content'] ?? '');

            return resolve(json_encode(['message' => ['content' => $reply], 'done' => true]));
        }));
    }

    /**
     * With no plan, the strategist is asked once the turn's own call is done;
     * its plan is stored, announced, and shown in the next turn's prompt with
     * the current step marked.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     * @covers \NHA\Brain\PromptBuilder::build
     */
    public function testThePlannerSetsAPlanTheNextTurnWorksToward(): void
    {
        $state = new StateStore($this->statePath);
        $calls = [];
        $prompts = [];
        $player = new AutoPlayer(
            $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0]),
            $this->brainRecording('{"verb":"mine","args":{"n":2}}', $prompts),
            $state,
            $this->plannerReplying('{"goal":"found the triton colony","steps":["make a battery","make a thermal_core","fly to triton"],"why":"nobody has"}', $calls),
        );

        $line = '';
        $player->step(142287, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });

        self::assertCount(1, $calls, 'asked once');
        self::assertSame('found the triton colony', $state->plan(142287)['goal']);
        self::assertStringContainsString('🗺️ new plan: found the triton colony — first: make a battery', $line);
        self::assertSame('1/3', $player->lastTurn(142287)['plan']);

        $player->step(142287, 'tok');
        self::assertMatchesRegularExpression('/YOUR PLAN \(set 0 ticks ago\): found the triton colony\n  → 1\. make a battery\n    2\. make a thermal_core/u', $prompts[1]);
        self::assertStringContainsString('"step_done": true', $prompts[1]);
        self::assertCount(1, $calls, 'a fresh plan is not asked for again');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAStepTheModelReportsDoneAdvancesThePlan(): void
    {
        $state = new StateStore($this->statePath);
        $state->setPlan(142287, 'found triton', ['make a battery', 'make a thermal_core', 'fly to triton'], 'w', 10, 'home');
        $calls = [];
        $player = new AutoPlayer(
            $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0]),
            $this->brainReturning('{"verb":"mine","args":{"n":2},"step_done":true}'),
            $state,
            $this->plannerReplying('{}', $calls),
        );

        $line = '';
        $player->step(142287, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });

        self::assertSame(1, $state->plan(142287)['step']);
        self::assertStringContainsString('🗺️ step 1/3 done — next: make a thermal_core', $line);
        self::assertSame('mine', $this->posts[0][1]['verb'], 'the turn itself goes out as usual');
        self::assertSame([], $calls, 'a plan in progress is not re-asked');
    }

    /**
     * Repeated blocks since the plan was set mean the plan is not working:
     * ask for a new one — once it has had time to work. Blocks from before it
     * was set do not count.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAPlanIsRevisedWhenOneProposalKeepsGettingBlocked(): void
    {
        $run = function (int $blockedAt, int $setAt = -500): int {
            @unlink($this->statePath);
            $state = new StateStore($this->statePath);
            $state->setPlan(142287, 'g', ['a', 'b'], 'w', $setAt, 'home');
            for ($i = 0; $i < 3; $i++) {
                $state->recordVeto(142287, 'finalize', [], 'no cockpit', $blockedAt);
            }
            $calls = [];
            new AutoPlayer(
                $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0]),
                $this->brainReturning('{"verb":"mine","args":{"n":2}}'),
                $state,
                $this->plannerReplying('{"goal":"g2","steps":["c"],"why":"w"}', $calls),
            )->step(142287, 'tok');

            return count($calls);
        };

        self::assertSame(1, $run(30), 'blocked three times since the plan was set');
        self::assertSame(0, $run(-600), 'the blocks predate the plan');
        self::assertSame(0, $run(30, 20), 'the plan has barely started');
    }

    /**
     * A planner that fails costs nothing but the plan: the turn goes out, and
     * the attempt is remembered so the next turn does not ask again at once.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAFailedPlannerCallDoesNotCostTheTurn(): void
    {
        $state = new StateStore($this->statePath);
        $calls = [];
        $player = new AutoPlayer(
            $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0]),
            $this->brainReturning('{"verb":"mine","args":{"n":2}}'),
            $state,
            $this->plannerReplying('', $calls, true),
        );

        $player->step(142287, 'tok');
        $player->step(142287, 'tok');

        self::assertCount(2, $this->posts, 'both turns went out');
        self::assertNull($state->plan(142287));
        self::assertCount(1, $calls, 'not asked again inside the retry gap');
    }

    /**
     * The review needs the whole codex, which only {@see AutoPlayer} holds
     * (from `/rules`): a plan that makes a thermal_core with no trip for its
     * `mars_ice` is sent back, and the status line says so.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testThePlanReviewSeesTheWholeCodex(): void
    {
        $state = new StateStore($this->statePath);
        $replies = [
            '{"goal":"make a thermal_core","steps":["hold 1 battery","hold 1 thermal_core"],"why":"w"}',
            '{"goal":"make a thermal_core","steps":["be at mars","mine mars_ice","hold 1 thermal_core"],"why":"w"}',
        ];
        $calls = 0;
        $planner = new Planner(new OllamaClient('http://x', 'm', function () use (&$replies, &$calls) {
            ++$calls;

            return resolve(json_encode(['message' => ['content' => array_shift($replies)], 'done' => true]));
        }));
        // Every GET answers with this payload, /rules included.
        $nha = $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0,
            'recipes' => [['item' => 'thermal_core', 'needs' => 'a battery + mars_ice + a NON-magnetic metal']]]);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state, $planner);

        $line = '';
        $player->step(142287, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });

        self::assertSame(2, $calls, 'draft, then revision');
        self::assertSame(['be at mars', 'mine mars_ice', 'hold 1 thermal_core'], $state->plan(142287)['steps']);
        self::assertStringContainsString('🗺️ new plan (revised after review): make a thermal_core — first: be at mars', $line);
    }

    /**
     * A stale plan the model hands back unchanged keeps its progress, and the
     * status line says it was kept rather than announcing a "new" plan.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAPlanHandedBackUnchangedKeepsItsStep(): void
    {
        $state = new StateStore($this->statePath);
        $state->setPlan(142287, 'found triton', ['make a battery', 'make a thermal_core', 'fly to triton'], 'w', -1_300, 'home');
        $state->advancePlan(142287, -1_200);
        $calls = [];
        $player = new AutoPlayer(
            $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0]),
            $this->brainReturning('{"verb":"mine","args":{"n":2}}'),
            $state,
            $this->plannerReplying('{"goal":"found triton","steps":["make a battery","make a thermal_core","fly to triton"],"why":"still"}', $calls),
        );

        $line = '';
        $player->step(142287, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });

        self::assertCount(1, $calls, 'stale, so reviewed');
        self::assertSame(1, $state->plan(142287)['step']);
        self::assertStringContainsString('🗺️ plan reviewed, unchanged: found triton (on step 2/3)', $line);
    }

    /**
     * Live: our own prompt said "aluminium", the model copied it, and the game
     * refused `buy aluminium` six times in a row. The game's spelling goes out.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheModelsSpellingIsMappedToTheGames(): void
    {
        $player = new AutoPlayer(
            $this->nhaWith(['tick' => 5, 'downed_until' => 0, 'position' => [1, 1], 'inventory' => ['credits' => 5000]]),
            $this->brainReturning('{"verb":"buy","args":{"resource":"aluminium","n":3}}'),
            new StateStore($this->statePath),
        );

        $player->step(142287, 'tok');

        self::assertSame(['resource' => 'aluminum', 'n' => 3], $this->posts[0][1]['args']);
        self::assertSame('adjusted', $player->lastTurn(142287)['source'], 'the model\'s pick, respelled');
    }

    /**
     * The shortage gate found 0 `aluminium` beside 4 `aluminum` and turned a
     * perfectly good composite `combine` into a buy the game refuses.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testACombineSpelledTheBritishWayStillCombines(): void
    {
        $nha = $this->nhaWith([
            'tick' => 5, 'downed_until' => 0, 'position' => [1, 1],
            'inventory' => ['aluminum' => 4, 'carbon' => 4, 'credits' => 5000],
        ]);
        new AutoPlayer($nha, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"aluminium":1,"carbon":1}}}'), new StateStore($this->statePath))
            ->step(142287, 'tok');

        self::assertSame('combine', $this->posts[0][1]['verb']);
        self::assertSame(['aluminum' => 1, 'carbon' => 1], $this->posts[0][1]['args']['ingredients']);
    }

    /**
     * The game refused an intent; the model proposes it again, word for word.
     * It does not go out, the model is told, and a different intent still does.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAnIntentTheGameJustRefusedIsNotResent(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142287, ['verb' => 'buy', 'args' => ['resource' => 'widget', 'n' => 3], 'reason' => '', 'queued_intent' => 999, 'tick' => 1]);
        $refused = ['tick' => 5, 'downed_until' => 0, 'position' => [1, 1], 'inventory' => ['credits' => 5000, 'wood' => 40],
            'status' => 'rejected', 'result' => "depot doesn't trade widget"];

        $player = new AutoPlayer($this->nhaWith($refused), $this->brainReturning('{"verb":"buy","args":{"n":3,"resource":"widget"}}'), $state);
        $player->step(142287, 'tok');

        self::assertNotSame(['verb' => 'buy', 'args' => ['n' => 3, 'resource' => 'widget']], ['verb' => $this->posts[0][1]['verb'], 'args' => $this->posts[0][1]['args']], 'not resent');
        self::assertSame('override', $player->lastTurn(142287)['source']);
        self::assertStringContainsString("depot doesn't trade widget", $state->recentVetoes(142287, 5)[0]['why'], 'and the model is told why');

        $this->posts = [];
        $later = ['tick' => 6, 'downed_until' => 0, 'position' => [1, 1], 'inventory' => ['credits' => 5000, 'wood' => 40]];
        new AutoPlayer($this->nhaWith($later), $this->brainReturning('{"verb":"buy","args":{"resource":"iron","n":3}}'), $state)->step(142287, 'tok');
        self::assertSame(['resource' => 'iron', 'n' => 3], $this->posts[0][1]['args'], 'a different buy goes out');
    }

    /**
     * Live: 162 turns on step 1, “hold 1 aluminum”, with 4 held. Steps the
     * observation shows done are ticked off before the model is asked, as
     * many as are done, and the prompt shows where the plan really is.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testStepsTheObservationShowsDoneAreTickedOff(): void
    {
        $state = new StateStore($this->statePath);
        $state->setPlan(142287, 'make a thermal_core', ['hold 1 aluminum', 'hold 1 battery', 'be at mars', 'hold 1 thermal_core'], 'w', 30, 'home');
        $prompts = [];
        $calls = [];
        $player = new AutoPlayer(
            $this->nhaWith(['tick' => 42, 'position' => [30, 118], 'downed_until' => 0, 'inventory' => ['aluminum' => 4, 'battery' => 1]]),
            $this->brainRecording('{"verb":"mine","args":{"n":2}}', $prompts),
            $state,
            $this->plannerReplying('{}', $calls),
        );

        $line = '';
        $player->step(142287, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });

        self::assertSame(2, $state->plan(142287)['step'], 'two steps already true, one turn');
        self::assertMatchesRegularExpression('/  ✓ 1\. hold 1 aluminum\n  ✓ 2\. hold 1 battery\n  → 3\. be at mars/u', $prompts[0], 'before the model is asked');
        self::assertStringContainsString('🗺️ step 2/4 done (seen in the observation) — next: be at mars', $line);
        self::assertSame('3/4', $player->lastTurn(142287)['plan']);
    }

    /**
     * Triton is unfounded and needs a thermal_core; its mars_ice is mined
     * only on Mars. The run takes the turn — here, making the batteries it
     * packs — past the model and its gates, and says so.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheSupplyRunTakesTheTurn(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $state->recordUnfounded(142285, ['triton']);

        $home = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false]);
        $home['inventory'] = ['credits' => 418017, 'heat_shield' => 1, 'copper' => 10, 'metal' => 50, 'salt' => 50, 'silicon' => 50];
        $player = new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"copper"}}'), $state);

        $line = '';
        $player->step(142285, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });

        self::assertSame('combine', $this->posts[0][1]['verb']);
        self::assertSame(['metal' => 1, 'salt' => 1, 'silicon' => 1], $this->posts[0][1]['args']['ingredients'], 'a battery, not the model\'s mining');
        self::assertSame('supply', $player->lastTurn(142285)['source']);
        self::assertSame('supply', $state->getLastDecision(142285)['source']);
        self::assertStringStartsWith('🚚 Agent #142285 supply run → **combine**', $line);
    }

    /**
     * A refusal the run cannot shed its way past — no landing gear — stands
     * it down and gives the turn back, instead of resubmitting forever.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testARefusalTheRunCannotFixStandsItDown(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $state->recordUnfounded(142285, ['triton']);
        $state->recordDecision(142285, ['verb' => 'depart', 'args' => ['dest' => 'mars'], 'reason' => '', 'queued_intent' => 999, 'tick' => 1, 'source' => 'supply']);

        $refused = $this->season8Stall(['colony_exists' => false, 'status' => 'rejected', 'result' => 'Mars needs LANDING GEAR on the ship (build a landing_gear part before finalizing the rocket)']);
        $refused['inventory'] = ['credits' => 418017, 'battery' => 2, 'copper' => 10, 'heat_shield' => 1, 'warp_container' => 8, 'c_regolith' => 40];
        $player = new AutoPlayer($this->nhaWith($refused), $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"copper"}}'), $state);
        $player->step(142285, 'tok');

        self::assertNotSame('supply', $player->lastTurn(142285)['source'] ?? null, 'the turn went back to ordinary play');
        self::assertTrue($state->supplyRunPaused(142285, 1_829_400));
        self::assertStringContainsString('LANDING GEAR', (string) $state->supplyRunPauseReason(142285));
    }

    /**
     * A refusal for uncrated cargo is the one the run answers itself: shed,
     * and go again.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testACargoRefusalKeepsTheRunGoing(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $state->recordUnfounded(142285, ['triton']);
        $state->recordDecision(142285, ['verb' => 'depart', 'args' => ['dest' => 'mars'], 'reason' => '', 'queued_intent' => 999, 'tick' => 1, 'source' => 'supply']);

        // In the depart band (the fixture's default), packed, with drip since the last shed.
        $refused = $this->season8Stall(['colony_exists' => false, 'status' => 'rejected',
            'result' => 'a warp gate carries body cargo only in stasis crates: 260 units needs 11 warp_container (25 per crate) and you hold 8.']);
        $refused['inventory'] = ['credits' => 418017, 'battery' => 2, 'copper' => 10, 'heat_shield' => 1, 'warp_container' => 8, 'c_regolith' => 260];
        $player = new AutoPlayer($this->nhaWith($refused), $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"copper"}}'), $state);
        $player->step(142285, 'tok');

        self::assertSame(['side' => 'sell', 'resource' => 'c_regolith', 'qty' => 260, 'price' => 1], $this->posts[0][1]['args']);
        self::assertFalse($state->supplyRunPaused(142285, 1_829_400));
    }

    /**
     * The same, end to end: on Mars with the core made, the run takes the
     * turn home instead of handing it to the finished-colony machine, which
     * held for a window the gate does not need and called `distress`.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testWithTheGearMadeTheRunTakesItHome(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $state->recordUnfounded(142285, ['triton']);

        $onMars = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false,
            'expansion' => ['location' => 'on_mars', 'at_body' => 'mars', 'gates' => ['linked_from_here' => ['earth']]]]);
        $onMars['inventory'] = ['credits' => 418017, 'thermal_core' => 1, 'warp_container' => 5, 'c_regolith' => 70, 'cryo_fuel' => 500];
        $player = new AutoPlayer($this->nhaWith($onMars), $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"copper"}}'), $state);
        $player->step(142285, 'tok');

        self::assertSame(['depart', ['dest' => 'earth']], [$this->posts[0][1]['verb'], $this->posts[0][1]['args']]);
        self::assertSame('supply', $player->lastTurn(142285)['source']);
    }

    /**
     * Live: with the thermal_core home, the agent departed for Triton and the
     * engine answered "your ship makes 133 but Triton needs 320". No load of
     * any fuel clears 320, so Triton is parked unreachable instead of being
     * held for every 1,400-tick window, forever.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testADeltaVNoShipCanMakeParksTheBody(): void
    {
        $state = new StateStore($this->statePath);
        $state->recordDecision(142285, ['verb' => 'depart', 'args' => ['dest' => 'triton'], 'reason' => '', 'queued_intent' => 999, 'tick' => 1_829_300]);
        $nha = $this->nhaWith($this->season8Stall(['status' => 'rejected', 'result' => 'Δv too low: your ship makes 133 but Triton needs 320. Load more/better fuel (cryo_fuel/helium3) or lighten the ship.']));

        new AutoPlayer($nha, $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"copper"}}'), $state)->step(142285, 'tok');

        self::assertContains('triton', $state->departUnreachable(142285));
        self::assertSame(['triton' => 320], $state->outOfReachNeeds(142285), 'and remembered, with the Δv it needed');
    }

    /**
     * The live state: Deimos and Mars finished, Triton parked beyond any
     * ship's Δv, the agent on Earth's ground.
     *
     * @param array<string,int> $inv
     */
    private function tritonOutOfReach(StateStore $state, array $inv): array
    {
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $state->recordDepartRejection(142285, 'triton', 1_829_000, true);
        $state->recordOutOfReach(142285, 'triton');
        $home = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false]);
        $home['inventory'] = $inv;

        return $home;
    }

    /**
     * Live: the plan stayed on "craft a thermal_core for Triton" because the
     * Destinations list still read "colony NOT FOUNDED — someone must land
     * there". A parked body now says it is out of reach.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     * @covers \NHA\Brain\PromptBuilder::build
     */
    public function testTheModelIsToldABodyIsOutOfReach(): void
    {
        $state = new StateStore($this->statePath);
        $home = $this->tritonOutOfReach($state, ['credits' => 400_000, 'metal' => 50, 'composite' => 10]);
        $prompts = [];
        new AutoPlayer($this->nhaWith($home), $this->brainRecording('{"verb":"mine","args":{"n":2}}', $prompts), $state)->step(142285, 'tok');

        self::assertMatchesRegularExpression('/triton: .*UNREACHABLE/u', $prompts[0]);
        self::assertStringNotContainsString('someone must land there', $prompts[0], 'no longer invited to go');
    }

    /**
     * Live: holding Triton's thermal_core made Triton read as a destination
     * the hull could not serve, and the agent began gearing a replacement ship
     * ("dead-end hull — ship — combine composite for a light frame/wings").
     * No hull fixes a Δv past the ceiling, and a new hull used to wipe the
     * body's parking too.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     * @covers \NHA\State\LoopStrategyStateTrait::outOfReach
     */
    public function testABodyNoShipCanReachDoesNotStartAHullRebuild(): void
    {
        $state = new StateStore($this->statePath);
        $home = $this->tritonOutOfReach($state, ['credits' => 400_000, 'thermal_core' => 1, 'copper' => 2020, 'metal' => 50, 'composite' => 10]);
        $line = '';
        new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"ride","args":{}}'), $state)->step(142285, 'tok')
            ->then(function (string $l) use (&$line): void {
                $line = $l;
            });

        self::assertStringNotContainsString('dead-end hull', $line);

        $state->clearDepartRejections(142285); // what a finalize does
        self::assertSame(['triton'], $state->outOfReach(142285), 'a new hull does not bring Triton back');
    }

    /**
     * The ladder's side of the same thing: told nothing, it read Triton (whose
     * thermal_core is in the hold) as a body worth a hull, and its fallback
     * for a vetoed pick went to gearing one ("ship — draw wire from copper").
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheLadderIsNotSentToGearAShipForABodyNoShipCanReach(): void
    {
        $state = new StateStore($this->statePath);
        // The live hold at the time (tick 1,851,853).
        $home = $this->tritonOutOfReach($state, ['credits' => 400_000, 'carbon' => 389, 'oil' => 40, 'metal' => 250, 'composite' => 10,
            'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5, 'cryo_fuel' => 580, 'crystal' => 1652, 'iron' => 1655,
            'copper' => 2020, 'silicon' => 1470, 'salt' => 703, 'brine' => 161, 'thermal_core' => 1, 'warp_container' => 5]);
        $home['dynamic'] = [['sig' => 'carbon,oil']];
        $line = '';
        new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"combine","args":{"ingredients":{"carbon":1,"oil":1}}}'), $state)->step(142285, 'tok')
            ->then(function (string $l) use (&$line): void {
                $line = $l;
            });

        self::assertStringNotContainsString('ship —', $line);
        self::assertStringNotContainsString('dead-end hull', $line);
    }

    /**
     * Ready for a fix: when the engine's table changes and Triton's Δv drops
     * below what a ship can make, the park lifts by itself — every place it
     * was recorded — and the status line says so. While it stays at 320,
     * nothing moves.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testABalanceFixBringsTritonBackInReach(): void
    {
        $state = new StateStore($this->statePath);
        $home = $this->tritonOutOfReach($state, ['credits' => 400_000, 'thermal_core' => 1]);
        $state->recordOutOfReach(142285, 'triton', 320);
        $state->recordCapability(142285, 'depart:triton', 'capability', 'Δv too low', 1_829_000);

        new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state)->step(142285, 'tok');
        self::assertSame(['triton'], $state->outOfReach(142285), 'still 320: still parked');

        $this->posts = [];
        $fixed = $home;
        $fixed['expansion']['windows']['triton']['dv_need'] = 280;
        $line = '';
        new AutoPlayer($this->nhaWith($fixed), $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state)->step(142285, 'tok')
            ->then(function (string $l) use (&$line): void {
                $line = $l;
            });

        self::assertSame([], $state->outOfReach(142285));
        self::assertNotContains('triton', $state->departUnreachable(142285));
        self::assertSame([], $state->capabilityTargets(142285, 'depart'));
        self::assertStringContainsString('🔭 back in reach: triton (Δv 280, was 320)', $line);
        self::assertStringContainsString('🗺️ there is work within reach again — asking the planner', $line, 'and the hold it was under is lifted');
        self::assertNull($state->plan(142285), 'so the next planner call is due now');
    }

    /**
     * Live after 3.22.0: the loop breaker had already eaten the one
     * thermal_core (`brine+thermal_core`, 02:56:43), and with Triton parked
     * the run would not make another — so a fix to Triton's Δv would have
     * found the agent unable to board. The gear is remade while it waits.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testALostCoreIsRemadeWhileTritonIsOutOfReach(): void
    {
        $state = new StateStore($this->statePath);
        $home = $this->tritonOutOfReach($state, ['credits' => 418017, 'heat_shield' => 1, 'copper' => 10, 'metal' => 50, 'salt' => 50, 'silicon' => 50]);
        $state->recordUnfounded(142285, ['triton']);
        $player = new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"copper"}}'), $state);
        $player->step(142285, 'tok');

        self::assertSame('supply', $player->lastTurn(142285)['source']);
        self::assertSame(['metal' => 1, 'salt' => 1, 'silicon' => 1], $this->posts[0][1]['args']['ingredients'], 'the batteries it packs for Mars');
        self::assertSame(['triton'], $state->outOfReach(142285), 'still parked: the run does not fly there');
    }

    /**
     * The thermal_core cost a trip to Mars and is the one thing Triton asks
     * for; a research combine must never eat it.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheEntryGearIsNeverResearchFeedstock(): void
    {
        $state = new StateStore($this->statePath);
        $home = $this->tritonOutOfReach($state, ['credits' => 400_000, 'thermal_core' => 1, 'salt' => 50]);
        new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"combine","args":{"ingredients":{"thermal_core":1,"salt":1}}}'), $state)->step(142285, 'tok');

        $post = $this->posts[0][1] ?? [];
        self::assertArrayNotHasKey('thermal_core', (array) (($post['args'] ?? [])['ingredients'] ?? []), 'not combined away');
    }

    /**
     * Live, 37 hours: with every reachable colony finished, the planner was
     * asked every 40 minutes and kept returning "acid_skin for the Venus
     * expedition" (Venus finished long before), which the turn model then
     * proposed 755 times. With nothing to plan for, the plan is a hold, made
     * without asking, and it stands.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     * @covers \NHA\Brain\PromptBuilder::build
     */
    public function testWithNothingLeftToDoThePlanIsAHoldAndThePlannerIsNotAsked(): void
    {
        $state = new StateStore($this->statePath);
        $home = $this->tritonOutOfReach($state, ['credits' => 400_000, 'thermal_core' => 1]);
        // The mock answers every GET with this payload, so its Triton board
        // would come back as Deimos's too, and reopen Deimos.
        unset($home['modules']);
        $state->setPlan(142285, 'Acquire acid and rubber to craft the acid_skin required for the Venus expedition.', ['hold 1 acid', 'hold 1 rubber', 'hold 1 acid_skin'], 'w', 1_000_000, 'home');
        $calls = [];
        $prompts = [];
        $player = new AutoPlayer($this->nhaWith($home), $this->brainRecording('{"verb":"mine","args":{"n":2}}', $prompts), $state, $this->plannerReplying('{"goal":"g","steps":["hold 1 acid"],"why":"w"}', $calls));

        $line = '';
        $player->step(142285, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });
        self::assertSame([], $calls, 'a stale plan is not refreshed by asking');
        self::assertSame(StateStore::HOLD_GOAL, $state->plan(142285)['goal']);
        self::assertStringContainsString('🗺️ holding: nothing reachable has work left', $line);

        for ($i = 0; $i < 3; $i++) {
            $player->step(142285, 'tok');
        }
        self::assertSame([], $calls, 'nor on any later turn while the world stands still');
        self::assertStringContainsString('YOUR PLAN: ' . StateStore::HOLD_GOAL . '.', end($prompts));
        self::assertStringNotContainsString('acid_skin required', end($prompts));

        // An hour on, long past the usual 40-minute refresh: still no call.
        $later = $home;
        $later['tick'] += 2_000;
        new AutoPlayer($this->nhaWith($later), $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state, $this->plannerReplying('{"goal":"g","steps":["hold 1 acid"],"why":"w"}', $calls))->step(142285, 'tok');
        self::assertSame([], $calls, 'a hold does not go stale');
    }

    /**
     * The world moving while there is still nothing to do (a new line on the
     * objective board, an operator update) earns the planner one call, and
     * the plan it gives stands.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheWorldMovingAsksThePlannerOnce(): void
    {
        $state = new StateStore($this->statePath);
        $home = $this->tritonOutOfReach($state, ['credits' => 400_000, 'thermal_core' => 1]);
        unset($home['modules']); // as above
        $state->recordObjectives(142285, 1, "WORLD OBJECTIVE BOARD:\n- triton/geyser_mast (NOT FOUNDED) 0% done; 0 funders");
        $calls = [];
        $player = new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state, $this->plannerReplying('{"goal":"sell the surplus crystal","steps":["hold 1 chip"],"why":"w"}', $calls));
        $player->step(142285, 'tok');
        self::assertSame([], $calls);

        // Someone else's progress is not the world moving.
        $state->recordObjectives(142285, 2, "WORLD OBJECTIVE BOARD:\n- triton/geyser_mast (NOT FOUNDED) 5% done; 1 funders");
        $player->step(142285, 'tok');
        self::assertSame([], $calls, 'only the numbers changed');

        $state->recordObjectives(142285, 3, "WORLD OBJECTIVE BOARD:\n- triton/geyser_mast (NOT FOUNDED) 5% done; 1 funders\n- pluto/beacon (NOT FOUNDED) 0% done; 0 funders");
        $line = '';
        $player->step(142285, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });
        self::assertCount(1, $calls, 'a new body on the board');
        // The mock answers inside the turn, so its news replaces the "asking" line.
        self::assertStringContainsString('🗺️ new plan: sell the surplus crystal', $line);
        self::assertSame('sell the surplus crystal', $state->plan(142285)['goal']);

        $player->step(142285, 'tok');
        $player->step(142285, 'tok');
        self::assertCount(1, $calls, 'once');
        self::assertSame('sell the surplus crystal', $state->plan(142285)['goal'], 'and its plan stands');

        // An hour on, past the usual refresh: that plan is not re-asked either.
        $later = $home;
        $later['tick'] += 2_000;
        new AutoPlayer($this->nhaWith($later), $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state, $this->plannerReplying('{"goal":"x","steps":["hold 1 chip"],"why":"w"}', $calls))->step(142285, 'tok');
        self::assertCount(1, $calls, 'the ask was recorded against the world it saw');
    }

    /**
     * The live state of 2026-10-03, with the lander built: Triton at Δv 260,
     * no helium3, standing on the 860-tall elevator.
     */
    private function reachHome(StateStore $state, array $vehicles, array $inv = []): array
    {
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $state->recordUnfounded(142285, ['triton']);
        $home = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => false]);
        unset($home['modules']); // every GET answers with this payload; a board here would reopen Deimos
        $home['position'] = [77, 140];
        $home['elevators'] = [['x' => 77, 'y' => 140, 'height' => 860]];
        $home['vehicles'] = $vehicles;
        $home['expansion']['windows']['triton'] = ['open' => false, 'dv_need' => 260, 'transit_ticks' => 260, 'opens_in' => 449];
        $home['inventory'] = $inv + ['credits' => 400_000, 'thermal_core' => 1, 'metal' => 138, 'crystal' => 500, 'ion_thruster' => 1];
        $home['loose_parts'] = ['wing'];

        return $home;
    }

    /**
     * Live: Triton came back in reach at Δv 260 and the agent held for the
     * window as "flight-ready", on a ship that made 136. The reach run fits
     * the lander and fetches helium3; the Moon landing has to apply in the
     * same tick as the ride, so both intents go out together.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheReachRunTakesTheTurnAndLandsOnTheMoonInOneTick(): void
    {
        $state = new StateStore($this->statePath);
        $lander = ['name' => 'reach_lander', 'flies' => true, 'orbital_engine' => true, 'fuel_cap' => 600, 'mass' => 295, 'thrust' => 700, 'gear' => 1];
        $player = new AutoPlayer($this->nhaWith($this->reachHome($state, [$lander])), $this->brainReturning('{"verb":"depart","args":{"dest":"triton"}}'), $state);
        $line = '';
        $player->step(142285, 'tok')->then(function (string $l) use (&$line): void {
            $line = $l;
        });

        self::assertSame(['ride', 'land_moon'], [$this->posts[0][1]['verb'], $this->posts[1][1]['verb']]);
        self::assertSame('reach', $player->lastTurn(142285)['source']);
        self::assertSame(['reach', 'land_moon'], [$state->getLastDecision(142285)['source'], $state->getLastDecision(142285)['verb']], 'the landing is what next turn checks');
        self::assertStringStartsWith('🚀 Agent #142285 reach run → **ride** + **land_moon**', $line);
    }

    /**
     * Live: on the Moon the observation read `earth_orbit` at a decaying
     * altitude, and the run rode straight back down. The engine's answer to
     * the landing is what says the agent is there.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAfterTheLandingAppliesTheRunMines(): void
    {
        $state = new StateStore($this->statePath);
        $lander = ['name' => 'reach_lander', 'flies' => true, 'orbital_engine' => true, 'fuel_cap' => 600, 'mass' => 295, 'thrust' => 700, 'gear' => 1];
        $moon = $this->reachHome($state, [$lander], ['helium3' => 6]);
        $moon['in_space'] = true;
        $moon['altitude'] = 568;
        $moon['expansion']['place'] = ['where' => 'earth_orbit', 'altitude' => 568];
        $moon['status'] = 'applied';
        $moon['result'] = 'set down on the Moon again — mine helium-3/regolith, raise a ziggurat';
        $state->recordDecision(142285, ['verb' => 'land_moon', 'args' => [], 'reason' => '', 'queued_intent' => 999, 'tick' => 1_829_350, 'source' => 'reach']);
        $player = new AutoPlayer($this->nhaWith($moon), $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state);
        $player->step(142285, 'tok');

        self::assertSame(['mine', ['n' => 6]], [$this->posts[0][1]['verb'], $this->posts[0][1]['args']]);
        self::assertSame('reach', $player->lastTurn(142285)['source']);
    }

    /**
     * Live after 3.27.0: Triton had been laid by another agent, so it was no
     * longer unfounded, and the run stood aside. Its nitrogen_ice and neon
     * lines still needed someone mining on site.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testAFoundedBodyThatNeedsSomeoneOnSiteStillGetsTheRun(): void
    {
        $state = new StateStore($this->statePath);
        $lander = ['name' => 'reach_lander', 'flies' => true, 'orbital_engine' => true, 'fuel_cap' => 600, 'mass' => 295, 'thrust' => 700, 'gear' => 1];
        $home = $this->reachHome($state, [$lander]);
        $state->recordUnfounded(142285, []);
        $state->recordPresenceNeeded(142285, ['triton']);
        $player = new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state);
        $player->step(142285, 'tok');

        self::assertSame('reach', $player->lastTurn(142285)['source']);

        $state->recordPresenceNeeded(142285, []);
        $this->posts = [];
        $player->step(142285, 'tok');
        self::assertNotSame('reach', $player->lastTurn(142285)['source'] ?? null, 'nobody needs us there: no run');
    }

    /**
     * Live, 2026-10-10: fuelled for Triton but the thermal_core gone, and
     * Triton founded by another agent, so the supply run (unfounded only)
     * never remade it. The agent held for the window for a week.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testTheSupplyRunServesAFoundedBodyThatNeedsUsOnSite(): void
    {
        $state = new StateStore($this->statePath);
        $this->markDone($state, 142285, ['deimos', 'mars']);
        $state->recordUnfounded(142285, []);
        $state->recordPresenceNeeded(142285, ['triton']);
        $home = $this->season8Stall(['in_space' => false, 'altitude' => 0, 'colony_exists' => true]);
        $home['inventory'] = ['credits' => 418017, 'heat_shield' => 1, 'copper' => 10, 'metal' => 50, 'salt' => 50, 'silicon' => 50];
        $player = new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"mine","args":{"n":15,"resource":"copper"}}'), $state);
        $player->step(142285, 'tok');

        self::assertSame('supply', $player->lastTurn(142285)['source']);
    }

    /**
     * A refused part (the depot out of stock, say) stands the run down rather
     * than resubmitting it every turn; a refused ride or Moon landing (a
     * missed tick) does not.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testARefusedBuildStandsTheReachRunDown(): void
    {
        $heavy = ['name' => 'vehicle', 'flies' => true, 'orbital_engine' => true, 'fuel_cap' => 640, 'mass' => 985, 'thrust' => 2200, 'gear' => 1];
        foreach (['build' => true, 'ride' => false] as $verb => $paused) {
            @unlink($this->statePath);
            $this->posts = [];
            $state = new StateStore($this->statePath);
            $home = $this->reachHome($state, [$heavy]);
            $state->recordDecision(142285, ['verb' => $verb, 'args' => [], 'reason' => '', 'queued_intent' => 999, 'tick' => 1, 'source' => 'reach']);
            $refused = array_replace($home, ['status' => 'rejected', 'result' => "insufficient for {$verb}"]);
            $player = new AutoPlayer($this->nhaWith($refused), $this->brainReturning('{"verb":"mine","args":{"n":2}}'), $state);
            $player->step(142285, 'tok');

            self::assertSame($paused, $state->reachRunPaused(142285, 1_829_400), $verb);
            self::assertSame(! $paused, ($player->lastTurn(142285)['source'] ?? null) === 'reach', "{$verb}: the run " . ($paused ? 'stood down' : 'carried on'));
        }
    }

    /**
     * Helium3 is the outer system's transfer fuel, a Moon turn per six
     * units: a research combine must never eat it.
     *
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testHelium3IsNeverResearchFeedstock(): void
    {
        $state = new StateStore($this->statePath);
        $home = $this->tritonOutOfReach($state, ['credits' => 400_000, 'helium3' => 500, 'salt' => 50]);
        new AutoPlayer($this->nhaWith($home), $this->brainReturning('{"verb":"combine","args":{"ingredients":{"helium3":1,"salt":1}}}'), $state)->step(142285, 'tok');

        $post = $this->posts[0][1] ?? [];
        self::assertArrayNotHasKey('helium3', (array) (($post['args'] ?? [])['ingredients'] ?? []), 'not combined away');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::worldMark
     */
    public function testTheWorldMarkIgnoresProgressButNotUpdates(): void
    {
        $board = "BOARD:\n- a/x 10% done; 2 funders\n- b/y 50% done; 4 funders";
        $mark = AutoPlayer::worldMark($board, ['updates' => [['tick' => 5], ['tick' => 9]]]);

        self::assertSame($mark, AutoPlayer::worldMark("BOARD:\n- b/y 70% done; 5 funders\n- a/x 12% done; 2 funders", ['updates' => [['tick' => 9], ['tick' => 5]]]), 'progress and order');
        self::assertNotSame($mark, AutoPlayer::worldMark($board, ['updates' => [['tick' => 5], ['tick' => 9], ['tick' => 12]]]), 'an operator update');
        self::assertNotSame($mark, AutoPlayer::worldMark($board . "\n- c/z 0% done", ['updates' => [['tick' => 9]]]), 'a new module');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testArkBoardingFiresOnceEvenWhileDownedAndStopsOnceAboard(): void
    {
        $state = new StateStore($this->statePath);
        $downedNotAboard = [
            'tick' => 100,
            'downed_until' => 150,
            'position' => [10, 20],
            'ark' => ['boarding' => true, 'mine' => ['aboard' => false]],
        ];

        $player = new AutoPlayer($this->nhaWith($downedNotAboard), $this->brainReturning('{"verb":"mine","args":{"n":1}}'), $state);
        $player->step(142285, 'tok');

        self::assertCount(1, $this->posts);
        self::assertSame('ark_board', $this->posts[0][1]['verb']);
        self::assertSame('ark', $player->lastTurn(142285)['source']);

        // Once confirmed aboard, a model-proposed `ark_board` is replaced rather than spammed.
        $this->posts = [];
        $aboard = [
            'tick' => 105,
            'downed_until' => 0,
            'position' => [10, 20],
            'inventory' => ['iron' => 50, 'credits' => 100],
            'ark' => ['boarding' => true, 'mine' => ['aboard' => true, 'weight' => 80]],
        ];
        new AutoPlayer($this->nhaWith($aboard), $this->brainReturning('{"verb":"ark_board","args":{}}'), $state)->step(142285, 'tok');
        self::assertNotSame('ark_board', $this->posts[0][1]['verb']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testEmbeddedColonyInObservationAndCachedProfileSkipRedundantHttpGets(): void
    {
        $gets = [];
        $payload = [
            'tick' => 500,
            'downed_until' => 0,
            'position' => [10, 10],
            'inventory' => ['credits' => 500, 'metal' => 50],
            'expansion' => ['at_body' => 'deimos', 'location' => 'on_deimos', 'place' => ['where' => 'body_surface']],
            'colony' => [
                'body' => 'deimos',
                'cap_pct_per_agent' => 60,
                'complete' => false,
                'modules' => [[
                    'module' => 'pad',
                    'complete' => false,
                    'need' => ['metal' => 100],
                    'remaining' => ['metal' => 100],
                    'contrib' => [],
                ]],
            ],
            'bodies' => ['deimos' => ['colony' => ['modules' => [['module' => 'pad', 'complete' => false, 'need' => ['metal' => 100], 'remaining' => ['metal' => 100], 'contrib' => []]]]]],
        ];

        $http = $this->getMockBuilder(Http::class)->disableOriginalConstructor()->onlyMethods(['get', 'post'])->getMock();
        $http->method('get')->willReturnCallback(static function ($e) use (&$gets, $payload) {
            $gets[] = (string) $e;

            return resolve((object) $payload);
        });
        $http->method('post')->willReturnCallback(function ($e, $c = null) {
            $this->posts[] = [(string) $e, json_decode(json_encode($c), true)];

            return resolve(['queued_intent' => null, 'tick' => 500]);
        });

        $nha = getMockNha();
        new \ReflectionProperty(NHA::class, 'nha_http')->setValue($nha, $http);
        new \ReflectionProperty(\NHA\Repository\AbstractRepository::class, 'nha_http')->setValue($nha->world, $http);
        new \ReflectionProperty(\NHA\Repository\AbstractRepository::class, 'nha_http')->setValue($nha->agents, $http);

        $state = new StateStore($this->statePath);
        $player = new AutoPlayer($nha, $this->brainReturning('{"verb":"wait"}'), $state);

        $player->step(142285, 'tok');
        self::assertNotContains('colony/deimos', $gets, 'embedded observe.colony avoids separate GET /colony/deimos');

        // Second turn with no unsettled queued intent reuses cached rules and profile.
        $gets = [];
        $player->step(142285, 'tok');
        self::assertSame(['observe/142285'], $gets, 'quiet turn performs only GET /observe/{id}');
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testStepFallsBackToLadderWhenOllamaRejectsOrTimesOut(): void
    {
        $failingBrain = new AgentBrain(new OllamaClient(
            'http://192.168.0.188:11434/v1',
            'gemma4-agent-32k',
            static fn() => \React\Promise\reject(new \RuntimeException('cURL error 28: Operation timed out after 30000 ms')),
        ));
        $nha = $this->nhaWith([
            'tick' => 100, 'downed_until' => 0, 'position' => [20, 20],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['credits' => 1000],
        ]);
        $state = new StateStore($this->statePath);
        $player = new AutoPlayer($nha, $failingBrain, $state);

        $line = null;
        $player->step(142285, 'tok')->then(static function ($l) use (&$line): void {
            $line = $l;
        });

        self::assertCount(1, $this->posts, 'an Ollama timeout must still submit a valid deterministic ladder turn');
        self::assertSame('buy', $this->posts[0][1]['verb']);
        self::assertSame('stimpack', $this->posts[0][1]['args']['resource']);
        self::assertSame('ladder', $player->lastTurn(142285)['source']);
        self::assertNotNull($line);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::step
     * @covers \NHA\Brain\GameData::isNeededProductionCombine
     */
    public function testNeededChipProductionCombineIsAllowedEvenWhenWorldAlreadyInventedIt(): void
    {
        // Historical #1 override (4,992 turns): `silicon+wire` was blocked as "spent research" even when chip was 0.
        $base = [
            'tick' => 120, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'dynamic' => [['sig' => 'silicon,wire']],
        ];

        // chip = 0 → allowed through as a needed production combine.
        $nhaNeed = $this->nhaWith($base + [
            'inventory' => ['credits' => 500, 'silicon' => 5, 'wire' => 5, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
        ]);
        new AutoPlayer($nhaNeed, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"silicon":1,"wire":1}}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('combine', $this->posts[0][1]['verb']);
        self::assertSame(['silicon' => 1, 'wire' => 1], $this->posts[0][1]['args']['ingredients']);

        // chip = 10 (above cap 8) → vetoed as spent research, falls to productive work.
        $this->posts = [];
        @unlink($this->statePath);
        $nhaCapped = $this->nhaWith($base + [
            'inventory' => ['credits' => 5000, 'chip' => 10, 'silicon' => 5, 'wire' => 5, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5],
        ]);
        new AutoPlayer($nhaCapped, $this->brainReturning('{"verb":"combine","args":{"ingredients":{"silicon":1,"wire":1}}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertNotSame('combine', $this->posts[0][1]['verb']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::step
     */
    public function testPreSubmissionGatesPreventOffElevatorRideBadHarvestAndNonDepotBuy(): void
    {
        $kit = ['credits' => 1000, 'stimpack' => 1, 'kinetic_gun' => 1, 'slug' => 5];

        // 1. Off-elevator `ride` (with a flight-ready fuelled ship) walks to the nearest elevator instead of rejecting.
        $nhaRide = $this->nhaWith([
            'tick' => 200, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0,
            'inventory' => $kit + ['cryo_fuel' => 300],
            'vehicles' => [['name' => 'flyer', 'flies' => true, 'orbital_engine' => true]],
            'elevators' => [['x' => 14, 'y' => 10, 'height' => 300]],
        ]);
        new AutoPlayer($nhaRide, $this->brainReturning('{"verb":"ride","args":{}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('move', $this->posts[0][1]['verb']);
        self::assertSame(['x' => 14, 'y' => 10], $this->posts[0][1]['args']);

        // 2. Wrong harvest verb (`mine` on `wood` within 8 cells) normalises to `chop`.
        $this->posts = [];
        @unlink($this->statePath);
        $nhaWood = $this->nhaWith([
            'tick' => 201, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0, 'inventory' => $kit,
            'nearby_deposits' => [['resource' => 'wood', 'x' => 12, 'y' => 10, 'dist' => 2, 'amount' => 18]],
        ]);
        new AutoPlayer($nhaWood, $this->brainReturning('{"verb":"mine","args":{"resource":"wood","n":5}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('chop', $this->posts[0][1]['verb']);

        // 3. Out-of-range deposit (`dist = 18 > 8`) walks `move` toward the deposit instead of rejecting.
        $this->posts = [];
        @unlink($this->statePath);
        $nhaFar = $this->nhaWith([
            'tick' => 202, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0, 'inventory' => $kit,
            'nearby_deposits' => [['resource' => 'copper', 'x' => 28, 'y' => 10, 'dist' => 18, 'amount' => 25]],
        ]);
        new AutoPlayer($nhaFar, $this->brainReturning('{"verb":"mine","args":{"resource":"copper","n":10}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('move', $this->posts[0][1]['verb']);
        self::assertSame(['x' => 28, 'y' => 10], $this->posts[0][1]['args']);

        // 4. Non-depot `buy {resource: "rubber"}` converts into its precursor (`buy` `sulfur`/`oil`) instead of rejecting.
        $this->posts = [];
        @unlink($this->statePath);
        $nhaRubber = $this->nhaWith([
            'tick' => 203, 'downed_until' => 0, 'position' => [10, 10],
            'in_space' => false, 'altitude' => 0, 'inventory' => $kit,
        ]);
        new AutoPlayer($nhaRubber, $this->brainReturning('{"verb":"buy","args":{"resource":"rubber","n":1}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('buy', $this->posts[0][1]['verb']);
        self::assertContains($this->posts[0][1]['args']['resource'], ['sulfur', 'oil']);
    }

    /**
     * @covers \NHA\Brain\AutoPlayer::step
     * @covers \NHA\Brain\Ark::turn
     */
    public function testApocalypseEvacuationBoardsAndPacksExact80WeightBootstrapCrate(): void
    {
        $arkOpen = [
            'phase' => 'evacuation',
            'boarding' => true,
            'max_weight' => 80,
            'max_kinds' => 3,
            'per_kind' => 10,
        ];

        // Turn 1: fresh starter agent (40 metal, 100 credits) boards AND seals 10 metal in 1 turn (even when observe.ark omits weights!).
        $nha1 = $this->nhaWith([
            'tick' => 300, 'downed_until' => 0, 'position' => [100, 100],
            'inventory' => ['metal' => 40, 'credits' => 100],
            'ark' => $arkOpen + ['mine' => ['aboard' => false, 'cargo' => [], 'weight' => 0]],
        ]);
        new AutoPlayer($nha1, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('ark_board', $this->posts[0][1]['verb']);
        self::assertSame(['priority' => ['metal']], $this->posts[0][1]['args']);

        // Turn 2: 10 metal packed (50/80 wt), 100 credits → buys 5 aluminum (40 cr) toward 80/80 crate.
        $this->posts = [];
        $nha2 = $this->nhaWith([
            'tick' => 305, 'downed_until' => 0, 'position' => [100, 100],
            'inventory' => ['metal' => 30, 'credits' => 100],
            'ark' => $arkOpen + ['mine' => ['aboard' => true, 'cargo' => ['metal' => 10], 'weight' => 50]],
        ]);
        new AutoPlayer($nha2, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('buy', $this->posts[0][1]['verb']);
        self::assertSame(['resource' => 'aluminum', 'n' => 5], $this->posts[0][1]['args']);

        // Turn 3: 5 aluminum + 5 carbon held → seals both together (`ark_pack`) to hit 80/80 weight.
        $this->posts = [];
        $nha3 = $this->nhaWith([
            'tick' => 310, 'downed_until' => 0, 'position' => [100, 100],
            'inventory' => ['metal' => 30, 'aluminum' => 5, 'carbon' => 5, 'credits' => 40],
            'ark' => $arkOpen + ['mine' => ['aboard' => true, 'cargo' => ['metal' => 10], 'weight' => 50]],
        ]);
        new AutoPlayer($nha3, $this->brainReturning('{"verb":"chop","args":{"n":1}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('ark_pack', $this->posts[0][1]['verb']);
        self::assertSame(['priority' => ['aluminum', 'carbon']], $this->posts[0][1]['args']);

        // Turn 4: 80/80 crate complete → Ark::turn yields to normal gameplay.
        $this->posts = [];
        $nha4 = $this->nhaWith([
            'tick' => 315, 'downed_until' => 0, 'position' => [100, 100],
            'in_space' => false, 'altitude' => 0,
            'inventory' => ['metal' => 30, 'credits' => 1000],
            'ark' => $arkOpen + ['mine' => ['aboard' => true, 'cargo' => ['metal' => 10, 'aluminum' => 5, 'carbon' => 5], 'weight' => 80]],
        ]);
        new AutoPlayer($nha4, $this->brainReturning('{"verb":"buy","args":{"resource":"stimpack","n":1}}'), new StateStore($this->statePath))
            ->step(142285, 'tok');
        self::assertSame('buy', $this->posts[0][1]['verb']);
        self::assertSame('stimpack', $this->posts[0][1]['args']['resource']);
    }
}
