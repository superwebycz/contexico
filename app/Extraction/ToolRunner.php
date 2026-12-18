<?php

namespace App\Extraction;

use App\Enums\ExtractionError;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class ToolRunner
{
    private readonly float $deadline;

    /**
     * @param  int  $memoryBytes  cap of the address space of the tool (prlimit --as); 0 = no cap
     * @param  int  $niceness  lower priority of the tool (nice -n), added to the priority of the worker; 0 = unchanged
     * @param  int  $threads  threads of an OpenMP tool such as tesseract or convert (OMP_THREAD_LIMIT); 0 = unchanged
     */
    public function __construct(int $timeoutSeconds, private readonly int $memoryBytes = 0, private readonly int $niceness = 0, private readonly int $threads = 0)
    {
        $this->deadline = microtime(true) + $timeoutSeconds;
    }

    public static function resolve(string $binary): ?string
    {
        if ($binary === '') {
            return null;
        }

        if (str_contains($binary, '/')) {
            return is_file($binary) && is_executable($binary) ? $binary : null;
        }

        return (new ExecutableFinder)->find($binary);
    }

    /**
     * @param  list<string>  $arguments
     * @return array{exit: int, stdout: string, stderr: string}
     *
     * @throws ExtractionException
     */
    public function run(string $binary, array $arguments): array
    {
        $path = self::resolve($binary) ?? throw new ExtractionException(ExtractionError::BinaryMissing);
        $remaining = $this->deadline - microtime(true);

        if ($remaining <= 0) {
            throw new ExtractionException(ExtractionError::Timeout);
        }

        $priority = $this->niceness > 0 ? self::resolve('nice') : null;
        if ($priority !== null) {
            $arguments = ['-n', (string) $this->niceness, $path, ...$arguments];
            $path = $priority;
        }

        $limiter = $this->memoryBytes > 0 ? self::resolve('prlimit') : null;
        if ($limiter !== null) {
            $arguments = ['--as='.$this->memoryBytes, '--', $path, ...$arguments];
            $path = $limiter;
        }

        $process = new Process([$path, ...$arguments]);
        if ($this->threads > 0) {
            $process->setEnv(['OMP_THREAD_LIMIT' => (string) $this->threads]);
        }
        $process->setTimeout($remaining);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new ExtractionException(ExtractionError::Timeout);
        } catch (ProcessSignaledException) {
            throw new ExtractionException(ExtractionError::Unexpected);
        }

        return ['exit' => (int) $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];
    }
}
