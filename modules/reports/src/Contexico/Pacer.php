<?php

namespace Reports\Contexico;

/**
 * Keeps the module gentle with Contexico (milestone 20): at most one request per second (the core allows 60 a minute
 * on the summary statistics) and the waits Contexico asks for with Retry-After. Every wait ends early when the worker
 * is asked to stop (SIGTERM); the job then goes back to the queue. The tick is called before every request and every
 * second of a wait (the worker notes there that it runs).
 */
final class Pacer
{
    private ?float $last = null;

    private readonly \Closure $clock;

    private readonly \Closure $sleep;

    private readonly \Closure $stopped;

    private readonly \Closure $tick;

    /**
     * @param  (\Closure(): float)|null  $clock  microtime(true) unless a test replaces it
     * @param  (\Closure(float): void)|null  $sleep  seconds
     * @param  (\Closure(): bool)|null  $stopped  whether the worker should stop
     * @param  (\Closure(): void)|null  $tick
     */
    public function __construct(private readonly float $interval = 1.0, ?\Closure $clock = null, ?\Closure $sleep = null, ?\Closure $stopped = null, ?\Closure $tick = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
        $this->sleep = $sleep ?? function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        $this->stopped = $stopped ?? fn (): bool => false;
        $this->tick = $tick ?? function (): void {};
    }

    /**
     * Waits until a second has passed since the previous request.
     *
     * @throws Interrupted
     */
    public function beforeRequest(): void
    {
        $this->step();
        $this->settle();
        $this->last = ($this->clock)();
    }

    /**
     * Waits until a second has passed since the last request (before another process may ask Contexico).
     */
    public function settle(): void
    {
        if ($this->last !== null) {
            $wait = $this->last + $this->interval - ($this->clock)();
            if ($wait > 0) {
                ($this->sleep)($wait);
            }
        }
    }

    /**
     * Waits the given number of seconds in steps of one second.
     *
     * @throws Interrupted
     */
    public function pause(int $seconds): void
    {
        for ($left = $seconds; $left > 0; $left--) {
            $this->step();
            ($this->sleep)(1.0);
        }
    }

    /**
     * @throws Interrupted
     */
    private function step(): void
    {
        if (($this->stopped)()) {
            throw new Interrupted;
        }
        ($this->tick)();
    }
}
