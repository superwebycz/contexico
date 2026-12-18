<?php

namespace App\Models;

use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;

/**
 * A module registered from its manifest. The module itself runs outside Contexico; this row holds what the
 * administrator approved (scopes, events, webhook) and never a token in readable form.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string|null $version
 * @property string|null $description
 * @property string|null $author
 * @property string|null $license
 * @property string|null $homepage
 * @property array<string, mixed>|null $manifest
 * @property string|null $manifest_hash
 * @property ModuleStatus $status
 * @property string|null $status_reason
 * @property list<string>|null $warnings
 * @property list<string>|null $granted_scopes
 * @property list<string>|null $granted_events
 * @property string|null $webhook_url
 * @property string|null $webhook_secret
 * @property array<string, mixed>|null $settings
 * @property Carbon|null $settings_updated_at
 * @property string|null $secrets_ack_origin
 * @property Carbon|null $secrets_ack_at
 * @property list<string>|null $settings_overridden
 * @property Carbon|null $settings_overridden_at
 * @property int|null $activated_by
 * @property Carbon|null $activated_at
 * @property Carbon|null $discovered_at
 * @property-read ApiClient|null $client
 * @property-read int|null $failed_deliveries_count
 * @property-read string|null $last_delivered_at
 */
class Module extends Model
{
    /**
     * The languages with their own variant of the texts of a manifest (milestone 21): name_en, description_en and, in
     * the settings, label_en, help_en and description_en of a card. Any other language of the interface reads the base
     * text; a new variant of the module protocol adds its language here.
     */
    public const TEXT_VARIANTS = ['en'];

    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    protected $hidden = ['webhook_secret', 'settings'];

    /**
     * The name in the language of the request: name_en of the manifest for English when it is filled, else the name.
     * Needs the manifest column; without it the base name is shown.
     */
    public function displayName(): string
    {
        return self::textVariant($this->manifest, 'name') ?? $this->name;
    }

    /**
     * The description in the language of the request: description_en of the manifest for English when it is filled,
     * else the description.
     */
    public function displayDescription(): ?string
    {
        return self::textVariant($this->manifest, 'description') ?? $this->description;
    }

    /**
     * The variant of a text of the manifest, of a setting card or of a field ($key + "_" + language) for the language
     * of the request, or null when the language has no variant or the variant is empty: then the base text is shown.
     *
     * @param  array<mixed>|null  $entry
     */
    public static function textVariant(?array $entry, string $key): ?string
    {
        $locale = App::getLocale();
        $text = in_array($locale, self::TEXT_VARIANTS, true) ? ($entry[$key.'_'.$locale] ?? null) : null;

        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'manifest' => 'array', 'warnings' => 'array', 'granted_scopes' => 'array', 'granted_events' => 'array',
            'status' => ModuleStatus::class, 'webhook_secret' => 'encrypted', 'settings' => 'encrypted:array', 'settings_updated_at' => 'datetime', 'secrets_ack_at' => 'datetime', 'settings_overridden' => 'array', 'settings_overridden_at' => 'datetime', 'activated_at' => 'datetime', 'discovered_at' => 'datetime',
        ];
    }

    /**
     * @return HasOne<ApiClient, $this>
     */
    public function client(): HasOne
    {
        return $this->hasOne(ApiClient::class);
    }

    /**
     * Last successful delivery and the number of failed deliveries, for the administration.
     *
     * @param  Builder<Module>  $query
     * @return Builder<Module>
     */
    public function scopeWithDeliverySummary(Builder $query): Builder
    {
        return $query->withCount(['deliveries as failed_deliveries_count' => fn (Builder $q) => $q->where('status', DeliveryStatus::Failed->value)])
            ->withMax('deliveries as last_delivered_at', 'delivered_at');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * @return list<string>
     */
    public function requestedScopes(): array
    {
        return array_values((array) ($this->manifest['scopes'] ?? []));
    }

    /**
     * @return list<string>
     */
    public function requestedEvents(): array
    {
        return array_values((array) ($this->manifest['events'] ?? []));
    }
}
