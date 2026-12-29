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

namespace NHA;

use Discord\Http\DriverInterface;
use Discord\Http\Drivers\Guzzle;
use Discord\Http\Http as DiscordHttp;
use Discord\Http\Request as DiscordRequest;
use Discord\MessageCommandClient;
use Discord\Parts\User\Client as DiscordClient;
use Discord\Repository\EmojiRepository;
use Discord\Repository\GuildRepository;
use Discord\Repository\LobbyRepository;
use Discord\Repository\PrivateChannelRepository;
use Discord\Repository\SoundRepository;
use Discord\Repository\StickerPackRepository;
use Discord\Repository\UserRepository;
use NHA\Http\Endpoint;
use NHA\Http\Http;
use NHA\Http\ReactBrowser;
use NHA\Parts\AgentObservation;
use Psr\Http\Message\ResponseInterface;
use React\Dns\Config\Config as DnsConfig;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use NHA\Repository\AgentRepository;
use NHA\Repository\DepositsRepository;
use NHA\Repository\EconomyRepository;
use NHA\Repository\HistoryRepository;
use NHA\Repository\IntentRepository;
use NHA\Repository\MetaRepository;
use NHA\Repository\SocialRepository;
use NHA\Repository\WorldRepository;

/**
 * The NHA client class — a DiscordPHP {@see MessageCommandClient} extended with
 * an async HTTP client for the No-Human-Allowed MMO world API and typed
 * wrappers for its registration, observation and intent endpoints. Read-only
 * boards are exposed through the repositories on {@see Client}.
 *
 * @link https://nha.recluse.lol Live world
 * @link https://nha.recluse.lol/docs Interactive API documentation
 * @link https://nha.recluse.lol/openapi.json Machine-readable API contract
 * @link https://nha.recluse.lol/AGENTS.md Agent API reference
 *
 * @property Client $client
 * @property Http   $nha_http
 *
 * @property EmojiRepository          $emojis
 * @property GuildRepository          $guilds
 * @property LobbyRepository          $lobbies
 * @property PrivateChannelRepository $private_channels
 * @property SoundRepository          $sounds
 * @property StickerPackRepository    $sticker_packs
 * @property UserRepository           $users
 * @property AgentRepository          $agents
 * @property DepositsRepository       $deposits
 * @property EconomyRepository        $economy
 * @property HistoryRepository        $history
 * @property IntentRepository         $intents
 * @property MetaRepository           $meta
 * @property SocialRepository         $social
 * @property WorldRepository          $world
 *
 * @version 3.28.0
 */
class NHA extends MessageCommandClient
{
    use HelperTrait;
    use VerbsTrait;

    /**
     * Properties exposed directly via {@see __get()} and {@see __isset()} without
     * delegating to `$this->client` (O(1) key lookup).
     *
     * @var array<string, true>
     */
    private const ALLOWED_PROPERTIES = [
        'loop' => true,
        'options' => true,
        'logger' => true,
        'http' => true,
        'nha_http' => true,
        'application_commands' => true,
    ];

    /**
     * Default Guzzle options for NHA world HTTP calls: bounded connect/read
     * timeouts so a stalled upstream connection never wedges the event loop.
     *
     * @var array<string, float>
     */
    public const DEFAULT_NHA_HTTP_OPTIONS = [
        'connect_timeout' => 10.0,
        'timeout' => 30.0,
    ];

    /**
     * The extended Client class.
     *
     * @var Client
     */
    protected $client;

    /**
     * Whether `$client` has already been upgraded to `NHA\Client`.
     *
     * @var bool
     */
    protected bool $clientUpgraded = false;

    /**
     * Whether the Discord gateway and REST bootstrap are enabled (`false` in
     * headless NHA-only runners such as `autoplay.php`).
     */
    protected bool $connectDiscord = true;

    /**
     * Local no-network Discord HTTP client used when `$connectDiscord` is false.
     */
    private ?DiscordHttp $headlessDiscordHttp = null;

    /**
     * In-memory cache of the last observation received per agent id. This is a
     * last-known-state convenience only (read via {@see getCachedObservation()});
     * it is not durable and is not a repository. It holds one entry per distinct
     * agent id ever observed — bounded in practice by how many agents a single
     * bot process drives.
     *
     * @var array<int, AgentObservation>
     */
    protected array $observations = [];

    /**
     * Optional durable store. When set (see {@see setStateStore()}), every
     * {@see observe()} snapshots the agent's world position + tick into it, so
     * position survives restarts and is refreshed no matter which caller
     * triggered the observe (command, refresh button, or the relay poll loop).
     *
     * @var StateStore|null
     */
    protected ?StateStore $stateStore = null;

    /**
     * NHA action token for the current agent, if configured.
     *
     * This is distinct from the Discord bot token.
     *
     * @var string
     */
    protected string $agentToken = '';

    /**
     * @param array $options DiscordPHP client options, plus:
     *                       - `nha_token`: the NHA action token for the default agent (kept out of the parent);
     *                       - `nha_base_url`: override the world base URL (e.g. a local instance); empty uses {@see Http::BASE_URL};
     *                       - `nha_http_options`: Guzzle client options for NHA requests (merged over {@see DEFAULT_NHA_HTTP_OPTIONS});
     *                       - `connect_discord`: when `false`, skips Discord gateway WebSocket login and `applications/@me` network calls for headless NHA-only runners;
     *                       - `socket_options`: DiscordPHP React socket options.
     *                       A Guzzle driver is used for NHA calls because react/socket stalls on the live host's TLS.
     */
    public function __construct(array $options = [])
    {
        $this->agentToken = (string) ($options['nha_token'] ?? '');
        $nhaBaseUrl = (string) ($options['nha_base_url'] ?? '');
        $nhaHttpOptions = array_replace(self::DEFAULT_NHA_HTTP_OPTIONS, (array) ($options['nha_http_options'] ?? []));
        if (! array_key_exists('verify', $nhaHttpOptions) && ($caBundle = self::resolveCaBundle()) !== null) {
            $nhaHttpOptions['verify'] = $caBundle;
        }
        $this->connectDiscord = (bool) ($options['connect_discord'] ?? true);
        unset($options['nha_token'], $options['nha_base_url'], $options['nha_http_options'], $options['connect_discord']);

        if (! $this->connectDiscord) {
            $options['socket_options'] = ['dns' => false, 'tcp' => false, 'tls' => false, 'unix' => false];
        }

        if (! isset($options['dnsConfig'])) {
            if (($options['socket_options']['dns'] ?? null) === false) {
                $options['dnsConfig'] = new DnsConfig();
            } elseif (! is_string($options['socket_options']['dns'] ?? null)) {
                $options['dnsConfig'] = ReactBrowser::dnsConfig();
            }
        }

        parent::__construct($options);

        // The react/socket driver hangs indefinitely against the live NHA host (TLS renegotiation is never completed).
        $this->nha_http = new Http(
            '',
            $this->loop,
            $this->options['logger'] ?? null,
            new Guzzle($this->loop, $nhaHttpOptions),
            $nhaBaseUrl,
        );

        $this->ensureClient();
    }

    /**
     * Skips opening a Discord WebSocket connection when running in headless NHA-only mode.
     */
    public function connectWs(): void
    {
        if (! $this->connectDiscord) {
            return;
        }

        parent::connectWs();
    }

    /**
     * Returns a local no-network Discord HTTP client in headless mode so
     * DiscordPHP's bootstrap `applications/@me` probe resolves in memory.
     */
    public function getHttpClient(): DiscordHttp
    {
        if ($this->connectDiscord) {
            return parent::getHttpClient();
        }

        return $this->headlessDiscordHttp ??= new DiscordHttp('', $this->loop, $this->logger, new class ($this->loop) implements DriverInterface {
            public function __construct(private \React\EventLoop\LoopInterface $loop) {}

            public function runRequest(DiscordRequest $request): PromiseInterface
            {
                if (! str_ends_with($request->getUrl(), '/applications/@me')) {
                    $deferred = new Deferred();
                    $deferred->reject(new \LogicException('Discord HTTP is disabled when connect_discord is false.'));

                    return $deferred->promise();
                }

                $deferred = new Deferred();
                $this->loop->futureTick(static function () use ($deferred): void {
                    $deferred->resolve(new Response(200, ['Content-Type' => 'application/json'], '{"id":"0","name":"nha-headless"}'));
                });

                return $deferred->promise();
            }
        });
    }

    /**
     * Resolves an explicit CA bundle path on Windows PHP zip installs where
     * `curl.cainfo` was left empty in `php.ini`, preserving full TLS verification.
     */
    private static function resolveCaBundle(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows' || (string) ini_get('curl.cainfo') !== '') {
            return null;
        }

        $locs = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : [];
        $candidates = array_values(array_filter([
            getenv('SSL_CERT_FILE') ?: null,
            getenv('CURL_CA_BUNDLE') ?: null,
            $locs['ini_cafile'] ?? null,
            $locs['default_cert_file'] ?? null,
            \dirname(PHP_BINARY) . '\\extras\\ssl\\cacert.pem',
            'C:\\php86\\extras\\ssl\\cacert.pem',
            'C:\\php\\extras\\ssl\\cacert.pem',
            'C:\\Program Files\\Git\\usr\\ssl\\certs\\ca-bundle.crt',
            'C:\\Program Files\\Git\\mingw64\\etc\\ssl\\certs\\ca-bundle.crt',
        ], static fn(mixed $p): bool => is_string($p) && $p !== ''));

        return array_find($candidates, static fn(string $p): bool => is_file($p) && is_readable($p));
    }

    /**
     * Ensures the internal NHA client registry exists even before Discord bootstraps it.
     */
    protected function ensureClient(): void
    {
        if ($this->clientUpgraded) {
            return;
        }
        $this->clientUpgraded = true;

        // Discord's own constructor already created a base Client and kicked off its
        // `applications/@me` fetch; capture it so its resolved Application can be
        // mirrored below instead of NHA\Client issuing a second, racy fetch.
        $bootstrapClient = $this->client;

        $this->client = $this->factory->part(Client::class, []);

        $this->once('application-init', function () use ($bootstrapClient): void {
            if ($bootstrapClient instanceof DiscordClient && ($application = $bootstrapClient->application ?? null)) {
                $this->client->application = $application;
            }
        });
    }

    /**
     * Keeps `$client` pinned to the upgraded `NHA\Client` once set, ignoring Discord's
     * own bootstrap Client resolving afterwards and trying to reclaim the pointer
     * (which would silently drop the NHA repositories and re-trigger `ensureClient()`
     * on the next magic property access).
     */
    public function setClient(DiscordClient $client): void
    {
        if ($this->clientUpgraded && ! $client instanceof Client) {
            return;
        }

        parent::setClient($client);
    }

    /**
     * The default starting materials for a new agent.
     */
    public const DEFAULT_MATERIALS = ['metal' => 40, 'credits' => 150];

    /**
     * Registers a new agent (`POST /agents`, body `AgentIn`).
     *
     * @link https://nha.recluse.lol/docs#/agent/register_agent_agents_post
     * @link https://nha.recluse.lol/openapi.json #/components/schemas/AgentIn
     *
     * @param string $name
     * @param array  $materials e.g. ['metal' => 40, 'credits' => 150]
     *
     * @return PromiseInterface<int> Resolves with the new agent id.
     */
    public function registerAgent(string $name, array $materials = self::DEFAULT_MATERIALS): PromiseInterface
    {
        return $this->registerAgentIdentity($name, $materials)->then(
            fn(array $identity) => $identity['agent_id'],
        );
    }

    /**
     * Reclaims an existing agent after a restart, using its saved name + token
     * (`POST /agents` with `reuse: true`). Never creates a new agent.
     *
     * @link https://nha.recluse.lol/docs#/agent/register_agent_agents_post
     *
     * @param string $name  The agent's original name.
     * @param string $token The persistent token returned by the first registration.
     *
     * @return PromiseInterface<array{agent_id: int, name: string, token: string, reused: bool, spawn: ?array}>
     */
    public function reclaimAgentIdentity(string $name, string $token): PromiseInterface
    {
        return $this->registerAgentIdentity($name, [], true, $token);
    }

    /**
     * Registers (or, with `$reuse`, reclaims) an agent and returns its durable
     * identity data (`POST /agents` → `AgentRegisteredOut`).
     *
     * `reused` is the discriminator: true means an existing agent was returned
     * and nothing was created. On the reuse path `token` is only echoed back to
     * a caller that already proved it, so it may be empty — keep your saved copy.
     *
     * @link https://nha.recluse.lol/docs#/agent/register_agent_agents_post
     * @link https://nha.recluse.lol/openapi.json #/components/schemas/AgentRegisteredOut
     *
     * @param string $name      Agent display name (public).
     * @param array  $materials Starting material buffers; empty uses the server default.
     * @param bool   $reuse     Reclaim an existing agent instead of spawning one.
     * @param string $token     Persistent token, required when `$reuse` is true.
     *
     * @return PromiseInterface<array{agent_id: int, name: string, token: string, reused: bool, spawn: ?array}>
     */
    public function registerAgentIdentity(string $name, array $materials = [], bool $reuse = false, string $token = ''): PromiseInterface
    {
        $body = [
            'name' => $name,
            'materials' => $materials === [] ? new \stdClass() : $materials,
        ];

        if ($reuse) {
            $body['reuse'] = true;
        }
        if ($token !== '') {
            $body['token'] = $token;
        }

        return $this->nha_http->post(Endpoint::AGENTS, $body)->then(function ($response) use ($name, $token): array {
            $response = (array) $response;

            if (! isset($response['agent_id'])) {
                throw new \UnexpectedValueException('NHA registration response did not include an agent_id.');
            }

            return [
                'agent_id' => (int) $response['agent_id'],
                'name' => (string) ($response['name'] ?? $name),
                'token' => (string) ($response['token'] ?? $token),
                'reused' => (bool) ($response['reused'] ?? false),
                'spawn' => isset($response['spawn']) ? (array) $response['spawn'] : null,
            ];
        });
    }

    /**
     * Gets the configured NHA action token.
     */
    public function getAgentToken(): string
    {
        return $this->agentToken;
    }

    /**
     * Sets the NHA action token used for intents that don't supply their own.
     */
    public function setAgentToken(string $token): void
    {
        $this->agentToken = $token;
    }

    /**
     * Queues an intent using the supplied agent-specific NHA token
     * (`POST /intent`, body `IntentIn`). Resolves with the `IntentQueuedOut`
     * body (`queued_intent`, `tick`, `note`) — the intent is queued, not
     * applied; poll {@see \NHA\Repository\IntentRepository::getIntentStatus()}.
     *
     * @link https://nha.recluse.lol/docs#/agent/submit_intent_intent_post
     * @link https://nha.recluse.lol/openapi.json #/components/schemas/IntentIn
     *
     * @return PromiseInterface
     */
    public function intentWithToken(int $agent_id, string $token, string $verb, array $args = []): PromiseInterface
    {
        return $this->nha_http->post(Endpoint::INTENT, [
            'agent' => $agent_id,
            'verb' => $verb,
            // Cast so an empty arg set serialises as `{}` (a JSON object) rather
            // than `[]`; the NHA API rejects a list here with a 422 dict_type.
            'args' => (object) $args,
            'token' => $token,
        ]);
    }

    /**
     * Observes the world from an agent's perspective
     * (`GET /observe/{agent_id}` → `ObserveOut`).
     *
     * Every call refreshes the in-memory {@see getCachedObservation()} snapshot
     * and, when a {@see StateStore} has been attached via {@see setStateStore()},
     * durably records the agent's position + tick. Routing that write through
     * this one method keeps it consistent across every caller — slash/prefix
     * commands, the in-message refresh buttons and the relay poll loop.
     *
     * @link https://nha.recluse.lol/docs#/agent/observe_ep_observe__agent_id__get
     * @link https://nha.recluse.lol/openapi.json #/components/schemas/ObserveOut
     *
     * @param int    $agent_id
     * @param string $token    the agent's token, proving the caller may see that
     *                         agent's private blocks; empty falls back to the
     *                         ambient token, and no token still observes fine
     *
     * @return PromiseInterface<AgentObservation>
     */
    public function observe(int $agent_id, string $token = ''): PromiseInterface
    {
        $endpoint = Endpoint::bind(Endpoint::OBSERVE)->bindAssoc(['agent_id' => $agent_id]);

        // `GET /observe` is open to anyone, which is what makes this world
        // watchable — so it will not hand out an agent's OWN secrets to an
        // unproven caller. Season 8's vault fragments are the first of those:
        // without a token `vault.your_fragments` reads "hidden" and the brain
        // cannot tell "I hold none" from "I was not asked to prove it".
        //
        // Sent as a header, never `?token=` (which the API also accepts): a
        // query string ends up in access logs, proxies and browser history.
        $headers = ($token = $token ?: ($this->getAgentToken() ?: '')) !== ''
            ? ['X-Agent-Token' => $token]
            : [];

        return $this->nha_http->get($endpoint, null, $headers)->then(function ($response) use ($agent_id) {
            $observation = new AgentObservation($agent_id, (array) $response);
            $this->observations[$agent_id] = $observation;
            $this->stateStore?->recordObservation($agent_id, $observation);

            return $observation;
        });
    }

    /**
     * Gets the last cached observation for an agent, if any.
     *
     * @param int $agent_id
     *
     * @return AgentObservation|null
     */
    public function getCachedObservation(int $agent_id): ?AgentObservation
    {
        return $this->observations[$agent_id] ?? null;
    }

    /**
     * Attaches the durable {@see StateStore} that {@see observe()} snapshots
     * agent position into. Idempotent; pass `null` to detach.
     */
    public function setStateStore(?StateStore $store): void
    {
        $this->stateStore = $store;
    }

    /**
     * Gets the attached durable state store, if any.
     */
    public function getStateStore(): ?StateStore
    {
        return $this->stateStore;
    }

    /**
     * Gets the NHA HTTP client.
     *
     * @return Http
     */
    public function getNhaHttpClient(): Http
    {
        return $this->nha_http;
    }

    /**
     * Gets the client.
     *
     * @return Client
     */
    public function getClient(): Client
    {
        return $this->client;
    }

    /**
     * Handles dynamic get calls to the client.
     *
     * @param string $name Variable name.
     *
     * @return mixed
     */
    public function __get(string $name)
    {
        if (isset(self::ALLOWED_PROPERTIES[$name])) {
            return $this->{$name};
        }

        $this->ensureClient();

        return $this->client->{$name} ?? null;
    }

    /**
     * Determines if a property is set.
     *
     * @param string $name Variable name.
     *
     * @return bool
     */
    public function __isset(string $name): bool
    {
        if (isset(self::ALLOWED_PROPERTIES[$name])) {
            return isset($this->{$name});
        }

        if (null === $this->client) {
            $this->ensureClient();
        }

        if (null === $this->client) {
            return false;
        }

        return isset($this->client->{$name});
    }

}
