<?php

namespace App\Http\Requests\Client;

use App\Support\Delivery;
use App\Support\VisitorCurrency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IntakeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Personal details (pre-filled from profile, still validated)
            'first_name'   => ['required', 'string', 'max:255'],
            'last_name'    => ['required', 'string', 'max:255'],
            'email'        => ['required', 'email', 'max:255'],
            'phone'        => ['required', 'string', 'max:30'],

            // Document details
            'document_use'     => ['required', 'string', 'max:2000'],
            'document'         => ['required', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:15360'],
            'additional'       => ['nullable', 'array'],
            'additional.*'     => ['file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:15360'],
            'identification'   => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            // Optional in-app signature (base64 PNG data URI from canvas)
            'client_signature' => ['nullable', 'string', 'starts_with:data:image/png;base64,'],

            // Currency for this request.
            //
            // Narrowed to what checkout can actually take, not every currency
            // the platform knows about. While the dollar valve is shut (see
            // config/nvn.php) a posted USD would otherwise be accepted here
            // and quietly turned into naira further down; rejected is better
            // than silently changed, because the figure a client agreed to is
            // the one they should be charged.
            'currency'     => ['required', Rule::in(array_values(array_filter(
                config('nvn.currencies'),
                fn (string $currency) => VisitorCurrency::canCharge($currency),
            )))],

            // Hard-copy delivery
            // none | post | collect. Collect is only a choice once an admin
            // has said where; otherwise a client would be told to come to an
            // address nobody wrote down.
            'delivery'     => ['required', Rule::in(array_filter([
                'none', Delivery::POST, Delivery::collectionAddress() ? Delivery::COLLECT : null,
            ]))],
            'street'       => ['nullable', 'required_if:delivery,post', 'string', 'max:255'],
            'apartment'    => ['nullable', 'string', 'max:255'],
            'city'         => ['nullable', 'required_if:delivery,post', 'string', 'max:255'],
            'state'        => ['nullable', 'required_if:delivery,post', 'string', 'max:255',
                // In Nigeria the state decides the price (Lagos is not Kano),
                // so it is one of the 37, not whatever was typed.
                Rule::when($this->input('delivery') === Delivery::POST && $this->input('country') === 'Nigeria',
                    [Rule::in(Delivery::NIGERIAN_STATES)]),
            ],
            'postal_code'  => ['nullable', 'string', 'max:30'],
            // Only the countries an admin has switched on.
            'country'      => ['nullable', 'required_if:delivery,post', Rule::in(Delivery::enabledCountries())],

            // Consent
            'consent'      => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'consent.accepted' => 'You must agree to the privacy policy and terms, and confirm legal use, to continue.',
            'document.required' => 'Please upload the document to be notarized (signed and filled).',
            'street.required_if'  => 'Please enter the street address to post your hard copy to.',
            'city.required_if'    => 'Please enter the city to post your hard copy to.',
            'state.required_if'   => 'Please enter the state or province to post your hard copy to.',
            'state.in'            => 'Please choose your state from the list.',
            'country.required_if' => 'Please choose the country to post your hard copy to.',
            'country.in'          => 'We do not deliver to that country yet. Please choose one from the list.',
        ];
    }
}
