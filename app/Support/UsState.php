<?php

namespace App\Support;

/**
 * US states, DC, territories and military "states" with their 2-letter USPS codes.
 *
 * Browsers often autofill the full name ("Florida"), older links and integrations may
 * send variants ("Fla.", "fl", "N.Y."), while gateways expect the code ("FL") for AVS.
 */
class UsState
{
    private const STATES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas',
        'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware',
        'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii',
        'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa',
        'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine',
        'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota',
        'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska',
        'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico',
        'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio',
        'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island',
        'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas',
        'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington',
        'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
    ];

    private const TERRITORIES = [
        'AS' => 'American Samoa', 'GU' => 'Guam', 'MP' => 'Northern Mariana Islands',
        'PR' => 'Puerto Rico', 'VI' => 'U.S. Virgin Islands', 'UM' => 'U.S. Minor Outlying Islands',
    ];

    private const MILITARY = [
        'AA' => 'Armed Forces Americas', 'AE' => 'Armed Forces Europe', 'AP' => 'Armed Forces Pacific',
    ];

    /**
     * Other spellings, keyed the way normalise() leaves them (upper case; dots and
     * apostrophes dropped; commas and runs of spaces become one space). Traditional/AP
     * abbreviations plus a few common long forms.
     */
    private const VARIANTS = [
        'ALA' => 'AL', 'ARIZ' => 'AZ', 'ARK' => 'AR', 'CAL' => 'CA', 'CALIF' => 'CA',
        'COLO' => 'CO', 'CONN' => 'CT', 'DEL' => 'DE', 'FLA' => 'FL', 'FLOR' => 'FL',
        'HAWAII' => 'HI', 'ILL' => 'IL', 'IND' => 'IN', 'KAN' => 'KS', 'KANS' => 'KS',
        'MASS' => 'MA', 'MICH' => 'MI', 'MINN' => 'MN', 'MISS' => 'MS', 'MONT' => 'MT',
        'NEB' => 'NE', 'NEBR' => 'NE', 'NEV' => 'NV', 'NMEX' => 'NM', 'NDAK' => 'ND',
        'OKLA' => 'OK', 'ORE' => 'OR', 'OREG' => 'OR', 'PENN' => 'PA', 'PENNA' => 'PA',
        'SDAK' => 'SD', 'TENN' => 'TN', 'TEX' => 'TX', 'WASH' => 'WA', 'WVA' => 'WV',
        'WIS' => 'WI', 'WISC' => 'WI', 'WYO' => 'WY',
        'WASHINGTON DC' => 'DC', 'US VIRGIN ISLANDS' => 'VI', 'VIRGIN ISLANDS' => 'VI',
        'COMMONWEALTH OF PUERTO RICO' => 'PR',
    ];

    /**
     * The 2-letter code for a state name, code or common variant (any case, dots and
     * extra spaces ignored). Anything unrecognised is returned trimmed, so validation
     * can reject it and the audit log shows what was actually sent.
     */
    public static function toCode(?string $value): string
    {
        $value = trim((string) $value);
        $key = self::normalise($value);

        if ($key === '') {
            return $value;
        }

        $lookup = self::lookup();

        // As typed; without spaces ("N Y", "W VA", "WASHINGTON D C"); ISO 3166-2 ("US-FL").
        $candidates = [$key, str_replace(' ', '', $key), (string) preg_replace('/^US[ -]/', '', $key)];
        $candidates[] = (string) preg_replace('/ D ?C$/', ' DC', $key);

        foreach ($candidates as $candidate) {
            if (isset($lookup[$candidate])) {
                return $lookup[$candidate];
            }
        }

        return $value;
    }

    public static function isCode(?string $code): bool
    {
        return is_string($code) && isset(self::all()[$code]);
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::all());
    }

    /**
     * The checkout's State dropdown: group label => [code => name].
     *
     * @return array<string, array<string, string>>
     */
    public static function groups(): array
    {
        return [
            'States'             => self::STATES,
            'U.S. territories'   => self::TERRITORIES,
            'Military (APO/FPO)' => self::MILITARY,
        ];
    }

    /** @return array<string, string> code => name */
    private static function all(): array
    {
        return self::STATES + self::TERRITORIES + self::MILITARY;
    }

    /** @return array<string, string> normalised spelling => code */
    private static function lookup(): array
    {
        static $lookup = null;

        if ($lookup === null) {
            $lookup = [];
            foreach (self::all() as $code => $name) {
                $lookup[$code] = $code;
                $lookup[self::normalise($name)] = $code;
                $lookup[str_replace(' ', '', self::normalise($name))] = $code;
            }
            $lookup += self::VARIANTS;
        }

        return $lookup;
    }

    private static function normalise(string $value): string
    {
        $value = strtoupper(str_replace(['.', "'", '’', ','], ['', '', '', ' '], $value));

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }
}
