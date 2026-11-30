<?php

declare(strict_types=1);

namespace NeuronAI\RAG\DataLoader;

use NeuronAI\Exceptions\DataReaderException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

use function array_map;
use function array_merge;
use function array_reduce;
use function dirname;
use function explode;
use function is_executable;
use function is_file;
use function is_null;
use function is_readable;
use function preg_match;
use function trim;

use const DIRECTORY_SEPARATOR;

/**
 * Requires symfony/process and the pdftotext and pdfinfo binaries from
 * poppler-utils: pdftotext extracts the text, pdfinfo counts the pages.
 *
 * https://en.wikipedia.org/wiki/Pdftotext
 */
class PdfReader implements ReaderInterface
{
    protected string $pdf;

    protected string $binPath;

    protected array $options = [];

    protected int $timeout = 60;

    protected array $env = [];

    protected array $commonBasePaths = [
        '/usr/bin',          // Common on Linux
        '/usr/local/bin',    // Common on Linux
        '/opt/homebrew/bin', // Homebrew on macOS (Apple Silicon)
        '/opt/local/bin',    // MacPorts on macOS
    ];

    /**
     * @throws DataReaderException
     */
    public function __construct(?string $binPath = null)
    {
        if (!is_null($binPath)) {
            $this->setBinPath($binPath);
        }
    }

    public function setBinPath(string $binPath): self
    {
        if (!is_file($binPath) || !is_executable($binPath)) {
            throw new DataReaderException("The provided path is not executable.");
        }
        $this->binPath = $binPath;
        return $this;
    }

    protected function findBinary(string $binaryName): string
    {
        if (isset($this->binPath)) {
            $basePath = dirname($this->binPath);
            $candidatePath = $basePath . DIRECTORY_SEPARATOR . $binaryName;
            if (is_executable($candidatePath)) {
                return $candidatePath;
            }
        }

        foreach ($this->commonBasePaths as $basePath) {
            $candidatePath = $basePath . DIRECTORY_SEPARATOR . $binaryName;
            if (is_executable($candidatePath)) {
                return $candidatePath;
            }
        }

        throw new DataReaderException("The {$binaryName} binary was not found or is not executable.");
    }

    /**
     * @throws DataReaderException
     */
    protected function findPdfToText(): string
    {
        return $this->binPath ?? $this->findBinary('pdftotext');
    }

    /**
     * @throws DataReaderException
     */
    protected function findPdfInfo(): string
    {
        return $this->findBinary('pdfinfo');
    }

    public function setPdf(string $pdf): self
    {
        if (!is_readable($pdf)) {
            throw new DataReaderException("Could not read `{$pdf}`. Invalid path or permission denied.");
        }

        $this->pdf = $pdf;

        return $this;
    }

    public function setOptions(array $options): self
    {
        $this->options = $this->parseOptions($options);

        return $this;
    }

    public function addOptions(array $options): self
    {
        $this->options = array_merge(
            $this->options,
            $this->parseOptions($options)
        );

        return $this;
    }

    protected function parseOptions(array $options): array
    {
        $mapper = function (string $content): array {
            $content = trim($content);
            if ('-' !== ($content[0] ?? '')) {
                $content = '-' . $content;
            }

            return explode(' ', $content, 2);
        };

        $reducer = array_merge(...);

        return array_reduce(array_map($mapper, $options), $reducer, []);
    }

    public function setTimeout(int $timeout): self
    {
        $this->timeout = $timeout;
        return $this;
    }

    protected function executeProcess(array $command): string
    {
        $process = new Process($command);
        $process->setTimeout($this->timeout);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new ProcessFailedException($process);
        }

        return $process->getOutput();
    }

    /**
     * @throws DataReaderException
     */
    public function text(): string
    {
        $command = array_merge([$this->findPdfToText()], $this->options, [$this->pdf, '-']);
        $output = $this->executeProcess($command);

        return trim($output, " \t\n\r\0\x0B\x0C");
    }

    /**
     * Get the number of pages in the PDF.
     *
     * @throws DataReaderException
     */
    public function getPageCount(string $pdfPath): int
    {
        $pdfInfoPath = $this->findPdfInfo();
        $output = $this->executeProcess([$pdfInfoPath, $pdfPath]);

        if (preg_match('/Pages:\s+(\d+)/', $output, $matches)) {
            return (int) $matches[1];
        }

        throw new DataReaderException('Could not determine page count from pdfinfo output.');
    }

    /**
     * Reads on a copy, so a reader shared by many files keeps none of them.
     *
     * @throws DataReaderException
     */
    public function read(string $filePath): string
    {
        return (clone $this)->setPdf($filePath)->text();
    }
}
