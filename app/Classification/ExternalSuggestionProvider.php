<?php

namespace App\Classification;

use App\Documents\DocumentAccess;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Suggestions delivered by active modules through the external API (e.g. an AI classifier running outside
 * Contexico). No network: it only reads stored suggestions. Modules are ordered by activation time.
 */
class ExternalSuggestionProvider implements SuggestionProvider
{
    public const PREFIX = 'module:';

    /**
     * The states of a module whose suggestions count (with a client that is not revoked).
     */
    public const MODULE_STATES = [ModuleStatus::Active, ModuleStatus::NeedsReview, ModuleStatus::Missing];

    /**
     * The module name behind a provider key, null for anything that is not a module.
     */
    public static function moduleName(?string $provider): ?string
    {
        if ($provider === null || ! str_starts_with($provider, self::PREFIX)) {
            return null;
        }

        return ApiClient::query()->with('module')->find((int) substr($provider, strlen(self::PREFIX)))?->module?->displayName();
    }

    /**
     * The module's own note on the suggestion it gave for an item: confidence, one-sentence reason and whether it
     * saw only part of a long text. Null for anything that is not a module suggestion.
     *
     * @return array{confidence: string|null, reason: string|null, truncated: bool}|null
     */
    public static function moduleNote(InboxItem $item, ?string $provider, ?User $reader): ?array
    {
        if ($provider === null || ! str_starts_with($provider, self::PREFIX)) {
            return null;
        }

        $suggestion = InboxItemExternalSuggestion::query()->where('inbox_item_id', $item->id)->where('api_client_id', (int) substr($provider, strlen(self::PREFIX)))->first();

        if ($suggestion === null) {
            return null;
        }
        $names = [];
        $typeId = $suggestion->document_type_id;
        $hidden = $typeId !== null && ! ($reader instanceof User && ($reader->isAdmin() || app(DocumentAccess::class)->allowsType($reader, $typeId)));
        if ($typeId !== null && ! $hidden) {
            $type = DocumentType::query()->find($typeId);
            $names = $type === null ? [] : $type->fieldsAtVersion($type->version)->pluck('name', 'key')->all();
        }
        $dropped = [];
        foreach ((array) ($suggestion->dropped ?? []) as $key => $code) {
            if ($key === 'department') {
                $dropped[] = ['key' => 'department', 'name' => __('dms.classification.suggestion.dropped_department'), 'code' => (string) $code];
            } elseif (! $hidden) {
                $dropped[] = ['key' => (string) $key, 'name' => $names[$key] ?? null, 'code' => (string) $code];
            }
        }

        return ['confidence' => $suggestion->confidence, 'reason' => $suggestion->reason, 'truncated' => $suggestion->truncated, 'dropped' => $dropped];
    }

    /**
     * The summary the first module (by activation) suggested for the item, with the module's name; milestone 15.
     *
     * @return array{text: string, module_name: string|null}|null
     */
    public static function summary(InboxItem $item): ?array
    {
        $suggestion = self::stored($item)->first(fn (InboxItemExternalSuggestion $suggestion) => ($suggestion->summary ?? '') !== '');

        return $suggestion === null ? null : ['text' => (string) $suggestion->summary, 'module_name' => self::moduleName(self::PREFIX.$suggestion->api_client_id)];
    }

    public function key(): string
    {
        return 'modules';
    }

    public function suggestClassification(InboxItem $item, ?string $text): ?ClassificationSuggestion
    {
        $type = null;
        $department = null;

        foreach ($this->suggestions($item) as $suggestion) {
            $type ??= $suggestion->document_type_id === null ? null : $suggestion;
            $department ??= $suggestion->department_id;
        }

        if ($type === null && $department === null) {
            return null;
        }

        return new ClassificationSuggestion(self::PREFIX.($type ?? $this->suggestions($item)->first())?->api_client_id, $type?->document_type_id, $department);
    }

    public function suggestFields(InboxItem $item, ?string $text, DocumentType $documentType): array
    {
        $fields = [];

        foreach ($this->suggestions($item)->where('document_type_id', $documentType->id) as $suggestion) {
            foreach ($suggestion->fields ?? [] as $key => $field) {
                $fields[$key] ??= ['value' => $field['value'], 'rule_id' => null, 'evidence' => $field['evidence'], 'provider' => self::PREFIX.$suggestion->api_client_id, 'confidence' => $field['confidence'] ?? null];
            }
        }

        return $fields;
    }

    /**
     * @return Collection<int, InboxItemExternalSuggestion>
     */
    private function suggestions(InboxItem $item): Collection
    {
        return self::stored($item);
    }

    /**
     * @return Collection<int, InboxItemExternalSuggestion>
     */
    public static function stored(InboxItem $item): Collection
    {
        return InboxItemExternalSuggestion::query()
            ->join('api_clients as c', 'c.id', '=', 'inbox_item_external_suggestions.api_client_id')
            ->join('modules as m', 'm.id', '=', 'c.module_id')
            ->whereNull('c.revoked_at')
            ->whereIn('m.status', array_map(fn (ModuleStatus $status) => $status->value, self::MODULE_STATES))
            ->where('inbox_item_external_suggestions.inbox_item_id', $item->id)
            ->orderBy('m.activated_at')->orderBy('m.id')
            ->select('inbox_item_external_suggestions.*')
            ->get();
    }
}
