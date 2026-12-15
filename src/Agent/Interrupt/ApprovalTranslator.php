<?php

declare(strict_types=1);

namespace NeuronAI\Agent\Interrupt;

use NeuronAI\Workflow\Interrupt\InterruptRequest;
use NeuronAI\Exceptions\InputTranslationException;
use NeuronAI\Exceptions\WorkflowException;

use function array_is_list;
use function count;
use function is_array;
use function is_string;
use function in_array;

/** Translates native decisions keyed by tool call ID. */
class ApprovalTranslator extends ToolInputTranslator
{
    /**
     * @throws InputTranslationException
     * @throws WorkflowException
     */
    public function translate(array $payload, InterruptRequest $request): array
    {
        foreach ($payload as $decision) {
            if (in_array($decision, ['approve', 'reject', 'cancel'], true)) {
                continue;
            }
            if (!is_array($decision) || !array_is_list($decision) || count($decision) !== 2
                || $decision[0] !== 'reject' || !is_string($decision[1])) {
                throw new InputTranslationException("A decision must be 'approve', 'reject', ['reject', reason] or 'cancel'.");
            }
        }
        return $this->translateCalls($payload, $request, ApprovalRequest::class);
    }
}
