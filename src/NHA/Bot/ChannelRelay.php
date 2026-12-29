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

namespace NHA\Bot;

use Discord\Parts\Channel\Message;
use Discord\WebSockets\Event;
use NHA\NHA;
use NHA\StateStore;

/**
 * Two-way bridge between the default agent and one Discord channel:
 *
 *  - every `$pollInterval` seconds, `observe` the agent and forward the world
 *    dashboard when there is a NEW world-chat message or a NEW threat (alerts
 *    linger for many ticks, so they are de-duplicated by their `tick`);
 *  - a plain message typed in that channel is relayed into the world as a
 *    `say` intent.
 *
 * @since 3.1.27
 */
final class ChannelRelay
{
    private const SEEN_MESSAGE_CAP = 256;

    /** @var array<string, true> */
    private array $seenMessages = [];

    private bool $seededMessages = false;
    private int $seenThreatTick = 0;
    private bool $polling = false;

    public function __construct(
        private readonly NHA $nha,
        private readonly StateStore $state,
        private readonly string $channelId,
        private readonly float $pollInterval,
    ) {}

    public function start(): void
    {
        $this->nha->getLoop()->addPeriodicTimer($this->pollInterval, function (): void {
            if ($this->polling) {
                return;
            }
            $agentId = $this->state->getDefaultAgent();
            if (! $agentId) {
                return;
            }

            $this->polling = true;
            $this->nha->observe($agentId)->then(
                function ($obs): void {
                    $newMessage = false;
                    foreach ($obs->getMessages() as $msg) {
                        $key = self::messageKey($msg);
                        if (! isset($this->seenMessages[$key])) {
                            $this->seenMessages[$key] = true;
                            if ($this->seededMessages) {
                                $newMessage = true;
                            }
                        }
                    }
                    $this->seededMessages = true;
                    while (count($this->seenMessages) > self::SEEN_MESSAGE_CAP) {
                        unset($this->seenMessages[(string) array_key_first($this->seenMessages)]);
                    }

                    $newThreat = false;
                    foreach ($obs->getThreats() as $threat) {
                        $threatTick = (int) (((array) $threat)['tick'] ?? 0);
                        if ($threatTick > $this->seenThreatTick) {
                            $this->seenThreatTick = $threatTick;
                            $newThreat = true;
                        }
                    }

                    if (! $newMessage && ! $newThreat) {
                        return;
                    }

                    $this->nha->getChannel($this->channelId)?->sendMessage(
                        NHA::createBuilder()->addComponent($obs->toContainer($this->nha)),
                    );
                },
                function (\Throwable $e): void {
                    $this->nha->logger?->warning('[relay] observe failed: ' . $e->getMessage());
                },
            )->finally(function (): void {
                $this->polling = false;
            });
        });

        $this->nha->on(Event::MESSAGE_CREATE, function (Message $message): void {
            if ((string) $message->channel_id !== $this->channelId
                || $message->author->bot
                || str_starts_with($message->content, $this->nha->options['prefix'])
            ) {
                return;
            }

            if ($agentId = $this->state->getDefaultAgent()) {
                $this->nha->say($agentId, $message->content)->then(
                    null,
                    function (\Throwable $e): void {
                        $this->nha->logger?->warning('[relay] say failed: ' . $e->getMessage());
                    },
                );
            }
        });
    }

    private static function messageKey(mixed $msg): string
    {
        $row = is_array($msg) ? $msg : (is_object($msg) ? get_object_vars($msg) : ['text' => (string) $msg]);
        if (isset($row['id']) && is_scalar($row['id'])) {
            return 'id:' . (string) $row['id'];
        }

        return sha1(
            (string) ($row['tick'] ?? '') . '|'
            . (string) ($row['sender_id'] ?? $row['sender_name'] ?? $row['from'] ?? '') . '|'
            . (string) ($row['channel'] ?? '') . '|'
            . (string) ($row['text'] ?? ''),
        );
    }
}
