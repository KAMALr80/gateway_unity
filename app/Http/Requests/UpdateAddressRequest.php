<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesAddressRegion;
use App\Models\Address;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAddressRequest extends FormRequest
{
    use ValidatesAddressRegion;

    private ?Address $existing = null;

    public function authorize(): bool
    {
        return true;
    }

    /** The address being changed (the controller still 404s for someone else's). */
    private function existing(): ?Address
    {
        return $this->existing ??= Address::where('user_id', auth('api')->id())->find((int) $this->route('id'));
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeRegion($this->existing()?->country);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // A partial update (e.g. only is_default) leaves the region alone; one that sets the country or the state
        // must leave a valid combination.
        $country = fn () => $this->input('country', $this->existing()?->country);
        $touchesRegion = $this->has('country') || $this->has('state');

        return [
            'label'      => ['sometimes', 'nullable', 'string', 'max:50'],
            'first_name' => ['sometimes', 'string', 'max:100'],
            'last_name'  => ['sometimes', 'string', 'max:100'],
            'company'    => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_1'  => ['sometimes', 'string', 'max:255'],
            'address_2'  => ['sometimes', 'nullable', 'string', 'max:255'],
            'city'       => ['sometimes', 'string', 'max:100'],
            'state'      => $this->stateRules($country, checkWhenAbsent: $touchesRegion),
            'postcode'   => ['sometimes', 'string', 'max:20'],
            'country'    => $this->countryRules(required: false),
            'phone'      => ['sometimes', 'nullable', 'string', 'max:20'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }
}
