<?php

namespace App\Http\Requests\Api;

use App\Documents\CompanyIdentifiers;
use App\Settings\AppSettings;
use App\Settings\Locales;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * At least one setting; Naše firma (milestone 19) as up to five rows of IČO and DIČ, each checked by the same
 * normalization as the reader of documents (an empty list clears it).
 */
class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'four_eyes' => [Rule::requiredIf(fn () => ! $this->has('appearance') && ! $this->has(AppSettings::OUR_COMPANY) && ! $this->has(AppSettings::DEFAULT_LOCALE)), 'boolean:strict'],
            'appearance' => ['sometimes', 'required', 'array:theme'],
            'appearance.theme' => ['required_with:appearance', 'string', Rule::in(AppSettings::THEMES)],
            'our_company' => ['sometimes', 'present', 'array', 'list', 'max:'.AppSettings::OUR_COMPANY_ROWS],
            'our_company.*' => ['array:ico,dic'],
            'our_company.*.ico' => ['nullable', 'string', 'max:40', 'required_without:our_company.*.dic'],
            'our_company.*.dic' => ['nullable', 'string', 'max:40'],
            'default_locale' => ['sometimes', 'nullable', 'string', Rule::in(Locales::codes())],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $rows = $this->input('our_company');
            if (! is_array($rows) || $validator->errors()->has('our_company')) {
                return;
            }
            foreach ($rows as $i => $row) {
                foreach (['ico' => CompanyIdentifiers::COMPANY, 'dic' => CompanyIdentifiers::VAT] as $field => $kind) {
                    $value = is_array($row) ? ($row[$field] ?? null) : null;
                    if (is_string($value) && trim($value) !== '' && ! $validator->errors()->has("our_company.$i.$field") && CompanyIdentifiers::normalize($kind, $value) === null) {
                        $validator->errors()->add("our_company.$i.$field", __('dms.settings.our_company.invalid_'.$field));
                    }
                }
            }
        }];
    }
}
