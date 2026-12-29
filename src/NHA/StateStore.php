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

use NHA\State\AutoplayLeaseTrait;
use NHA\State\CapabilityLedgerTrait;
use NHA\State\CombineMemoryTrait;
use NHA\State\DecisionLogTrait;
use NHA\State\IdentityStateTrait;
use NHA\State\LoopStrategyStateTrait;
use NHA\State\PlanStateTrait;
use NHA\State\PositionStateTrait;
use NHA\State\SupplyRunStateTrait;

/**
 * Tiny JSON-file backed store for data that must survive a bot restart: the
 * default agent id + token, the per-Discord-user identity map, each agent's
 * last-known world position, the autoplay flag + driver lease, the brain's
 * decision log, its `combine` / loop-guard / stance memory, the strategist's
 * plan, and the registered slash-command signatures. Volatile per-tick world
 * state (market, scene, feed,
 * …) is deliberately NOT stored here — it is re-fetched live every time. Writes
 * are atomic (temp file + rename).
 *
 * The accessors are grouped into cohesive traits under {@see \NHA\State}; this
 * class is just the JSON file — load, the shared `$data` array, and the atomic
 * {@see save()} they all call. No NHA API schema backs it; it is local bot
 * state only. Attached to the client via {@see NHA::setStateStore()} so
 * {@see NHA::observe()} can snapshot position for every caller.
 *
 * @since 3.0.0
 */
class StateStore
{
    use AutoplayLeaseTrait;
    use CapabilityLedgerTrait;
    use CombineMemoryTrait;
    use DecisionLogTrait;
    use IdentityStateTrait;
    use LoopStrategyStateTrait;
    use PlanStateTrait;
    use PositionStateTrait;
    use SupplyRunStateTrait;

    protected array $data;

    /** Nesting depth of active {@see batch()} scopes. */
    private int $batchDepth = 0;

    /** Whether `$data` was mutated inside an active {@see batch()} scope. */
    private bool $dirty = false;

    /**
     * Loads the store from `$path` (an empty state when the file is missing)
     * and sweeps any `.tmp` file left behind by a crash mid-{@see save()}.
     *
     * @param string $path Absolute path to the JSON state file.
     */
    public function __construct(protected readonly string $path)
    {
        $this->data = $this->readState();

        // Sweep any temp file orphaned by a previous crash mid-{@see save()}.
        foreach (glob($path . '.*.tmp') ?: [] as $stale) {
            @unlink($stale);
        }
    }

    /**
     * Coalesces every state mutation performed inside `$fn` into at most one
     * atomic disk write when the outermost batch completes. Supports nesting.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public function batch(callable $fn): mixed
    {
        ++$this->batchDepth;
        try {
            $result = $fn();
        } catch (\Throwable $e) {
            if (--$this->batchDepth === 0 && $this->dirty) {
                $this->dirty = false;
                $this->flush();
            }

            throw $e;
        }

        if (--$this->batchDepth === 0 && $this->dirty) {
            $this->dirty = false;
            $this->flush();
        }

        return $result;
    }

    /**
     * Marks state dirty inside an active {@see batch()}, or flushes atomically
     * to disk immediately when called standalone.
     */
    protected function save(): void
    {
        if ($this->batchDepth > 0) {
            $this->dirty = true;

            return;
        }

        $this->flush();
    }

    /**
     * Atomically persists the current state: writes a sibling temp file then
     * renames it over the target, so a crash (or SIGTERM) mid-write can never
     * leave a truncated file. Encoding and filesystem errors are surfaced to
     * the caller; a failed save must not be mistaken for a durable identity.
     */
    protected function flush(): void
    {
        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $dir = dirname($this->path);
        if (! is_dir($dir) && ! @mkdir($dir, 0o777, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Unable to create NHA state directory.');
        }

        // Write to a sibling temp file then rename, so a crash (or a SIGTERM
        // mid-write) can never leave a truncated / half-written state file.
        $tmp = $this->path . '.' . getmypid() . '.tmp';
        try {
            if (@file_put_contents($tmp, $json) !== strlen($json)) {
                throw new \RuntimeException('Unable to write complete NHA state.');
            }
            if (! @rename($tmp, $this->path)) {
                throw new \RuntimeException('Unable to replace NHA state file.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** Reads existing state without interpreting damaged identity data as a fresh start. */
    protected function readState(): array
    {
        if (! file_exists($this->path)) {
            return [];
        }
        if (! is_file($this->path) || ($json = @file_get_contents($this->path)) === false) {
            throw new \RuntimeException('Unable to read NHA state file.');
        }
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('Invalid JSON in NHA state file; preserve and repair it before restarting.');
        }
        if (! is_array($data)) {
            throw new \UnexpectedValueException('NHA state file must contain a JSON object or array.');
        }

        $this->resetCombineIndexes();

        return $data;
    }
}
