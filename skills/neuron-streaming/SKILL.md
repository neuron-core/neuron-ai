---
name: neuron-streaming
description: Stream Neuron AI agent and workflow output to a consumer — iterating native chunks, yielding portable progress events from nodes, attaching a stream adapter for a UI protocol (Vercel AI SDK, AG-UI, SSE) or for Neuron's native vocabulary, and pushing output through a streaming channel when the consumer is not the HTTP response (queue worker, websocket, resumed run). Use this skill whenever the user mentions streaming, stream chunks, TextChunk, real-time responses, SSE, server-sent events, useChat, Vercel AI SDK, AG-UI, CopilotKit, stream adapters, streaming channels, pushing output to a websocket, Redis, Pusher, a Mercure hub or an IQ streaming server, progress events from a workflow node, or testing streamed output. Also trigger for any task involving setStreamAdapter, setChannel, StreamAdapterInterface, NativeAdapter, StreamingChannelInterface, AbstractChannel, CallbackChannel, RedisChannel, PusherChannel, MercureChannel, IQStreamChannel, FakeChannel, ProtocolEvent, SSEEncoder, ActivityStreamEvent, StepStartedStreamEvent, or CustomStreamEvent.
---

# Neuron AI Streaming

This skill covers how output leaves a running agent or workflow and reaches a consumer: the native chunk stream, portable progress events, protocol adapters for UI libraries, and channels for push delivery.

## The Mental Model

A Workflow segment produces a sequence of live objects while it runs. Four independent concerns decide what happens to them:

| Concern | Question it answers | Component |
|---|---|---|
| **Source** | What is emitted? | Provider chunks and events yielded by nodes |
| **Shape** | What does the wire format look like? | `StreamAdapterInterface` via `setStreamAdapter()` |
| **Destination** | Where does it go? | Pull iteration over the generator, or eager delivery through `StreamingChannelInterface` via `setChannel()` |
| **Encoding** | How does it become bytes? | `SSEEncoder` on the HTTP edge; a channel encodes for its own transport |

Adapter and channel compose. The adapter decides the shape, the channel the destination. The Workflow converts each item once into a `ProtocolEvent`. `run()` consumes the pipeline eagerly; `events()` and `Agent::stream()` always return lazy generators. Consumption also delivers adapted events to a configured channel. It never frames bytes: the edge that owns the transport encodes it.

Live output is **ephemeral**. Nothing yielded during a segment is stored in persistence or replayed when a completed step is restored. Chat history is the record the UI reconciles from. Never make correctness depend on a client receiving a streamed item.

## Resources constructed per segment

Use the `streamAdapter()` and `channel()` hooks, or pass a factory to
`setStreamAdapter()` / `setChannel()`; the setters take factories only:

```php
$agent->setStreamAdapter(fn () => new AGUIAdapter($input['threadId'], $input['runId'] ?? null));
$state = $agent->run($request);
```

These factories run only for an owned execution and return a new adapter or channel
for each segment: both hold the state of one segment's stream. There is no Workflow-mutating preparation callback; saved outcomes and idle
polls skip resource construction. The AG-UI run ID is the client's per-request ID from
its input, not Neuron's durable run ID. Lazy calls capture input at creation and
execute during iteration. Setters configure the definition; an active execution keeps
its already resolved resources and graph. This rule applies to Workflow, Agent and RAG
configuration.

## Pull Streaming: Native Chunks

`Agent::stream()` and `Workflow::events()` always return a lazy `Generator`.
Iterate it for output, then read state from `getReturn()`. For eager channel delivery,
use `chat($messages, stream: true)`.

```php
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\UserMessage;

$stream = $agent->stream(new UserMessage('Hello'));

foreach ($stream as $item) {
    if ($item instanceof TextChunk) {
        echo $item->content;
    }
}

$state = $stream->getReturn();
$message = $state->getMessage();
```

Chunk types under `NeuronAI\Chat\Messages\Stream\Chunks`:

| Chunk | Carries |
|---|---|
| `TextChunk` | A piece of assistant text (`content`) |
| `ReasoningChunk` | A piece of model reasoning (`content`) |
| `ToolCallChunk` | A tool call the model decided to make |
| `ToolArgumentChunk` | An argument delta for a tool call (`toolName`, `delta`, `toolCallId`) |
| `ToolResultChunk` | The result of an executed tool |
| `ImageChunk`, `AudioChunk` | Multimodal content |

Every chunk extends `StreamChunk` and exposes `toArray()`.

Without an adapter the generator also yields the portable events described next as their native value objects. Handle them when the application wants to show intermediate activity, or ignore them when only model content matters.

## Yielding Progress From a Node

A node that returns a `Generator` can `yield` any object as live output. It must still `return` its routing `Event` to reach the next node. Yielded values are output, not routing.

```php
use NeuronAI\Agent\Adapters\Events\ActivityStreamEvent;

public function __invoke(ProcessEvent $event, WorkflowState $state): \Generator
{
    yield new ActivityStreamEvent(
        id: $event->jobId,
        type: 'indexing',
        data: ['processed' => 10, 'total' => 100],
    );

    $result = $this->memoize('indexing', fn () => $this->finishIndexing($event));

    return new ResultEvent($result);
}
```

Yield the portable value objects from `NeuronAI\Agent\Adapters\Events` so the node never imports a UI protocol:

| Event | Meaning |
|---|---|
| `StepStartedStreamEvent(name, metadata)` | A named phase began |
| `StepFinishedStreamEvent(name, metadata)` | A named phase ended |
| `ActivityStreamEvent(id, type, data)` | A replaceable progress snapshot; the same `id` updates the previous one |
| `CustomStreamEvent(name, value)` | A named escape hatch with a JSON-serializable value |

Names and IDs cannot be empty. Because yielded output is never replayed, wrap the durable work in `memoize()` and let the progress event be lost on a resumed run.

## Stream Adapters: Shaping Output for a UI Protocol

An adapter turns each live object into zero or more `ProtocolEvent`s: small value objects carrying the event `type` and a JSON-serializable `data` payload (`jsonSerialize()` places the type first). Attach it with `setStreamAdapter()` to produce protocol events instead of native objects. Without a channel these are yielded to the caller; with a channel they are delivered eagerly.

**Built-in adapters** in `NeuronAI\Agent\Adapters`:

- `VercelAIAdapter(?messageId, parts)` for the Vercel AI SDK data stream (`useChat`, `useCompletion`). Pass the latest assistant message ID and parts on a continuation so pending tool parts are not redispatched.
- `AGUIAdapter(threadId, ?runId, messages, state)` for the AG-UI protocol (CopilotKit). `messages` and `state` seed the frontend snapshot.
- `NativeAdapter()` for Neuron's own vocabulary, when the consumer speaks no UI protocol (typically a custom frontend behind a channel). See *Native vocabulary* below.

The two UI protocol adapters expose `getHeaders()` with the HTTP response headers their protocol requires; the native vocabulary requires none. Framing is not the adapter's job: `SSEEncoder::encode($generator)` turns the events into `data:` lines on the HTTP edge and forwards the generator's return value, so the final state is still reachable after streaming. `SSEEncoder::frame($event)` frames a single event.

**Laravel endpoint:** This pull-stream example assumes `MyAgent` has no configured channel, including through its `channel()` hook. `SSEEncoder::encode()` takes a generator; the generator can also deliver to a configured channel during iteration.

```php
use NeuronAI\Agent\Adapters\VercelAIAdapter;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Workflow\Streaming\SSEEncoder;

Route::post('/chat', function (Request $request) {
    $adapter = new VercelAIAdapter();

    // The request runs one segment, so it builds its adapter once and keeps it for the headers.
    $stream = MyAgent::make(workflowId: $request->input('threadId'))
        ->setStreamAdapter(fn (): VercelAIAdapter => $adapter)
        ->stream(new UserMessage($request->input('message')));

    // A generator callback: Laravel echoes and flushes every frame.
    return response()->stream(function () use ($stream) {
        yield from SSEEncoder::encode($stream);
    }, 200, $adapter->getHeaders());
});
```

A complete Laravel or Symfony endpoint (thread authorization, errors mapped to statuses before the first frame, the failure frame after it) is in the **neuron-laravel-integration** and **neuron-symfony-integration** skills.

An adapter holds the state of one segment's stream. The factory runs for every segment, so a suspension and its continuation in one process, as a queue worker runs them, each get their own adapter. Seed a continuation's adapter with what the client already holds: the AG-UI `messages`, the Vercel message and its `parts`.

### Terminal frames

The Workflow selects the terminal from the segment's outcome, so application code never calls these itself:

| Outcome | Adapter method | What the client learns |
|---|---|---|
| Completed | `end()` | The run finished |
| Suspended | `interrupt($request)` | The current `InterruptRequest` the run waits for |
| Failed | `error($e)` | A neutral failure text (override the adapter's protected `errorMessage()` to expose more), then the exception is rethrown to the caller |

With `AGUIAdapter` a suspended stream ends with `RUN_FINISHED` whose `outcome` lists the pending interrupts; with `VercelAIAdapter` it ends with a `tool-approval-request` part per pending call; with `AgentChunkAdapter` it ends with one `interrupt` event carrying the serialized request. Continue native approvals with `$agent->submitApprovalDecisions($decisions)->events()` and deferred tool results with `$agent->submitToolResults($results)->events()`. Both maps use tool call IDs; a result entry contains exactly one `result` value or `error` string. Raw AG-UI and Vercel envelopes still use their protocol translators through `submitInputs()`. See **neuron-tool-approval** and **neuron-frontend-integration** for the inbound round trip.

### Mapping domain events

Every built-in adapter implements `CustomizableStreamAdapterInterface`. Use `mapEvent()` when nodes yield application objects that should stay independent from Neuron's event classes:

```php
$adapter->mapEvent(
    IndexingProgress::class,
    static fn (IndexingProgress $event): ?ActivityStreamEvent => new ActivityStreamEvent(
        id: $event->jobId,
        type: 'indexing',
        data: ['processed' => $event->processed, 'total' => $event->total],
    ),
);
```

The mapper returns a portable event, never a string or protocol array. Return `null` to suppress the event. Matching is by exact class, so a parent-class mapping does not capture subclasses.

Resolution order for a yielded object: a portable event is encoded directly, then an exact-class mapping, then built-in chunk conversion, then the object is ignored.

### Protocol translation

| Portable meaning | AG-UI | Vercel AI SDK | Native |
|---|---|---|---|
| step started / finished | `STEP_STARTED` / `STEP_FINISHED` | transient `data-workflow-step` | `step-started` / `step-finished` |
| activity or progress | `ACTIVITY_SNAPSHOT` | transient `data-workflow-activity` | `activity` |
| named custom data | `CUSTOM` | transient `data-{name}` | `custom` |

Vercel parts are transient, so intermediate information reaches the UI without entering assistant-message history.

### Native vocabulary

`AgentChunkAdapter` is stateless and one-to-one: each yielded object becomes one event named after its kind, there are no start or end frames, and unknown objects are ignored. A chunk's payload is its own `toArray()`, so it always includes `messageId`: the ID of the message the chunk belongs to, the `ToolCallMessage` for a tool call chunk, and `null` on tool result chunks.

| Yielded object | Event `type` | `data` |
|---|---|---|
| `TextChunk`, `ReasoningChunk`, `ImageChunk`, `AudioChunk` | `text`, `reasoning`, `image`, `audio` | `messageId`, `content` |
| `ToolArgumentChunk` | `tool-argument` | `messageId`, `toolName`, `toolCallId`, `delta` |
| `ToolCallChunk`, `ToolResultChunk` | `tool-call`, `tool-result` | `tool`: the serialized `ToolCall` (`callId`, `name`, `inputs`, `result`, approval fields) |
| `StepStartedStreamEvent`, `StepFinishedStreamEvent` | `step-started`, `step-finished` | `name`, `metadata` |
| `ActivityStreamEvent` | `activity` | `id`, `activityType`, `data` |
| `CustomStreamEvent` | `custom` | `name`, `value` |
| Suspended segment | `interrupt` | `request`: the serialized `InterruptRequest` (`interruptId`, `type`, `message`, and `actions` or `toolCalls`) |
| Failed segment | `error` | `message`: the neutral `errorMessage()` text |

`type` is the event discriminator, so a payload never carries a `type` of its own: the activity's type travels as `activityType` and the interrupt request stays nested under `request`. It is the only built-in adapter that carries `ImageChunk` and `AudioChunk`. A completed segment emits no frame: a channel reports it with `stream.completed`, and an SSE response simply closes.

### Custom adapters

Implement `StreamAdapterInterface`: `start()`, `transform(object)`, `end()`, `interrupt(InterruptRequest)`, `error(Throwable)` each return an iterable of `ProtocolEvent`s, and an instance serves one segment. Generate ids with `UniqueIdGenerator::generateId('msg_')` and expose the HTTP headers the protocol needs from the adapter itself. Return an empty iterable from `interrupt()` or `error()` when the protocol cannot express that outcome. Add `MapsStreamEvents` and implement `CustomizableStreamAdapterInterface` to support `mapEvent()`.

## Streaming Channels: Push Delivery

Pull iteration only works when the code driving the generator is also the consumer, typically an HTTP response. Often it is not:

- A queue worker runs the agent and the browser is connected to a websocket, a Redis or Pusher stream, a Mercure hub, or an IQ streaming server.
- A run is resumed after an approval from a different process than the one the client is watching.
- The application calls `run()` or `chat()` and still wants live output somewhere.

Attach a channel with `setChannel()` and an adapter with `setStreamAdapter()`.
`run($request)` consumes execution, delivers protocol events synchronously, and
returns state. `events($request)` and `stream($messages)` always return lazy generators;
iteration sends events to the channel and yields them to the caller. Components
supplied through the protected hooks obey the same rules.

Call `chat($messages, stream: true)` when an eager worker needs provider chunks:
the provider streams its answer to the channel, and `chat()` still returns state.

```php
namespace NeuronAI\Workflow\Streaming\Channel;

interface StreamingChannelInterface
{
    public function send(ProtocolEvent $event): void;                    // the adapter's events, in stream order
    public function interrupted(WorkflowState $state): void;
    public function completed(WorkflowState $state, string $workflowId): void;
    public function failed(Throwable $exception, string $workflowId): void;
}
```

A channel speaks the adapter's protocol, so content delivery needs an adapter:

| Adapter | Channel | `events()` / `stream()` returns |
|---|---|---|
| No | No | Lazy generator of native objects |
| Yes | No | Lazy generator of `ProtocolEvent`s |
| No | Yes | Lazy generator of native objects; channel receives lifecycle during iteration |
| Yes | Yes | Lazy generator; iteration delivers protocol events through `send()` |

The channel encodes for its own transport. Native objects never reach it: a push destination is another system and needs a wire vocabulary, which is exactly what the adapter provides. When the consumer speaks no UI protocol, attach `AgentChunkAdapter`: it is that vocabulary for Neuron's own chunks and events.

The lifecycle methods fire once per segment after the adapter's terminal frames. `interrupted()` receives a clone of the state so the channel can inspect the pending interrupts. The channel receives lifecycle calls even when nothing was streamed, so a zero-item run still reports completion.

### CallbackChannel

`CallbackChannel` wraps up to four closures, one per method. Unset hooks are silent no-ops, so a transport usually needs a single closure. With Laravel Broadcast, for example, the event type is the broadcast name and `data` the payload, sent synchronously because a queued broadcast with several workers loses ordering:

```php
use NeuronAI\Agent\Adapters\VercelAIAdapter;
use NeuronAI\Workflow\Streaming\Channel\CallbackChannel;
use NeuronAI\Workflow\Streaming\ProtocolEvent;

// Inside a queued job: the HTTP request already returned.
$agent = MyAgent::make(workflowId: $threadId)
    ->setStreamAdapter(fn (): VercelAIAdapter => new VercelAIAdapter())
    ->setChannel(fn (): CallbackChannel => new CallbackChannel(
        onSend: fn (ProtocolEvent $event) => Broadcast::private("chat.{$threadId}")
            ->as($event->type)
            ->with($event->data)
            ->sendNow(),
    ));

$state = $agent->chat(new UserMessage($message), stream: true);
```

Without `stream: true`, `chat()` uses buffered model inference; attaching an adapter and channel does not change that inference mode.

For a dedicated transport extend `AbstractChannel` (see *Writing a channel* below). Declare a channel once on the class by overriding the protected `channel()` hook, the same way `streamAdapter()` declares a default adapter. Declare both: a `channel()` hook alone delivers only the lifecycle.

```php
use NeuronAI\Agent\Adapters\AgentChunkAdapter;
use NeuronAI\Workflow\Streaming\Adapter\StreamAdapterInterface;
use NeuronAI\Workflow\Streaming\Channel\CallbackChannel;
use NeuronAI\Workflow\Streaming\Channel\StreamingChannelInterface;
use NeuronAI\Workflow\Streaming\ProtocolEvent;

class MyAgent extends Agent
{
    protected function streamAdapter(): ?StreamAdapterInterface
    {
        return new AgentChunkAdapter();
    }

    protected function channel(): ?StreamingChannelInterface
    {
        return new CallbackChannel(
            onSend: fn (ProtocolEvent $event) => Broadcast::private("chat.{$this->getThreadId()}")
                ->as($event->type)
                ->with($event->data)
                ->sendNow(),
        );
    }
}
```

### RedisChannel

`RedisChannel` publishes the segment on a Redis Pub/Sub channel, the usual fan-out between a worker running the agent and the process holding the client's connection (an SSE endpoint, a websocket server). It needs `ext-redis` and a connected client, the same requirement as `RedisPersistence`.

```php
use NeuronAI\Workflow\Streaming\Channel\RedisChannel;

$agent = MyAgent::make(workflowId: $threadId)
    ->setStreamAdapter(fn (): VercelAIAdapter => new VercelAIAdapter())
    ->setChannel(fn (): RedisChannel => new RedisChannel($redis, "chat:{$threadId}"));

$state = $agent->chat(new UserMessage($message), stream: true);
```

Every message is a JSON envelope `{streamId, sequence, type, data}`. Unwrap it before passing the protocol event to an SSE encoder; forwarding the envelope directly is not the UI protocol. The Redis client must be connected and outside a transaction or pipeline. A publish result of zero subscribers is valid; Pub/Sub does not replay missed messages. Read [Channel wire contract and consumers](references/channels.md) when wiring subscribers, reassembly, or gap recovery.

**One SSE response for a queued run.** When a worker runs the turn and the client needs a single SSE response (the AG-UI `HttpAgent`, Vercel `useChat`), name the channel after a run ID the endpoint mints, give the worker's channel `awaitListener`, and relay it in the endpoint with `RedisChannelReader`:

```php
use NeuronAI\Workflow\Streaming\Channel\RedisChannelReader;

// Worker: the first publish waits up to 5 seconds for the endpoint to subscribe.
->setChannel(fn (): RedisChannel => new RedisChannel($redis, "agent-run.{$runId}", awaitListener: 5))

// Endpoint, after dispatching the job, inside the streamed response:
(new RedisChannelReader($redis, "agent-run.{$runId}"))->listen(function (ProtocolEvent $event): void {
    echo SSEEncoder::frame($event);
    if (ob_get_level() > 0) {
        ob_flush();
    }
    flush();
});
```

`listen()` passes the protocol events of the channel's first segment to the callback and returns at its terminal event. It throws `ChannelReadException` when nothing arrives within its timeout (300 seconds by default: pass `timeout:` above the longest silent step), when the segment started before it subscribed, or when another segment starts before the first one ends (a redelivered job recovering the run): answer with the adapter's `error()` frames. It handles the client's key prefix, sets its own read timeout and closes the connection when it returns; phpredis reconnects on the next command. `awaitListener` defaults to 0 because the wait counts only subscribers of that exact channel: a pattern subscriber or a page that is not listening would delay every segment.

### PusherChannel

`PusherChannel` accepts an application-configured `Pusher\Pusher` instance from the optional `pusher/pusher-php-server` package (`composer require pusher/pusher-php-server:^7.2.4`). The official SDK owns signing, encryption, endpoint settings and HTTP delivery. Configure `host`, `port` and `scheme` on that client for Pusher-compatible servers such as Reverb and Soketi; a custom Guzzle client can be passed as its fifth constructor argument.

```php
use NeuronAI\Workflow\Streaming\Channel\PusherChannel;
use Pusher\Pusher;

$pusher = new Pusher(
    $_ENV['PUSHER_APP_KEY'],
    $_ENV['PUSHER_APP_SECRET'],
    $_ENV['PUSHER_APP_ID'],
    [
        'cluster' => 'eu',
        'timeout' => 5,
        'encryption_master_key_base64' => $_ENV['PUSHER_ENCRYPTION_MASTER_KEY'],
    ],
);

// Inside a queued job: the HTTP request already returned.
$agent = MyAgent::make(workflowId: $threadId)
    ->setStreamAdapter(fn (): VercelAIAdapter => new VercelAIAdapter())
    ->setChannel(fn (): PusherChannel => new PusherChannel(
        client: $pusher,
        channel: "private-encrypted-chat.{$threadId}",
    ));

$state = $agent->chat(new UserMessage($message), stream: true);
```

Each protocol event becomes a Pusher event named by its `type`, carrying the same `{streamId, sequence, type, data}` envelope as Redis. The three lifecycle events carry only `workflowId` in `data`; exception details and workflow state are not exposed.

For encryption, configure a base64-encoded 32-byte master key on the SDK and use a `private-encrypted-*` channel. The SDK encrypts every envelope, including fragments and lifecycle events. Use the encryption-enabled Pusher JavaScript client; it decrypts before invoking event callbacks, so the envelope consumer stays unchanged. The application must authenticate and authorize subscribers before returning `$pusher->authorizeChannel($channel, $socketId)` from its authorization endpoint. Only the per-channel shared secret goes to an authorized subscriber; never expose the master key. An encrypted channel without a configured key fails delivery; it never falls back to plaintext. For ordinary private channels, use `private-*` and omit the encryption key.

Pusher keeps `batchSize: 10` by default, with an independent 10,000-byte event-data limit and `maxRequestBytes: 10_000` request limit. Increasing the request limit does not increase the event limit. Encrypted channels conservatively reserve space for the authentication tag, nonce, base64 and both layers of JSON escaping; encrypted fragments may be smaller and batches may flush before ten events. Partial batches wait until another event fills the batch or the segment ends; choose `batchSize: 1` for immediate delivery.

Use Pusher SDK 7.2.4 or later; earlier releases do not propagate the SDK timeout to HTTP requests. Neuron does not mutate the injected Pusher client or configure its timeouts. Set the SDK's `timeout` option explicitly (five seconds in the example); the SDK passes this timeout per request even when a custom Guzzle client is injected. Configure `connect_timeout` on that Guzzle client if needed.

### MercureChannel

`MercureChannel` publishes the segment to a [Mercure](https://mercure.rocks) hub, where a browser subscribes with a plain `EventSource`. It accepts an application-configured `Symfony\Component\Mercure\HubInterface` from the optional `symfony/mercure` package (`composer require symfony/mercure:^0.8`, the release that speaks the Mercure 1.0 protocol this channel is tested against). The hub object owns the publisher token and the HTTP delivery: it is the service the Symfony Mercure bundle autowires, and `Broadcast::connection('mercure')->getHub()` in a Laravel application that uses the Mercure broadcaster.

```php
use NeuronAI\Workflow\Streaming\Channel\MercureChannel;

// Inside a queued job: the HTTP request already returned.
$agent = MyAgent::make(workflowId: $threadId)
    ->setStreamAdapter(fn (): VercelAIAdapter => new VercelAIAdapter())
    ->setChannel(fn (): MercureChannel => new MercureChannel($hub, "https://example.com/threads/{$threadId}"));

$state = $agent->chat(new UserMessage($message), stream: true);
```

The `data` of every update is a JSON array of envelopes, the same `{streamId, sequence, type, data}` as Redis and Pusher, sent without an SSE event type. Updates are private by default: the hub delivers them only to subscribers whose token grants `subscribe` on the topic, and the topic name protects nothing by itself. The application mints that token, after authorizing the thread. Pass `private: false` only for a hub that serves anonymous subscribers.

A hub limits the size of a publish request, and a managed one (Mercure Cloud) also the requests it accepts per second. State both limits:

```php
// A plan of 4 requests per second and 512KB per message, shared by four concurrent runs.
new MercureChannel($hub, $topic, maxRequestBytes: 512_000, maxRequestsPerSecond: 1.0);
```

- `maxRequestBytes` is the form-encoded request the hub receives: its `max_request_body_size`, 1 MiB by default, which is this parameter's default (`15KB` is exactly 15,000 bytes). Form encoding makes an envelope about 1.5 times its JSON size: a text delta takes about 220 bytes, so 15,000 bytes carry about 65 of them. A larger event is fragmented, one fragment per request.
- `maxRequestsPerSecond` is the share of the hub's publish rate this run may use, null by default. The cap belongs to the hub, so every concurrent run and anything else the application publishes share it: divide the plan's rate by the runs that stream at the same time. The first event leaves at once; afterwards, what the segment produces while the slot is closed leaves in one update when it opens. With null every event is published as it is produced, which suits a hub without a rate limit.

A paced channel waits for its slot when an update is full and at the end of the segment, and sends an update the hub refuses with 429 again after its `Retry-After` (one second when the header is missing). Waiting freezes the run, so it is bounded: once the hub would hold the run for more than ten seconds it has not worked off, the channel throws, the stream stops for that segment like any transport failure, and the run goes on. On a limit of 15,000 bytes and one request per second that is a single event of about 100 KB. A rate below three requests every ten seconds is refused when the channel is built: the end of a segment can need three requests in a row.

PHP has no timer, so a partial update leaves only with the next event or at the end of the segment. The events produced just before a silent step, such as a tool executing, arrive when it ends, and so does the last fragment of a large event. Keep `maxRequestsPerSecond` null where the hub allows it.

A publish blocks the run until the hub answers: configure timeouts on the HTTP client the hub was built with. Failures other than a 429 are not retried.

In the browser, `subscribeToMercure` from `@neuron-core/streaming` takes the `EventSource`, unwraps every update and delivers its events one at a time. Read [Channel wire contract and consumers](references/channels.md) for it, and for driving the AG-UI client or `useChat` from a channel.

### IQStreamChannel

`IQStreamChannel` publishes the segment to an IQ streaming server, which relays it to browsers over plain Server-Sent Events. It publishes through the server's PHP client, which the application requires: `composer require neuron-core/iq-stream-php`. The channel holds one request open from the segment's first event to its end and writes every event into it as soon as it is produced, which is how IQ is meant to be published to.

IQ authorizes every request with a token signed with the app's secret, and the client signs them: the application never builds a token. It takes three moves, and only a string crosses from the endpoint to the job:

1. **One client for the application**, made from `IQ_STREAM_URL`, `IQ_STREAM_APP_KEY`, `IQ_STREAM_APP_SECRET` and, when browsers reach the server at another address, `IQ_STREAM_PUBLIC_URL`. Bind it once in the container, where the framework has one.
2. **The endpoint makes a ticket.** `ticket()` picks a new stream and signs the browser's subscribe token for it. The endpoint dispatches the job with the stream's ID and answers the browser with the ticket.
3. **The job builds the channel** from the client and that ID. It mints nothing: the client signs a short-lived publish token for each request it opens.

```php
use IQStream\IQClient;
use NeuronAI\Workflow\Streaming\Channel\IQStreamChannel;

$iq = IQClient::fromEnvironment();

// The endpoint: a new stream, the job that publishes to it, and the ticket the browser subscribes with.
$ticket = $iq->ticket();
dispatch(new RunAgent($threadId, $message, $ticket->streamId->value));
return $ticket; // JSON: {"streamId", "token", "url", "expiresAt"}; the browser subscribes to its url

// Inside the queued job, with the client from the container and $this->streamId from the dispatch:
$agent = MyAgent::make(workflowId: $threadId)
    ->setStreamAdapter(fn (): AGUIAdapter => new AGUIAdapter($threadId))
    ->setChannel(fn (): IQStreamChannel => new IQStreamChannel($iq, $this->streamId));

$state = $agent->chat(new UserMessage($message), stream: true);
```

Every frame is the same `{streamId, sequence, type, data}` envelope as Redis, Pusher and Mercure, sent without an SSE event name, so the browser's `message` listener receives them all. A terminal envelope closes the IQ stream after its own frame: a completed or interrupted segment ends it, and subscribers get `iq:end`; a failed one fails it, and they get `iq:fail` with the reason `publisher`.

- **Local development publishes to IQ too.** IQ's image is not public, so there is no server to run on a laptop: local development uses the managed IQ service through an IQ app of its own, with that app's URL, key and secret in the local environment and no `IQ_STREAM_PUBLIC_URL`. Production keeps its own app's keys. The worker and the page both reach IQ from the laptop, and nothing else changes. Do not switch to another channel locally: its endpoint and page differ from IQ's.
- **Only the stream ID goes to the job.** Never the client or the ticket: the client holds the app's secret, and a job's arguments wait in the queue as they are. The job takes the client from the container, or makes its own with `IQClient::fromEnvironment()`.
- **One ticket per segment.** A closed stream takes no more frames: a second segment on it is refused with `stream_closed`. Every request that runs the agent makes a new ticket and answers with it, a continuation after an approval or an interruption included, and the browser subscribes to the new one. Do not use the run ID as the stream ID: a continuation and a redelivered job share it.
- **A job that waits in a queue.** A page that subscribes first keeps the stream waiting for its worker for 30 seconds by default, after which the stream fails with `publisher_timeout`. Where the job can wait longer, reserve the stream in the endpoint, `$iq->reserve($ticket->streamId)`: it then waits for its worker for as long as the server waits for an idle stream, two minutes by default.
- **Token lifetime.** The browser's `EventSource` reconnects with the ticket's subscribe token, which lives an hour by default (`ticket(ttl:)`), the longest the server accepts unless its `MAX_TOKEN_TTL_S` says otherwise. The job's tokens are the client's concern: one per request, five minutes each, however long the run.
- **Frame size.** The client's `maxFrameBytes`, 64 KiB by default (`new PublisherOptions(maxFrameBytes:)`), is the longest line the server takes from the app. A larger event is fragmented.
- **Silent steps.** IQ lets go of a publish request that sends nothing for a minute by default, as while a tool runs, and the next event continues the stream over a new request, with nothing lost. The stream itself waits for that event only so long, then closes with `publisher_idle`: for tools that run for minutes, raise the server's limit on idle streams.
- **A short segment closes after three seconds.** The client holds the close of a stream younger than its `minOpen`, three seconds by default, so that a page that subscribes just after a fast segment still receives it. The job waits that long; `new PublisherOptions(minOpen: 0)` skips the wait.
- **Failures.** A refusal (an invalid token, a closed stream, a limit) or a server out of reach after the client's retries stops the segment's delivery with an `IQStream\Exceptions\IQError` that carries the server's status and code and never the secret, reported as `ChannelError`; the run goes on. The client closes the stream with `fail` when the server may still hold it, so the page hears of it at once.
- **Reverse proxy.** The proxy in front of IQ must not buffer request bodies and must allow requests as long as a run: see the Deployment section of IQ's README.

IQ keeps every frame while the stream runs and resumes a reconnecting `EventSource` after the last frame it received, so a page that subscribes after the worker started still gets the stream from its first frame; one that comes after the end gets `iq:gone` and reloads from history. A page that subscribes first makes the stream wait for its worker for a limited time, after which the stream fails with `publisher_timeout` and refuses the worker. In the browser, `subscribeToIQ` from `@neuron-core/streaming` takes the stream's subscribe URL, reads it through the IQ server's own client, and reports through `onGap` a segment that ended without its terminal event: see [Channel wire contract and consumers](references/channels.md).

### Writing and consuming a channel

Extend `AbstractChannel` for a transport with the shared wire contract; `CallbackChannel` remains a direct lifecycle callback adapter, and an `onSend` callback alone receives no lifecycle notifications. The base class serializes each payload once, splits oversized events incrementally, batches encoded bytes, and enforces event and delivery limits. Implement `deliver(string $batch)`; only override the encoding/limit hooks your transport needs.

Read [Channel wire contract and consumers](references/channels.md) for the exact envelope and fragment shapes, `@neuron-core/streaming` consumer examples, extension hooks, and the socket transport example. Do not assume Pusher batches arrive in order or concatenate fragments by arrival order.

### Failure policy

A channel error never fails the workflow. Workflow dispatches `ChannelError` with the exception. After the first transport delivery failure, `AbstractChannel` stops ordinary delivery for that segment; it does not retry uncertain batches. At termination it attempts pending data, then separately attempts the terminal notification even if that flush failed. Terminal delivery is not retried. A channel serves one segment: every segment builds its own through the factory or the hook, with a fresh stream ID.

Clients detect gaps using sequence numbers, bound fragment buffering, and reconcile from application history on a timeout, disconnect, or incomplete segment. Streamed output is not a durable delivery channel.

## Testing Streamed Output

`FakeAIProvider::setStreamChunkSize()` makes chunking deterministic. `FakeChannel` records every delivery: `getSent()` returns the protocol events in stream order, `getSuspensions()`, `getCompletions()` and `getFailures()` the segment lifecycle. `setThrowOnSend()` exercises the failure policy.

```php
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\FakeChannel;

$channel = new FakeChannel();

// The factory returns the same fake, so the test can read what every segment delivered.
$agent = Agent::make()
    ->setThreadId('test-thread')
    ->setStreamAdapter(fn (): VercelAIAdapter => new VercelAIAdapter())
    ->setChannel(fn (): FakeChannel => $channel);
$agent->setAiProvider((new FakeAIProvider(new AssistantMessage('Hello world')))->setStreamChunkSize(5));

$state = $agent->chat(new UserMessage('Hi'), stream: true);

$this->assertSame('Hello world', $state->getMessage()->getContent());
$this->assertNotEmpty($channel->getSent());
$channel->assertCompleted();
```

See the **neuron-test** skill for the provider fake and assertion helpers.

## Related

- **Agent setup** (providers, history, persistence) and the `stream()` / `chat()` entry points: the **neuron-agent** skill.
- **Writing nodes, memoization, and durable resume**: the **neuron-workflow** skill.
- **Approval round trip** (rendering the pending approval, translating client decisions, continuing the run): the **neuron-tool-approval** skill.
- **Frontend tools executed in the browser** (deferred tools, the endpoint, Vercel `useChat`, the AG-UI client, CopilotKit): the **neuron-frontend-integration** skill.
- **Laravel or Symfony apps** (controllers, queue jobs and Messenger handlers, Reverb, Mercure and Redis delivery): the **neuron-laravel-integration** and **neuron-symfony-integration** skills.
