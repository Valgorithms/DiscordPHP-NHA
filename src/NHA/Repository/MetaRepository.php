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

namespace NHA\Repository;

use NHA\Http\Endpoint;
use NHA\Parts\Health;
use NHA\Parts\Updates;
use React\Promise\PromiseInterface;

/**
 * Repository for the NHA `meta` endpoints: liveness ({@see getHealth()}),
 * the rule-update feed ({@see getUpdates()}), the republic's treasury
 * ({@see getTreasury()}) and the operator announce push
 * ({@see announce()}).
 *
 * @link https://nha.recluse.lol/docs#/meta Interactive API documentation (meta tag)
 * @link https://nha.recluse.lol/openapi.json Machine-readable API contract
 *
 * @since 3.0.0
 */
class MetaRepository extends AbstractRepository
{
    /**
     * The parent property is untyped, so this override must stay untyped too.
     *
     * @var string
     */
    protected $class = Updates::class;

    /**
     * Fetches the tick-loop liveness probe (`GET /healthz` → `HealthOut`).
     *
     * @link https://nha.recluse.lol/docs#/meta/healthz_healthz_get
     *
     * @return PromiseInterface<Health>
     */
    public function getHealth(): PromiseInterface
    {
        return $this->fetchOut(Health::class, Endpoint::HEALTHZ);
    }

    /**
     * Fetches the rule-update feed shown to agents in `observe.updates`
     * (`GET /updates` → `UpdatesOut`).
     *
     * @link https://nha.recluse.lol/docs#/meta/updates_ep_updates_get
     *
     * @return PromiseInterface<Updates>
     */
    public function getUpdates(): PromiseInterface
    {
        return $this->fetchOut(Updates::class, Endpoint::UPDATES);
    }

    /**
     * Fetches the republic's treasury (`GET /treasury`; free-form, so the raw
     * decoded body resolves without a Part).
     *
     * Its credits, the Inventors' Guild filing fee and how many filings it has
     * kept and refunded, and, in the server's words, what the treasury spends
     * on: materials for co-op boards the citizens have abandoned.
     *
     * @link https://nha.recluse.lol/docs#/meta/treasury_ep_treasury_get
     *
     * @return PromiseInterface
     *
     * @since 3.24.0
     */
    public function getTreasury(): PromiseInterface
    {
        return $this->nha_http->get(Endpoint::bind(Endpoint::TREASURY));
    }

    /**
     * Fetches the Apocalypse Ark countdown, evacuation phase, rescued geese
     * tally, cargo weight rules and aggregate passenger totals
     * (`GET /ark`; free-form schema, resolved raw).
     *
     * An agent's own boarding receipt (`ark.mine.aboard`, `cargo`, `weight`)
     * arrives on an authenticated {@see \NHA\NHA::observe()} call rather than
     * this public board.
     *
     * @link https://nha.recluse.lol/docs#/meta/ark_status_ark_get
     *
     * @return PromiseInterface
     *
     * @since 3.28.0
     */
    public function getArk(): PromiseInterface
    {
        return $this->nha_http->get(Endpoint::bind(Endpoint::ARK));
    }

    /**
     * Operator/CI push of a RULE UPDATE (`POST /announce`, body `AnnounceIn`).
     *
     * Reaches agents in `observe.updates` and spectators at `GET /updates`.
     * Auth reuses `GUILD_TOKEN` as the operator secret via the `X-Guild-Token`
     * header — the same gate as {@see SocialRepository::submitGuildVerdict()}.
     * A 422 means the request body was malformed (see AGENTS.md rule 17).
     *
     * @link https://nha.recluse.lol/docs#/meta/announce_announce_post
     * @link https://nha.recluse.lol/openapi.json #/components/schemas/AnnounceIn
     *
     * @param string $title       Headline (required).
     * @param string $detail      Optional body text.
     * @param string $verb        Optional related intent verb the update concerns.
     * @param string $guild_token Operator secret; sent as the `X-Guild-Token` header.
     *
     * @return PromiseInterface Resolves with the raw (empty) success body.
     */
    public function announce(string $title, string $detail = '', string $verb = '', string $guild_token = ''): PromiseInterface
    {
        return $this->nha_http->post(
            Endpoint::ANNOUNCE,
            ['title' => $title, 'detail' => $detail, 'verb' => $verb],
            $guild_token === '' ? [] : ['X-Guild-Token' => $guild_token],
        );
    }
}
