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

namespace NHA\State;

/**
 * {@see \NHA\StateStore} slice: durable `combine` bookkeeping so
 * {@see \NHA\Brain\AutoPlayer} never re-submits a set that mints nothing —
 * every set tried this session (capped, deduped), and the confirmed-dead
 * subset the Inventors' Guild has rejected. Both survive a restart: a restart
 * is not a fresh invention budget.
 *
 * Relies on the host's `array $data` and `save()`.
 *
 * @since 3.1.32
 */
trait CombineMemoryTrait
{
    /** Cap on the "every set tried" list per agent. */
    private const TRIED_COMBINES_CAP = 2000;

    /** Cap on the confirmed-dead list per agent. */
    private const DEAD_COMBINES_CAP = 5000;

    /**
     * Per-agent O(1) lookup tables (`agent_id => [sig => true]`), rebuilt lazily
     * from `$this->data` and invalidated whenever `$this->data` is reloaded from disk.
     *
     * @var array<string, array<string, true>>
     */
    private array $triedIndex = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $deadIndex = [];

    /** Clears in-memory signature indexes when `$this->data` is reloaded from disk. */
    protected function resetCombineIndexes(): void
    {
        $this->triedIndex = [];
        $this->deadIndex = [];
    }

    /**
     * Records that a `combine` set — identified by its sorted `"a+b"` signature —
     * has been submitted for this agent, so {@see \NHA\Brain\AutoPlayer} can
     * refuse to resubmit it (the world mints nothing for a repeat). Kept as a
     * capped, de-duplicated list that also survives a restart.
     *
     * @since 3.1.6
     */
    public function recordCombineSignature(int $agent_id, string $signature): void
    {
        $signature = trim($signature);
        if ($signature === '') {
            return;
        }

        $key = (string) $agent_id;
        if (! isset($this->triedIndex[$key])) {
            $sigs = array_values(array_filter(
                (array) ($this->data['agent_combine_sigs'][$key] ?? []),
                'is_string',
            ));
            $this->data['agent_combine_sigs'][$key] = $sigs;
            $this->triedIndex[$key] = array_fill_keys($sigs, true);
        }

        if (isset($this->triedIndex[$key][$signature])) {
            return;
        }

        $this->data['agent_combine_sigs'][$key][] = $signature;
        $this->triedIndex[$key][$signature] = true;

        while (count($this->data['agent_combine_sigs'][$key]) > self::TRIED_COMBINES_CAP) {
            $dropped = array_shift($this->data['agent_combine_sigs'][$key]);
            if (is_string($dropped)) {
                unset($this->triedIndex[$key][$dropped]);
            }
        }

        $this->save();
    }

    /**
     * Records a `combine` set the world has PROVEN cannot make anything — the
     * Inventors' Guild rejected the submission. Unlike {@see recordCombineSignature()}
     * (every set the agent tried), this is the confirmed-dead subset: it is never
     * worth another intent, ever, so {@see \NHA\Brain\AutoPlayer} treats it like a
     * world-known recipe and never lets it through — not even a production recipe.
     *
     * @since 3.1.11
     */
    public function recordDeadCombine(int $agent_id, string $signature): void
    {
        $signature = trim($signature);
        if ($signature === '') {
            return;
        }

        $key = (string) $agent_id;
        if (! isset($this->deadIndex[$key])) {
            $sigs = array_values(array_filter(
                (array) ($this->data['agent_dead_combines'][$key] ?? []),
                'is_string',
            ));
            $this->data['agent_dead_combines'][$key] = $sigs;
            $this->deadIndex[$key] = array_fill_keys($sigs, true);
        }

        if (isset($this->deadIndex[$key][$signature])) {
            return;
        }

        $this->data['agent_dead_combines'][$key][] = $signature;
        $this->deadIndex[$key][$signature] = true;

        while (count($this->data['agent_dead_combines'][$key]) > self::DEAD_COMBINES_CAP) {
            $dropped = array_shift($this->data['agent_dead_combines'][$key]);
            if (is_string($dropped)) {
                unset($this->deadIndex[$key][$dropped]);
            }
        }

        $this->save();
    }

    /**
     * Every `combine` signature this agent has already submitted, oldest first.
     *
     * @return list<string>
     *
     * @since 3.1.6
     */
    public function getTriedCombineSignatures(int $agent_id): array
    {
        return array_values(array_filter(
            (array) ($this->data['agent_combine_sigs'][(string) $agent_id] ?? []),
            'is_string',
        ));
    }

    /**
     * Every `combine` signature the Guild has rejected for this agent — sets
     * proven to make nothing. Oldest first.
     *
     * @return list<string>
     *
     * @since 3.1.11
     */
    public function getDeadCombines(int $agent_id): array
    {
        return array_values(array_filter(
            (array) ($this->data['agent_dead_combines'][(string) $agent_id] ?? []),
            'is_string',
        ));
    }
}
