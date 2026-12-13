<?php

declare(strict_types=1);

namespace NeuronAI\Workflow\Executor;

use Closure;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Exceptions\WorkflowRefusedException;

/** Durable memoization bound to one node-execution step, and the lease renewal of its run. */
final class StepMemoizer
{
    public function __construct(
        protected WorkflowRunStore $store,
        protected string $stepId,
    ) {
    }

    /**
     * @throws WorkflowException
     * @throws WorkflowRefusedException
     */
    public function memo(string $name, Closure $operation): mixed
    {
        return $this->store->memo($this->stepId, $name, $operation);
    }

    public function get(string $name): mixed
    {
        return $this->store->recallMemo($this->stepId, $name);
    }

    /**
     * @throws WorkflowRefusedException
     * @throws WorkflowException
     */
    public function heartbeat(): void
    {
        $this->store->heartbeat();
    }
}
