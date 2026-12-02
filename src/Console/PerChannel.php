<?php

declare(strict_types=1);

namespace Threadlive\Console;

use Closure;
use Threadlive\Support\Channels;

/**
 * A command that does its work per channel (config threadlive.channels):
 * --channel=name for one; without it every channel, or only the default
 * one where $all is false. With one channel there is nothing to tell apart,
 * so the output stays as it was before channels.
 *
 * The signature declares {--channel= : …}.
 */
trait PerChannel
{
    /**
     * @param  Closure(string): int  $work  runs inside the channel
     */
    protected function perChannel(Closure $work, bool $all = true): int
    {
        $only = $this->option('channel');

        if (is_string($only) && $only !== '') {
            if (! Channels::exists($only)) {
                $this->components->error("There is no channel \"{$only}\": the config's are ".implode(', ', Channels::names()).'.');

                return self::FAILURE;
            }
            $names = [$only];
        } else {
            $names = $all ? Channels::names() : [Channels::DEFAULT];
        }

        $result = self::SUCCESS;

        foreach ($names as $name) {
            if (count($names) > 1) {
                $this->newLine();
                $this->line("  <options=bold>Channel {$name}</>");
            }

            if (Channels::run($name, fn () => $work($name)) !== self::SUCCESS) {
                $result = self::FAILURE;
            }
        }

        return $result;
    }
}
