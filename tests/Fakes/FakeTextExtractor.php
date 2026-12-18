<?php

namespace Tests\Fakes;

use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Extraction\ExtractionException;
use App\Extraction\ExtractionResult;
use App\Extraction\TextExtractor;
use Closure;
use RuntimeException;

class FakeTextExtractor implements TextExtractor
{
    /** @var list<array{path: string, mime: string, content: string, dir_exists: bool}> */
    public array $calls = [];

    /** @var list<ExtractionResult|ExtractionError|RuntimeException> */
    private array $queue = [];

    private ?Closure $during = null;

    /**
     * @param  list<string>  $supported
     */
    public function __construct(private readonly array $supported = ['application/pdf', 'image/png', 'image/jpeg', 'text/plain']) {}

    public function supports(string $mimeType): bool
    {
        return in_array($mimeType, $this->supported, true);
    }

    public function returns(string $text, ExtractionMethod $method = ExtractionMethod::TextLayer, ?int $pages = 1, bool $truncated = false): static
    {
        $this->queue[] = new ExtractionResult($text, $method, $pages, $truncated);

        return $this;
    }

    public function fails(ExtractionError $error): static
    {
        $this->queue[] = $error;

        return $this;
    }

    public function crashes(): static
    {
        $this->queue[] = new RuntimeException('/secret/path stderr detail');

        return $this;
    }

    /**
     * @param  Closure(): void  $callback
     */
    public function during(Closure $callback): static
    {
        $this->during = $callback;

        return $this;
    }

    public function extract(string $localPath, string $mimeType): ExtractionResult
    {
        $this->calls[] = ['path' => $localPath, 'mime' => $mimeType, 'content' => (string) file_get_contents($localPath), 'dir_exists' => is_dir(dirname($localPath))];

        if ($this->during !== null) {
            ($this->during)();
        }

        $next = array_shift($this->queue) ?? new ExtractionResult('default text', ExtractionMethod::TextLayer, 1);

        if ($next instanceof ExtractionError) {
            throw new ExtractionException($next);
        }

        if ($next instanceof RuntimeException) {
            throw $next;
        }

        return $next;
    }
}
