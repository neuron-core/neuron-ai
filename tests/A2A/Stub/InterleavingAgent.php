<?php

declare(strict_types=1);

namespace NeuronAI\Tests\A2A\Stub;

use Closure;
use NeuronAI\Agent\Agent;
use NeuronAI\Workflow\WorkflowRunSnapshot;

/**
 * Lets a test act as another PHP process right after a read of the run, as a race would.
 */
class InterleavingAgent extends Agent
{
    protected static ?Closure $otherProcess = null;

    protected static int $readsLeft = 0;

    /**
     * Runs $otherProcess right after the $reads-th next inspect(), of any copy of the agent. It gets that copy,
     * bound to the conversation's thread.
     */
    public static function afterInspect(?Closure $otherProcess, int $reads = 1): void
    {
        static::$otherProcess = $otherProcess;
        static::$readsLeft = $reads;
    }

    public function inspect(): ?WorkflowRunSnapshot
    {
        $run = parent::inspect();

        if (static::$otherProcess instanceof Closure && --static::$readsLeft === 0) {
            $otherProcess = static::$otherProcess;
            static::$otherProcess = null;
            $otherProcess($this);
        }

        return $run;
    }
}
