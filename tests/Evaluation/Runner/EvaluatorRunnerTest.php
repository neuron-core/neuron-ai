<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Evaluation\Runner;

use NeuronAI\Evaluation\Assertions\StringContains;
use NeuronAI\Evaluation\BaseEvaluator;
use NeuronAI\Evaluation\Contracts\DatasetInterface;
use NeuronAI\Evaluation\Contracts\NamedDatasetInterface;
use NeuronAI\Evaluation\Dataset\ArrayDataset;
use NeuronAI\Evaluation\EvaluationException;
use NeuronAI\Tests\Evaluation\Stub\ChildProcessEvaluator;
use NeuronAI\Tests\Evaluation\Stub\FailingItemEvaluator;
use NeuronAI\Tests\Evaluation\Stub\StringContainsEvaluator;
use NeuronAI\Evaluation\Runner\EvaluatorResult;
use NeuronAI\Evaluation\Runner\EvaluatorRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use NeuronAI\Tests\Support\LocatesSourceLines;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

use function array_keys;
use function array_map;
use function array_unique;
use function escapeshellarg;
use function file;
use function file_put_contents;
use function getmypid;
use function json_decode;
use function shell_exec;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;

use const FILE_APPEND;
use const FILE_IGNORE_NEW_LINES;
use const PHP_BINARY;
use const PHP_EOL;

class EvaluatorRunnerTest extends TestCase
{
    use LocatesSourceLines;

    protected function setUp(): void
    {
        ChildProcessEvaluator::$preparedBy = null;
    }

    public function test_assertion_state_does_not_leak_between_dataset_items(): void
    {
        $evaluator = new StringContainsEvaluator();
        $runner = new EvaluatorRunner();

        $summary = $runner->run($evaluator);

        $results = $summary->getResults();
        $this->assertCount(2, $results);

        // First item: failing assertion
        $result0 = $results[0];
        $this->assertFalse($result0->isPassed());
        $this->assertEquals(0, $result0->getAssertionsPassed());
        $this->assertEquals(1, $result0->getAssertionsFailed());
        $this->assertEquals(1, $result0->getTotalAssertions());

        // Second item: passing assertion (should not inherit first item's failures)
        $result1 = $results[1];
        $this->assertTrue($result1->isPassed());
        $this->assertEquals(1, $result1->getAssertionsPassed());
        $this->assertEquals(0, $result1->getAssertionsFailed());
        $this->assertEquals(1, $result1->getTotalAssertions());

        // Summary: exactly 2 assertions total (one per dataset item)
        $this->assertEquals(2, $summary->getTotalAssertions());
        $this->assertEquals(1, $summary->getTotalAssertionsPassed());
        $this->assertEquals(1, $summary->getTotalAssertionsFailed());
    }

    public function test_concurrent_run_produces_same_results_as_sequential(): void
    {
        // Exercises the parallel path where pcntl is available (Linux/macOS),
        // and the sequential fallback elsewhere (e.g. Windows)
        $evaluator = new StringContainsEvaluator();
        $runner = new EvaluatorRunner();

        $summary = $runner->run($evaluator, 4);

        $results = $summary->getResults();
        $this->assertCount(2, $results);

        // Results are keyed by their dataset index
        $this->assertEquals(0, $results[0]->getIndex());
        $this->assertEquals(1, $results[1]->getIndex());

        // The stamp must survive the fork boundary
        $this->assertSame(StringContainsEvaluator::class, $results[0]->getEvaluatorClass());

        $this->assertFalse($results[0]->isPassed());
        $this->assertTrue($results[1]->isPassed());

        $this->assertEquals(2, $summary->getTotalAssertions());
        $this->assertEquals(1, $summary->getTotalAssertionsPassed());
        $this->assertEquals(1, $summary->getTotalAssertionsFailed());
    }

    public function test_results_are_stamped_with_the_evaluator_class(): void
    {
        $summary = (new EvaluatorRunner())->run(new StringContainsEvaluator());

        foreach ($summary->getResults() as $result) {
            $this->assertSame(StringContainsEvaluator::class, $result->getEvaluatorClass());
            $this->assertSame('StringContainsEvaluator', $result->getShortEvaluatorClass());
        }
    }

    public function test_child_hooks_run_in_each_child_around_its_item(): void
    {
        $this->requireForking();
        $log = tempnam(sys_get_temp_dir(), 'neuron_child_hooks_');
        $runner = new EvaluatorRunner(
            beforeChild: static function (): void {
                ChildProcessEvaluator::$preparedBy = getmypid();
            },
            afterChild: static function () use ($log): void {
                file_put_contents($log, getmypid() . PHP_EOL, FILE_APPEND);
            },
        );

        try {
            $results = $runner->run(new ChildProcessEvaluator(), 2)->getResults();
            $finishedBy = array_map(intval(...), file($log, FILE_IGNORE_NEW_LINES) ?: []);
        } finally {
            unlink($log);
        }

        $preparedBy = array_map(static fn (EvaluatorResult $result): mixed => $result->getOutput(), $results);
        $this->assertCount(2, array_unique($preparedBy));
        $this->assertNotContains(null, $preparedBy);
        $this->assertNotContains(getmypid(), $preparedBy);
        $this->assertEqualsCanonicalizing($preparedBy, $finishedBy);
        $this->assertNull(ChildProcessEvaluator::$preparedBy);
    }

    public function test_after_child_hook_runs_even_when_the_item_fails(): void
    {
        $this->requireForking();
        $log = (string) tempnam(sys_get_temp_dir(), 'neuron_child_hooks_');
        $runner = new EvaluatorRunner(afterChild: static function () use ($log): void {
            file_put_contents($log, 'released' . PHP_EOL, FILE_APPEND);
        });
        $evaluator = new FailingItemEvaluator([
            ['name' => 'first', 'fail' => 'run'],
            ['name' => 'second', 'fail' => 'evaluate'],
        ]);

        try {
            $results = $runner->run($evaluator, 2)->getResults();
            $released = file($log, FILE_IGNORE_NEW_LINES) ?: [];
        } finally {
            unlink($log);
        }

        $this->assertSame(['released', 'released'], $released);
        $this->assertStringContainsString('RuntimeException: run failed for first', $results[0]->getError());
        $this->assertStringContainsString('RuntimeException: evaluate failed for second', $results[1]->getError());
    }

    public function test_child_hooks_do_not_run_without_child_processes(): void
    {
        $runner = new EvaluatorRunner(beforeChild: static function (): void {
            ChildProcessEvaluator::$preparedBy = getmypid();
        });

        $results = $runner->run(new ChildProcessEvaluator())->getResults();

        $this->assertNull($results[0]->getOutput());
        $this->assertNull(ChildProcessEvaluator::$preparedBy);
    }

    /** @return array<string, array{EvaluatorRunner}> */
    public static function failingChildHookProvider(): array
    {
        $fail = static function (): never {
            throw new RuntimeException('connection refused');
        };

        return [
            'before' => [new EvaluatorRunner(beforeChild: $fail)],
            'after' => [new EvaluatorRunner(afterChild: $fail)],
        ];
    }

    #[DataProvider('failingChildHookProvider')]
    public function test_a_failing_child_hook_fails_its_item(EvaluatorRunner $runner): void
    {
        $this->requireForking();

        $results = $runner->run(new ChildProcessEvaluator(), 2)->getResults();

        $this->assertCount(2, $results);
        foreach ($results as $result) {
            $this->assertInstanceOf(EvaluatorResult::class, $result);
            $this->assertFalse($result->isPassed());
            $this->assertStringContainsString('RuntimeException: connection refused', $result->getError());
        }
    }

    public function test_an_exception_in_run_fails_only_its_item(): void
    {
        $evaluator = new FailingItemEvaluator([
            ['name' => 'first'],
            ['name' => 'second', 'fail' => 'run'],
            ['name' => 'third'],
        ]);

        $results = (new EvaluatorRunner())->run($evaluator)->getResults();

        $this->assertCount(3, $results);
        $this->assertTrue($results[0]->isPassed());
        $this->assertTrue($results[2]->isPassed());

        $this->assertFalse($results[1]->isPassed());
        $this->assertStringContainsString('RuntimeException: run failed for second', $results[1]->getError());
        $this->assertNull($results[1]->getOutput());
        $this->assertSame(0, $results[1]->getTotalAssertions());
        $this->assertSame([], $results[1]->getScoreRecords());
        $this->assertSame(['name' => 'second', 'fail' => 'run'], $results[1]->getInput());
    }

    public function test_an_exception_in_evaluate_is_an_item_error_even_after_passing_assertions(): void
    {
        $evaluator = new FailingItemEvaluator([
            ['name' => 'first', 'fail' => 'evaluate'],
            ['name' => 'second'],
        ]);

        $results = (new EvaluatorRunner())->run($evaluator)->getResults();

        $this->assertFalse($results[0]->isPassed());
        $this->assertStringContainsString('RuntimeException: evaluate failed for first', $results[0]->getError());
        $this->assertSame('output for first', $results[0]->getOutput());
        $this->assertTrue($results[1]->isPassed());
        $this->assertNull($results[1]->getError());
    }

    public function test_an_exception_without_a_message_is_still_an_item_error(): void
    {
        $evaluator = new class () extends BaseEvaluator {
            public function getDataset(): DatasetInterface
            {
                return new ArrayDataset([['name' => 'silent']]);
            }

            public function run(array $datasetItem): mixed
            {
                throw new RuntimeException();
            }

            public function evaluate(mixed $output, array $datasetItem): void
            {
            }
        };

        $result = (new EvaluatorRunner())->run($evaluator)->getResults()[0];

        $this->assertFalse($result->isPassed());
        $this->assertTrue($result->hasError());
        $this->assertStringStartsWith('RuntimeException (', $result->getError());
    }

    public function test_concurrent_run_isolates_failing_items(): void
    {
        $this->requireForking();
        $evaluator = new FailingItemEvaluator([
            ['name' => 'first', 'fail' => 'run'],
            ['name' => 'second'],
            ['name' => 'third', 'fail' => 'evaluate'],
        ]);

        $results = (new EvaluatorRunner())->run($evaluator, 3)->getResults();

        $this->assertCount(3, $results);
        foreach ([0, 1, 2] as $index) {
            $this->assertSame($index, $results[$index]->getIndex());
        }
        $this->assertStringContainsString('RuntimeException: run failed for first', $results[0]->getError());
        $this->assertTrue($results[1]->isPassed());
        $this->assertSame('output for second', $results[1]->getOutput());
        $this->assertStringContainsString('RuntimeException: evaluate failed for third', $results[2]->getError());
    }

    public function test_set_up_runs_once_per_run_not_per_item(): void
    {
        $evaluator = new FailingItemEvaluator([['name' => 'a'], ['name' => 'b'], ['name' => 'c']]);

        (new EvaluatorRunner())->run($evaluator);

        $this->assertSame(1, $evaluator->setUpCalls);
    }

    public function test_result_indices_are_the_dataset_keys(): void
    {
        $evaluator = new FailingItemEvaluator([3 => ['name' => 'a'], 8 => ['name' => 'b']]);

        $results = (new EvaluatorRunner())->run($evaluator)->getResults();

        $this->assertSame([3, 8], array_map(static fn (EvaluatorResult $result): int => $result->getIndex(), $results));
        $this->assertSame('output for b', $results[1]->getOutput());
    }

    public function test_empty_dataset_produces_no_results(): void
    {
        $summary = (new EvaluatorRunner())->run(new FailingItemEvaluator([]), 4);

        $this->assertSame([], $summary->getResults());
        $this->assertFalse($summary->hasFailures());
    }

    public function test_the_results_carry_the_dataset_when_it_has_a_name(): void
    {
        $dataset = new class () implements NamedDatasetInterface {
            public function load(): array
            {
                return [['name' => 'Ada']];
            }

            public function getName(): string
            {
                return 'greetings';
            }
        };
        $evaluator = new class ($dataset) extends BaseEvaluator {
            public function __construct(protected DatasetInterface $dataset)
            {
                parent::__construct();
            }

            public function getDataset(): DatasetInterface
            {
                return $this->dataset;
            }

            public function run(array $datasetItem): mixed
            {
                return $datasetItem['name'];
            }

            public function evaluate(mixed $output, array $datasetItem): void
            {
            }
        };

        $this->assertSame($dataset, (new EvaluatorRunner())->run($evaluator)->getDataset());
    }

    public function test_the_results_carry_no_dataset_when_it_has_no_name(): void
    {
        $this->assertNull((new EvaluatorRunner())->run(new FailingItemEvaluator([['name' => 'a']]))->getDataset());
    }

    public function test_concurrent_run_replaces_non_serializable_outputs_with_a_placeholder(): void
    {
        $this->requireForking();
        $evaluator = new class () extends BaseEvaluator {
            public function getDataset(): DatasetInterface
            {
                return new ArrayDataset([['greeting' => 'hello'], ['greeting' => 'ciao']]);
            }

            public function run(array $datasetItem): mixed
            {
                return fn (): string => $datasetItem['greeting'];
            }

            public function evaluate(mixed $output, array $datasetItem): void
            {
                $this->assert(new StringContains($datasetItem['greeting']), $output(), 'greeting');
            }
        };

        $results = (new EvaluatorRunner())->run($evaluator, 2)->getResults();

        $this->assertCount(2, $results);
        foreach ($results as $result) {
            // Only the output is replaced: the verdict computed in the child survives
            $this->assertSame('[non-serializable output of type Closure]', $result->getOutput());
            $this->assertTrue($result->isPassed());
            $this->assertSame(1, $result->getAssertionsPassed());
            $this->assertSame('greeting', $result->getScoreRecords()[0]->label);
        }
        $this->assertSame(['greeting' => 'ciao'], $results[1]->getInput());
    }

    public function test_single_item_dataset_runs_in_process_even_with_concurrency(): void
    {
        $evaluator = new class () extends ChildProcessEvaluator {
            public function getDataset(): DatasetInterface
            {
                return new ArrayDataset([['item' => 1]]);
            }
        };
        $runner = new EvaluatorRunner(beforeChild: static function (): void {
            ChildProcessEvaluator::$preparedBy = getmypid();
        });

        $results = $runner->run($evaluator, 4)->getResults();

        $this->assertNull($results[0]->getOutput());
    }

    public function test_items_run_in_the_calling_process_without_posix_kill(): void
    {
        // Without it a child ends with exit(), closing the connections it inherited for the parent too
        $script = <<<'PHP'
            require $argv[1];
            $runner = new NeuronAI\Evaluation\Runner\EvaluatorRunner(beforeChild: static function (): void {
                NeuronAI\Tests\Evaluation\Stub\ChildProcessEvaluator::$preparedBy = getmypid();
            });
            $results = $runner->run(new NeuronAI\Tests\Evaluation\Stub\ChildProcessEvaluator(), 2)->getResults();
            echo json_encode([
                'supportsConcurrency' => NeuronAI\Evaluation\Runner\EvaluatorRunner::supportsConcurrency(),
                'preparedBy' => array_map(static fn ($result): ?int => $result->getOutput(), $results),
            ]);
            PHP;
        $command = escapeshellarg(PHP_BINARY) . ' -d disable_functions=posix_kill -r ' . escapeshellarg($script)
            . ' ' . escapeshellarg(__DIR__ . '/../../../vendor/autoload.php') . ' 2>&1';

        $output = json_decode((string) shell_exec($command), true);

        $this->assertSame(['supportsConcurrency' => false, 'preparedBy' => [null, null]], $output);
    }

    protected function requireForking(): void
    {
        if (!EvaluatorRunner::supportsConcurrency()) {
            $this->markTestSkipped('Child hooks run in forked processes, which require pcntl, posix and spatie/fork.');
        }
    }

    public function test_an_item_error_names_the_exception_class_and_where_it_was_thrown(): void
    {
        $evaluator = new FailingItemEvaluator([['name' => 'first', 'fail' => 'run']]);
        $stub = new ReflectionClass(FailingItemEvaluator::class);
        $throwLine = $this->lineContaining((string) $stub->getFileName(), 'throw new RuntimeException("run failed');

        $error = (new EvaluatorRunner())->run($evaluator)->getResults()[0]->getError();

        $this->assertSame("RuntimeException: run failed for first ({$stub->getFileName()}:{$throwLine})", $error);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function malformedDatasets(): iterable
    {
        yield 'items keyed by name' => [
            ['refund_case' => ['name' => 'refund']],
            "must be a list of items: found the key 'refund_case'",
        ];
        yield 'scalar item' => [
            [['name' => 'first'], 'second'],
            'must be a list of items, each a JSON object or array: item 1 is string',
        ];
        yield 'null item' => [
            [null],
            'must be a list of items, each a JSON object or array: item 0 is null',
        ];
    }

    /**
     * @param array<mixed> $items
     */
    #[DataProvider('malformedDatasets')]
    public function test_a_malformed_dataset_fails_the_evaluator_with_a_clear_message(array $items, string $message): void
    {
        $evaluator = new FailingItemEvaluator($items);

        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage('The dataset of ' . FailingItemEvaluator::class . ' ' . $message);

        (new EvaluatorRunner())->run($evaluator);
    }

    public function test_concurrent_results_follow_the_dataset_order_not_the_completion_order(): void
    {
        $this->requireForking();
        // Earlier items take longer, so children finish in reverse order
        $evaluator = new class () extends BaseEvaluator {
            public function getDataset(): DatasetInterface
            {
                return new ArrayDataset([['delay' => 300_000], ['delay' => 150_000], ['delay' => 0]]);
            }

            public function run(array $datasetItem): mixed
            {
                usleep($datasetItem['delay']);

                return $datasetItem['delay'];
            }

            public function evaluate(mixed $output, array $datasetItem): void
            {
            }
        };

        $results = (new EvaluatorRunner())->run($evaluator, 3)->getResults();

        $this->assertSame([0, 1, 2], array_keys($results));
        $this->assertSame([0, 1, 2], array_map(static fn (EvaluatorResult $result): int => $result->getIndex(), $results));
        $this->assertSame([300_000, 150_000, 0], array_map(static fn (EvaluatorResult $result): mixed => $result->getOutput(), $results));
    }
}
