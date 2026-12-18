<?php

namespace App\Documents;

use App\Enums\ExtractionStatus;
use App\Models\Document;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleCapabilities;
use App\Modules\ModuleSettings;
use App\Search\TextFolder;

/**
 * Where the document assistant may be used (milestone 25, part A1). The module that answers is the first active module
 * offering the capability with the switch on (ModuleCapabilities::offering ordered by name, as for the filter
 * assistant). The core decides the exclusion before anything is sent (refinement 2) from the stored settings of that
 * module: the department by its name (exclude_departments) and the type by its code (exclude_types), comma separated
 * entries compared as whole entries after TextFolder::fold with whitespace collapsed — the comparison of the module
 * (Folding::normalize). A value the module's own .env overrides is not seen by the core; the module then refuses the
 * request by itself (excluded).
 *
 * The state is computed only for the detail of one document, never for rows of a list, and without a module offering
 * the capability there is no state at all (the shape of the detail stays as it was).
 */
final class DocumentAssistantScope
{
    public const EXCLUDED = 'excluded';

    public const NO_TEXT = 'no_text';

    public const TEXT_PENDING = 'text_pending';

    public function __construct(private readonly ModuleSettings $settings) {}

    /**
     * The module that answers the document assistant: one query on the active modules, none while modules are off.
     */
    public function module(): ?Module
    {
        return ModuleCapabilities::offering(ModuleCapabilities::DOCUMENT_ASSISTANT)[0] ?? null;
    }

    /**
     * The assistant of the detail: summary (may ask for a summary and save it: DocumentPolicy::summary and not excluded),
     * questions (not excluded) and why it cannot work (excluded first, then the text of the attachments); null without
     * a module offering the capability.
     *
     * @return array{summary: bool, questions: bool, reason: 'excluded'|'no_text'|'text_pending'|null}|null
     */
    public function state(User $user, Document $document): ?array
    {
        $module = $this->module();
        if ($module === null) {
            return null;
        }
        $excluded = $this->excluded($module, $document);

        return [
            'summary' => ! $excluded && $user->can('summary', $document),
            'questions' => ! $excluded,
            'reason' => $excluded ? self::EXCLUDED : self::textReason($document),
        ];
    }

    /**
     * The department (by name) or the type (by code) of the document is in the stored exclusion settings of the module.
     */
    public function excluded(Module $module, Document $document): bool
    {
        $settings = $this->settings->forModule($module);

        return self::listed((string) $document->department->name, $settings['exclude_departments'] ?? null)
            || self::listed((string) $document->type->code, $settings['exclude_types'] ?? null);
    }

    /**
     * The character limit of the text for the module: its stored "max_input_chars" (DocumentAssistantText::limit).
     */
    public function limit(Module $module): int
    {
        return DocumentAssistantText::limit($this->settings->forModule($module)['max_input_chars'] ?? null);
    }

    /**
     * Whether the value is a whole entry of the comma separated setting, compared folded (case and diacritics) with
     * whitespace collapsed; an empty value or a setting that is not text never matches.
     */
    public static function listed(string $value, mixed $setting): bool
    {
        $wanted = self::normalize($value);
        if ($wanted === '' || ! is_string($setting)) {
            return false;
        }
        foreach (explode(',', $setting) as $entry) {
            if (self::normalize($entry) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why there is no text for the assistant: null when an active attachment has a finished text that is not empty,
     * text_pending while an attachment still waits for its text (pending, processing), otherwise no_text. Reads the
     * active attachments the detail loads (Document::activeFiles), loading them only when they are not loaded yet.
     *
     * @return 'no_text'|'text_pending'|null
     */
    public static function textReason(Document $document): ?string
    {
        $pending = false;
        foreach ($document->activeFiles as $file) {
            $text = $file->text;
            if ($text !== null && $text->status === ExtractionStatus::Done && (bool) $text->getAttribute('has_text')) {
                return null;
            }
            $pending = $pending || ($text !== null && in_array($text->status, [ExtractionStatus::Pending, ExtractionStatus::Processing], true));
        }

        return $pending ? self::TEXT_PENDING : self::NO_TEXT;
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', TextFolder::fold($text)));
    }
}
