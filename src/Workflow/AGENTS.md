# Workflow Module

Neuron's event-driven orchestration foundation. Agent and RAG are compositions built on it; nothing here knows about AI providers, chat or tools.

## Core model

A workflow routes events through nodes until a `StopEvent`. A node's `__invoke()` input type determines routing; the engine owns admission and lifecycle transitions, and the segment it opens for each execution owns traversal, durable replay and suspension, while nodes stay unaware of workers, HTTP requests, queues or cloud platforms.

```php
$state = Workflow::make(state: $state)
    ->setWorkflowId($orderId)
    ->addNodes([new NodeA(), new NodeB()])
    ->run();
```

Subclasses build their graph in the `nodes()` hook, which takes no argument and runs fresh at every execution segment, so the graph is always a function of the current configuration. Middleware wraps node execution (`addMiddleware(NodeClass::class, ...)`, subclass-aware, or `addGlobalMiddleware()`): it shapes events before a node acts, while flow control and I/O belong to nodes. Keep platform integration outside middleware and branch runners; the returned lifecycle outcome is the integration boundary.

## State and resources

State is what a run knows; resources are what it can use. `WorkflowState` is persisted with every step. `WorkflowResources` holds the services of one execution segment (clients, connections, a conversation), built once per segment by the `resources()` hook or a `setResources()` factory and never persisted: a continuation builds them again.

```php
class ReportResources extends WorkflowResources
{
    public function __construct(public readonly ReportClient $client)
    {
        parent::__construct();
    }
}

class ReportWorkflow extends Workflow
{
    protected function resources(): ReportResources
    {
        return new ReportResources(new ReportClient());
    }
}

class FetchNode extends Node
{
    public function __invoke(StartEvent $event, WorkflowState $state, ReportResources $resources): FetchedEvent
    {
        $state->set('report', $resources->client->fetch());

        return new FetchedEvent();
    }
}
```

A node declares them as an optional third `__invoke()` parameter, typed `WorkflowResources` or a subclass; a node asking for a subclass the workflow does not provide fails when the graph is built. Middleware receive them as the fourth argument of `before()` and `after()`, and what one of them changes is what the others and the nodes see for the rest of the segment. Nodes are built without services, so they stay constructible outside a workflow. `set()`, `get()` and `has()` hold loose values for a composition that needs no subclass.

## Suspend, inspect, resume

Nodes pause through focused helpers, each producing a portable `InterruptRequest` (`WaitForEventRequest`, `SleepUntilRequest`, `ApprovalRequest`, or your own serializable subclass):

```php
$payload = $this->awaitEvent('order.approved', expiresAt: $deadline);
$this->sleepUntil($wakeAt);
$payload = $this->interrupt(new MyApprovalRequest(...));
```

A resumed node runs again from the top, and a node may wait more than once. Each answer is recorded with its step, so every wait the node already passed returns its own answer and the new one reaches the wait that asked for it. A wait is identified by its order in the node, counted apart inside each `memoize()` closure because a recorded closure is skipped. The node must therefore reach its waits in the same order every time: one that reaches a new wait before the one being answered, or that finishes or records a new `memoize()` value before reaching it, fails with `WorkflowException` instead of losing the answer. The answer stays accepted, so an inputless `resume()` recovers the run once the node reaches that wait again, and `isResuming()` never decides whether a wait is reached. Code between waits runs again whenever the node does, so side effects belong inside `memoize()`.

A workflow exposes one current interruption through `$state->getInterruptRequest()`. Requests have positive, run-scoped IDs for correlation; callers do not address response maps by ID.

- `run(ExecutionRequest::resume($payload))` answers the current interruption with one plain array. `resume([])` supplies an empty answer; `resume()` supplies no answer and handles recovery or a due deadline. On a run marked running with no lease it takes the run over even while its process still works: call it only once that process is gone.
- `run(ExecutionRequest::signal('order.approved', $payload))` answers the same current interruption, additionally requiring its event name to match. A mismatch throws without persisting the payload. Signals are neither broadcast nor queued for future or deferred waits.
- `submitInputs($payload, $translator)` returns a `PendingExecution` holding the workflow and an immutable `ExecutionRequest` with the answer and observed run/attempt fences; the Workflow supplies its fixed address. The translator is optional: omit it for a native response payload, including `[]`, or supply it to translate an external payload. Chain `->run()` or `->events()` on the result. Native Agent approval/tool-result helpers return the same pending execution type. Submission and creating a stream do not execute nodes or write persistence.


A node reads the parallel branch it runs in from `$this->branchId`, null outside a branch; the branch is not part of the state. Parallel branches expose interruptions sequentially. The default `SequentialBranchRunner` stops at the first interruption. `AsyncBranchRunner` stops starting new nodes but drains nodes already running, including their streams and memo writes, to their terminal result or interruption. Each result is persisted. Concurrent requests wait in arrival order on their branch step records; control holds only deferred step IDs and the current request. Resolving the current step promotes the oldest deferred request, before any new interruption from that step. An accepted reply reaches its waiting node before other branches start new nodes.

The current request blocks later requests, including their deadlines. A deferred deadline keeps its original value; it is evaluated by inputless continuation only after that request becomes current. This design requires no live fibers across segments and does not cancel running external operations. A node may take time to reach its boundary: memoization persists an operation but is not a traversal suspension point.

`run(?ExecutionRequest $request = null)` always returns state; `events()` has the same arguments and always returns a lazy generator. Use `ExecutionRequest::start($event, runId:)`, `::resume($payload, expectedRunId:, expectedExecutionAttempt:)`, or `::signal($name, $payload, expectedRunId:, expectedExecutionAttempt:)`. Import the request from `NeuronAI\Workflow\Executor`.

Requests are independent read-only envelopes, not staged fields on Workflow. Constructing another request cannot overwrite an earlier one. Without a request, the terminals start, or automatically recover a failed run that the same start event began; a failed run another start event began refuses them with `RunInFlightException`. Explicit starts without a reserved run ID select a new generation; reserved starts refuse existing generations, except that one with `recoverFailed: true` recovers its own run when it failed or its process died (lease expired). Inputless resume handles recovery (of a run marked running with no lease, only once its process is gone), due deadlines, or retained completion.


A duplicate request is refused while its run is still persisted, never executed twice. A retried reserved start fails with `RunInFlightException` naming its run and the verb that reaches it, unless it asks to recover its own dead run; a retried resume carrying the run ID and execution attempt its caller observed fails as stale, also when its run ends or is replaced between the two reads of its admission. Neither replays the original response: read the result through `inspect()` or a retained completion. A clean completion deletes the run by default, so a reserved start redelivered after it runs again: opt into `retainCompletionUntilAcknowledged()` where a delivery can be repeated after completion. A resume that may be retried must carry both fences from what the caller saw. `submitInputs()` captures them when called, so a repeated HTTP request picks up the new attempt, unless its translator matches the answer to the current interrupt's IDs, as the AG-UI and Vercel translators do.

Whatever the engine refuses because of the state a run is in throws `WorkflowRefusedException`, and its `reason` is a `RefusalReason`: `RunInFlight`, `NoRun`, `StaleRun`, `StaleAttempt`, `Executing`, `NotAwaited`, `Completed`, `NotCompleted` or `Conflict`. Callers route on the reason, never on the message. A segment whose write is refused because it lost its run reports `StaleAttempt` too. `RunInFlightException` and `StaleWorkflowRunException` are refusals that also describe the generation they met. A request's `validate()` rejects an answer in its own words and the engine reports it as `NotAwaited`. Corrupted records and programming errors stay plain `WorkflowException`, and a node's own exception is a failure of the run, not a refusal.

## Platform-owned coordination

The core has no scheduler interface and no suspend/resume/complete callbacks. A platform SDK is an invocation gateway: reconstruct the workflow and its live dependencies through its own factory, configure persistence, serializer, lease and completion retention, build a resume request and call `run($request)`, inspect the returned status, run ID, execution attempt and current interruption, then reconcile its own timers, subscriptions and jobs. HTTP round trips, queue workers and CLI loops are equivalent callers; platform transport details never enter Workflow persistence, and factory identity enters it only as the run's tag (`ExecutionRequest::start(tag:)`), which the engine carries without reading: an SDK may store there the name of the definition that started the run and compare it, through `inspect()`, with the one a later message names; an SDK may use its stable delivery ID as the reserved run ID of a start, with `recoverFailed: true` so a redelivery after a failure or a killed worker finishes the run from its last committed step.

The complete `InterruptRequest` stays authoritative in Workflow persistence; a platform stores only the projection it needs to route work (`workflowId`, `runId`, `interruptId`, type, event name, deadline). A delivery job retains the observed run ID and execution attempt and passes both fences to `ExecutionRequest::resume($payload, ...)`; retries must not rematch by name against a later wait. Accepted input remains immutable until its node settles. Timer jobs use the current request's deadline and invoke a fenced resume request without a payload. Reconstruction is the factory's job.

## Standalone engine

`WorkflowEngine` inspects, abandons and acknowledges runs by workflow ID without an Agent or Workflow definition:

```php
$engine = new \NeuronAI\Workflow\WorkflowEngine($persistence);
$snapshot = $engine->inspect($workflowId);
$engine->abandon($workflowId, $snapshot->runId, $snapshot->executionAttempt);
$engine->acknowledge($workflowId, $completedRunId);
```

Only `PersistenceInterface` is required. The optional second constructor argument is a `Serializer`, defaulting to `PhpSerializer`; use the same serializer as the executing workflow. The engine keeps nothing between calls, and every workflow ID is validated where it enters the engine, so reserved `__` partitions are refused on every path. `inspect()` reads fresh control and the run's ignition through an independent run store and returns `WorkflowRunSnapshot` or null; the snapshot carries `startEvent`, the run's original input, as its own copy, `leaseExpiresAt`, the Unix time at which the lease on the run expires or null when it has none, `deferredInterrupts`, how many interruptions wait behind the current one, and `tag`, the caller's own label for the run, 1 to 255 characters without control characters. `ExecutionRequest::start(tag:)` sets it: the engine stores it with the run's ignition, never reads it and never changes it, so a start that recovers a run leaves that run's tag as it was, and a run started without one, or saved before tags existed, shows null. A run that ends or is replaced between the two reads is read again, and a control record without its ignition raises `WorkflowException`. Inspection performs no writes. A Workflow builds its engine for every call from its configured persistence and serializer, and its `inspect()`, `abandon()` and `acknowledge()` pass the bound identity. These by-ID verbs are the raw path: Agent's own verbs add guards, such as refusing to abandon a run that waits for a tool call's approval or result. Null means no current persisted run; it does not distinguish never-started workflows from completed runs already cleaned up. Frontend formatting belongs to the protocol adapters (`AGUIAdapter::hydrate()`), full transcripts to `MessageStoreInterface::loadAll()`.

## One partition, optimistic ownership

All records for a workflow ID live in one persistence partition:

| key | purpose |
|---|---|
| `__ignition` | immutable start event, run ID and tag |
| `__control` | mutable lifecycle authority: run ID, status, execution attempt, lease deadline, next interrupt ID, current interruption with its accepted input, deferred step IDs |
| `<runId>/__checkpoint` | the suspended run's state |
| `<runId>/__outcome` | the retained terminal state (completion retention only) |
| `<runId>/<stepId>` | durable step result or marker (branch steps hash their parent-fork path) |
| `<runId>/<stepId>::<memo>` | durable memo result |

`PersistenceInterface` offers `get()` plus three atomic intents, `initializeIfAbsent()`, `writeIfUnchanged()` and `deleteIfUnchanged()`; there is no unconditional runtime write or delete. Every mutation is derived from a byte-exact read of `__control` and commits only if control still holds that value:

```text
read control A -> calculate transition -> write only if control is still A
```

A successful claim increments the execution attempt; an older process may finish local work but can no longer commit a step, memo, suspension, failure or cleanup. `__control` never carries workflow state (checkpoint and outcome are separate records written in the same conditional write, keyed under the run ID, so an older process reads its own generation's state or nothing). The backend treats keys and values as opaque strings and understands nothing about runs. `WorkflowRunStore` is the internal boundary that owns reserved keys, serialization, the control snapshot, conditional writes and a segment-local record cache; `StepMemoizer` is a step-bound view of it; the engine and the segment work with typed `WorkflowControl` and never touch raw bytes.

`PersistenceListingInterface` adds one read, `partitions($prefix)`: the names of the partitions that hold a record and start with the prefix, each once, in no order, every partition for an empty prefix. The prefix is plain text compared byte by byte, never a pattern, and the list is no snapshot: a partition written or removed while it is built may or may not be in it. Every built-in backend implements it, and a custom backend may. It is a separate interface only so that existing implementations of `PersistenceInterface` keep working; the method moves into `PersistenceInterface` in the next major version, so code that needs it asks for `PersistenceInterface&PersistenceListingInterface`. The SQL backends answer it from the primary key; `RedisPersistence` has to walk every key of its database, so there its cost grows with the whole database, and it finds the keys whatever key prefix or scan option the client has. The engine itself never lists: it reaches a run by its workflow ID. Listing serves what sits on top of the store, such as the `neuron-core/subagents` package, which keeps its ledgers under `__background:` partitions that no workflow ID can take.

Backends: `DatabasePersistence` and `EloquentPersistence` coordinate multiple processes by performing each condition check and its mutation in one transaction; `RedisPersistence` uses one hash per partition and atomic Lua scripts for the same guarantees. `InMemoryPersistence` is process-local; `FilePersistence` gives restart durability for controlled single-process use only and is deliberately not a worker-farm lock manager. Its file names keep the workflow ID's letter case, so on a case-insensitive filesystem (the macOS and Windows defaults) IDs that differ only by case share one file. Serializers return raw bytes; transport encoding belongs to persistence. Constructing a backend performs no I/O: `FilePersistence` creates its directory on the first write.

The store must be as trusted as the code. `PhpSerializer` and `IgbinarySerializer` decode records with no class restriction, so whoever can write to the store can make a worker instantiate any class, and a gadget chain in the application's dependencies turns that into code execution. Credentials only the application uses close that path: a database user or Redis ACL user of its own, or a directory only it can write. That is the developer's decision: recommend it, and never create users, change grants or edit connection settings on their behalf.

`DatabasePersistence` requires a PDO in `PDO::ERRMODE_EXCEPTION` and never changes its attributes; MySQL strict mode is checked at the first write. Inside a transaction the application opened on that PDO, each operation runs in a savepoint and commits or rolls back with the enclosing transaction; a failed operation undoes only its own writes. A rollback therefore erases the run too, with the start marks of tools that already ran, so a request sent again runs them again; until the commit other processes cannot see the run, and workers wait on its row locks. Recommend to the developer, as their decision, a connection of its own for the run store (with SQLite, a database file of its own) and dispatching work after the commit. The PDO's lifetime, including reconnection in long-running workers, is the application's.

`EloquentPersistence` accepts a model class and resolves model queries and the connection at operation time. Creates, updates and deletes use model instances, so model events, scopes, accessors/casts and timestamps participate. A cancelled model mutation throws and rolls back the whole conditional operation. Configure the model with a single primary key, a unique `(partition, key)` constraint and mass assignment for `partition`, `key`, `value`; identifiers hold up to 510 hex characters and values hold base64-encoded bytes. Casts must round-trip those strings. Soft deletes are unsuitable: cleanup must physically remove records. Reads use the write connection, and transactions remain owned by Laravel, including when called inside an application transaction. Model events follow Laravel's normal transaction timing; use after-commit listeners for external effects.

`RedisPersistence` requires optional `ext-redis` and a connected `\Redis` client: `new RedisPersistence($redis, prefix: 'neuron:workflow:')`. The prefix shown is the default; reconnect to the same Redis database and prefix on continuation. The client must be outside a transaction or pipeline. Lua reads and writes preserve opaque bytes independently of client serializer settings. Redis failures raise `PersistenceException`; condition conflicts return `false`. The backend sets no TTL: workflow lifecycle operations own cleanup. Configure Redis persistence and eviction so active and retained runs survive for their required lifetime.

## Durable steps and memoization

Every completed node step is persisted and skipped on replay, except the step that ends the run: the completion is the write that follows it, so it gets no record of its own and runs again if that write is lost. A node that fails before its step commits runs again (failure updates control without writing a failed-step marker). Inside a node, `memoize('name', fn () => ...)` makes an expensive or non-deterministic sub-operation replay-safe; the memo write is fenced by the same control record as step writes. It reuses committed results, it cannot make an uncertain external side effect exactly-once: supply an idempotency key to the external system where that matters. `recallMemo()` is the read-only counterpart for streaming flows.

State recalled for an owned execution (completed steps and deferred interruptions) is data only: executable dependencies come from the segment's resources. Saved outcomes and idle checkpoint polls return persisted data without building resources. Serialization and cloning are separate contracts: parallel branches work on clones, so state subclasses with mutable object properties outside the data array must define how they clone.

## Leases, failures, dead generations

Leases are opt-in (`setLeaseTimeout()`; `Agent` holds a ten-minute one by default). The deadline lives inside `__control`, and every step commit renews it in full in the same conditional write; suspension and caught failure clear it. Inside a node, a memo commit carries a renewal once half of the lease has passed, and so does `heartbeat()`, which a long loop calls as it goes and which writes nothing before then. A heartbeat is fenced like every write: once another process has taken the run over it throws `WorkflowRefusedException`, so the node stops instead of finishing work it can no longer commit; without a lease, or with the node run in isolation, it does nothing. A process killed with no chance to write leaves the record `running`: without a lease only `run(ExecutionRequest::resume())` can take it over, or `abandon()` discard it, and only once that process is gone, because either one done while it still works makes its work run twice or get thrown away; with a lease the next ignition supersedes it once the deadline passes. A lease is a crash-overlap safeguard, not proof the prior process died: choose a timeout longer than any node that neither memoizes nor calls `heartbeat()`, and at least twice the longest stretch between two such calls. A single blocking call (one HTTP request, one query) gives the node no chance to renew.

A cycle that never reaches a `StopEvent` runs and persists forever, and every commit renews its lease. A step budget is opt-in (`setMaxSteps()`, or the `maxSteps()` hook): once one of the run's paths, the main one or a parallel branch, goes past that many steps, replayed ones included, the run fails with `WorkflowException`. There is no budget by default, since a workflow may loop on purpose.

A caught failure commits `failed` and leaves the partition in place. A plain `run()` or `events()` recovers that generation (committed steps and memos reused, only the failed step reruns, same run ID) when its start event serializes to the same bytes as the one that began the run. Otherwise it is refused with `RunInFlightException` and the failed run stays until an inputless `resume()` finishes it or `abandon()` drops it; a start event that carries a creation time or a random ID never matches. An Agent's bare `run()` carries no messages, so it recovers a failed turn whatever message began it. Automatic recovery fences the observed failed run and attempt before claiming it. A `running` generation whose lease expired is dead in the same sense. Suspended generations, retained completions and live leases refuse a fresh ignition with `RunInFlightException`, whose message names the verb that settles that state (deliver the awaited input, acknowledge the completion, wait for the lease). `abandon()` discards a paused, failed or dead run without igniting a new one; a retained completion or a fresh lease refuses. With no lease it also discards a run marked running whose process may still be working: call it only once that process is gone. Every sweep is fenced by the control bytes just read, so a recovery worker that claims first keeps the generation.

## Completion

A clean `StopEvent` conditionally deletes the whole partition by default, so completed data does not grow and the workflow ID is free for a new generation. A platform that must survive a lost completion response opts into `retainCompletionUntilAcknowledged()`: the terminal state is committed to `<runId>/__outcome` together with `completed` control, retries replay it without executing nodes, and `acknowledge($runId)` purges that exact generation. Core keeps no permanent history; history belongs to the platform or application.

## Engine, segments and streaming

`WorkflowEngine` admits requests and owns the lifecycle verbs; it never holds a definition. Admission claims the run's next execution attempt and opens a `Segment` for it, which traverses the graph, commits its steps and settles the outcome. Whatever fails inside the segment, building its graph and output included, fails the run. A `BranchRunner` decides only how the branches of a fork run: `SequentialBranchRunner` by default, or `AsyncBranchRunner` for concurrent Amp fibers, set with `setBranchRunner()` or the `branchRunner()` hook. The branches share the segment's nodes, so two branches running concurrently must not reach the same node: a branch that enters a node another branch is running fails the run with `WorkflowException`. Give each branch its own event and node, or keep the sequential runner. Application code uses `WorkflowInterface`. A workflow instance keeps nothing of its segments, so a call made while one is in flight meets the persisted run as another process would: the running generation refuses a new ignition, a live lease refuses an abandon, and an abandoned run fences its segment out.

Nodes may `yield` live output while a segment streams. Every segment builds its own output, a stream adapter and a channel, and discards it with the segment. The adapter converts each item once into `ProtocolEvent` value objects, inside the step that streamed it, so a failing adapter fails the step like a failing node. `events()` always returns a lazy generator. Iteration delivers adapted events to a configured channel as well as yielding them. `run()` always consumes execution and returns final state. Without an adapter the pull path yields the native objects and a channel receives only the segment lifecycle. The segment's persisted outcome selects the adapter's terminal frames: `end()`, `interrupt($request)` or `error($e)`; a failure is committed before its error frames. A consumer that cannot carry an event throws it into the generator, as `SSEEncoder` does, and the segment fails the same way. The Workflow knows no transport: SSE framing is applied at the HTTP edge by `SSEEncoder`, and a channel encodes for its own transport. RedisChannel, PusherChannel, MercureChannel and IQStreamChannel extend `AbstractChannel`, which owns a sequenced JSON envelope `{streamId, sequence, type, data}`, fragmentation, buffering and delivery failure isolation. The stream ID is unique per segment; fragments share their logical event's sequence and carry `{event, index, total, part}` in `data`. Lifecycle payloads contain only `workflowId`. Consumers must reorder by sequence and reconcile gaps from application history; send order is not a transport delivery guarantee. Transports implement `deliver(string $batch)` and optionally `encode()`, `batch()`, `budget()`, `eventBudget()`, `batchBytes()` and `batchSize()`; the base class enforces measured byte limits. SDK transformations must be covered by a conservative `batchBytes()` upper bound. The first transport failure stops ordinary delivery for the segment; termination separately attempts pending data and the terminal event. `CallbackChannel` is a direct lifecycle callback adapter and intentionally bypasses this wire contract. Pusher accepts an application-configured `Pusher\Pusher` client (optional `pusher/pusher-php-server` dependency), delegates encryption and signing to it, and defaults to ten events per batch; encrypted payload limits account for ciphertext expansion. Configure SDK timeouts on that client; partial batches wait for further events or termination. Redis Pub/Sub requires a connected client outside a transaction/pipeline; with `awaitListener`, a segment's first publish waits for a subscriber such as `RedisChannelReader`, which relays one segment to the process holding the client's connection. Mercure accepts an application-configured `Symfony\Component\Mercure\HubInterface` (optional `symfony/mercure` dependency, `^0.8` for the Mercure 1.0 protocol the channel is tested against) and publishes every update as a JSON array of envelopes, private by default. `maxRequestBytes` is the hub's limit on the form-encoded publish request (`max_request_body_size`, 1 MiB by default). `maxRequestsPerSecond`, null by default, paces a hub that limits its publish rate: the first event leaves at once, then one update per slot carries what the segment produced meanwhile; a full update and the end of the segment wait for their slot, and an update refused with 429 is sent again after its `Retry-After`. Waiting freezes the run: once the hub would hold it for more than ten seconds it has not worked off, the channel throws and the segment's stream stops, and a rate below three requests every ten seconds is refused. A paced channel holds a partial update, the last fragment of a large event included, until the next event or the end of the segment. IQStreamChannel accepts the application's `IQStream\IQClient` (optional `neuron-core/iq-stream-php` dependency), which holds the app's key and secret and signs every request, and the ID of the stream the browser's ticket names. Its publisher holds one request open from the segment's first event to its end and writes each envelope as one NDJSON frame without an SSE event name, as soon as it is produced; the longest line the server takes, as the client reports it, is the channel's budget. The terminal envelope closes the IQ stream after its own frame: `end` for a completed or interrupted segment, `fail` for a failed one, so every segment, a resumed one included, needs a stream ID of its own. The client continues the stream over a new request after the server let go of a silent one and resends what a lost connection did not deliver; a refusal, or a server out of reach after its retries, stops the segment's delivery with the client's `IQError`, which carries the server's status and code and never the secret. See [channel wire guidance](../../skills/neuron-streaming/references/channels.md) for consumer ordering and transport extension examples. Yielded output is ephemeral and never replayed; see `src/Agent/Adapters/AGENTS.md`.


## Definition and execution ownership

Workflow retains configuration and resource recipes; nothing calls back into it. Each
owned segment carries an `ExecutionContext` (workflow ID, run ID, attempt and detached
original input), its working state, and a `Graph` of fresh nodes and middleware with
the resources they share, next to its output.
There is no `prepare:` callback, adopted run ID, live state getter or graph
cache on the definition. Read result identity from returned state and live metadata
from observability events' `execution` property; `source` retains the definition.

The graph hook (`nodes()`) and the resource hooks (`resources()`, `streamAdapter()`,
`channel()`) take no argument; `setResources()`, `setStreamAdapter()` and `setChannel()`
take factories. Hooks and factories run once per owned segment; saved outcomes and
idle polls are passive. An adapter or channel holds the state of one segment's
stream, so its factory returns a new one every time. The instance is bound before execution, so these hooks read
the address from `getWorkflowId()`. A factory is a closure every `for()` copy shares, still bound to the
instance it captured: it reads that instance's address, never the copy's. Set a factory that needs the
address on the copy, capturing the ID itself.

`getWorkflowId()` returns the instance address, or null before binding.
`setWorkflowId()` binds an unbound instance and accepts the same ID again, but
rejects a different ID. `for($workflowId)` returns a copy bound to that ID and
never modifies the receiver, so one definition serves every workflow ID; a
declared `workflowId()` accepts only copies for itself. The copy shares the
collaborators the definition holds, set or already resolved, and runs its own
hooks for the rest. The optional constructor ID and the `workflowId()`
declaration hook remain supported. The framework never makes up an address:
executing an unbound Workflow throws `WorkflowException` naming `setWorkflowId()`,
and `events()` throws when called, before returning its generator. Later runs share the workflow ID and have
separate run IDs; the engine does not generate or bind the instance identity, and
it refuses an invalid ID before touching persistence.

`ExecutionRequest` carries execution input and run/attempt fences, not the
workflow address. `inspect()`, `submitInputs()`, `acknowledge()`
and `abandon()` use the instance identity, accept no address override and throw
on an unbound instance like execution. Pending submissions retain the bound Workflow and an independent
request capturing the inspected run and attempt, so later submissions cannot
overwrite their input and another worker's continuation cannot silently retarget it.
Queue jobs
must transport the workflow address separately and bind their reconstructed
Workflow before submitting a continuation. Execution contexts, results, snapshots
and persistence retain identity metadata.

Requests serialize input data at creation. `event()` and `payload()` return detached
copies; context `startEvent()` does likewise. Lazy calls capture input
when created and choose configuration when consumed. Never serialize live clients
or closures into input/state. Configured state seeds are copied as serializable data;
`state()` is a factory for fresh state. State subclasses retain responsibility for
cloning mutable custom properties when used as branch states or returned snapshots.

Configured nodes/middleware are prototypes cloned per execution. Their `__clone()`
contract must detach owned mutable fields while retaining explicitly shared clients.
Use node factories (`fn (): NodeInterface => ...`) or
middleware factories (`fn (): WorkflowMiddleware => ...`) for uncloneable services.
Hook-created nodes/middleware are already fresh and are used directly. Factories
that deliberately return shared objects must support sequential reuse. Resource setters
configure the definition without checking whether a segment is active. Identity
setters always enforce the fixed instance address. Once resolved,
resources, graph, middleware, completion policy and dispatcher stay with that segment.
Listener registration preserves earlier dispatcher snapshots. When the `events()`
generator starts, the Workflow builds its engine from the configured storage and
serializer and resolves the lease, completion policy, branch runner and dispatcher
before admission; persisted ownership arbitrates overlapping calls.
Sharing clients does not imply concurrent safety or protect against direct mutation
of a supplied service. Nodes and middleware read services from the segment's
resources, never from definition settings that may change while the segment runs.


`export()` builds the graph for the definition's start event without admission,
output factories or transport delivery. It builds the segment's state and resources
like an execution does, so their construction must stay free of business effects.
