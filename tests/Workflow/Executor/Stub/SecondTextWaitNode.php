<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Workflow\Executor\Stub;

use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\WorkflowState;

class SecondTextWaitNode extends ConcurrentWaitNode
{
    public function __invoke(SecondTextProcessEvent $event, WorkflowState $state): StopEvent
    {
        return $this->waitInOwnBranch();
    }
}
