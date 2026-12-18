<?php

namespace App\System;

/**
 * How many attachment workers "Automatic" runs on this server: half of the processors, at most one worker per whole
 * GB of available memory, always 1 to MAX. Processors are those the process may use (Cpus_allowed_list, as nproc),
 * lowered by the cgroup v2 cpu.max of its own group and of every parent; memory is MemAvailable, lowered by the room
 * left under memory.max of the group and its parents (the page cache the kernel can drop does not count as used).
 * An unreadable file or an unknown format counts as no limit; cgroup v1 is not read. The roots of /proc and of the
 * cgroup tree can be passed for tests.
 */
final class WorkerCount
{
    public const MAX = 4;

    private const GB = 1024 ** 3;

    public function __construct(private readonly string $proc = '/proc', private readonly string $cgroup = '/sys/fs/cgroup') {}

    public function automatic(): int
    {
        return max(1, min(self::MAX, intdiv($this->cpus(), 2), intdiv($this->availableMemory(), self::GB)));
    }

    /**
     * Processors the process may use, at least 1 (1 when /proc cannot be read).
     */
    public function cpus(): int
    {
        $count = $this->allowedCpus();
        foreach ($this->groups() as $group) {
            $count = min($count, $this->cpuLimit($group) ?? $count);
        }

        return max(1, $count);
    }

    /**
     * Available memory in bytes (0 when /proc cannot be read).
     */
    public function availableMemory(): int
    {
        $meminfo = $this->read($this->proc.'/meminfo');
        $available = preg_match('/^MemAvailable:\s+(\d+)\s+kB$/m', $meminfo, $match) === 1 ? (int) $match[1] * 1024 : 0;
        foreach ($this->groups() as $group) {
            $available = min($available, $this->memoryRoom($group) ?? $available);
        }

        return max(0, $available);
    }

    private function allowedCpus(): int
    {
        $status = $this->read($this->proc.'/self/status');
        if (preg_match('/^Cpus_allowed_list:\s*([0-9,\-]+)\s*$/m', $status, $match) !== 1) {
            return 1;
        }

        $count = 0;
        foreach (explode(',', $match[1]) as $range) {
            $bounds = array_map('intval', explode('-', $range));
            $count += count($bounds) === 2 ? max(0, $bounds[1] - $bounds[0] + 1) : 1;
        }

        return max(1, $count);
    }

    /**
     * The own cgroup v2 directory and its parents up to the root; only the root when the own path is not visible here
     * (a container with its own cgroup namespace).
     *
     * @return list<string>
     */
    private function groups(): array
    {
        $root = rtrim($this->cgroup, '/');
        $path = preg_match('/^0::(\/\S*)$/m', $this->read($this->proc.'/self/cgroup'), $match) === 1 ? trim($match[1], '/') : '';
        if ($path === '' || str_contains($path, '..') || ! @is_dir($root.'/'.$path)) {
            return [$root];
        }

        $groups = [];
        for ($parts = explode('/', $path); $parts !== []; array_pop($parts)) {
            $groups[] = $root.'/'.implode('/', $parts);
        }
        $groups[] = $root;

        return $groups;
    }

    /**
     * Processors allowed by cpu.max of the group (quota / period, rounded up), null for none or unknown.
     */
    private function cpuLimit(string $group): ?int
    {
        if (preg_match('/^(\d+)\s+(\d+)$/', trim($this->read($group.'/cpu.max')), $match) !== 1 || (int) $match[2] === 0) {
            return null;
        }

        return max(1, (int) ceil((int) $match[1] / (int) $match[2]));
    }

    /**
     * Bytes left under memory.max of the group, null for no limit or an unknown format.
     */
    private function memoryRoom(string $group): ?int
    {
        $max = trim($this->read($group.'/memory.max'));
        $current = trim($this->read($group.'/memory.current'));
        if (! ctype_digit($max) || ! ctype_digit($current)) {
            return null;
        }
        $inactive = preg_match('/^inactive_file\s+(\d+)$/m', $this->read($group.'/memory.stat'), $match) === 1 ? (int) $match[1] : 0;

        return max(0, (int) $max - max(0, (int) $current - $inactive));
    }

    private function read(string $file): string
    {
        $content = @is_file($file) && @is_readable($file) ? @file_get_contents($file) : false;

        return is_string($content) ? $content : '';
    }
}
