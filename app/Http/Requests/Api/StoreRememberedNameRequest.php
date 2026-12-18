<?php

namespace App\Http\Requests\Api;

use App\Documents\CompanyIdentifiers;
use App\Documents\DocumentLinks;
use App\Models\RememberedName;
use App\Settings\AppSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A remembered name an administrator adds himself (milestone 19, part B3): the name and the IČO or DIČ (normalized like
 * the reader and Naše firma) of one company, like the offer of Propojit (an IČO and a Czech DIČ of 8 digits the same),
 * never one of Naše firma; the name long enough and not remembered yet.
 */
class StoreRememberedNameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.RememberedName::MAX],
            'ico' => ['nullable', 'string', 'max:40'],
            'dic' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => __('dms.settings.remembered_names.name'), 'ico' => __('dms.settings.remembered_names.ico'), 'dic' => __('dms.settings.remembered_names.dic')];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $identifiers = [];
            foreach (['ico' => CompanyIdentifiers::COMPANY, 'dic' => CompanyIdentifiers::VAT] as $field => $kind) {
                $value = $this->input($field);
                if (is_string($value) && trim($value) !== '') {
                    $normalized = CompanyIdentifiers::normalize($kind, $value);
                    $normalized === null
                        ? $validator->errors()->add($field, __('dms.settings.our_company.invalid_'.$field))
                        : $identifiers[$field] = ['kind' => $kind, 'value' => $normalized];
                }
            }
            if ($identifiers === [] && $validator->errors()->isEmpty()) {
                $validator->errors()->add('ico', __('dms.settings.remembered_names.errors.identifiers'));
            }
            if (isset($identifiers['ico'], $identifiers['dic']) && CompanyIdentifiers::comparable($identifiers['ico'], $identifiers['dic']) && ! CompanyIdentifiers::same($identifiers['ico'], $identifiers['dic'])) {
                $validator->errors()->add('dic', __('dms.settings.remembered_names.errors.two_companies'));
            }
            $ours = app(AppSettings::class)->ourIdentifiers();
            foreach ($identifiers as $field => $identifier) {
                if (CompanyIdentifiers::without([$identifier], $ours) === []) {
                    $validator->errors()->add($field, __('dms.settings.remembered_names.errors.ours'));
                }
            }
            $problem = app(DocumentLinks::class)->nameProblem((string) $this->input('name'), null);
            if ($problem !== null) {
                $validator->errors()->add('name', __('dms.settings.remembered_names.errors.'.$problem));
            }
        }];
    }

    public function ico(): ?string
    {
        return $this->normalized('ico', CompanyIdentifiers::COMPANY);
    }

    public function dic(): ?string
    {
        return $this->normalized('dic', CompanyIdentifiers::VAT);
    }

    private function normalized(string $field, string $kind): ?string
    {
        $value = $this->validated($field);

        return is_string($value) && trim($value) !== '' ? CompanyIdentifiers::normalize($kind, $value) : null;
    }
}
