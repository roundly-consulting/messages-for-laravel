<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\Channel;
use Illuminate\Database\Eloquent\BroadcastableModelEventOccurred;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Messages\Enums\MessageType;
use RoundlyConsulting\Messages\Enums\ParticipantRole;
use RoundlyConsulting\Messages\Events\ParticipantTyping;
use RoundlyConsulting\Messages\Facades\Messages;
use RoundlyConsulting\Messages\Http\Resources\MessageResource;
use RoundlyConsulting\Messages\Http\Resources\ParticipantResource;
use RoundlyConsulting\Messages\Http\Resources\ThreadResource;
use RoundlyConsulting\Messages\Models\Message;
use RoundlyConsulting\Messages\Models\Participant;
use RoundlyConsulting\Messages\Models\Thread;
use RoundlyConsulting\Messages\Notifications\NewMessageNotification;
use RoundlyConsulting\Messages\Support\BroadcastChannels;
use RoundlyConsulting\Messages\Tests\Models\Company;
use RoundlyConsulting\Messages\Tests\Models\ContractPerson;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (messages-for-rust-laravel) copies byte-identical: the three
 * tables' SQLite schema, and the wire of a fixed scenario — direct keys, channel names, broadcast
 * channels/names/payloads, resources, read receipts and unread counts, the notification payload
 * and error messages. Time is frozen on whole seconds. Run with MESSAGES_WRITE_CONTRACT=1 to
 * rewrite them. Only the default key types on SQLite produce them.
 */

function messagesContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('MESSAGES_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function messagesContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

function messagesContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

/**
 * @param  Channel|string|array<int, Channel|string>  $channels
 * @return list<string>
 */
function messagesContractChannels(Channel|string|array $channels): array
{
    $channels = is_array($channels) ? $channels : [$channels];

    return array_values(array_map(static fn (Channel|string $channel): string => $channel instanceof Channel ? $channel->name : $channel, $channels));
}

beforeEach(function (): void {
    $defaults = KeyType::fromConfig('messages.key_type') === KeyType::BigInt
        && KeyType::fromConfig('messages.primary_key_type') === KeyType::BigInt;

    if (Schema::getConnection()->getDriverName() !== 'sqlite' || ! $defaults) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['messaging_threads', 'messaging_messages', 'messaging_participants'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    messagesContract('schema.sqlite.json', messagesContractJson($tables));
});

it('matches the wire contract fixture', function (): void {
    // The morph names the Rust twin stores: its fixture models and its own three models. The
    // fixtures' morph names are their class basenames, so PHP's basename renderings (the context
    // resource, the quoted sender, the notification's sender_type) read as the Rust morph names.
    $previous = Relation::morphMap();
    Relation::morphMap([
        'ContractPerson' => ContractPerson::class,
        'Company' => Company::class,
        'messaging_thread' => Thread::class,
        'messaging_message' => Message::class,
        'messaging_participant' => Participant::class,
    ]);

    config()->set('messages.broadcasting.enabled', true);
    config()->set('messages.system-messages.enabled', true);

    $this->travelTo(CarbonImmutable::parse('2026-01-02 03:04:05'));

    $broadcasts = [];
    $step = 'setup';

    Event::listen(BroadcastableModelEventOccurred::class, static function (BroadcastableModelEventOccurred $event) use (&$broadcasts, &$step): void {
        $channels = messagesContractChannels($event->broadcastOn());

        if ($channels === []) {
            return;
        }

        $broadcasts[] = [
            'step' => $step,
            'event' => $event->broadcastAs(),
            'channels' => $channels,
            'payload' => $event->broadcastWith(),
        ];
    });

    Event::listen(ParticipantTyping::class, static function (ParticipantTyping $event) use (&$broadcasts, &$step): void {
        $broadcasts[] = [
            'step' => $step,
            'event' => $event->broadcastAs(),
            'channels' => messagesContractChannels($event->broadcastOn()),
            'payload' => $event->broadcastWith(),
        ];
    });

    $tick = function (string $name) use (&$step): void {
        $this->travel(1)->seconds();
        $step = $name;
    };

    try {
        $ada = ContractPerson::create(['name' => 'Ada']);
        $bob = ContractPerson::create(['name' => 'Bob']);
        $cy = ContractPerson::create(['name' => null]);
        $acme = Company::create();

        $tick('direct');
        $direct = Messages::direct($ada, $bob);

        $tick('group');
        $crew = Messages::start('Crew')->for($acme)->withParticipants([$ada, $bob])->create();

        $tick('send');
        $hello = Messages::send($crew, $ada, 'Hello crew, this is the first message of our shared thread.');

        $tick('reply');
        $reply = Messages::to($crew)->from($bob)->replyingTo($hello)->send('Hi Ada');

        $tick('direct-send');
        $ping = Messages::send($direct, $bob, 'ping');

        $tick('add');
        Messages::thread($crew)->participants()->add($cy, by: $ada);

        $tick('read');
        Messages::markRead($crew, $bob);

        $tick('after-read');
        $late = Messages::send($crew, $ada, 'Anyone there?');

        $tick('edit');
        Messages::message($hello)->edit('Hello crew!', by: $ada);

        $tick('unsend');
        Messages::message($reply)->delete(by: $bob);

        $tick('restore');
        $reply->restore();

        $tick('unsend-again');
        Messages::message($reply)->delete(by: $bob);

        $tick('typing');
        Messages::thread($crew)->typing($ada);

        $tick('rename');
        Messages::thread($crew)->rename('Crew HQ', by: $ada);

        $tick('promote');
        Messages::thread($crew)->participants()->setRole($bob, ParticipantRole::Admin, by: $ada);

        $tick('leave');
        Messages::thread($crew)->participants()->leave($cy);

        $tick('public');
        $lobby = Messages::start('Lobby')->public()->everyoneCanJoin()->withParticipants([$cy])->create();

        $tick('read-direct');
        Messages::markRead($direct, $ada);

        $tick('resources');
        $request = Request::create('/');

        $crew->refresh();
        $messages = $crew->messages()->withTrashed()->with('sender')->orderBy('created_at')->orderBy('id')->get();

        $inbox = static fn (ContractPerson $person): array => array_map(
            static fn (Thread $thread): array => ThreadResource::make($thread)->resolve($request),
            Messages::inboxFor($person, page: 1)->items(),
        );

        $crewWithContext = Thread::query()->with('context')->findOrFail($crew->getKey());

        $wire = [
            'direct_keys' => [
                'pair' => Thread::directKeyFor($ada, $bob),
                'pair_reversed' => Thread::directKeyFor($bob, $ada),
                'self' => Thread::directKeyFor($ada, $ada),
                'in_context' => Thread::directKeyFor($ada, $bob, $acme),
                'stored' => $direct->direct_key,
            ],
            'channels' => (function () use ($ada, $crew): array {
                $names = [
                    'participant' => Messages::channels()->participant($ada),
                    'thread' => Messages::channels()->thread($crew),
                ];

                config()->set('messages.broadcasting.threads.per-participant-channel', 'messaging.participant.{alias}.{id}');
                $names['alias'] = BroadcastChannels::participant('ContractPerson', '7');
                $names['alias_unsafe'] = BroadcastChannels::participant('App\\Models\\User', '7');

                config()->set('messages.broadcasting.threads.per-participant-channel', 'messaging.participant.{type}.{id}');
                $names['type'] = BroadcastChannels::participant('ContractPerson', '7');

                config()->set('messages.broadcasting.threads.per-participant-channel', 'messaging.participant.{name}.{id}');
                $names['name'] = BroadcastChannels::participant('team_member', '7');

                return $names;
            })(),
            'broadcasts' => $broadcasts,
            'messages' => array_map(
                static fn (Message $message): array => MessageResource::make($message)->resolve($request),
                $messages->all(),
            ),
            'inbox' => [
                'ada' => $inbox($ada),
                'bob' => $inbox($bob),
                'cy' => $inbox($cy),
            ],
            'thread_with_context' => ThreadResource::make($crewWithContext)->resolve($request),
            'thread_bare' => ThreadResource::make(Thread::query()->findOrFail($lobby->getKey()))->resolve($request),
            'participants' => array_map(
                static fn (Participant $participant): array => ParticipantResource::make($participant)->resolve($request),
                $crew->participants()->withTrashed()->with('participant')->orderBy('id')->get()->all(),
            ),
            'unread' => [
                'ada' => ['crew' => Messages::unreadCount($ada, $crew), 'direct' => Messages::unreadCount($ada, $direct), 'all' => Messages::unreadCount($ada), 'acme' => Messages::unreadCount($ada, context: $acme)],
                'bob' => ['crew' => Messages::unreadCount($bob, $crew), 'direct' => Messages::unreadCount($bob, $direct), 'all' => Messages::unreadCount($bob), 'acme' => Messages::unreadCount($bob, context: $acme)],
                'cy' => ['crew' => Messages::unreadCount($cy, $crew), 'all' => Messages::unreadCount($cy)],
            ],
            'read_receipts' => [
                'hello_seen_by' => $crew->seenBy($hello->fresh())->pluck('id')->all(),
                'late_seen_by' => $crew->seenBy($late->fresh())->pluck('id')->all(),
                'ping_read_by_ada' => $ping->fresh()->isReadBy($ada),
                'ping_read_by_bob' => $ping->fresh()->isReadBy($bob),
                'late_read_by_bob' => $late->fresh()->isReadBy($bob),
            ],
            'previews' => [
                'latest_crew' => $crew->latestMessagePreview(),
                'latest_direct' => $direct->fresh()->latestMessagePreview(),
                'unsent' => $reply->fresh()->preview(),
            ],
            'notification' => (new NewMessageNotification($late))->toArray($bob),
            'notification_system' => (new NewMessageNotification($messages->firstWhere('type', MessageType::System)))->toArray($bob),
            'errors' => [
                'send_after_leaving' => messagesContractError(static fn () => Messages::send($crew, $cy, 'still here?')),
                'reply_across_threads' => messagesContractError(static fn () => Messages::to($direct)->from($ada)->replyingTo($hello)->send('wrong thread')),
                'direct_is_closed' => messagesContractError(static fn () => Messages::thread($direct)->participants()->add($cy)),
                'ownership_by_transfer' => messagesContractError(static fn () => Messages::thread($crew)->participants()->setRole($bob, ParticipantRole::Owner, by: $ada)),
                'owner_must_transfer' => messagesContractError(static fn () => Messages::thread($crew)->participants()->leave($ada)),
                'requires_role' => messagesContractError(static fn () => Messages::thread($crew)->participants()->setRole($bob, ParticipantRole::Member, by: $bob)),
                'not_a_participant' => messagesContractError(static fn () => Messages::markRead($direct, $cy)),
                'not_the_owner' => messagesContractError(static fn () => Messages::thread($crew)->participants()->transferOwnership($bob, $ada)),
                'direct_has_no_roles' => messagesContractError(static fn () => Messages::thread($direct)->participants()->setRole($bob, ParticipantRole::Admin)),
                'already_deleted' => messagesContractError(static fn () => Messages::message($reply->fresh())->edit('again')),
                'edit_by_other' => messagesContractError(static fn () => Messages::message($hello->fresh())->edit('mine now', by: $bob)),
                'message_in_another_thread' => messagesContractError(static fn () => Messages::thread($direct)->message($hello)),
                'join_closed_thread' => messagesContractError(static fn () => Messages::thread($crew)->participants()->add($cy, by: $cy)),
            ],
        ];

        $tick('prune');
        $this->travel(100)->days();
        $wire['pruned'] = Messages::prune(90, $crew);
        $wire['after_prune'] = [
            'crew_latest' => $crew->fresh()->latest_message_id,
            'crew_remaining' => $crew->messages()->withTrashed()->count(),
            'unread_bob_crew' => Messages::unreadCount($bob, $crew),
        ];

        // Nested resources serialise lazily: encode while the morph map is still in place.
        $json = messagesContractJson($wire);
    } finally {
        Relation::morphMap($previous, false);
    }

    messagesContract('wire.json', $json);
});
