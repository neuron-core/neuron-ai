<?php

declare(strict_types=1);

namespace NeuronAI\Tests\A2A\Stub;

use ArrayObject;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;

/**
 * A tool that asks for approval: it records the paths it deletes instead of deleting anything.
 */
class DeleteFileTool extends Tool
{
    protected string $name = 'delete_file';

    protected ?string $description = 'Delete a file.';

    /**
     * @param ArrayObject<int, string> $deleted
     */
    public function __construct(protected ArrayObject $deleted)
    {
    }

    protected function properties(): array
    {
        return [new ToolProperty('path', PropertyType::STRING, 'The file to delete.', true)];
    }

    protected function approvalPolicy(): string
    {
        return 'It deletes data.';
    }

    public function __invoke(string $path): string
    {
        $this->deleted[] = $path;

        return "Deleted {$path}.";
    }
}
