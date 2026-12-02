<?php

declare(strict_types=1);

namespace Threadlive\Support;

use Closure;
use InvalidArgumentException;

/**
 * One backend, several chats: each channel is a website's chat with a
 * support group of its own (config `channels`). The settings at the top of
 * config/threadlive.php are the channel "default"; a channel's block
 * replaces those it names — its group, its ChatHost, its commands, hours,
 * assistant… — and takes the rest from there.
 *
 * While a channel runs, config('threadlive') is that channel's: every
 * request, Telegram update, job and scheduled pass runs in one, so the code
 * reading the config never asks which. Conversations remember theirs.
 */
final class Channels
{
    public const DEFAULT = 'default';

    /** The same for every channel: how the app serves the package. */
    public const SHARED = ['route_prefix', 'middleware', 'webhook_secret', 'queue', 'channels'];

    /**
     * The config as it was before each channel was switched to, innermost
     * last; the first is the config without any channel.
     *
     * @var list<array{name: string, config: array<string, mixed>}>
     */
    private static array $stack = [];

    /** The channel running now. */
    public static function current(): string
    {
        return self::$stack === [] ? self::DEFAULT : self::$stack[array_key_last(self::$stack)]['name'];
    }

    /**
     * Runs $callback with $name's config, and puts the config back after —
     * also when it throws.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws InvalidArgumentException a channel the config does not have
     */
    public static function run(string $name, Closure $callback): mixed
    {
        $before = self::config();
        $config = self::configFor($name);

        self::$stack[] = ['name' => $name, 'config' => $before];
        config(['threadlive' => $config]);

        try {
            return $callback();
        } finally {
            $left = array_pop(self::$stack);
            config(['threadlive' => $left['config'] ?? $before]);
        }
    }

    /**
     * Every channel: "default" first, then the config's `channels`.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return [self::DEFAULT, ...array_keys(self::declared())];
    }

    public static function exists(string $name): bool
    {
        return $name === self::DEFAULT || array_key_exists($name, self::declared());
    }

    /** The channel whose group this is; null: none of ours. */
    public static function forChat(int|string $chatId): ?string
    {
        foreach (self::names() as $name) {
            $id = (string) (self::value($name, 'chat_id') ?? '');
            if ($id !== '' && $id === (string) $chatId) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The bots, each once: token → the channels it serves. A channel without
     * a token of its own uses the default's.
     *
     * @return array<string, list<string>>
     */
    public static function bots(): array
    {
        $bots = [];
        foreach (self::names() as $name) {
            $token = (string) (self::value($name, 'bot_token') ?? '');
            if ($token !== '') {
                $bots[$token][] = $name;
            }
        }

        return $bots;
    }

    /**
     * A cache key of something that belongs to a group (a message id, a
     * topic, the dashboard): the default channel's keys stay as they were.
     */
    public static function key(string $key, ?string $channel = null): string
    {
        $channel ??= self::current();

        return $channel === self::DEFAULT ? $key : $key.'@'.$channel;
    }

    /**
     * The query a link to the package's routes carries when it is opened
     * without the widget's header (a file link in an <img> or an e-mail).
     *
     * @return array<string, string>
     */
    public static function linkParams(): array
    {
        $channel = self::current();

        return $channel === self::DEFAULT ? [] : ['channel' => $channel];
    }

    /**
     * A file of the running channel in storage/app/threadlive: the default
     * channel's where it always was, another's in channels/{name}/.
     */
    public static function storagePath(string $file): string
    {
        $channel = self::current();

        return storage_path('app/threadlive/'.($channel === self::DEFAULT ? '' : 'channels/'.$channel.'/').$file);
    }

    /**
     * A channel's whole config: the default's with the channel's on top.
     * Blocks merge key by key (a channel may set only `hours.tz`); lists
     * (commands, topics, mention…) are replaced whole.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public static function configFor(string $name): array
    {
        $base = self::base();

        if ($name === self::DEFAULT) {
            return $base;
        }

        $own = self::declared()[$name] ?? throw new InvalidArgumentException("Threadlive has no channel \"{$name}\" (config threadlive.channels).");

        foreach (self::SHARED as $key) {
            unset($own[$key]);
        }

        $config = self::merge($base, $own);

        // Its own FAQ unless it names one: two groups never share a file
        // that each of them replaces with /faq.
        if (! is_array($own['faq'] ?? null) || ! array_key_exists('path', $own['faq'])) {
            $faq = is_array($config['faq'] ?? null) ? $config['faq'] : [];
            $faq['path'] = storage_path('app/threadlive/channels/'.$name.'/faq.json');
            $config['faq'] = $faq;
        }

        return $config;
    }

    /** A name the config may use for a channel. */
    public static function validName(string $name): bool
    {
        return $name !== self::DEFAULT && preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $name) === 1;
    }

    /** One value of a channel's config, without switching to it. */
    private static function value(string $name, string $key): mixed
    {
        if ($name === self::DEFAULT) {
            return self::base()[$key] ?? null;
        }

        $own = self::declared()[$name] ?? [];

        return array_key_exists($key, $own) ? $own[$key] : (self::base()[$key] ?? null);
    }

    /**
     * The config without any channel switched to.
     *
     * @return array<string, mixed>
     */
    private static function base(): array
    {
        return self::$stack === [] ? self::config() : self::$stack[0]['config'];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function declared(): array
    {
        $channels = self::base()['channels'] ?? [];
        $declared = [];

        foreach (is_array($channels) ? $channels : [] as $name => $own) {
            if (is_string($name) && self::validName($name) && is_array($own)) {
                $declared[$name] = $own;
            }
        }

        return $declared;
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(): array
    {
        $config = config('threadlive');

        return is_array($config) ? $config : [];
    }

    /**
     * @param  array<mixed>  $base
     * @param  array<mixed>  $own
     * @return array<mixed>
     */
    private static function merge(array $base, array $own): array
    {
        foreach ($own as $key => $value) {
            $base[$key] = is_array($value) && ! array_is_list($value) && is_array($base[$key] ?? null) && ! array_is_list($base[$key])
                ? self::merge($base[$key], $value)
                : $value;
        }

        return $base;
    }
}
