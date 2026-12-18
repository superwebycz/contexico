<?php

namespace App\MailImport;

use App\Models\MailAccount;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/**
 * Where and how one connection goes (milestone 30, T4): the server as the administrator typed it, the encryption, the
 * option "Server is in the local network or on this computer", the user name and the secret (a password, an app
 * password or, only from microsoft() and microsoftTest() of milestone 33, an access token of Microsoft 365). The secret
 * stays in this object for one connection only: it is hidden from dumps of the object and from the call stack, and the
 * object refuses to be serialized (cache, queue, session).
 */
final class MailboxTarget
{
    public const MICROSOFT_HOST = 'outlook.office365.com';

    public const MICROSOFT_PORT = 993;

    private bool $oauth = false;

    /**
     * @param  string  $encryption  one of MailAccount::ENCRYPTIONS
     */
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $encryption,
        public readonly bool $allowPrivate,
        public readonly string $username,
        #[SensitiveParameter] private readonly string $secret,
    ) {
        if (! in_array($encryption, MailAccount::ENCRYPTIONS, true)) {
            throw new InvalidArgumentException('Unknown encryption of a mailbox.');
        }
    }

    public static function microsoft(string $username, #[SensitiveParameter] string $accessToken): self
    {
        return self::withAccessToken(new self(self::MICROSOFT_HOST, self::MICROSOFT_PORT, MailAccount::ENCRYPTION_SSL, false, $username, $accessToken));
    }

    public static function microsoftTest(string $host, int $port, string $username, #[SensitiveParameter] string $accessToken): self
    {
        return self::withAccessToken(new self($host, $port, MailAccount::ENCRYPTION_NONE, true, $username, $accessToken));
    }

    public function oauth(): bool
    {
        return $this->oauth;
    }

    private static function withAccessToken(self $target): self
    {
        $target->oauth = true;

        return $target;
    }

    /**
     * The secret for the adapter, which hands it to the library and nowhere else.
     */
    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * What a dump of the object shows: everything but the secret.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'encryption' => $this->encryption, 'allowPrivate' => $this->allowPrivate, 'username' => $this->username, 'oauth' => $this->oauth];
    }

    /**
     * A target never goes to the cache, a queue or the session (T3).
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A mailbox target is never serialized.');
    }
}
