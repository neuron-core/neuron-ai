<?php

declare(strict_types=1);

namespace NeuronAI\Agent\Interrupt;

use DateTimeImmutable;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Workflow\Interrupt\WaitForEventRequest;

use function array_map;
use function array_values;
use function sprintf;

/**
 * Outbound request carrying the actions that require a human decision before
 * the workflow may proceed. The request is an outbound snapshot for the caller
 * to render and use its ID to address a resume payload; decisions travel
 * inbound as a payload keyed by action id:
 *
 *   ['<callId>' => 'approve' | 'reject' | ['reject', $reason] | 'cancel']
 *
 * A 'cancel' ends the turn: no call of the batch runs and the model is not called again.
 *
 * The request is persisted while active. Its actions and all custom metadata
 * must therefore remain portable values; live services and other runtime
 * objects belong on the node, not in the request.
 */
class ApprovalRequest extends WaitForEventRequest
{
    public const EVENT_NAME = 'approval';

    /**
     * @var array<string, Action>
     */
    protected array $actions = [];

    /**
     * @param string                 $message   Human-readable reason for the interruption
     * @param Action[]               $actions   Actions requiring approval
     * @param DateTimeImmutable|null $expiresAt Optional deadline: the node that raised the request
     *                                          decides what its passing does. ToolNode sets none.
     * @throws WorkflowException When two actions share an id — the decision payload is keyed
     *                           by action id, so a duplicate action would be forever
     *                           undecidable (a silent deadlock).
     */
    public function __construct(
        protected string $message,
        array $actions = [],
        ?DateTimeImmutable $expiresAt = null,
    ) {
        // A human decision is an external event on the "approval" channel;
        // type() is inherited as WaitForEvent.
        parent::__construct(self::EVENT_NAME, $expiresAt);

        foreach ($actions as $action) {
            if (isset($this->actions[$action->id])) {
                throw new WorkflowException(sprintf(
                    'Duplicate approval action id "%s": every action needs a unique id, or its decision cannot be delivered.',
                    $action->id
                ));
            }

            $this->actions[$action->id] = $action;
        }
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * @return Action[]
     */
    public function getActions(): array
    {
        return array_values($this->actions);
    }

    /**
     * @return array<string, mixed>
     */
    protected function metadata(): array
    {
        return [
            'message' => $this->message,
            'actions' => array_map(
                static fn (Action $action): array => $action->jsonSerialize(),
                array_values($this->actions),
            ),
        ];
    }
}
