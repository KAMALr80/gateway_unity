<?php

namespace App\Http\Requests\Concerns;

use App\Support\RegionData;
use App\Support\Regions;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Country and state rules shared by the create and update address requests (client report #32), so the API
 * accepts exactly what the storefront's dropdowns offer: an ISO country code, and for the US and Canada a real
 * state/province (stored by full name).
 */
trait ValidatesAddressRegion
{
    /** Country in upper case; a US/Canadian state given by code or in another case becomes its full name. */
    protected function normalizeRegion(?string $existingCountry = null): void
    {
        $merge = [];
        if ($this->has('country') && is_string($this->input('country'))) {
            $merge['country'] = strtoupper(trim($this->input('country')));
        }
        $country = $merge['country'] ?? $existingCountry;
        if ($this->has('state') && is_string($this->input('state'))) {
            $state          = trim($this->input('state'));
            $merge['state'] = Regions::fullName($country, $state) ?? ($state === '' ? null : $state);
        }
        $this->merge($merge);
    }

    /** @return list<mixed> */
    protected function countryRules(bool $required): array
    {
        return [$required ? 'required' : 'sometimes', 'string', 'size:2', Rule::in(RegionData::COUNTRY_CODES)];
    }

    /**
     * @param  Closure(): ?string  $country  the address's country after this request
     * @return list<mixed>
     */
    protected function stateRules(Closure $country, bool $checkWhenAbsent): array
    {
        return [
            Rule::requiredIf(fn () => $checkWhenAbsent && Regions::regionsFor($country()) !== null),
            'nullable',
            'string',
            'max:100',
            function (string $attribute, mixed $value, Closure $fail) use ($country) {
                $regions = Regions::regionsFor($country());
                if ($regions !== null && Regions::fullName($country(), (string) $value) === null) {
                    $fail($country() === 'CA' ? 'Choose a province or territory from the list.' : 'Choose a state from the list.');
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'country.in'     => 'Choose a country from the list.',
            'country.size'   => 'Choose a country from the list.',
            'state.required' => 'Choose a state or province.',
        ];
    }
}
