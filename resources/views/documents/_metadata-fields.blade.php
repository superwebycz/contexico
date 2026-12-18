            <p class="hint" x-show="!form.document_type_id">{{ __('dms.documents.choose_type_first') }}</p>
            <p class="hint" x-show="form.document_type_id && fields.length === 0">{{ __('dms.documents.no_metadata') }}</p>
            <p class="hint" x-show="hasRequired()">{{ __('dms.documents.required_hint') }}</p>
            <template x-for="field in fields" :key="field.key">
                <div>
                    <label :for="'meta-' + field.key"><span x-text="field.name + (field.required ? ' *' : '')"></span> <span class="badge suggested" x-show="isSuggested(field.key)" :data-suggestion-source="suggestionSource(field.key) || null" :title="suggestionTitle(field.key)" x-cloak><svg class="icon" aria-hidden="true" focusable="false" x-show="suggestionSource(field.key)"><use :href="$dms.icon(suggestionIcon(field.key))"></use></svg><span x-text="suggestedText(field.key)"></span></span></label>
                    <template x-if="field.data_type === 'text'">
                        <input :id="'meta-' + field.key" type="text" maxlength="1000" x-model="values[field.key]" @input="touch(field.key)" @change="touch(field.key)" :required="field.required">
                    </template>
                    <template x-if="field.data_type === 'number'">
                        <input :id="'meta-' + field.key" type="text" inputmode="decimal" autocomplete="off" placeholder="{{ __('dms.documents.number_placeholder') }}" x-model="values[field.key]" @input="touch(field.key)" @change="touch(field.key)" :required="field.required">
                    </template>
                    <template x-if="field.data_type === 'date'">
                        <input :id="'meta-' + field.key" type="date" x-model="values[field.key]" @input="touch(field.key)" @change="touch(field.key)" :required="field.required">
                    </template>
                    <template x-if="field.data_type === 'amount'">
                        <div class="amount">
                            <input :id="'meta-' + field.key" type="text" inputmode="decimal" autocomplete="off" placeholder="{{ __('dms.documents.number_placeholder') }}" :aria-label="t.amountValue" x-model="values[field.key].value" @input="touch(field.key)" @change="touch(field.key)" :required="field.required">
                            <select :aria-label="t.currency" x-model="values[field.key].currency" @input="touch(field.key)" @change="touch(field.key)">
                                <template x-for="currency in currencies" :key="currency.code"><option :value="currency.code" x-text="currency.code + ' – ' + currency.name" :selected="currency.code === values[field.key].currency"></option></template>
                            </select>
                        </div>
                    </template>
                    <template x-if="field.data_type === 'select'">
                        <select :id="'meta-' + field.key" x-model="values[field.key]" @input="touch(field.key)" @change="touch(field.key)" :required="field.required">
                            <option value="">{{ __('dms.documents.choose') }}</option>
                            <template x-for="option in field.options" :key="option"><option :value="option" x-text="option" :selected="option === values[field.key]"></option></template>
                        </select>
                    </template>
                    <template x-if="field.data_type === 'department_ref'">
                        <select :id="'meta-' + field.key" x-model="values[field.key]" @input="touch(field.key)" @change="touch(field.key)" :required="field.required">
                            <option value="">{{ __('dms.documents.choose') }}</option>
                            <template x-for="department in departmentChoices(values[field.key])" :key="department.id"><option :value="department.id" x-text="label(department)" :selected="$dms.same(department.id, values[field.key])"></option></template>
                        </select>
                    </template>
                    <template x-if="field.data_type === 'user_ref'">
                        <select :id="'meta-' + field.key" x-model="values[field.key]" @input="touch(field.key)" @change="touch(field.key)" :required="field.required">
                            <option value="">{{ __('dms.documents.choose') }}</option>
                            <template x-for="person in peopleFor(field)" :key="person.id"><option :value="person.id" x-text="person.name + (person.active === false ? ' ' + @js(__('dms.users.inactive_suffix')) : '')" :selected="$dms.same(person.id, values[field.key])"></option></template>
                        </select>
                    </template>
                    <div class="field-error" x-show="fieldError(field.key)" x-text="fieldError(field.key)" x-cloak></div>
                </div>
            </template>
