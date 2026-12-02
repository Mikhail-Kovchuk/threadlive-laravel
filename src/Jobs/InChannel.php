<?php

declare(strict_types=1);

namespace Threadlive\Jobs;

use Closure;
use Threadlive\Models\Conversation;
use Threadlive\Support\Channels;

/**
 * A job runs in the channel it was dispatched in: its group, its bot, its
 * settings. DeliverVisitorMessages::useConfiguredQueue() notes the channel;
 * the job's first middleware switches to it.
 */
trait InChannel
{
    public string $channel = Channels::DEFAULT;

    /** The middleware that runs the job in its channel; first in middleware(). */
    protected function inChannel(): object
    {
        return new class
        {
            /**
             * @param  Closure(object): mixed  $next
             */
            public function handle(object $job, Closure $next): mixed
            {
                // A conversation's job: its conversation's channel, whoever
                // dispatched it (a retry from the console runs in none).
                $own = property_exists($job, 'conversationId') && is_int($job->conversationId)
                    ? Conversation::query()->whereKey($job->conversationId)->value('channel')
                    : null;
                $channel = match (true) {
                    is_string($own) => $own,
                    property_exists($job, 'channel') && is_string($job->channel) => $job->channel,
                    default => Channels::DEFAULT,
                };

                // A channel taken out of the config: nowhere to run it.
                if (! Channels::exists($channel)) {
                    return null;
                }

                return Channels::run($channel, fn () => $next($job));
            }
        };
    }
}
