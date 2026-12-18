<?php

namespace Tests\Unit;

use App\Webhooks\AddressGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * AddressGuard::checkHost for the servers of mailboxes (milestone 30, T4, refinement 4): classes public, private and
 * loopback, the option for private networks, the ranges that are blocked always, normalized forms of addresses, names
 * resolved by an own resolver, several addresses, and hosts refused before any lookup.
 */
class AddressGuardHostTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $lookups = [];

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function classes(): array
    {
        return [
            'public' => ['93.184.216.34', 'public'], 'public ipv6' => ['2606:2800:220:1:248:1893:25c8:1946', 'public'],
            'loopback' => ['127.0.0.1', 'loopback'], 'loopback other' => ['127.255.0.9', 'loopback'], 'ipv6 loopback' => ['::1', 'loopback'],
            'private 10' => ['10.1.2.3', 'private'], 'private 172.16' => ['172.16.0.1', 'private'], 'private 172.31' => ['172.31.255.255', 'private'],
            'public 172.32' => ['172.32.0.1', 'public'], 'private 192.168' => ['192.168.1.1', 'private'], 'shared 100.64' => ['100.64.0.1', 'private'],
            'public 100.128' => ['100.128.0.1', 'public'], 'unique local' => ['fd12::1', 'private'], 'unique local fc' => ['fc00::1', 'private'],
            'cloud metadata' => ['169.254.169.254', 'blocked'], 'ipv6 link local' => ['fe80::1', 'blocked'], 'this network' => ['0.0.0.0', 'blocked'],
            'this network 0.1' => ['0.1.2.3', 'blocked'], 'multicast' => ['224.0.0.1', 'blocked'], 'multicast high' => ['239.255.255.250', 'blocked'],
            'ipv6 multicast' => ['ff02::1', 'blocked'], 'reserved' => ['240.0.0.1', 'blocked'], 'broadcast' => ['255.255.255.255', 'blocked'],
            'documentation' => ['192.0.2.10', 'blocked'], 'documentation 198.51' => ['198.51.100.1', 'blocked'], 'documentation 203' => ['203.0.113.5', 'blocked'],
            'benchmarking' => ['198.19.0.1', 'blocked'], 'ietf protocol' => ['192.0.0.8', 'blocked'], '6to4 relay' => ['192.88.99.1', 'blocked'],
            'ipv6 unspecified' => ['::', 'blocked'], 'ipv4 compatible' => ['::7f00:1', 'blocked'], 'nat64 metadata' => ['64:ff9b::a9fe:a9fe', 'blocked'],
            'nat64 local' => ['64:ff9b:1::1', 'blocked'], 'discard' => ['100::1', 'blocked'], 'ipv6 documentation' => ['2001:db8::1', 'blocked'],
            '6to4' => ['2002:7f00:1::1', 'blocked'], 'site local' => ['fec0::1', 'blocked'],
            'mapped loopback' => ['::ffff:127.0.0.1', 'loopback'], 'mapped metadata' => ['::ffff:169.254.169.254', 'blocked'], 'mapped private' => ['::ffff:10.0.0.1', 'private'],
            'not an address' => ['mail.example.test', 'blocked'],
        ];
    }

    #[DataProvider('classes')]
    public function test_every_address_has_its_class(string $address, string $class): void
    {
        $this->assertSame($class, AddressGuard::addressClass($address));
    }

    public function test_public_addresses_pass_and_private_or_loopback_ones_only_with_the_option(): void
    {
        $guard = $this->guard(['imap.example.test' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34'], 'lan.example.test' => ['192.168.1.20'], 'self.example.test' => ['127.0.0.1', '::1']]);

        $this->assertSame(['ok' => true, 'host' => 'imap.example.test', 'port' => 993, 'literal' => false, 'addresses' => [['ip' => '93.184.216.34', 'class' => 'public'], ['ip' => '2606:2800:220:1:248:1893:25c8:1946', 'class' => 'public']]], $guard->checkHost('imap.example.test', 993, false), 'All addresses in the order of the resolver, each once.');
        $this->assertSame(['ok' => false, 'error' => 'blocked_address', 'class' => 'private'], $guard->checkHost('lan.example.test', 143, false));
        $this->assertSame(['ok' => false, 'error' => 'blocked_address', 'class' => 'loopback'], $guard->checkHost('self.example.test', 143, false));
        $this->assertSame([['ip' => '192.168.1.20', 'class' => 'private']], $guard->checkHost('lan.example.test', 143, true)['addresses'] ?? null);
        $this->assertSame([['ip' => '127.0.0.1', 'class' => 'loopback'], ['ip' => '::1', 'class' => 'loopback']], $guard->checkHost('self.example.test', 143, true)['addresses'] ?? null);
    }

    public function test_metadata_link_local_and_other_blocked_ranges_never_pass_even_with_the_option(): void
    {
        $guard = $this->guard(['metadata.example.test' => ['169.254.169.254'], 'link.example.test' => ['fe80::1'], 'mixed.example.test' => ['93.184.216.34', '169.254.169.254'], 'garbage.example.test' => ['93.184.216.34', 'not-an-ip']]);

        foreach (['metadata.example.test', 'link.example.test', 'mixed.example.test', 'garbage.example.test', '169.254.169.254', '[fe80::1]', '0.0.0.0', '224.0.0.1', '::ffff:169.254.169.254', '0xa9fea9fe'] as $host) {
            $this->assertSame(['ok' => false, 'error' => 'blocked_address', 'class' => null], $guard->checkHost($host, 993, true), $host);
        }
    }

    public function test_every_resolved_address_counts(): void
    {
        $guard = $this->guard(['split.example.test' => ['93.184.216.34', '10.0.0.5']]);

        $this->assertSame(['ok' => false, 'error' => 'blocked_address', 'class' => 'private'], $guard->checkHost('split.example.test', 993, false), 'One private address blocks the name without the option.');
        $this->assertSame([['ip' => '93.184.216.34', 'class' => 'public'], ['ip' => '10.0.0.5', 'class' => 'private']], $guard->checkHost('split.example.test', 993, true)['addresses'] ?? null);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function literals(): array
    {
        return [
            'dotted' => ['127.0.0.1', '127.0.0.1', 'loopback'], 'decimal' => ['2130706433', '127.0.0.1', 'loopback'], 'hexadecimal' => ['0x7f000001', '127.0.0.1', 'loopback'],
            'octal' => ['0177.0.0.01', '127.0.0.1', 'loopback'], 'short' => ['127.1', '127.0.0.1', 'loopback'], 'mixed hex' => ['0x7f.1', '127.0.0.1', 'loopback'],
            'ipv6 in brackets' => ['[::1]', '::1', 'loopback'], 'ipv6 long form' => ['0:0:0:0:0:0:0:1', '::1', 'loopback'], 'mapped private' => ['::ffff:10.0.0.1', '10.0.0.1', 'private'],
            'upper case ipv6' => ['FD00::1', 'fd00::1', 'private'], 'public with spaces' => [' 93.184.216.34 ', '93.184.216.34', 'public'],
        ];
    }

    #[DataProvider('literals')]
    public function test_addresses_written_as_the_host_are_normalized_and_never_resolved(string $host, string $ip, string $class): void
    {
        $checked = $this->guard([])->checkHost($host, 993, true);

        $this->assertSame(['ok' => true, 'host' => $ip, 'port' => 993, 'literal' => true, 'addresses' => [['ip' => $ip, 'class' => $class]]], $checked);
        $this->assertSame([], $this->lookups);
    }

    public function test_a_name_is_normalized_before_the_lookup_and_a_name_without_addresses_cannot_connect(): void
    {
        $guard = $this->guard(['mail.example.test' => ['93.184.216.34']]);

        $this->assertSame('mail.example.test', $guard->checkHost(' MAIL.Example.TEST. ', 993, false)['host'] ?? null);
        $this->assertSame(['ok' => false, 'error' => 'connect_failed', 'class' => null], $guard->checkHost('unknown.example.test', 993, false));
        $this->assertSame(['mail.example.test', 'unknown.example.test'], $this->lookups);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function refused(): array
    {
        return [
            'url' => ['imaps://mail.example.test', 993], 'path' => ['mail.example.test/inbox', 993], 'user' => ['user@mail.example.test', 993],
            'port in host' => ['mail.example.test:993', 993], 'space' => ['mail example.test', 993], 'zone id' => ['fe80::1%eth0', 993],
            'non ascii' => ['pošta.example.test', 993], 'empty' => ['', 993], 'dot only' => ['.', 993], 'leading hyphen' => ['-mail.example.test', 993],
            'too long' => [str_repeat('a.', 127).'test', 993], 'label too long' => [str_repeat('a', 64).'.example.test', 993], 'control character' => ["mail.exa\nmple.test", 993],
            'port 0' => ['mail.example.test', 0], 'port too high' => ['mail.example.test', 65536],
        ];
    }

    #[DataProvider('refused')]
    public function test_hosts_that_are_not_a_plain_name_or_address_are_refused_before_any_lookup(string $host, int $port): void
    {
        $this->assertSame(['ok' => false, 'error' => 'blocked_address', 'class' => null], $this->guard(['mail.example.test' => ['93.184.216.34']])->checkHost($host, $port, true));
        $this->assertSame([], $this->lookups);
    }

    public function test_the_form_of_a_mailbox_takes_the_hosts_check_host_takes_without_any_lookup(): void
    {
        foreach (['mail.example.test', ' MAIL.Example.TEST. ', 'imap_1.example.test', '127.0.0.1', '[::1]', '::1', '2001:db8::1', '0x7f.1'] as $host) {
            $this->assertTrue(AddressGuard::isHost($host), $host);
        }
        foreach (self::refused() as $case => [$host, $port]) {
            $this->assertSame($port < 1 || $port > 65535, AddressGuard::isHost($host), $case);
        }
        $this->assertSame([], $this->lookups);
    }

    public function test_the_check_of_webhook_addresses_is_unchanged(): void
    {
        config(['contexico.modules.allow_private_network' => false]);
        $guard = $this->guard(['hooks.example.test' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']]);

        $this->assertSame(['ok' => true, 'host' => 'hooks.example.test', 'port' => 443, 'ip' => '93.184.216.34'], $guard->check('https://hooks.example.test/x'));
        $this->assertSame(['ok' => false, 'error' => 'blocked_address'], $guard->check('https://10.0.0.1/x'), 'check() keeps its own rule: private needs MODULES_ALLOW_PRIVATE_NETWORK.');
    }

    /**
     * A guard with a fixed resolver that records every lookup.
     *
     * @param  array<string, list<string>>  $dns
     */
    private function guard(array $dns): AddressGuard
    {
        return new AddressGuard(function (string $host) use ($dns): array {
            $this->lookups[] = $host;

            return $dns[$host] ?? [];
        });
    }
}
