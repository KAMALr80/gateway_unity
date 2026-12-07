<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesAddressRegion;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreAddressRequest extends FormRequest
{
    use ValidatesAddressRegion;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeRegion();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'label'      => ['sometimes', 'nullable', 'string', 'max:50'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name'  => ['required', 'string', 'max:100'],
            'company'    => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_1'  => ['required', 'string', 'max:255'],
            'address_2'  => ['sometimes', 'nullable', 'string', 'max:255'],
            'city'       => ['required', 'string', 'max:100'],
            // Required (and from the list) for the US and Canada; free text elsewhere.
            'state'      => $this->stateRules(fn () => $this->input('country'), checkWhenAbsent: true),
            'postcode'   => ['required', 'string', 'max:20'],
            'country'    => $this->countryRules(required: true),
            'phone'      => ['sometimes', 'nullable', 'string', 'max:20'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }
}
