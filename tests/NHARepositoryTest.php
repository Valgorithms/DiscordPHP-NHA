<?php

declare(strict_types=1);

use NHA\NHA;
use NHA\Http\Http;
use NHA\Http\Endpoint;

use function React\Promise\resolve;

class NHARepositoryTest extends NHAUnitTestCase
{
    protected function getNha(): NHA
    {
        return getMockNha();
    }

    /**
     * Replaces the NHA transport with a resolved fixture response.
     *
     * @param mixed       $response
     * @param string|null $route    When given, the route the request must go to.
     */
    private function withHttpResponse($response, ?string $route = null): NHA
    {
        $http = $this->getMockBuilder(Http::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $http->expects($this->once())
            ->method('get')
            ->willReturnCallback(function ($endpoint) use ($response, $route) {
                $this->assertTrue(
                    is_string($endpoint) || $endpoint instanceof Endpoint,
                    'Repository requests must use a route string or a bound endpoint.',
                );
                if ($route !== null) {
                    $this->assertSame($route, (string) $endpoint);
                }

                return resolve($response);
            });

        $nha = $this->getNha();
        $property = new \ReflectionProperty(NHA::class, 'nha_http');
        $property->setValue($nha, $http);

        return $nha;
    }

    /**
     * @covers \NHA\Repository\HistoryRepository
     * @covers \NHA\Repository\AbstractRepositoryTrait
     */
    public function testLogCanFilterOneAgentWithoutLosingThePagingCursor(): void
    {
        $nha = $this->withHttpResponse(['rows' => [], 'has_more' => false], 'log?limit=10&kind=intent&before=200&after=100&before_id=50&agent=42');
        $resolved = null;
        $nha->history->getLog(10, 'intent', 200, 100, 50, 42)->then(function ($log) use (&$resolved) {
            $resolved = $log;
        });

        $this->assertInstanceOf(\NHA\Parts\Log::class, $resolved);
    }

    public function testLogStillDefaultsToAllAgents(): void
    {
        $nha = $this->withHttpResponse(['rows' => []], 'log?limit=60');
        $resolved = null;
        $nha->history->getLog()->then(function ($log) use (&$resolved) {
            $resolved = $log;
        });

        $this->assertInstanceOf(\NHA\Parts\Log::class, $resolved);
    }

    /** @dataProvider observationTokens */
    public function testObservationCredentialsUseHeadersOnly(string $ambient, string $explicit, array $headers): void
    {
        $http = $this->getMockBuilder(Http::class)->disableOriginalConstructor()->onlyMethods(['get'])->getMock();
        $http->expects($this->once())->method('get')->with(
            $this->callback(fn($endpoint) => (string) $endpoint === 'observe/42'),
            null,
            $headers,
        )->willReturn(resolve([]));
        $nha = $this->getNha();
        new \ReflectionProperty(NHA::class, 'nha_http')->setValue($nha, $http);
        $nha->setAgentToken($ambient);

        $nha->observe(42, $explicit);
    }

    public static function observationTokens(): array
    {
        return [
            'public observation' => ['', '', []],
            'configured identity' => ['ambient-fixture', '', ['X-Agent-Token' => 'ambient-fixture']],
            'explicit identity wins' => ['ambient-fixture', 'explicit-fixture', ['X-Agent-Token' => 'explicit-fixture']],
        ];
    }

    /**
     * @covers \NHA\Repository\WorldRepository
     * @covers \NHA\Repository\AbstractRepositoryTrait
     */
    public function testGetWorld()
    {
        $nha = $this->withHttpResponse([
            'tick' => 1,
            'tick_seconds' => 5,
            'entities' => [],
            'last_state_hash' => 'test-state',
            'visitors' => 0,
        ]);

        $world = null;
        $nha->world->getWorld()->then(function ($resolvedWorld) use (&$world) {
            $world = $resolvedWorld;
        });

        $this->assertInstanceOf(\NHA\Parts\World::class, $world);
    }

    /**
     * `/vault` has no schema, so the board resolves as the server sent it.
     *
     * @covers \NHA\Repository\WorldRepository
     */
    public function testGetVaultResolvesTheRawBoard()
    {
        $board = [
            'exists' => true,
            'open' => true,
            'where' => 'titan',
            'symbols_in_seal' => 6,
            'obelisks' => [['position' => 1, 'place' => 'earth', 'x' => 59, 'y' => 47]],
            'read_by' => ['1' => ['Barbarian']],
            'opened_by' => 'v2bot-flint',
            'opened_tick' => 1748900,
        ];
        $nha = $this->withHttpResponse($board, 'vault');

        $vault = null;
        $nha->world->getVault()->then(function ($resolved) use (&$vault) {
            $vault = $resolved;
        });

        $this->assertSame($board, $vault);
    }

    /**
     * @covers \NHA\Repository\MetaRepository
     */
    public function testGetTreasuryResolvesTheRawBoard()
    {
        $board = ['credits' => 9450, 'guild_fee' => 50, 'guild_filings_kept' => 640, 'guild_filings_refunded' => 160];
        $nha = $this->withHttpResponse($board, 'treasury');

        $treasury = null;
        $nha->meta->getTreasury()->then(function ($resolved) use (&$treasury) {
            $treasury = $resolved;
        });

        $this->assertSame($board, $treasury);
    }

    /**
     * @covers \NHA\Repository\MetaRepository
     */
    public function testGetArkResolvesTheRawBoard(): void
    {
        $board = ['event' => 'apocalypse-1', 'phase' => 'evacuation', 'boarding' => true, 'rescued' => 26];
        $nha = $this->withHttpResponse($board, 'ark');

        $ark = null;
        $nha->meta->getArk()->then(function ($resolved) use (&$ark): void {
            $ark = $resolved;
        });

        $this->assertSame($board, $ark);
    }

    /**
     * @covers \NHA\Repository\HistoryRepository
     */
    public function testGetArenaBindsEndpointObject(): void
    {
        $http = $this->getMockBuilder(Http::class)->disableOriginalConstructor()->onlyMethods(['get'])->getMock();
        $http->expects($this->once())->method('get')->with(
            $this->callback(static fn($endpoint): bool => $endpoint instanceof Endpoint && (string) $endpoint === 'arena'),
        )->willReturn(resolve(['bouts' => []]));

        $nha = $this->getNha();
        new \ReflectionProperty(NHA::class, 'nha_http')->setValue($nha, $http);

        $arena = null;
        $nha->history->getArena()->then(static function ($resolved) use (&$arena): void {
            $arena = $resolved;
        });

        $this->assertSame(['bouts' => []], $arena);
    }

    /**
     * @covers \NHA\Repository\EconomyRepository
     */
    public function testGetMarketOmitsZeroLimitQueryParameter(): void
    {
        $nha = $this->withHttpResponse(['orders' => [], 'total' => 0, 'truncated' => false], 'market?resource=crystal');

        $market = null;
        $nha->economy->getMarket(0, 'crystal')->then(static function ($resolved) use (&$market): void {
            $market = $resolved;
        });

        $this->assertInstanceOf(\NHA\Parts\Market::class, $market);
    }

    /**
     * @covers \NHA\NHA
     */
    public function testHeadlessConnectDiscordFalseSkipsDiscordNetworkCalls(): void
    {
        $nha = new NHA([
            'token' => '',
            'nha_token' => 'fixture-tok',
            'connect_discord' => false,
            'logger' => new \Psr\Log\NullLogger(),
        ]);

        $this->assertSame('fixture-tok', $nha->getAgentToken());
        $this->assertInstanceOf(\NHA\Client::class, $nha->getClient());

        $err = null;
        $nha->getHttpClient()->get('users/@me')->then(null, static function (\Throwable $e) use (&$err): void {
            $err = $e;
        });
        $this->assertInstanceOf(\LogicException::class, $err);
    }

    /**
     * @covers \NHA\Repository\DepositsRepository
     * @covers \NHA\Repository\AbstractRepositoryTrait
     */
    public function testGetDeposits()
    {
        $nha = $this->withHttpResponse((object) [
            'deposits' => [
                (object) [
                    'id' => 'deposit-1',
                    'resource' => 'metal',
                    'amount' => 10,
                    'x' => 1,
                    'y' => 1,
                    'dist' => 0,
                ],
            ],
        ]);

        $deposits = null;
        $nha->deposits->getDeposits(['x' => 1, 'y' => 1])->then(function ($resolvedDeposits) use (&$deposits) {
            $deposits = $resolvedDeposits;
        });

        $this->assertIsArray($deposits);
        $this->assertCount(1, $deposits);
        $this->assertInstanceOf(\NHA\Parts\Deposits::class, $deposits[0]);
    }

    /**
     * @covers \NHA\NHA
     * @covers \NHA\StateStore
     */
    public function testObserveWritesPositionThroughToAttachedStateStore()
    {
        $nha = $this->withHttpResponse(['position' => [30, 118], 'tick' => 1099632, 'hp' => 100]);

        $path = sys_get_temp_dir() . '/nha-observe-' . uniqid() . '/state.json';
        $store = new \NHA\StateStore($path);
        $nha->setStateStore($store);
        $this->assertSame($store, $nha->getStateStore());

        $nha->observe(142287);

        $this->assertSame(['x' => 30, 'y' => 118, 'updated_at' => $store->getAgentPosition(142287)['updated_at'], 'tick' => 1099632], $store->getAgentPosition(142287));
        $this->assertSame(30, new \NHA\StateStore($path)->getAgentPosition(142287)['x'], 'persisted to disk');

        @unlink($path);
        @rmdir(dirname($path));
    }

    /**
     * @covers \NHA\NHA
     */
    public function testObserveWithoutStateStoreDoesNotError()
    {
        $nha = $this->withHttpResponse(['position' => [1, 2]]);

        $observation = null;
        $nha->observe(1)->then(function ($obs) use (&$observation) {
            $observation = $obs;
        });

        $this->assertInstanceOf(\NHA\Parts\AgentObservation::class, $observation);
        $this->assertSame(['x' => 1, 'y' => 2], $observation->getPosition());
        $this->assertSame($observation, $nha->getCachedObservation(1));
    }
}
