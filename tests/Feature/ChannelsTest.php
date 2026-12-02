<?php

use Illuminate\Http\Client\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Threadlive\Enums\Direction;
use Threadlive\Enums\TopicState;
use Threadlive\Jobs\DeliverVisitorMessages;
use Threadlive\Jobs\RefreshDashboard;
use Threadlive\Models\Conversation;
use Threadlive\Support\Channels;
use Threadlive\Support\GroupSettings;

const PARTNERS_GROUP = '-1005555555555';

beforeEach(function () {
    config()->set('threadlive.topics', ['A question about my account']);
    config()->set('threadlive.channels', [
        'partners' => [
            'chat_id' => PARTNERS_GROUP,
            'topics' => ['Payouts'],
            'hours' => ['tz' => 'Europe/Kyiv'],
        ],
    ]);
});

/** A job through its own middleware, as a queue worker runs it. */
function runQueued(object $job): void
{
    (new Pipeline(app()))
        ->send($job)
        ->through(method_exists($job, 'middleware') ? $job->middleware() : [])
        ->then(fn (object $job) => app()->call([$job, 'handle']));
}

/**
 * A manager's message in the partners' group.
 *
 * @return array<string, mixed>
 */
function partnersMessage(int $thread, string $text): array
{
    return [...managerMessage($thread, $text), 'chat' => ['id' => (int) PARTNERS_GROUP, 'type' => 'supergroup']];
}

it('gives a channel the default settings with its own on top: blocks key by key, lists whole', function () {
    config()->set('threadlive.hours', ['from' => '08:00', 'to' => '20:00', 'tz' => 'UTC']);
    config()->set('threadlive.channels.partners.route_prefix', 'elsewhere');

    $config = Channels::configFor('partners');

    expect($config['chat_id'])->toBe(PARTNERS_GROUP)
        ->and($config['hours'])->toBe(['from' => '08:00', 'to' => '20:00', 'tz' => 'Europe/Kyiv'])
        ->and($config['topics'])->toBe(['Payouts'])
        ->and($config['bot_token'])->toBe('123:test-token')
        ->and($config['route_prefix'])->toBe('threadlive')
        ->and(str_replace('\\', '/', $config['faq']['path']))->toEndWith('threadlive/channels/partners/faq.json')
        ->and(Channels::configFor('default')['faq']['path'])->not->toContain('channels');
});

it('runs code in a channel and puts the config back after, also when it throws', function () {
    $seen = Channels::run('partners', fn () => [Channels::current(), config('threadlive.chat_id')]);

    expect($seen)->toBe(['partners', PARTNERS_GROUP])
        ->and(Channels::current())->toBe('default')
        ->and(config('threadlive.chat_id'))->toBe('-1001234567890');

    try {
        Channels::run('partners', fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect(Channels::current())->toBe('default')
        ->and(config('threadlive.chat_id'))->toBe('-1001234567890')
        ->and(Channels::run('partners', fn () => Channels::run('default', fn () => config('threadlive.chat_id'))))->toBe('-1001234567890');
});

it('finds a channel by its group, and knows its bots once each', function () {
    config()->set('threadlive.channels.own', ['chat_id' => '-1007777777777', 'bot_token' => '456:own-bot']);

    expect(Channels::forChat(PARTNERS_GROUP))->toBe('partners')
        ->and(Channels::forChat(-1001234567890))->toBe('default')
        ->and(Channels::forChat('-100000'))->toBeNull()
        ->and(Channels::bots())->toBe(['123:test-token' => ['default', 'partners'], '456:own-bot' => ['own']]);
});

it('serves the widget its channel\'s settings, and 404 for a channel there is none of', function () {
    $this->getJson('/threadlive/bootstrap')->assertOk()->assertJsonPath('topics', ['A question about my account']);
    $this->getJson('/threadlive/bootstrap', ['X-Threadlive-Channel' => 'partners'])->assertOk()->assertJsonPath('topics', ['Payouts']);
    $this->getJson('/threadlive/bootstrap', ['X-Threadlive-Channel' => 'nope'])->assertNotFound();
});

it('starts a conversation in the widget\'s channel, and posts it in that channel\'s group', function () {
    fakeTelegram();

    $this->postJson('/threadlive/messages', ['body' => 'Where is my payout?', 'client_msg_id' => (string) Str::uuid()], ['X-Threadlive-Channel' => 'partners'])
        ->assertCreated();

    $conversation = Conversation::query()->firstOrFail();
    expect($conversation->channel)->toBe('partners');

    Queue::assertPushed(DeliverVisitorMessages::class, fn (DeliverVisitorMessages $job) => $job->channel === 'partners');

    // A worker runs it outside any channel: the job finds its own.
    runQueued(new DeliverVisitorMessages($conversation->id));

    expect(telegramCalls('createForumTopic')[0]['chat_id'])->toBe(PARTNERS_GROUP)
        ->and(collect(telegramCalls('sendMessage'))->pluck('chat_id')->unique()->all())->toBe([PARTNERS_GROUP]);
});

it('keeps a guest\'s conversation to its channel, even with the same token', function () {
    $token = sendMessage('Hello from the shop')->json('visitor_token');

    // The shop's token on the partners' chat opens nothing there: a new
    // conversation, with a token of its own.
    $this->getJson('/threadlive/messages', ['X-Threadlive-Token' => $token, 'X-Threadlive-Channel' => 'partners'])->assertNotFound();
    $partnersToken = $this->postJson('/threadlive/messages', ['body' => 'Hello from partners', 'client_msg_id' => (string) Str::uuid()], [
        'X-Threadlive-Token' => $token,
        'X-Threadlive-Channel' => 'partners',
    ])->assertCreated()->json('visitor_token');

    expect($partnersToken)->toBeString()->not->toBe($token);

    $this->getJson('/threadlive/messages', ['X-Threadlive-Token' => $token])
        ->assertJsonFragment(['body' => 'Hello from the shop'])
        ->assertJsonMissing(['body' => 'Hello from partners']);
    $this->getJson('/threadlive/messages', ['X-Threadlive-Token' => $partnersToken, 'X-Threadlive-Channel' => 'partners'])
        ->assertJsonFragment(['body' => 'Hello from partners'])
        ->assertJsonMissing(['body' => 'Hello from the shop']);
    $this->getJson('/threadlive/messages', ['X-Threadlive-Token' => $partnersToken])->assertNotFound();

    expect(Conversation::query()->pluck('channel')->sort()->values()->all())->toBe(['default', 'partners']);
});

it('takes a reply in the partners\' group to the partners\' conversation, though a topic number repeats', function () {
    fakeTelegram();
    sendMessage('Shop question');
    $this->postJson('/threadlive/messages', ['body' => 'Partner question', 'client_msg_id' => (string) Str::uuid()], ['X-Threadlive-Channel' => 'partners']);

    [$shop, $partner] = Conversation::query()->orderBy('id')->get()->all();
    // Two groups, each with its own topic 300.
    $shop->forceFill(['telegram_thread_id' => 300, 'topic_state' => TopicState::Open])->save();
    $partner->forceFill(['telegram_thread_id' => 300, 'topic_state' => TopicState::Open])->save();

    telegramUpdate(['update_id' => 1, 'message' => partnersMessage(300, 'Paid out today')])->assertOk();

    expect($partner->messages()->where('direction', Direction::Agent)->value('body'))->toBe('Paid out today')
        ->and($shop->messages()->where('direction', Direction::Agent)->exists())->toBeFalse();
});

it('answers in a group with that channel\'s own bot', function () {
    config()->set('threadlive.channels.partners.bot_token', '456:partners-bot');
    fakeTelegram();
    $this->postJson('/threadlive/messages', ['body' => 'Hi', 'client_msg_id' => (string) Str::uuid()], ['X-Threadlive-Channel' => 'partners']);
    Conversation::query()->firstOrFail()->forceFill(['telegram_thread_id' => 300, 'topic_state' => TopicState::Open])->save();

    telegramUpdate(['update_id' => 1, 'message' => partnersMessage(300, '/find nobody-at-all')])->assertOk();

    $urls = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->map(fn (Request $r) => $r->url());
    expect($urls->filter(fn (string $u) => str_contains($u, 'sendMessage'))->all())->not->toBeEmpty()
        ->and($urls->every(fn (string $u) => str_contains($u, '/bot456:partners-bot/')))->toBeTrue();
});

it('ignores an update from a group that is no channel\'s', function () {
    fakeTelegram();
    sendMessage('Hello');
    $conversation = Conversation::query()->firstOrFail();
    $conversation->forceFill(['telegram_thread_id' => 300, 'topic_state' => TopicState::Open])->save();

    telegramUpdate(['update_id' => 1, 'message' => [...managerMessage(300, 'Wrong group'), 'chat' => ['id' => -100999, 'type' => 'supergroup']]])->assertOk();

    expect($conversation->messages()->where('direction', Direction::Agent)->exists())->toBeFalse();
});

it('keeps each group\'s ⚙️ settings and dashboard apart', function () {
    Channels::run('partners', fn () => GroupSettings::set(GroupSettings::ABOUT, 'Partners only'));

    try {
        expect(GroupSettings::about())->toBeNull()
            ->and(Channels::run('partners', fn () => GroupSettings::about()))->toBe('Partners only');
    } finally {
        Channels::run('partners', fn () => @unlink(GroupSettings::path()));
    }

    Queue::fake();
    Channels::run('partners', fn () => RefreshDashboard::dispatch());
    RefreshDashboard::dispatch();
    Queue::assertPushed(RefreshDashboard::class, 2);
});

it('maintains every channel in its own group', function () {
    fakeTelegram();
    Cache::flush();

    $this->artisan('threadlive:maintain')
        ->expectsOutputToContain('Channel partners')
        ->assertSuccessful();

    expect(collect(telegramCalls('sendMessage'))->pluck('chat_id')->unique()->sort()->values()->all())
        ->toBe([PARTNERS_GROUP, '-1001234567890']);
});

it('runs a command in one channel with --channel, and refuses one there is none of', function () {
    fakeTelegram();

    $this->artisan('threadlive:maintain', ['--channel' => 'partners'])->assertSuccessful();
    expect(collect(telegramCalls('sendMessage'))->pluck('chat_id')->unique()->all())->toBe([PARTNERS_GROUP]);

    $this->artisan('threadlive:maintain', ['--channel' => 'nope'])
        ->expectsOutputToContain('There is no channel "nope"')
        ->assertFailed();
});

it('refuses to set up two channels on one group', function () {
    config()->set('threadlive.channels.partners.chat_id', '-1001234567890');

    $this->artisan('threadlive:setup', ['--local' => true])
        ->expectsOutputToContain('have the same group')
        ->assertFailed();
});

it('listens to every bot, each from where it got to', function () {
    config()->set('threadlive.channels.partners.bot_token', '456:partners-bot');
    sendMessage('Hello');
    $this->postJson('/threadlive/messages', ['body' => 'Hi', 'client_msg_id' => (string) Str::uuid()], ['X-Threadlive-Channel' => 'partners']);
    [, $partner] = Conversation::query()->orderBy('id')->get()->all();
    $partner->forceFill(['telegram_thread_id' => 300, 'topic_state' => TopicState::Open])->save();

    Http::fake(['api.telegram.org/*' => function (Request $request) {
        $method = Str::afterLast($request->url(), '/');
        $partners = str_contains($request->url(), '456:partners-bot');

        return Http::response(['ok' => true, 'result' => match ($method) {
            'getWebhookInfo' => ['url' => ''],
            'getUpdates' => $partners ? [['update_id' => 7, 'message' => partnersMessage(300, 'From the other bot')]] : [],
            'sendMessage' => ['message_id' => 1],
            default => true,
        }]);
    }]);

    $this->artisan('threadlive:listen', ['--once' => true])->assertSuccessful();

    expect($partner->messages()->where('direction', Direction::Agent)->value('body'))->toBe('From the other bot')
        ->and(Cache::get('threadlive:listen:offset:partners'))->toBe(8)
        ->and(Cache::get('threadlive:listen:offset'))->toBeNull();
});

it('signs a file link of a channel with the channel in it', function () {
    expect(Channels::run('partners', fn () => Channels::linkParams()))->toBe(['channel' => 'partners'])
        ->and(Channels::linkParams())->toBe([]);
});
