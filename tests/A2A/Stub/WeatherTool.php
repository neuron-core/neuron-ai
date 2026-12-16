<?php

declare(strict_types=1);

namespace NeuronAI\Tests\A2A\Stub;

use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;

class WeatherTool extends Tool
{
    protected string $name = 'get_weather';

    protected ?string $description = 'The weather in a city.';

    protected function properties(): array
    {
        return [new ToolProperty('city', PropertyType::STRING, 'The city.', true)];
    }

    public function __invoke(string $city): string
    {
        return "Sunny in {$city}.";
    }
}
