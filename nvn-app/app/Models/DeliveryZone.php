<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An area with a flat hard-copy delivery price. See App\Support\Delivery. */
class DeliveryZone extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fee_ngn'         => 'integer',
            'fee_usd'         => 'integer',
            'nigerian_states' => 'array',
        ];
    }

    public function countries(): HasMany
    {
        return $this->hasMany(DeliveryCountry::class);
    }

    /** Minor units, or null when this zone has no price in that currency. */
    public function feeFor(string $currency): ?int
    {
        return $currency === 'USD' ? $this->fee_usd : $this->fee_ngn;
    }
}
