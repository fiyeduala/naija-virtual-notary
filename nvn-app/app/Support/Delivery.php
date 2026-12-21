<?php

namespace App\Support;

use App\Models\DeliveryCountry;
use App\Models\DeliveryZone;

/**
 * What a hard copy costs to deliver, and where it can go.
 *
 * Fixed prices by area, set by an admin; where no price applies the fee is
 * quoted by hand after notarization (see FulfillmentResource), and nothing is
 * posted until it is paid. A client can instead collect the copy, offered only
 * once an admin has written down where.
 *
 * Delivery money is its own payment type, 'delivery_fee', and never part of
 * NotarizationRequest::feeMinor(): payouts and partner commission are worked
 * out from request_fee payments, and a courier fee is not the notary's.
 */
class Delivery
{
    public const POST    = 'post';
    public const COLLECT = 'collect';

    /** The 193 UN members, plus the two observer states. */
    public const ALL_COUNTRIES = [
        // Africa
        'Algeria', 'Angola', 'Benin', 'Botswana', 'Burkina Faso', 'Burundi', 'Cabo Verde', 'Cameroon',
        'Central African Republic', 'Chad', 'Comoros', 'Congo (Republic)', 'Congo (Democratic Republic)',
        "Côte d'Ivoire", 'Djibouti', 'Egypt', 'Equatorial Guinea', 'Eritrea', 'Eswatini', 'Ethiopia', 'Gabon',
        'Gambia', 'Ghana', 'Guinea', 'Guinea-Bissau', 'Kenya', 'Lesotho', 'Liberia', 'Libya', 'Madagascar',
        'Malawi', 'Mali', 'Mauritania', 'Mauritius', 'Morocco', 'Mozambique', 'Namibia', 'Niger', 'Nigeria',
        'Rwanda', 'São Tomé and Príncipe', 'Senegal', 'Seychelles', 'Sierra Leone', 'Somalia', 'South Africa',
        'South Sudan', 'Sudan', 'Tanzania', 'Togo', 'Tunisia', 'Uganda', 'Zambia', 'Zimbabwe',
        // Europe
        'Albania', 'Andorra', 'Austria', 'Belarus', 'Belgium', 'Bosnia and Herzegovina', 'Bulgaria', 'Croatia',
        'Cyprus', 'Czechia', 'Denmark', 'Estonia', 'Finland', 'France', 'Germany', 'Greece', 'Hungary', 'Iceland',
        'Ireland', 'Italy', 'Latvia', 'Liechtenstein', 'Lithuania', 'Luxembourg', 'Malta', 'Moldova', 'Monaco',
        'Montenegro', 'Netherlands', 'North Macedonia', 'Norway', 'Poland', 'Portugal', 'Romania', 'Russia',
        'San Marino', 'Serbia', 'Slovakia', 'Slovenia', 'Spain', 'Sweden', 'Switzerland', 'Ukraine',
        'United Kingdom', 'Vatican City',
        // Asia and the Middle East
        'Afghanistan', 'Armenia', 'Azerbaijan', 'Bahrain', 'Bangladesh', 'Bhutan', 'Brunei', 'Cambodia', 'China',
        'Georgia', 'India', 'Indonesia', 'Iran', 'Iraq', 'Israel', 'Japan', 'Jordan', 'Kazakhstan', 'Kuwait',
        'Kyrgyzstan', 'Laos', 'Lebanon', 'Malaysia', 'Maldives', 'Mongolia', 'Myanmar', 'Nepal', 'North Korea',
        'Oman', 'Pakistan', 'Palestine', 'Philippines', 'Qatar', 'Saudi Arabia', 'Singapore', 'South Korea',
        'Sri Lanka', 'Syria', 'Tajikistan', 'Thailand', 'Timor-Leste', 'Türkiye', 'Turkmenistan',
        'United Arab Emirates', 'Uzbekistan', 'Vietnam', 'Yemen',
        // The Americas
        'Antigua and Barbuda', 'Argentina', 'Bahamas', 'Barbados', 'Belize', 'Bolivia', 'Brazil', 'Canada', 'Chile',
        'Colombia', 'Costa Rica', 'Cuba', 'Dominica', 'Dominican Republic', 'Ecuador', 'El Salvador', 'Grenada',
        'Guatemala', 'Guyana', 'Haiti', 'Honduras', 'Jamaica', 'Mexico', 'Nicaragua', 'Panama', 'Paraguay', 'Peru',
        'Saint Kitts and Nevis', 'Saint Lucia', 'Saint Vincent and the Grenadines', 'Suriname',
        'Trinidad and Tobago', 'United States', 'Uruguay', 'Venezuela',
        // Oceania
        'Australia', 'Fiji', 'Kiribati', 'Marshall Islands', 'Micronesia', 'Nauru', 'New Zealand', 'Palau',
        'Papua New Guinea', 'Samoa', 'Solomon Islands', 'Tonga', 'Tuvalu', 'Vanuatu',
    ];

    /** The 36 states and the FCT, so Lagos can be priced apart from Kano. */
    public const NIGERIAN_STATES = [
        'Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno', 'Cross River', 'Delta',
        'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'FCT (Abuja)', 'Gombe', 'Imo', 'Jigawa', 'Kaduna', 'Kano', 'Katsina',
        'Kebbi', 'Kogi', 'Kwara', 'Lagos', 'Nasarawa', 'Niger', 'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers',
        'Sokoto', 'Taraba', 'Yobe', 'Zamfara',
    ];

    /** @return list<string> Countries a client may choose, A–Z. */
    public static function enabledCountries(): array
    {
        return DeliveryCountry::where('enabled', true)->orderBy('name')->pluck('name')->all();
    }

    /**
     * The zone and fee for an address, in the request's currency.
     *
     * A Nigerian state named on a zone wins over Nigeria's own zone. No zone,
     * or a zone with no price in this currency, answers fee null: quoted later.
     *
     * @return array{zone: ?string, fee: ?int}
     */
    public static function quote(?string $country, ?string $state, string $currency): array
    {
        $zone = null;

        if ($country === 'Nigeria' && $state) {
            $zone = DeliveryZone::all()->first(
                fn (DeliveryZone $z) => in_array($state, $z->nigerian_states ?? [], true),
            );
        }

        $zone ??= DeliveryCountry::where('name', $country)->first()?->zone;

        return [
            'zone' => $zone?->name,
            'fee'  => $zone?->feeFor($currency),
        ];
    }

    /**
     * Every enabled country's (and Nigerian state's) fee, for the intake form
     * to show the price as the client picks their address. Null = quoted later.
     *
     * @return array{countries: array<string, array<string, ?int>>, states: array<string, array<string, ?int>>}
     */
    public static function priceTable(array $currencies): array
    {
        $zones = DeliveryZone::all();
        $row = fn (?DeliveryZone $z) => collect($currencies)
            ->mapWithKeys(fn (string $c) => [$c => $z?->feeFor($c)])->all();

        $countries = DeliveryCountry::with('zone')->where('enabled', true)->get()
            ->mapWithKeys(fn (DeliveryCountry $c) => [$c->name => $row($c->zone)])->all();

        $states = [];
        foreach ($zones as $zone) {
            foreach ($zone->nigerian_states ?? [] as $state) {
                $states[$state] = $row($zone);
            }
        }

        return ['countries' => $countries, 'states' => $states];
    }

    /** Where a client collects their copy, or null when collection is not offered. */
    public static function collectionAddress(): ?string
    {
        $address = trim(Settings::string('delivery_collection_address', ''));

        return $address !== '' ? $address : null;
    }
}
