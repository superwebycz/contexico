<?php

namespace Tests\Unit;

use App\Webhooks\AddressGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddressGuardTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function literals(): array
    {
        return [
            'dotted' => ['127.0.0.1', '127.0.0.1'],
            'decimal' => ['2130706433', '127.0.0.1'],
            'hexadecimal' => ['0x7f000001', '127.0.0.1'],
            'octal parts' => ['0177.0.0.01', '127.0.0.1'],
            'short form' => ['127.1', '127.0.0.1'],
            'mixed hex part' => ['0x7f.1', '127.0.0.1'],
            'ipv4 mapped ipv6' => ['::ffff:10.0.0.1', '10.0.0.1'],
            'ipv6' => ['2001:db8::1', '2001:db8::1'],
            'name' => ['example.org', null],
            'too large part' => ['256.0.0.1', null],
            'too many parts' => ['1.2.3.4.5', null],
        ];
    }

    #[DataProvider('literals')]
    public function test_literal_addresses_are_normalized_before_the_check(string $host, ?string $expected): void
    {
        $this->assertSame($expected, AddressGuard::literal($host));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function addresses(): array
    {
        return [
            'loopback' => ['127.0.0.1', false], 'loopback other' => ['127.9.9.9', false], 'ipv6 loopback' => ['::1', false],
            'private 10' => ['10.1.2.3', false], 'private 172' => ['172.16.0.1', false], 'private 192' => ['192.168.1.1', false],
            'unique local' => ['fd00::1', false], 'link local' => ['169.254.169.254', false], 'ipv6 link local' => ['fe80::1', false],
            'unspecified' => ['0.0.0.0', false], 'ipv6 unspecified' => ['::', false], 'multicast' => ['224.0.0.1', false], 'ipv6 multicast' => ['ff02::1', false],
            'mapped private' => ['::ffff:192.168.0.1', false], 'mapped loopback' => ['::ffff:127.0.0.1', false],
            'public' => ['93.184.216.34', true], 'public ipv6' => ['2606:2800:220:1:248:1893:25c8:1946', true],
        ];
    }

    #[DataProvider('addresses')]
    public function test_only_public_addresses_pass(string $address, bool $public): void
    {
        $this->assertSame($public, AddressGuard::isPublic($address));
    }

    public function test_every_resolved_address_counts_and_the_connection_is_pinned(): void
    {
        config(['contexico.modules.allow_private_network' => false]);
        $guard = new AddressGuard(fn (string $host) => match ($host) {
            'public.example' => ['93.184.216.34'],
            'rebind.example' => ['93.184.216.34', '10.0.0.5'],
            default => [],
        });

        $this->assertSame(['ok' => true, 'host' => 'public.example', 'port' => 8443, 'ip' => '93.184.216.34'], $guard->check('https://public.example:8443/hook'));
        $this->assertSame(['ok' => false, 'error' => 'blocked_address'], $guard->check('http://rebind.example/hook'));
        $this->assertSame(['ok' => false, 'error' => 'blocked_address'], $guard->check('http://2130706433/hook'));
        $this->assertSame(['ok' => false, 'error' => 'blocked_address'], $guard->check('http://[::ffff:127.0.0.1]/hook'));
        $this->assertSame(['ok' => false, 'error' => 'connect_failed'], $guard->check('http://unknown.example/hook'));
        $this->assertSame(['ok' => false, 'error' => 'blocked_address'], $guard->check('ftp://public.example/hook'));

        config(['contexico.modules.allow_private_network' => true]);
        $this->assertSame(['ok' => true, 'host' => '127.0.0.1', 'port' => 9201, 'ip' => '127.0.0.1'], $guard->check('http://127.0.0.1:9201/hook'));
    }
}
