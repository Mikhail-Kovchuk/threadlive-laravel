<?php

declare(strict_types=1);

namespace Threadlive\Http\Controllers;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Threadlive\Assistant\AssistantService;
use Threadlive\Contracts\ChatHost;
use Threadlive\Enums\ConversationStatus;
use Threadlive\Enums\Delivery;
use Threadlive\Enums\Direction;
use Threadlive\Events\ConversationStarted;
use Threadlive\Events\VisitorMessageReceived;
use Threadlive\Jobs\AnnounceRating;
use Threadlive\Jobs\AnswerWithAssistant;
use Threadlive\Models\Conversation;
use Threadlive\Models\Message;
use Threadlive\Support\Attachments;
use Threadlive\Support\Channels;
use Threadlive\Support\ChatLanguage;
use Threadlive\Support\ConversationActions;
use Threadlive\Support\Faq;
use Threadlive\Support\Turnstile;
use Threadlive\Support\Visitor;
use Threadlive\Support\WorkingHours;

/**
 * The widget's API. Every message here is shown to visitors as written, so
 * each is a sentence.
 */
final class VisitorController
{
    /** New conversations one IP may start per window: the stricter limit on creation. */
    private const STARTS_PER_WINDOW = 5;

    private const START_WINDOW_SECONDS = 600;

    /** Messages one conversation may send a minute; a burst within it goes to the topic as one post. */
    private const MESSAGES_PER_MINUTE = 15;

    /** An edit reaches an open widget within this long; later ones show on the next page load. */
    private const EDITS_SHOWN_MINUTES = 10;

    /** The most a full-history request returns. */
    private const HISTORY_LIMIT = 500;

    private const TURNSTILE_FAILED = 'We could not check that you are not a robot. Try sending again.';

    public function __construct(private readonly ChatHost $host) {}

    public function bootstrap(Request $request): JsonResponse
    {
        $hours = WorkingHours::fromConfig();
        $visitor = Visitor::resolve($request, $this->host);
        $pollMs = (array) config('threadlive.poll_ms');

        return response()->json([
            'enabled' => (bool) config('threadlive.enabled'),
            'online' => $hours->isOpen(now()),
            'hours' => $hours->toArray(),
            'can_write' => $visitor->canWrite(),
            'poll_ms' => [
                'open' => (int) ($pollMs['open'] ?? 3000),
                'closed' => (int) ($pollMs['closed'] ?? 30000),
                'idle' => (int) ($pollMs['idle'] ?? 15000),
                'idle_after' => (int) ($pollMs['idle_after'] ?? 300000),
            ],
            'topics' => array_values(array_filter(
                (array) config('threadlive.topics', []),
                fn ($topic) => is_string($topic) && trim($topic) !== '',
            )),
            // The widget's texts: the first of these it has (config threadlive.language).
            'languages' => ChatLanguage::wanted($request),
            'faq' => Faq::forWidget($request),
            'max_message_length' => $this->maxLength(),
            'fallback' => $this->fallback(),
            'attachments' => [
                'enabled' => Attachments::enabled(),
                'max_kb' => Attachments::maxKb(),
                'max_files' => Attachments::maxFiles(),
                'accept' => Attachments::accept(),
            ],
            'agent_display_name' => (string) config('threadlive.agent_display_name', 'Support'),
            // Only for whom store() checks: a guest with no conversation yet.
            'turnstile_site_key' => Turnstile::enabled() && $visitor->user === null && $visitor->conversation === null
                ? Turnstile::siteKey()
                : null,
            'conversation' => $visitor->conversation ? $this->conversationJson($visitor->conversation) : null,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $conversation = $this->conversationOr404($request);
        $after = $request->query('after');

        $query = $conversation->messages()->where('direction', '!=', Direction::Note);

        if (is_numeric($after)) {
            // What is new — and replies edited lately, which the widget
            // already has under the old text: it puts the new one in place.
            $messages = $query
                ->where(fn ($q) => $q
                    ->where('id', '>', (int) $after)
                    ->orWhere('edited_at', '>=', now()->subMinutes(self::EDITS_SHOWN_MINUTES)))
                ->orderBy('id')
                ->get();
        } else {
            $messages = $query->orderByDesc('id')->limit(self::HISTORY_LIMIT)->get()->reverse()->values();
        }

        return response()->json([
            'messages' => $messages->map(fn (Message $m) => $this->messageJson($m))->all(),
            'conversation' => $this->conversationJson($conversation),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // With files the widget posts multipart, and the context comes as JSON text.
        if (is_string($request->input('context'))) {
            $request->merge(['context' => json_decode((string) $request->input('context'), true)]);
        }

        if ($request->hasFile('files') && ! Attachments::enabled()) {
            abort(422, 'Files cannot be sent here.');
        }

        $max = $this->maxLength();
        $maxMb = round(Attachments::maxKb() / 1024, 1);
        $data = $request->validate([
            'body' => ['nullable', 'required_without:files', 'string', 'max:'.$max],
            'client_msg_id' => ['required', 'uuid'],
            'context' => ['nullable', 'array'],
            'context.url' => ['nullable', 'string', 'max:2048'],
            'context.title' => ['nullable', 'string', 'max:300'],
            'context.attributes' => ['nullable', 'array', 'max:20'],
            'context.faq' => ['nullable', 'array', 'max:'.Faq::MAX_ENTRIES],
            'context.faq.*' => ['string', 'max:64'],
            'files' => ['nullable', 'array', 'max:'.Attachments::maxFiles()],
            // mimes: judged by the content, not by the name.
            'files.*' => ['file', 'max:'.Attachments::maxKb(), 'mimes:'.implode(',', Attachments::types())],
            'turnstile_token' => ['nullable', 'string', 'max:2048'],
        ], [
            'turnstile_token.*' => self::TURNSTILE_FAILED,
            'body.required_without' => 'Write a message first.',
            'body.max' => 'The message may not be longer than :max characters.',
            'client_msg_id.*' => 'The message could not be sent. Reload the page and try again.',
            'context.*' => 'The message could not be sent. Reload the page and try again.',
            'files.max' => 'Up to :max files in one message.',
            'files.*.max' => "Each file may be up to {$maxMb} MB.",
            'files.*.mimes' => 'Send '.Attachments::typesForPeople().' files.',
            'files.*.file' => 'The file did not arrive. Try again.',
        ]);

        /** @var list<UploadedFile> $files */
        $files = array_values(array_filter((array) $request->file('files', []), fn ($f) => $f instanceof UploadedFile));

        $visitor = Visitor::resolve($request, $this->host);

        if (! $visitor->canWrite()) {
            abort(403, 'Sign in to write to us.');
        }

        $clientMsgId = (string) $data['client_msg_id'];
        $body = (string) ($data['body'] ?? '');
        $client = $this->clientContext(is_array($data['context'] ?? null) ? $data['context'] : []);

        // A retry of a send that did arrive: answer with what is stored.
        if ($visitor->conversation !== null) {
            $existing = $this->existing($visitor->conversation, $clientMsgId);
            if ($existing !== null) {
                return $this->stored($visitor->conversation, $existing, null, null, 200);
            }

            // Every message becomes a post in the group, and Telegram lets a
            // bot post about 20 a minute there — for all conversations
            // together. One visitor must not use that up for everyone.
            $key = 'threadlive:sends:'.$visitor->conversation->id;
            if (RateLimiter::tooManyAttempts($key, self::MESSAGES_PER_MINUTE)) {
                abort(429, 'You are sending messages too fast. Wait a moment and send again.');
            }
            RateLimiter::hit($key, 60);
        }

        if ($visitor->conversation === null) {
            $key = 'threadlive:start:'.$request->ip();
            if (RateLimiter::tooManyAttempts($key, self::STARTS_PER_WINDOW)) {
                abort(429, 'Too many new conversations from here. Try again in a few minutes.');
            }
            RateLimiter::hit($key, self::START_WINDOW_SECONDS);

            if ($visitor->user === null && Turnstile::enabled()
                && ! Turnstile::verify(is_string($data['turnstile_token'] ?? null) ? $data['turnstile_token'] : null, $request->ip())) {
                throw ValidationException::withMessages(['turnstile_token' => self::TURNSTILE_FAILED]);
            }
        }

        // Asked here, while there is a request: the topic is posted to later,
        // from the queue, where there is none.
        $line = $this->host->contextLine($request, $visitor->user, $client);
        $managerCard = [
            'lines' => $this->host->cardLines($request, $visitor->user, $client),
            'admin_url' => $this->host->adminUrl($visitor->user),
        ];

        $record = fn (Visitor $visitor) => DB::transaction(
            fn () => $this->record($request, $visitor, $body, $clientMsgId, $client, $line, $managerCard, $files),
        );

        try {
            if ($visitor->user !== null && $visitor->conversation === null) {
                // A signed-in user's first messages, sent side by side (two
                // tabs), must start one conversation: in turn, each asking
                // again whether there is one now.
                [$conversation, $card, $message, $token, $started] = Cache::lock(Channels::key('threadlive:start-user:'.$visitor->user->id), 10)
                    ->block(5, fn () => $record($visitor = Visitor::resolve($request, $this->host)));
            } else {
                [$conversation, $card, $message, $token, $started] = $record($visitor);
            }
        } catch (LockTimeoutException) {
            abort(409, 'The message could not be sent. Try again.');
        } catch (UniqueConstraintViolationException) {
            // The same retry arrived twice at once; the other one stored it.
            $conversation = $visitor->conversation ?? Visitor::resolve($request, $this->host)->conversation;
            $existing = $conversation ? $this->existing($conversation, $clientMsgId) : null;
            abort_if($conversation === null || $existing === null, 409, 'The message could not be sent. Try again.');

            return $this->stored($conversation, $existing, null, null, 200);
        }

        if ($started) {
            RateLimiter::hit('threadlive:sends:'.$conversation->id, 60); // the first counts too
            event(new ConversationStarted($conversation));
        }
        event(new VisitorMessageReceived($conversation, $message, $card));

        return $this->stored($conversation, $message, $card, $token, 201);
    }

    public function read(Request $request): Response
    {
        $data = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);
        $conversation = $this->conversationOr404($request);
        $id = (int) $data['message_id'];

        if ($id > ($conversation->visitor_read_message_id ?? 0) && $conversation->messages()->whereKey($id)->exists()) {
            $conversation->forceFill(['visitor_read_message_id' => $id])->save();
        }

        return response()->noContent();
    }

    public function email(Request $request): Response
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'name' => ['nullable', 'string', 'max:100'],
        ], [
            'email.*' => 'Enter a valid e-mail address.',
            'name.*' => 'The name may not be longer than 100 characters.',
        ]);

        $conversation = $this->conversationOr404($request);
        $conversation->forceFill([
            'email' => $data['email'],
            'name' => $data['name'] ?? $conversation->name,
        ])->save();

        return response()->noContent();
    }

    /**
     * @param  array{url?: string, title?: string, attributes?: array<string, string>, faq?: list<string>}  $client
     * @param  array{lines: list<array{label: string, value: string, url?: string}>, admin_url: string|null}  $managerCard
     * @param  list<UploadedFile>  $files
     * @return array{Conversation, ?Message, Message, ?string, bool}
     */
    private function record(Request $request, Visitor $visitor, string $body, string $clientMsgId, array $client, ?string $line, array $managerCard, array $files): array
    {
        $token = null;
        $started = false;
        $conversation = $visitor->conversation;

        if ($conversation === null) {
            $started = true;
            // A guest gets a token, returned this once; only its hash is kept.
            $token = $visitor->user === null ? Str::random(48) : null;

            $conversation = Conversation::query()->create([
                'public_id' => (string) Str::uuid(),
                'user_ref' => $visitor->user?->id,
                'visitor_token_hash' => $token === null ? null : hash('sha256', $token),
                'name' => $visitor->user?->name,
                'email' => $visitor->user?->email,
                // The column holds 16; an odd Accept-Language can be longer.
                'locale' => Str::limit((string) $request->getPreferredLanguage(), 16, '') ?: null,
            ]);
        }

        // A card when what the conversation is about changes — before the
        // message, so the history reads in order.
        $card = null;
        $line = $line === null ? null : trim($line);
        if ($line !== null && $line !== '') {
            $lastLine = $conversation->messages()->where('direction', Direction::Context)->latest('id')->value('body');
            if ($lastLine !== $line) {
                $card = $conversation->messages()->create([
                    'direction' => Direction::Context,
                    'body' => $line,
                    'delivery' => Delivery::Pending, // the topic shows it too
                ]);
            }
        }

        $message = $conversation->messages()->create([
            'direction' => Direction::Visitor,
            'body' => $body,
            'client_msg_id' => $clientMsgId,
            'delivery' => Delivery::Pending,
            'attachments' => $files === []
                ? null
                : array_map(fn (UploadedFile $file) => Attachments::storeUpload($file, $conversation), $files),
        ]);

        $wasWaiting = ! $started && $conversation->status === ConversationStatus::Waiting;
        $fresh = $started || $conversation->status === ConversationStatus::Closed;
        $now = now();

        // A new or reopened conversation: the assistant's first, when it answers.
        if ($fresh) {
            $conversation->forceFill([
                'handler' => app(AssistantService::class)->answersNew() ? Conversation::AI : Conversation::HUMAN,
                'handed_off_at' => null,
                'handoff_reason' => null,
                'assistant_replies' => 0,
            ]);
        }

        $conversation->forceFill([
            'status' => ConversationStatus::Waiting,
            'closed_at' => null,
            'closed_by' => null,
            'last_visitor_message_at' => $now,
            'last_activity_at' => $now,
            'context' => $client + [
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
                'card' => $managerCard,
            ],
        ]);

        // A new wait starts the waiting alert's clock again.
        if (! $wasWaiting) {
            $conversation->waiting_alert_sent_at = null;
        }

        $conversation->save();

        return [$conversation, $card, $message, $token, $started];
    }

    private function stored(Conversation $conversation, Message $message, ?Message $card, ?string $token, int $status): JsonResponse
    {
        $payload = [
            'message' => $this->messageJson($message),
            'context' => $card ? $this->messageJson($card) : null,
            'conversation' => $this->conversationJson($conversation),
        ];

        if ($token !== null) {
            $payload['visitor_token'] = $token;
        }

        return response()->json($payload, $status);
    }

    private function existing(Conversation $conversation, string $clientMsgId): ?Message
    {
        return $conversation->messages()->where('client_msg_id', $clientMsgId)->first();
    }

    /** 404, not 403: a token or user with no conversation learns nothing. */
    private function conversationOr404(Request $request): Conversation
    {
        $conversation = Visitor::resolve($request, $this->host)->conversation;
        abort_if($conversation === null, 404, 'There is no conversation yet.');

        return $conversation;
    }

    /**
     * Only what the widget sends, strings only, bounded: the host reads it
     * and it is stored.
     *
     * @param  array<mixed>  $context
     * @return array{url?: string, title?: string, attributes?: array<string, string>, faq?: list<string>}
     */
    private function clientContext(array $context): array
    {
        $client = [];

        foreach (['url', 'title'] as $key) {
            if (is_string($context[$key] ?? null) && $context[$key] !== '') {
                $client[$key] = $context[$key];
            }
        }

        $attributes = [];
        foreach ((array) ($context['attributes'] ?? []) as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $attributes[Str::limit($name, 64, '')] = Str::limit((string) $value, 500, '');
            }
        }

        if ($attributes !== []) {
            $client['attributes'] = $attributes;
        }

        // The FAQ answers the visitor opened before writing: shown on the card.
        $faq = array_values(array_unique(array_filter(
            (array) ($context['faq'] ?? []),
            fn ($id) => is_string($id) && preg_match('/^[a-z0-9_-]{1,64}$/', $id) === 1,
        )));

        if ($faq !== []) {
            $client['faq'] = $faq;
        }

        return $client;
    }

    /**
     * The header's "go elsewhere" button, or null for none. Only link kinds
     * that cannot run anything (no javascript:).
     *
     * @return array{url: string, label: string|null}|null
     */
    private function fallback(): ?array
    {
        $url = config('threadlive.fallback.url');
        $label = config('threadlive.fallback.label');

        if (! is_string($url) || preg_match('#^(https?://|tg://|mailto:)#i', trim($url)) !== 1) {
            return null;
        }

        return ['url' => trim($url), 'label' => is_string($label) && trim($label) !== '' ? trim($label) : null];
    }

    private function maxLength(): int
    {
        return max(1, (int) config('threadlive.max_message_length', 2000));
    }

    /**
     * "Talk to a person": the assistant's conversation goes to the managers
     * now. Nothing to do when it is theirs already.
     */
    public function handoff(Request $request): JsonResponse
    {
        $conversation = $this->conversationOr404($request);

        ConversationActions::handOff($conversation, 'The visitor asked for a person.');

        return response()->json(['conversation' => $this->conversationJson($conversation->refresh())]);
    }

    /**
     * 👍 / 👎 for a closed conversation, and then — the same call again —
     * a comment. Told in the topic (AnnounceRating).
     */
    public function rate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rating' => ['required', 'string', 'in:'.Conversation::GOOD.','.Conversation::BAD],
            'comment' => ['nullable', 'string', 'max:1000'],
        ], [
            'rating.*' => 'Choose 👍 or 👎.',
            'comment.max' => 'The comment may not be longer than :max characters.',
        ]);

        $conversation = $this->conversationOr404($request);
        abort_if(! $this->asksRating($conversation), 422, 'There is nothing to rate yet.');

        $comment = is_string($data['comment'] ?? null) && trim($data['comment']) !== '' ? trim($data['comment']) : null;
        $wasRated = $conversation->ratedSinceClosed();

        $conversation->forceFill([
            'rating' => $data['rating'],
            // A comment sent once stays when only the thumb changes.
            'rating_comment' => $comment ?? ($wasRated ? $conversation->rating_comment : null),
            'rated_at' => now(),
        ]);

        if ($conversation->isDirty(['rating', 'rating_comment']) || ! $wasRated) {
            $conversation->save();
            AnnounceRating::dispatch($conversation->id);
        }

        return response()->json(['conversation' => $this->conversationJson($conversation)]);
    }

    /**
     * Asked once a conversation is closed (config rating), when anyone —
     * a manager or the assistant — answered in it.
     */
    private function asksRating(Conversation $conversation): bool
    {
        return config('threadlive.rating', true) === true
            && $conversation->status === ConversationStatus::Closed
            && $conversation->messages()->where('direction', Direction::Agent)->exists();
    }

    /**
     * @return array{status: string, unread: int, email: string|null, active: bool, handler: string, assistant_typing: bool, rating: array{value: string|null, comment: string|null}|null}
     */
    private function conversationJson(Conversation $conversation): array
    {
        return [
            'status' => $conversation->status->value,
            'unread' => $conversation->unreadCount(),
            'email' => $conversation->email,
            'active' => $this->isLive($conversation),
            // 'ai': the assistant answers — the widget offers "Talk to a person".
            'handler' => $conversation->withAssistant() ? Conversation::AI : Conversation::HUMAN,
            'assistant_typing' => $conversation->withAssistant() && AnswerWithAssistant::isTyping($conversation->id),
            // Null: no rating asked. value null: asked, not given since the close.
            'rating' => $this->asksRating($conversation)
                ? ($conversation->ratedSinceClosed()
                    ? ['value' => $conversation->rating, 'comment' => $conversation->rating_comment]
                    : ['value' => null, 'comment' => null])
                : null,
        ];
    }

    /** Worth polling for with the panel closed: not closed, and recent. */
    private function isLive(Conversation $conversation): bool
    {
        $hours = max(0, (int) config('threadlive.live_hours', 24));

        return $conversation->status !== ConversationStatus::Closed
            && $conversation->last_activity_at !== null
            && $conversation->last_activity_at->gt(now()->subHours($hours));
    }

    /**
     * @return array{id: int, direction: string, body: string, created_at: string|null, author: string|null, client_msg_id?: string|null, ai?: true, attachments?: list<array<string, mixed>>}
     */
    private function messageJson(Message $message): array
    {
        // A reply translated for the visitor (/translate) reaches them in
        // their language; the manager's original stays in the topic.
        $body = $message->direction === Direction::Agent && is_string($message->translation['text'] ?? null)
            ? $message->translation['text']
            : $message->body;

        $json = [
            'id' => $message->id,
            'direction' => $message->direction->value,
            'body' => $body,
            'created_at' => $message->created_at?->toIso8601ZuluString('millisecond'),
            'author' => $message->direction === Direction::Agent && config('threadlive.show_agent_name', true)
                ? $message->agent_name
                : null,
        ];

        if ($message->direction === Direction::Visitor) {
            $json['client_msg_id'] = $message->client_msg_id;
        }

        // Written by the AI assistant: the widget marks it so.
        if ($message->by_assistant) {
            $json['ai'] = true;
            $json['author'] = $message->agent_name;
        }

        if ($message->attachments !== null && $message->attachments !== []) {
            $json['attachments'] = array_map(
                fn (array $file) => Attachments::forVisitor($message, $file),
                array_values($message->attachments),
            );
        }

        return $json;
    }
}
