<?php

namespace Tests\Unit;

use App\Extraction\CountingStream;
use PHPUnit\Framework\TestCase;

/**
 * The counting stream wrapper (milestone 27, T5): it counts the bytes read, ends over its cap with its own flag and
 * reads the rest of a source on demand.
 */
class CountingStreamTest extends TestCase
{
    public function test_bytes_are_counted_and_the_source_ends_normally(): void
    {
        $uri = CountingStream::open($this->source(str_repeat('a', 20000)), 20000);
        $stream = fopen($uri, 'rb');
        $this->assertIsResource($stream);

        $this->assertSame(20000, strlen((string) stream_get_contents($stream)));
        $this->assertTrue(feof($stream));
        $this->assertSame(20000, CountingStream::bytes($uri));
        $this->assertFalse(CountingStream::capped($uri));
        $this->assertFalse(CountingStream::failed($uri));
        $this->assertSame(0100444, fstat($stream)['mode'] ?? null);
        $this->assertSame(0100444, stat($uri)['mode'] ?? null);
        fclose($stream);
        CountingStream::close($uri);
    }

    public function test_over_the_cap_the_stream_ends_and_only_the_flag_tells(): void
    {
        $uri = CountingStream::open($this->source(str_repeat('b', 50000)), 10000);
        $stream = fopen($uri, 'rb');
        $this->assertIsResource($stream);

        $read = (string) stream_get_contents($stream);

        $this->assertLessThanOrEqual(10000, strlen($read));
        $this->assertTrue(CountingStream::capped($uri));
        $this->assertFalse(CountingStream::failed($uri));
        $this->assertGreaterThan(10000, CountingStream::bytes($uri));
        $this->assertTrue(feof($stream));
        fclose($stream);
        CountingStream::close($uri);
    }

    public function test_drain_counts_the_rest_up_to_the_cap(): void
    {
        $whole = CountingStream::open($this->source(str_repeat('c', 30000)), 30000);
        CountingStream::drain($whole);
        $this->assertSame(30000, CountingStream::bytes($whole));
        $this->assertFalse(CountingStream::capped($whole));
        CountingStream::close($whole);

        $over = CountingStream::open($this->source(str_repeat('c', 30000)), 29999);
        CountingStream::drain($over);
        $this->assertTrue(CountingStream::capped($over));
        CountingStream::close($over);
    }

    public function test_close_closes_the_source_and_an_unknown_uri_reads_as_failed(): void
    {
        $source = $this->source('x');
        $uri = CountingStream::open($source, 10);
        CountingStream::close($uri);

        $this->assertFalse(is_resource($source));
        foreach ([$uri, 'contexico-counting://999999', 'php://memory'] as $unknown) {
            $this->assertSame(0, CountingStream::bytes($unknown));
            $this->assertFalse(CountingStream::capped($unknown));
            $this->assertTrue(CountingStream::failed($unknown));
        }
        $this->assertFalse(@fopen($uri, 'rb'));
        $this->assertFalse(@stat($uri));
        CountingStream::drain($uri);
        CountingStream::close($uri);
    }

    public function test_a_source_is_only_read(): void
    {
        $uri = CountingStream::open($this->source('x'), 10);

        $this->assertFalse(@fopen($uri, 'wb'));
        CountingStream::close($uri);
    }

    /**
     * @return resource
     */
    private function source(string $content)
    {
        $stream = fopen('php://memory', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
