<?php

namespace App\Http\Resources;

use App\MailImport\MailboxErrors;
use App\Models\MailAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A mailbox of the import from email for the administration (milestone 30, T3, T13): settings and state, never the
 * secret. secret_set says a readable secret is stored; secret_state tells none, set and unreadable (APP_KEY lost)
 * apart, so a list after the loss of the key answers instead of failing. importing counts the items still being taken
 * over (refinement 11).
 *
 * @mixin MailAccount
 */
class MailAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var MailAccount $account */
        $account = $this->resource;
        $state = $account->secretState();

        return [
            'id' => $account->id,
            'name' => $account->name,
            'enabled' => $account->enabled,
            'auth' => $account->auth,
            'host' => $account->host,
            'port' => $account->port,
            'encryption' => $account->encryption,
            'private_network' => $account->private_network,
            'username' => $account->username,
            'secret_set' => $state === MailAccount::SECRET_SET,
            'secret_state' => $state,
            'ms_client_id' => $account->ms_client_id,
            'ms_tenant' => $account->ms_tenant,
            'ms_account' => $account->ms_account,
            'ms_connected_at' => $account->ms_connected_at?->toJSON(),
            'connection' => $account->connectionState(),
            'reconnect_reason' => $account->reconnectReason(),
            'folder' => $account->folder,
            'after_action' => $account->after_action,
            'processed_folder' => $account->processed_folder,
            'fetch_from' => $account->fetch_from->toDateString(),
            'fetch_requested_at' => $account->fetch_requested_at?->toJSON(),
            'last_run_at' => $account->last_run_at?->toJSON(),
            'last_success_at' => $account->last_success_at?->toJSON(),
            'last_error_at' => $account->last_error_at?->toJSON(),
            'last_error' => $account->last_error,
            'last_error_hint' => MailboxErrors::hint($account->last_error, $account->secretHasNonAscii(...)),
            'last_summary' => $account->last_summary,
            'notice' => $account->notice,
            'importing' => (int) $account->getAttribute('importing'),
            'created_at' => $account->created_at?->toJSON(),
            'updated_at' => $account->updated_at?->toJSON(),
        ];
    }
}
