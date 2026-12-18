<?php

namespace App\Webhooks;

/**
 * Decides where an outbound connection may go: check() for webhooks and module calls, checkHost() for the mail
 * servers of mailboxes (milestone 30). The host is normalized first (decimal, octal, hexadecimal and short IPv4
 * forms, IPv4 mapped into IPv6) and names are resolved. For check() every resolved address must be public unless
 * MODULES_ALLOW_PRIVATE_NETWORK is on; for checkHost() private and loopback addresses need the option of the mailbox
 * and the blocked ranges never pass. The returned address is the one the connection is pinned to, so a DNS change
 * between the check and the connection cannot redirect it.
 */
class AddressGuard
{
    /**
     * Classes of an address of a mail server (milestone 30, refinement 4): only public connects without the option
     * "Server is in the local network or on this computer" of the mailbox.
     */
    public const CLASS_PUBLIC = 'public';

    public const CLASS_PRIVATE = 'private';

    public const CLASS_LOOPBACK = 'loopback';

    /**
     * Ranges of checkHost(), first match wins; blocked never connects, not even with the option (cloud metadata at
     * 169.254.169.254, link-local, 0/8, multicast, reserved, documentation and translated ranges). The rest is public.
     */
    private const RANGES = [
        '0.0.0.0/8' => 'blocked',
        '10.0.0.0/8' => self::CLASS_PRIVATE,
        '100.64.0.0/10' => self::CLASS_PRIVATE,
        '127.0.0.0/8' => self::CLASS_LOOPBACK,
        '169.254.0.0/16' => 'blocked',
        '172.16.0.0/12' => self::CLASS_PRIVATE,
        '192.0.0.0/24' => 'blocked',
        '192.0.2.0/24' => 'blocked',
        '192.88.99.0/24' => 'blocked',
        '192.168.0.0/16' => self::CLASS_PRIVATE,
        '198.18.0.0/15' => 'blocked',
        '198.51.100.0/24' => 'blocked',
        '203.0.113.0/24' => 'blocked',
        '224.0.0.0/4' => 'blocked',
        '240.0.0.0/4' => 'blocked',
        '::1/128' => self::CLASS_LOOPBACK,
        '::/96' => 'blocked',
        '64:ff9b::/96' => 'blocked',
        '64:ff9b:1::/48' => 'blocked',
        '100::/64' => 'blocked',
        '2001:db8::/32' => 'blocked',
        '2002::/16' => 'blocked',
        'fc00::/7' => self::CLASS_PRIVATE,
        'fe80::/10' => 'blocked',
        'fec0::/10' => 'blocked',
        'ff00::/8' => 'blocked',
    ];

    /**
     * @var callable(string): list<string>
     */
    private $resolver;

    /**
     * @param  (callable(string): list<string>)|null  $resolver  host name => addresses (tests replace DNS)
     */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? self::dns(...);
    }

    /**
     * @return array{ok: true, host: string, port: int, ip: string}|array{ok: false, error: string}
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : '';
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';

        if ($host === '' || ! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'error' => 'blocked_address'];
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $literal = self::literal($host);
        $addresses = $literal !== null ? [$literal] : ($this->resolver)($host);

        if ($addresses === []) {
            return ['ok' => false, 'error' => 'connect_failed'];
        }

        foreach ($addresses as $address) {
            if (! config('contexico.modules.allow_private_network') && ! self::isPublic($address)) {
                return ['ok' => false, 'error' => 'blocked_address'];
            }
        }

        return ['ok' => true, 'host' => $host, 'port' => $port, 'ip' => $addresses[0]];
    }

    /**
     * Milestone 30 (T4, refinement 4): checks the server of a mailbox before every connection. The host is normalized
     * as in check() (a trailing dot and IPv6 brackets are dropped), a name is resolved, and every address of the name
     * must pass: public always, private (10/8, 100.64/10, 172.16/12, 192.168/16, fc00::/7) and loopback (127/8,
     * ::1) only with $allowPrivate, the blocked ranges never. All checked addresses are returned with their class; the
     * adapter tries them in this order and pins the connection to the one it uses. A failure carries the class of the
     * address that was refused for the audit of a test, never the address.
     *
     * @return array{ok: true, host: string, port: int, literal: bool, addresses: non-empty-list<array{ip: string, class: string}>}|array{ok: false, error: string, class: string|null}
     */
    public function checkHost(string $host, int $port, bool $allowPrivate): array
    {
        $host = self::hostOf($host);

        $literal = self::literal($host);
        if ($port < 1 || $port > 65535 || ($literal === null && ! self::isHostName($host))) {
            return ['ok' => false, 'error' => 'blocked_address', 'class' => null];
        }

        $addresses = [];
        foreach ($literal !== null ? [$literal] : ($this->resolver)($host) as $address) {
            $ip = self::normalized($address);
            $class = $ip === null ? 'blocked' : self::addressClass($ip);
            if ($ip === null || $class === 'blocked') {
                return ['ok' => false, 'error' => 'blocked_address', 'class' => null];
            }
            if ($class !== self::CLASS_PUBLIC && ! $allowPrivate) {
                return ['ok' => false, 'error' => 'blocked_address', 'class' => $class];
            }
            $addresses[$ip] = ['ip' => $ip, 'class' => $class];
        }

        if ($addresses === []) {
            return ['ok' => false, 'error' => 'connect_failed', 'class' => null];
        }

        return ['ok' => true, 'host' => $literal ?? $host, 'port' => $port, 'literal' => $literal !== null, 'addresses' => array_values($addresses)];
    }

    /**
     * Milestone 30 (T13): whether the server of a mailbox is written as a plain host name or address, normalized as in
     * checkHost(); nothing is resolved. A scheme, a port, a path, a user name or a zone id is refused.
     */
    public static function isHost(string $host): bool
    {
        $host = self::hostOf($host);

        return self::literal($host) !== null || self::isHostName($host);
    }

    /**
     * The host as checkHost() and isHost() read it: lower case, without IPv6 brackets and one trailing dot.
     */
    private static function hostOf(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        return $host;
    }

    /**
     * The class of one normalized address for checkHost(): public, private, loopback or blocked.
     */
    public static function addressClass(string $ip): string
    {
        $binary = (string) @inet_pton(self::mappedIpv4($ip) ?? $ip);

        foreach (self::RANGES as $range => $class) {
            [$network, $bits] = explode('/', $range);
            $prefix = (string) inet_pton($network);
            if (strlen($prefix) !== strlen($binary)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            $mask = $rest === 0 ? 0 : (0xFF << (8 - $rest)) & 0xFF;
            if (substr($binary, 0, $bytes) === substr($prefix, 0, $bytes) && ($rest === 0 || (ord($binary[$bytes]) & $mask) === (ord($prefix[$bytes]) & $mask))) {
                return $class;
            }
        }

        return $binary === '' ? 'blocked' : self::CLASS_PUBLIC;
    }

    /**
     * An address from the resolver in its canonical form (IPv4 mapped into IPv6 becomes IPv4); null when it is not an
     * address at all.
     */
    private static function normalized(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return self::mappedIpv4($address) ?? (string) inet_ntop((string) inet_pton($address));
    }

    /**
     * Whether $host is a plain DNS name (letters, digits, hyphens, underscores, dots; at most 253 characters). Ports,
     * paths, user names, zone ids and non-ASCII names are refused before anything is resolved.
     */
    private static function isHostName(string $host): bool
    {
        return strlen($host) <= 253 && preg_match('/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?)*$/', $host) === 1;
    }

    /**
     * Whether the host of $url is outside this machine and the private networks (milestone 13: a module there
     * gets keys only over HTTPS). null = the name cannot be resolved (treated as remote by callers).
     */
    public function isRemote(string $url): ?bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '') {
            return null;
        }
        $literal = self::literal($host);
        $addresses = $literal !== null ? [$literal] : ($this->resolver)($host);
        if ($addresses === []) {
            return null;
        }
        foreach ($addresses as $address) {
            if (self::isPublic($address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The address written in the URL itself, normalized; null for a host name.
     */
    public static function literal(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::mappedIpv4($host) ?? (string) inet_ntop((string) inet_pton($host));
        }

        if (preg_match('/^[0-9a-fx.]+$/i', $host) !== 1 || preg_match('/^[0-9]|^0x/i', $host) !== 1) {
            return null;
        }

        $parts = explode('.', $host);

        if (count($parts) > 4 || in_array('', $parts, true)) {
            return null;
        }

        $numbers = [];
        foreach ($parts as $part) {
            $value = match (true) {
                preg_match('/^0x[0-9a-f]*$/i', $part) === 1 => hexdec(substr($part, 2) === '' ? '0' : substr($part, 2)),
                preg_match('/^0[0-7]+$/', $part) === 1 => octdec($part),
                preg_match('/^[0-9]+$/', $part) === 1 => (int) $part,
                default => null,
            };
            if ($value === null) {
                return null;
            }
            $numbers[] = (int) $value;
        }

        $last = array_pop($numbers);
        $limit = [0 => 0xFFFFFFFF, 1 => 0xFFFFFF, 2 => 0xFFFF, 3 => 0xFF][count($numbers)];

        if ($last > $limit) {
            return null;
        }

        foreach ($numbers as $number) {
            if ($number > 0xFF) {
                return null;
            }
        }

        $value = $last;
        foreach ($numbers as $index => $number) {
            $value += $number << (24 - 8 * $index);
        }

        $ip = long2ip($value);

        return $ip === false ? null : $ip;
    }

    public static function isPublic(string $address): bool
    {
        $mapped = self::mappedIpv4($address);
        $address = $mapped ?? $address;

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $binary = (string) inet_pton($address);

        return match (strlen($binary)) {
            4 => (ord($binary[0]) & 0xF0) !== 0xE0 && ord($binary[0]) !== 0 && ord($binary[0]) !== 127,
            16 => ord($binary[0]) !== 0xFF && (ord($binary[0]) & 0xFE) !== 0xFC && ! (ord($binary[0]) === 0xFE && (ord($binary[1]) & 0xC0) === 0x80) && trim($binary, "\0") !== '' && $binary !== str_repeat("\0", 15)."\1",
            default => false,
        };
    }

    private static function mappedIpv4(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }

        $binary = (string) inet_pton($address);

        return substr($binary, 0, 12) === str_repeat("\0", 10)."\xFF\xFF" ? (string) inet_ntop(substr($binary, 12)) : null;
    }

    /**
     * @return list<string>
     */
    private static function dns(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA);

        foreach (is_array($records) ? $records : [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }
}
