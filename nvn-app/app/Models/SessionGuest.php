<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Somebody who came into the verification call on the guest link.
 *
 * Not a user and not a session participant: the name is whatever they typed,
 * and nothing about them is verified by coming in. Identity verification is of
 * the client on the booking, and is recorded by the notary as before.
 */
class SessionGuest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(Session::class);
    }
}
