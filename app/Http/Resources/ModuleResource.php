<?php

namespace App\Http\Resources;

use App\Enums\ModuleStatus;
use App\Models\Module;
use App\Modules\Catalog;
use App\Modules\ModuleHealth;
use App\Modules\ModuleSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * A module for the administration. Never the token, its hash or the webhook secret (P-21).
 *
 * @mixin Module
 */
class ModuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $client = $this->client;

        return [
            'slug' => $this->slug,
            'name' => $this->displayName(),
            'version' => $this->version,
            'description' => $this->displayDescription(),
            'author' => $this->author,
            'license' => $this->license,
            'homepage' => $this->homepage,
            'status' => $this->status->value,
            'status_reason' => $this->status_reason,
            'warnings' => $this->warnings ?? [],
            'requested_scopes' => array_map(fn (string $scope) => ['scope' => $scope, 'risk' => Catalog::SCOPES[$scope] ?? 'high'], $this->requestedScopes()),
            'requested_events' => $this->requestedEvents(),
            'requested_webhook_url' => $this->manifest['webhook_url'] ?? null,
            'has_settings' => ModuleSettings::fields($this->resource) !== [],
            'granted_scopes' => $this->granted_scopes ?? [],
            'granted_events' => $this->granted_events ?? [],
            'webhook_url' => $this->webhook_url,
            'activated_at' => $this->activated_at,
            'discovered_at' => $this->discovered_at,
            'deliveries' => [
                'last_delivered_at' => $this->last_delivered_at === null ? null : Carbon::parse($this->last_delivered_at),
                'failed' => (int) ($this->failed_deliveries_count ?? 0),
            ],
            'health' => $this->status === ModuleStatus::Active ? array_intersect_key(app(ModuleHealth::class)->of($this->resource), array_flip(['status', 'message', 'advice'])) : null,
            'client' => $client === null ? null : [
                'token_prefix' => $client->token_prefix,
                'last_used_at' => $client->last_used_at,
                'revoked' => $client->revoked_at !== null,
            ],
        ];
    }
}
