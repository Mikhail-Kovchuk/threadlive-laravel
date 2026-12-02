<?php

declare(strict_types=1);

namespace Threadlive\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Threadlive\Models\Conversation;
use Threadlive\Telegram\TelegramException;
use Threadlive\Telegram\Topics;

/**
 * Brings a topic's name and open/closed state in line with its conversation
 * after something changed in Telegram (a reply, a claim, /close). Queued,
 * so the webhook answers Telegram at once.
 */
final class SyncTopic implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InChannel;
    use InteractsWithQueue;
    use Queueable;

    /**
     * Held back by the rate limit, or by another job of this conversation,
     * is not a failure: only real errors count, up to 5, within two hours.
     */
    public int $maxExceptions = 5;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(2);
    }

    /** Like DeliverVisitorMessages: a lost job must not block the topic for good. */
    public int $uniqueFor = DeliverVisitorMessages::UNIQUE_SECONDS;

    public function __construct(public readonly int $conversationId)
    {
        DeliverVisitorMessages::useConfiguredQueue($this);
    }

    public function uniqueId(): string
    {
        return (string) $this->conversationId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            $this->inChannel(),
            (new WithoutOverlapping('threadlive:'.$this->conversationId))->releaseAfter(5)->expireAfter(180),
            new RateLimited('threadlive-telegram'),
        ];
    }

    public function handle(Topics $topics): void
    {
        $conversation = Conversation::query()->find($this->conversationId);

        if ($conversation === null) {
            return;
        }

        try {
            $topics->sync($conversation);
        } catch (TelegramException $e) {
            if ($e->retryAfter === null) {
                throw $e;
            }
            $this->release($e->retryAfter);
        }
    }
}
