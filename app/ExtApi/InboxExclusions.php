<?php

namespace App\ExtApi;

use App\Classification\RuleSuggestionSummary;
use App\Documents\DocumentAssistantScope;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\Module;
use App\Modules\ModuleSettings;

/**
 * Whether a module may have the text of a new incoming item (milestone 34, T6b): the stored exclude_departments and
 * exclude_types of the module against the winner of the classification rules. With an exclusion set, an item the
 * rules do not place is refused too.
 */
final class InboxExclusions
{
    public const EXCLUDED = 'item_excluded';

    public const UNCLASSIFIED = 'item_unclassified';

    public const MESSAGES = [
        self::EXCLUDED => 'The item belongs to a department or type this module excludes.',
        self::UNCLASSIFIED => 'The rules do not place the item; with exclusions set, its text is not given out.',
    ];

    public function __construct(private readonly ModuleSettings $settings, private readonly RuleSuggestionSummary $rules) {}

    /**
     * @return 'item_excluded'|'item_unclassified'|null
     */
    public function refusal(Module $module, InboxItem $item, ?string $text): ?string
    {
        $excluded = $this->excluded($module);

        return $excluded === null ? null : self::decide($excluded, $this->rules->winner($item, $text));
    }

    /**
     * @param  array{type: DocumentType, department: Department|null}|null  $winner
     * @return 'item_excluded'|'item_unclassified'|null
     */
    public function refusalFor(Module $module, ?array $winner): ?string
    {
        $excluded = $this->excluded($module);

        return $excluded === null ? null : self::decide($excluded, $winner);
    }

    /**
     * @return array{departments: string|null, types: string|null}|null
     */
    private function excluded(Module $module): ?array
    {
        $settings = $this->settings->forModule($module);
        $departments = self::entries($settings['exclude_departments'] ?? null);
        $types = self::entries($settings['exclude_types'] ?? null);

        return $departments === null && $types === null ? null : ['departments' => $departments, 'types' => $types];
    }

    private static function entries(mixed $setting): ?string
    {
        return is_string($setting) && preg_match('/[^\s,]/', $setting) === 1 ? $setting : null;
    }

    /**
     * @param  array{departments: string|null, types: string|null}  $excluded
     * @param  array{type: DocumentType, department: Department|null}|null  $winner
     * @return 'item_excluded'|'item_unclassified'|null
     */
    private static function decide(array $excluded, ?array $winner): ?string
    {
        $department = $winner === null ? null : $winner['department'];

        return match (true) {
            $department !== null && DocumentAssistantScope::listed((string) $department->name, $excluded['departments']) => self::EXCLUDED,
            $winner !== null && DocumentAssistantScope::listed((string) $winner['type']->code, $excluded['types']) => self::EXCLUDED,
            $excluded['departments'] !== null && $department === null => self::UNCLASSIFIED,
            $excluded['types'] !== null && $winner === null => self::UNCLASSIFIED,
            default => null,
        };
    }
}
