<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Workflow\Persistence\Stub;

use NeuronAI\Workflow\Persistence\InMemoryPersistence;

use function Amp\delay;

/**
 * In-memory backend whose conditional writes suspend the calling Fiber
 * before they compare, as a backend doing network I/O does.
 */
class SuspendingPersistence extends InMemoryPersistence
{
    public function writeIfUnchanged(
        string $partition,
        string $conditionKey,
        string $expectedValue,
        array $records,
    ): bool {
        delay(0.001);

        return parent::writeIfUnchanged($partition, $conditionKey, $expectedValue, $records);
    }

    public function deleteIfUnchanged(string $partition, string $conditionKey, string $expectedValue): bool
    {
        delay(0.001);

        return parent::deleteIfUnchanged($partition, $conditionKey, $expectedValue);
    }
}
