<?php

declare(strict_types=1);

namespace Threadlive\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Threadlive\Support\Channels;

/**
 * The widget names its channel (the `channel` prop → X-Threadlive-Channel);
 * a file link carries it in its signed query, as an <img> sends no headers.
 * None: the default channel. One the config does not have: 404.
 */
final class SelectChannel
{
    public const HEADER = 'X-Threadlive-Channel';

    public function handle(Request $request, Closure $next): Response
    {
        $channel = $request->header(self::HEADER) ?? $request->query('channel');
        $channel = is_string($channel) && trim($channel) !== '' ? trim($channel) : Channels::DEFAULT;

        abort_unless(Channels::exists($channel), 404);

        return Channels::run($channel, fn () => $next($request));
    }
}
