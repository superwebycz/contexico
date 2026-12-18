<?php

namespace Database\Factories;

use App\Models\MailAccount;
use App\Models\MailMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The record of a message of the watched folder INBOX that is being taken over (milestone 30).
 *
 * @extends Factory<MailMessage>
 */
class MailMessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mail_account_id' => MailAccount::factory(),
            'epoch' => 1,
            'folder' => MailAccount::DEFAULT_FOLDER,
            'uidvalidity' => 1,
            'uid' => fake()->unique()->numberBetween(1, 4000000),
            'message_id_hash' => hash('sha256', fake()->unique()->uuid().'@example.test'),
            'outcome' => MailMessage::OUTCOME_PROCESSING,
            'items' => 0,
            'action' => MailMessage::ACTION_NONE,
            'received_at' => now(),
        ];
    }

    /**
     * A message done with the given outcome and action.
     */
    public function done(string $outcome = MailMessage::OUTCOME_IMPORTED, string $action = MailMessage::ACTION_DONE): static
    {
        return $this->state(fn (array $attributes) => ['outcome' => $outcome, 'action' => $action]);
    }
}
