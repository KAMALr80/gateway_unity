<?php

namespace App\Support;

/**
 * Countries and states for addresses (client report #32). Countries are ISO 3166-1 alpha-2 codes. For the US
 * and Canada an address stores the state/province by full name ("Georgia"), which the ERP expects; the two-letter
 * code ("GA") is accepted too and stored as the full name. Other countries keep a free-text region.
 */
final class Regions
{
    public static function isCountry(?string $code): bool
    {
        return $code !== null && in_array($code, RegionData::COUNTRY_CODES, true);
    }

    /** @return array<string, string>|null code => full name, or null when the country has no fixed list */
    public static function regionsFor(?string $country): ?array
    {
        return match ($country) {
            'US'    => RegionData::US_STATES,
            'CA'    => RegionData::CA_PROVINCES,
            default => null,
        };
    }

    /** The full name for a code or name of a region of `country` (any case), or null if it is not one. */
    public static function fullName(?string $country, ?string $state): ?string
    {
        $regions = self::regionsFor($country);
        $value   = strtolower(trim((string) $state));
        if ($regions === null || $value === '') {
            return null;
        }
        foreach ($regions as $code => $name) {
            if ($value === strtolower($code) || $value === strtolower($name)) {
                return $name;
            }
        }

        return null;
    }
}
