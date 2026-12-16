<?php

declare(strict_types=1);

namespace NeuronAI\Tests\A2A\Stub;

use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Agent\Events\AIInferenceEvent;
use NeuronAI\Agent\Nodes\AgentStartNode;
use NeuronAI\Workflow\Interrupt\WaitForEventRequest;

/**
 * Asked to "Wait for my consent.", it pauses on its own, for an event only the app can send.
 */
class WaitingAgent extends Agent
{
    protected function entryNodes(): array
    {
        return [new class () extends AgentStartNode {
            public function __invoke(AgentStartEvent $event, AgentState $state, AgentResources $resources): AIInferenceEvent
            {
                if ($event->messages[0]->getContent() === 'Wait for my consent.') {
                    $this->interrupt(new WaitForEventRequest('consent'));
                }

                return parent::__invoke($event, $state, $resources);
            }
        }];
    }
}
