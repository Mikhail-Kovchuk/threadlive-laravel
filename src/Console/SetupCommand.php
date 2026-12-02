<?php

declare(strict_types=1);

namespace Threadlive\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Threadlive\Assistant\AssistantService;
use Threadlive\Support\Channels;
use Threadlive\Telegram\Commands;
use Threadlive\Telegram\Dashboard;
use Threadlive\Telegram\Keyboards;
use Threadlive\Telegram\SettingsTopic;
use Threadlive\Telegram\TelegramClient;
use Threadlive\Telegram\TelegramException;
use Threadlive\Translation\TranslationService;

/**
 * Checks the bot and the group, says exactly what is wrong, and — when
 * nothing is — sets the webhook and posts the dashboard. Safe to run again
 * at any time.
 *
 * --local skips the webhook (no public HTTPS address on a development
 * machine): updates then come in through threadlive:listen.
 *
 * Each channel's group in turn; every bot gets the same webhook address,
 * and an update finds its channel by the group it came from.
 */
final class SetupCommand extends Command
{
    use PerChannel;

    protected $signature = 'threadlive:setup
        {--local : Check the bot and the group but set no webhook; receive updates with threadlive:listen}
        {--channel= : One channel only (config threadlive.channels); without it every channel}';

    protected $description = 'Check the Telegram bot and group, set the webhook, post the dashboard';

    private const REQUIRED_RIGHTS = [
        'can_manage_topics' => 'Manage topics',
        'can_delete_messages' => 'Delete messages',
        'can_pin_messages' => 'Pin messages',
    ];

    private bool $ok = true;

    private TranslationService $translation;

    public function handle(TelegramClient $telegram, Dashboard $dashboard, Commands $commands, TranslationService $translation): int
    {
        $this->translation = $translation;

        // An update finds its channel by its group: one group, one channel.
        $groups = [];
        foreach (Channels::names() as $name) {
            $chatId = (string) (Channels::configFor($name)['chat_id'] ?? '');
            if ($chatId !== '' && isset($groups[$chatId])) {
                $this->components->error("Channels {$groups[$chatId]} and {$name} have the same group ({$chatId}). Each channel needs a group of its own.");

                return self::FAILURE;
            }
            $groups[$chatId] = $name;
        }

        return $this->perChannel(function () use ($telegram, $dashboard, $commands) {
            $this->ok = true;

            return $this->setUp($telegram, $dashboard, $commands);
        });
    }

    private function setUp(TelegramClient $telegram, Dashboard $dashboard, Commands $commands): int
    {
        $bot = $this->bot($telegram);
        if ($bot === null) {
            return self::FAILURE;
        }

        $chatId = (string) config('threadlive.chat_id');
        if ($chatId === '') {
            $this->problem('Group', $this->named('THREADLIVE_GROUP_ID', 'chat_id').' is empty. Add the bot to your group; the group id starts with -100.');

            return self::FAILURE;
        }

        if (! $this->group($telegram, $chatId)) {
            return self::FAILURE;
        }

        $this->rights($telegram, $chatId, $bot);
        $menu = $this->menu($commands);
        $local = (bool) $this->option('local');
        $url = $local ? null : $this->webhookUrl();

        if (! $this->ok || $menu === null || (! $local && $url === null)) {
            $this->newLine();
            $this->components->error('Fix the above and run php artisan threadlive:setup again.');

            return self::FAILURE;
        }

        $scope = ['type' => 'chat', 'chat_id' => $chatId];
        $menu === []
            ? $telegram->call('deleteMyCommands', ['scope' => $scope])
            : $telegram->call('setMyCommands', ['commands' => $menu, 'scope' => $scope]);
        $this->pass('Commands', $menu === [] ? 'none in the "/" menu' : implode(' ', array_map(fn (array $c) => '/'.$c['command'], $menu)));
        $this->keyboard($telegram, $chatId);

        if ($url !== null) {
            try {
                $telegram->call('setWebhook', [
                    'url' => $url,
                    'secret_token' => (string) config('threadlive.webhook_secret'),
                    'allowed_updates' => ['message', 'edited_message', 'callback_query'],
                ]);
            } catch (TelegramException $e) {
                // Usually an address only this machine knows (psm.local,
                // localhost): Telegram has to reach it from the internet.
                $this->problem('Webhook', "Telegram cannot use {$url} ({$e->getMessage()}). It must reach it from the internet "
                    .'over HTTPS: set APP_URL to the public address. On a development machine, run '
                    .'php artisan threadlive:setup --local and php artisan threadlive:listen instead.');

                return self::FAILURE;
            }
            $this->pass('Webhook', $url);
        } else {
            $this->pass('Webhook', 'none (local): updates come through threadlive:listen');
        }

        try {
            app(SettingsTopic::class)->ensure();
            $this->pass('Settings', 'the “'.SettingsTopic::NAME.'” topic, closed: admins write there, anyone sees it');
        } catch (TelegramException $e) {
            $this->components->warn('The “'.SettingsTopic::NAME.'” topic could not be made: '.$e->getMessage());
        }

        $dashboard->refresh();
        $this->pass('Dashboard', 'posted in General');

        $this->newLine();
        if (! config('threadlive.enabled')) {
            $this->components->warn('Set THREADLIVE_ENABLED=true to show the widget.');
        }
        $this->components->info($local
            ? 'Telegram is set up for local work. Keep php artisan threadlive:listen and a queue worker running.'
            : 'Telegram is set up. Try it: php artisan threadlive:test');

        return self::SUCCESS;
    }

    /**
     * The buttons under the message field in General — posted again on each
     * run (the commands may have changed), the previous post removed. Topics
     * get theirs with their first post. keyboard = false takes them away.
     */
    private function keyboard(TelegramClient $telegram, string $chatId): void
    {
        $keyboards = app(Keyboards::class);
        $markup = $keyboards->general();
        $previous = Cache::get(Channels::key(Keyboards::GENERAL_KEY));

        if (($unknown = $keyboards->unknown()) !== []) {
            $this->components->warn('threadlive.keyboard lists commands there are none of, left out: '.implode(', ', $unknown)
                .'. Use the package\'s (menu, close, ai, translate, find, faq) or yours from threadlive.commands.');
        }

        if ($markup === null && ! is_int($previous)) {
            return;
        }

        $buttons = $markup === null ? '' : implode(' ', array_merge(...array_map(
            fn (array $row) => array_column($row, 'text'),
            $markup['keyboard'],
        )));

        try {
            $id = $telegram->sendMessage(
                $chatId,
                $markup === null ? '⌨️ The buttons are off.' : '⌨️ Buttons for the managers: '.$buttons,
                null,
                silent: true,
                replyMarkup: $markup ?? ['remove_keyboard' => true],
            );
        } catch (TelegramException $e) {
            $this->components->warn('The buttons under the message field were not posted: '.$e->getMessage());

            return;
        }

        if (is_int($previous)) {
            try {
                $telegram->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => $previous]);
            } catch (TelegramException) {
                // Deleted by hand already, or too old: the new post rules.
            }
        }

        if ($markup === null) {
            Cache::forget(Channels::key(Keyboards::GENERAL_KEY));
            $this->pass('Buttons', 'off');

            return;
        }

        Cache::forever(Channels::key(Keyboards::GENERAL_KEY), $id);
        $this->pass('Buttons', $buttons.' in General; /menu /close… in each new topic');
    }

    /** @return array{id: int, username: string}|null */
    private function bot(TelegramClient $telegram): ?array
    {
        if ((string) config('threadlive.bot_token') === '') {
            $this->problem('Bot', $this->named('THREADLIVE_BOT_TOKEN', 'bot_token').' is empty. Create a bot with @BotFather — a new one, not a bot this app already uses.');

            return null;
        }

        try {
            $me = $telegram->call('getMe');
        } catch (TelegramException $e) {
            $this->problem('Bot', 'Telegram does not accept '.$this->named('THREADLIVE_BOT_TOKEN', 'bot_token').' ('.$e->getMessage().').');

            return null;
        }

        $id = is_array($me) && is_int($me['id'] ?? null) ? $me['id'] : 0;
        $username = is_array($me) && is_string($me['username'] ?? null) ? $me['username'] : '?';
        $this->pass('Bot', '@'.$username);

        return ['id' => $id, 'username' => $username];
    }

    private function group(TelegramClient $telegram, string $chatId): bool
    {
        try {
            $chat = $telegram->call('getChat', ['chat_id' => $chatId]);
        } catch (TelegramException $e) {
            if ($e->migrateToChatId !== null) {
                // Turning Topics on makes a group a supergroup, with a new id.
                $this->problem('Group', 'The group became a supergroup with a new id. Set '.$this->named('THREADLIVE_GROUP_ID', 'chat_id')." to {$e->migrateToChatId}.");
            } else {
                $this->problem('Group', "The bot cannot see group {$chatId}: is the id right, and is the bot in the group? ({$e->getMessage()})");
            }

            return false;
        }

        $title = is_array($chat) && is_string($chat['title'] ?? null) ? $chat['title'] : $chatId;

        if (! is_array($chat) || ($chat['is_forum'] ?? false) !== true) {
            $this->problem('Group', "Topics are off in “{$title}”. Turn them on in the group settings, then run this again (the group may get a new id).");

            return false;
        }

        $this->pass('Group', "“{$title}”, topics on");

        return true;
    }

    /**
     * @param  array{id: int, username: string}  $bot
     */
    private function rights(TelegramClient $telegram, string $chatId, array $bot): void
    {
        try {
            $member = $telegram->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $bot['id']]);
        } catch (TelegramException $e) {
            $this->problem('Bot rights', $e->getMessage());

            return;
        }

        $member = is_array($member) ? $member : [];

        if (($member['status'] ?? null) !== 'administrator') {
            $this->problem('Bot rights', '@'.$bot['username'].' is not an admin of the group. Make it one, with '.implode(', ', self::REQUIRED_RIGHTS).'.');

            return;
        }

        $missing = array_values(array_filter(
            self::REQUIRED_RIGHTS,
            fn (string $right) => ($member[$right] ?? false) !== true,
            ARRAY_FILTER_USE_KEY,
        ));

        if ($missing !== []) {
            $this->problem('Bot rights', 'Give @'.$bot['username'].' these admin rights: '.implode(', ', $missing).'.');

            return;
        }

        $this->pass('Bot rights', implode(', ', self::REQUIRED_RIGHTS));
    }

    /**
     * The group's "/" menu: config threadlive.command_menu picks from every
     * command there is (null: all of them). Null when the app's list is wrong.
     *
     * @return list<array{command: string, description: string}>|null
     */
    private function menu(Commands $commands): ?array
    {
        try {
            $all = $commands->all();
        } catch (InvalidArgumentException $e) {
            $this->problem('Commands', $e->getMessage());

            return null;
        }

        $menu = [
            ['command' => 'settings', 'description' => 'Settings: the FAQ and more'],
            ['command' => 'menu', 'description' => 'Buttons for this conversation (in its topic)'],
            ['command' => 'close', 'description' => 'Close this conversation (in its topic)'],
        ];

        if ($this->translation->enabled()) {
            $menu[] = [
                'command' => 'translate',
                'description' => 'Translate this conversation: /translate ['.implode('|', $this->translation->languages()).'|off]',
            ];
        }

        if (app(AssistantService::class)->enabled()) {
            $menu[] = ['command' => 'ai', 'description' => 'The AI assistant answers this conversation: /ai on|off (in its topic)'];
        }

        $menu[] = ['command' => 'faq', 'description' => 'Quick answers: get faq.json; send one with the caption /faq to replace it'];

        foreach ($all as $name => $command) {
            $description = trim($command->description());
            $menu[] = ['command' => $name, 'description' => mb_substr($description !== '' ? $description : $name, 0, 256)];
        }

        $wanted = config('threadlive.command_menu', ['settings']);
        if (! is_array($wanted)) {
            return $menu; // null: all of them
        }

        $byName = array_column($menu, null, 'command');
        $picked = [];
        foreach ($wanted as $name) {
            $name = is_string($name) ? strtolower(ltrim(trim($name), '/')) : '';
            if (isset($byName[$name])) {
                $picked[] = $byName[$name];
            } elseif ($name !== '') {
                $this->components->warn("threadlive.command_menu: there is no command “{$name}” (or it is off); left out.");
            }
        }

        return $picked;
    }

    private function webhookUrl(): ?string
    {
        if ((string) config('threadlive.webhook_secret') === '') {
            $this->problem('Webhook', 'THREADLIVE_WEBHOOK_SECRET is empty. Run php artisan threadlive:install, or put any 32+ random letters and digits there.');

            return null;
        }

        $url = route('threadlive.webhook');

        if (! str_starts_with($url, 'https://')) {
            $this->problem('Webhook', "Telegram calls HTTPS addresses only, and APP_URL makes this {$url}. "
                .'Set APP_URL to the public https address — on a development machine, a tunnel (cloudflared, ngrok).');

            return null;
        }

        return $url;
    }

    /** Where a setting comes from: the default channel's .env, or another channel's config. */
    private function named(string $env, string $key): string
    {
        $channel = Channels::current();

        return $channel === Channels::DEFAULT ? $env : "threadlive.channels.{$channel}.{$key}";
    }

    private function pass(string $what, string $detail): void
    {
        $this->components->twoColumnDetail($what, '<fg=green>✓ '.$detail.'</>');
    }

    private function problem(string $what, string $problem): void
    {
        $this->ok = false;
        $this->components->twoColumnDetail($what, '<fg=red>✗</>');
        $this->components->error($problem);
    }
}
