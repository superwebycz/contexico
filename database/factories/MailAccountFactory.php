<?php

namespace Database\Factories;

use App\MailImport\MailboxTarget;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A switched-off mailbox with a password on a fictitious server (milestone 30). Tests never connect anywhere: the
 * fake mailbox client answers for every test.
 *
 * @extends Factory<MailAccount>
 */
class MailAccountFactory extends Factory
{
    /**
     * The test password of the factory, never a real one.
     */
    public const SECRET = 'Tajne-heslo-123';

    public const REFRESH_TOKEN = 'Test-refresh-token-M33-0001';

    public const CLIENT_ID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    public const TENANT = '7d3e2f1a-9b8c-4d6e-a5f4-3c2b1a0f9e8d';

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Schránka '.fake()->unique()->numberBetween(1, 999999),
            'enabled' => false,
            'auth' => MailAccount::AUTH_PASSWORD,
            'host' => 'imap.example.test',
            'port' => 993,
            'encryption' => MailAccount::ENCRYPTION_SSL,
            'private_network' => false,
            'username' => 'faktury@example.test',
            'secret' => self::SECRET,
            'epoch' => 1,
            'folder' => MailAccount::DEFAULT_FOLDER,
            'after_action' => MailAccount::AFTER_MOVE,
            'fetch_from' => now()->subDays((int) config('contexico.mail.lookback_days'))->toDateString(),
            'created_by' => User::factory()->admin(),
        ];
    }

    /**
     * A switched-on mailbox.
     */
    public function enabled(): static
    {
        return $this->state(fn (array $attributes) => ['enabled' => true]);
    }

    /**
     * A mailbox without a stored secret.
     */
    public function withoutSecret(): static
    {
        return $this->state(fn (array $attributes) => ['secret' => null]);
    }

    public function microsoft(): static
    {
        return $this->state(fn (array $attributes) => ['auth' => MailAccount::AUTH_MICROSOFT, 'host' => MailboxTarget::MICROSOFT_HOST, 'port' => MailboxTarget::MICROSOFT_PORT,
            'encryption' => MailAccount::ENCRYPTION_SSL, 'private_network' => false, 'username' => 'faktury@contoso.test', 'secret' => self::REFRESH_TOKEN,
            'ms_client_id' => self::CLIENT_ID, 'ms_tenant' => self::TENANT, 'ms_account' => 'jan@contoso.test', 'ms_connected_at' => now()->subDay()]);
    }

    /**
     * A server on this machine without encryption, allowed only with the private network option (refinement 4).
     */
    public function loopback(int $port = 143): static
    {
        return $this->state(fn (array $attributes) => ['host' => '127.0.0.1', 'port' => $port, 'encryption' => MailAccount::ENCRYPTION_NONE, 'private_network' => true]);
    }

    /**
     * After processing, a message is only marked as read.
     */
    public function markSeen(): static
    {
        return $this->state(fn (array $attributes) => ['after_action' => MailAccount::AFTER_SEEN]);
    }
}
