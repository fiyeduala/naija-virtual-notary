<?php

namespace App\Models;

use App\Enums\RequestStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class NotarizationRequest extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    /**
     * Uploads that are notarial work rather than evidence.
     *
     * The identification and the client's captured signature live on the same
     * table and are neither sealed nor billed.
     */
    public const NOTARIZABLE_TYPES = ['document', 'additional'];

    protected function casts(): array
    {
        return [
            'status'              => RequestStatus::class,
            'intake_data'         => 'array',
            'attribution'         => 'array',
            'delivery_address'    => 'array',
            'hard_copy_requested' => 'boolean',
            'delivery_fee_minor'  => 'integer',
            'delivery_quoted_at'  => 'datetime',
            'was_fallback'        => 'boolean',
            'notary_notified_at'  => 'datetime',
            'fallback_due_at'     => 'datetime',
            'fallback_alerted_at' => 'datetime',
            'submitted_at'        => 'datetime',
            'payment_followed_up_at' => 'datetime',
            'paid_at'             => 'datetime',
            'accepted_at'         => 'datetime',
            'completed_at'        => 'datetime',
            'category_query_at'          => 'datetime',
            'category_query_resolved_at' => 'datetime',
            'is_offsite'          => 'boolean',
            'unit_fee_minor'      => 'integer',
            'organization_commission_rate' => 'integer',
            'organization_referred_at'     => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $request) {
            $request->reference ??= static::generateReference();
        });
    }

    public static function generateReference(): string
    {
        do {
            $ref = 'NVN-' . date('Y') . '-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
        } while (static::where('reference', $ref)->exists());

        return $ref;
    }

    // Relationships
    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function notary(): BelongsTo
    {
        return $this->belongsTo(NotaryProfile::class, 'notary_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(NotaryService::class, 'service_id');
    }

    /** The partner body that sent this work, if any. Null for most requests. */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(RequestDocument::class, 'request_id');
    }

    /**
     * The uploads that get notarized, primary first.
     *
     * The client's ID and their signature capture ride on the same table but
     * are evidence, not work: they are never sealed and never billed. This
     * relation is the definition of "what was actually asked for", and both
     * the price and the editor are driven from it so the two cannot disagree.
     */
    public function notarizableDocuments(): HasMany
    {
        return $this->hasMany(RequestDocument::class, 'request_id')
                    ->whereIn('file_type', self::NOTARIZABLE_TYPES)
                    // 'document' before 'additional' — the primary upload is the
                    // one the client thinks of as "the" document, so it leads
                    // the editor's tabs and seals first.
                    ->orderByRaw("CASE WHEN file_type = 'document' THEN 0 ELSE 1 END")
                    ->orderBy('id');
    }

    /**
     * Everything the client actually sent, sealed output excluded.
     *
     * Wider than notarizableDocuments() on purpose: this is "what is on this
     * request to look at", so it includes the identification and the captured
     * signature, which are evidence rather than billable work. The admin
     * preview uses it, because on a request that stalled before a notary was
     * chosen there is nothing else to see.
     */
    public function uploadedDocuments(): HasMany
    {
        return $this->hasMany(RequestDocument::class, 'request_id')
                    ->where('is_final_notarized', false)
                    ->orderByRaw("CASE WHEN file_type = 'document' THEN 0 ELSE 1 END")
                    ->orderBy('id');
    }

    /** Every sealed output — one per notarized upload. */
    public function finalDocuments(): HasMany
    {
        return $this->hasMany(RequestDocument::class, 'request_id')
                    ->where('is_final_notarized', true)
                    ->orderBy('id');
    }

    /**
     * The first sealed document.
     *
     * Kept because a request had exactly one of these before additional
     * documents were billed and sealed, and several screens still ask the
     * yes/no question "is there a finished document yet?". Anything that
     * offers the finished work to somebody should use finalDocuments().
     */
    public function finalDocument(): HasOne
    {
        // The filter belongs inside ofMany: a ->where() before oldestOfMany only
        // filters the outer row, so MIN(id) was taken over every document and
        // landed on the client's upload — the relation was always null.
        return $this->hasOne(RequestDocument::class, 'request_id')
                    ->ofMany(['id' => 'min'], fn ($q) => $q->where('is_final_notarized', true));
    }

    public function session(): HasOne
    {
        return $this->hasOne(Session::class, 'request_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'request_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'request_id');
    }

    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /** Whoever said the category was wrong — a notary or an admin. */
    public function categoryQueriedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'category_query_by');
    }

    /** What the desk thinks this document actually is. A recommendation only. */
    public function categorySuggestedService(): BelongsTo
    {
        return $this->belongsTo(NotaryService::class, 'category_suggested_service_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Wrong category
    |--------------------------------------------------------------------------
    |
    | The client picks a service before anyone has read the document, so the
    | pick is a guess. When the desk sees it is the wrong one, the request is
    | not cancelled and the money is not refunded: the query pauses the work,
    | the client re-picks, and any price difference becomes an ordinary
    | outstanding balance on the same request.
    */

    /** Raised and not yet answered. */
    public function hasOpenCategoryQuery(): bool
    {
        return $this->category_query_at !== null && $this->category_query_resolved_at === null;
    }

    /**
     * Answered, but the correction cost more and the difference has not landed.
     *
     * Scoped to requests that have actually been through a query, because an
     * ordinary part payment also leaves a balance and that client is mid-job
     * rather than blocked.
     */
    public function awaitingCategoryDifference(): bool
    {
        return $this->category_query_resolved_at !== null
            && ! $this->hasOpenCategoryQuery()
            && $this->balanceMinor() > 0;
    }

    /** Can the desk work on this, or is the category still being sorted out? */
    public function isCategoryBlocked(): bool
    {
        return $this->hasOpenCategoryQuery() || $this->awaitingCategoryDifference();
    }

    /** Requests sitting with the client, waiting to be re-categorised. */
    public function scopeUnderCategoryQuery($query)
    {
        return $query->whereNotNull('category_query_at')->whereNull('category_query_resolved_at');
    }

    /**
     * Paid more than the request now costs, in minor units.
     *
     * balanceMinor() floors at zero, which is right for "what is still owed"
     * and hides the case this creates: a client re-categorised down, from a
     * deed to an attestation, and is now in credit. Nothing here refunds it —
     * it is surfaced so a person can decide between a refund and a credit.
     */
    public function overpaidMinor(): int
    {
        return max(0, $this->amountPaidMinor() - $this->feeMinor());
    }

    /** The overpayment, formatted. */
    public function displayOverpaid(): string
    {
        return static::money($this->overpaidMinor(), $this->currency ?: 'NGN');
    }

    /*
    |--------------------------------------------------------------------------
    | What this request costs
    |--------------------------------------------------------------------------
    |
    | Every document on a request is a separate notarial act — a separate seal,
    | a separate signature, a separate finished PDF — so each is charged at the
    | notary's full price for the service. The fee is defined here and nowhere
    | else: the checkout, the review screen the client agrees to, and an admin
    | recording a bank transfer all read it from this method, because a total
    | computed twice is a total that will eventually disagree with itself.
    */

    /** How many documents are being notarized, and therefore billed. */
    public function billableDocumentCount(): int
    {
        $count = $this->relationLoaded('notarizableDocuments')
            ? $this->notarizableDocuments->count()
            : $this->notarizableDocuments()->count();

        // Intake will not accept a request without a primary document, so this
        // floor should never bind. It exists so that a request which somehow
        // arrives here with no documents is charged the old single-document
        // price rather than being handed over for nothing.
        return max(1, $count);
    }

    /**
     * What one document on this request costs, in minor units.
     *
     * A frozen unit price wins over the service, and is how an offsite job is
     * priced at all — it has no service, because there is no category to
     * choose when the platform is only doing the sealing. It is also how a
     * partner body's negotiated rate reaches the fee. Frozen when the category
     * is settled so that an admin changing a fee or renegotiating a rate
     * tomorrow cannot move the total of a job somebody is halfway through
     * paying for.
     *
     * Its own method because the screens that break a multi-document fee down
     * have to show the figure actually charged, and the service's public price
     * is the wrong one on both of those kinds of work.
     */
    public function unitFeeMinor(?string $currency = null): int
    {
        $currency ??= $this->currency ?: 'NGN';

        return (int) ($this->unit_fee_minor ?? $this->service?->priceFor($currency) ?? 0);
    }

    /** The full fee in minor units (kobo / cents). */
    public function feeMinor(?string $currency = null): int
    {
        return $this->unitFeeMinor($currency) * $this->billableDocumentCount();
    }

    /**
     * The payment type that settles this request.
     *
     * Not cosmetic. An offsite fee is money the *notary* pays the platform, so
     * it must never reach PayoutService::unpaidPayments(), which pays a share of
     * every successful request_fee back to the notary on the request — and the
     * notary on an offsite request is the person who just paid it. Keeping the
     * two types apart is what stops the platform refunding its own fee.
     */
    public function feeType(): string
    {
        return $this->is_offsite ? 'offsite_fee' : 'request_fee';
    }

    /** A job the notary brought in themselves; the platform only seals it. */
    public function isOffsite(): bool
    {
        return (bool) $this->is_offsite;
    }

    /*
    |--------------------------------------------------------------------------
    | Work that came from a partner body
    |--------------------------------------------------------------------------
    |
    | Whoever is at the desk needs to know this before they open anything. An
    | organization job is priced differently, it must be notarized by the
    | platform's own notary, and it may be one the office has promised a
    | turnaround on. So it is marked on every screen that lists a request.
    */

    /** Did a partner body send this? */
    public function fromOrganization(): bool
    {
        return $this->organization_id !== null;
    }

    /** The body's name, for a pill on the desk. Empty when there is none. */
    public function organizationName(): string
    {
        return (string) ($this->organization?->name ?? '');
    }

    /**
     * What the referring body earns on this job, in minor units.
     *
     * Computed from the rate FROZEN on this row, not the organization's
     * current one — a rate renegotiated tomorrow must not change what a body
     * earned on a job that completed last month. Zero for ordinary work and
     * for a body on the price_only arrangement, which earns nothing.
     */
    public function organizationShareOf(int $grossMinor): int
    {
        $rate = (int) ($this->organization_commission_rate ?? 0);

        return $rate > 0 ? (int) round($grossMinor * $rate / 100) : 0;
    }

    /**
     * Scope: work referred by a partner body.
     *
     * Plural on purpose, and not `fromOrganization`. A scope is only reached
     * through __call, which never fires when a real method of that name
     * exists — and fromOrganization() above is a real method. The two would
     * have resolved differently depending on whether they were reached from a
     * model or from a builder, and the model's answer would always have been
     * the boolean. One name, one meaning.
     */
    public function scopeFromOrganizations($query)
    {
        return $query->whereNotNull('organization_id');
    }

    /** The full fee, formatted — e.g. "₦45,000.00". */
    public function displayFee(?string $currency = null): string
    {
        $currency ??= $this->currency ?: 'NGN';

        return static::money($this->feeMinor($currency), $currency);
    }

    /**
     * What has actually cleared against this request, in minor units.
     *
     * A sum rather than a single row on purpose. A client may pay in parts —
     * they paid for one document, then sent the rest by transfer — and the
     * fee is settled when the parts add up, not when the first one arrives.
     */
    public function amountPaidMinor(): int
    {
        return (int) $this->payments()
            ->where('type', $this->feeType())
            ->where('status', 'successful')
            ->sum('amount');
    }

    /** Still owed, in minor units. Never negative: an overpayment is a refund question. */
    public function balanceMinor(): int
    {
        return max(0, $this->feeMinor() - $this->amountPaidMinor());
    }

    /** Has the whole fee arrived, however many payments it took? */
    public function isFullyPaid(): bool
    {
        return $this->balanceMinor() === 0;
    }

    /**
     * Is there a price at all yet?
     *
     * The fee comes from the service, and the service is chosen at the same
     * moment as the notary — see MarketplaceController::select(). So a client
     * who uploaded a document and stopped before picking anyone has no
     * service, and every money method on this model answers zero for them.
     */
    public function isPriced(): bool
    {
        return $this->service_id !== null || $this->unit_fee_minor !== null;
    }

    /**
     * Waiting on money that has never arrived.
     *
     * Narrower than "not fully paid": a request in flight can still owe a
     * balance after a part payment, and that client is mid-job rather than
     * stalled. This is the one who filled the form in and stopped.
     */
    public function awaitingPayment(): bool
    {
        // The mirror of the exclusion in scopeUnpaid(). This question is only
        // ever asked in order to chase somebody, and the unpaid party on an
        // offsite job is the notary buying their own sealing — who needs no
        // chasing, and would be sent a "complete your booking" message about a
        // client that does not exist.
        if ($this->is_offsite) {
            return false;
        }

        if (! in_array($this->status, [RequestStatus::Draft, RequestStatus::Submitted], true)) {
            return false;
        }

        // An unpriced request is the stalled case in its purest form, but it
        // is the one the arithmetic gets backwards: with no service there is
        // no fee, so the balance is zero and isFullyPaid() answers true. The
        // client who uploaded a document and never chose a notary would drop
        // out of the follow-up list entirely — and they are the most worth
        // chasing, not the least.
        //
        // Deliberately not fixed inside isFullyPaid(). That method answers
        // "is anything still owed", which offline settlement and the payments
        // list both rely on, and an unpriced request genuinely owes nothing
        // yet. The wrong answer is only wrong for this question.
        if (! $this->isPriced()) {
            return true;
        }

        return ! $this->isFullyPaid();
    }

    /**
     * The database-side half of awaitingPayment(), for listing and filtering.
     *
     * Named differently on purpose: a scope whose name matches a real method on
     * the model can only ever be reached through a builder, because the static
     * form calls the instance method instead and fatals. It is also the wider
     * of the two — status alone, since the paid total is a sum of rows rather
     * than a column — so callers that care re-check awaitingPayment().
     */
    public function scopeUnpaid($query)
    {
        // Offsite is excluded here rather than at every call site because every
        // caller of this scope is chasing a client who has not paid, and the
        // unpaid party on an offsite job is a notary paying for their own
        // sealing. Nobody should send them a "complete your booking" email.
        return $query->where('is_offsite', false)
                     ->whereIn('status', [RequestStatus::Draft->value, RequestStatus::Submitted->value]);
    }

    /** Offsite jobs only — a notary's own work, brought here to be sealed. */
    public function scopeOffsite($query)
    {
        return $query->where('is_offsite', true);
    }

    /**
     * Everything except offsite jobs: the marketplace, in other words.
     *
     * Applied to the desk queues, the overdue sweep and the admin's in-flight
     * list. An offsite job has no client waiting, no response window and no
     * notary to chase — it is a receipt and a file — so its presence in any of
     * those lists is noise that pushes real work off the screen.
     */
    public function scopeMarketplace($query)
    {
        return $query->where('is_offsite', false);
    }

    /** The outstanding balance, formatted. */
    public function displayBalance(): string
    {
        return static::money($this->balanceMinor(), $this->currency ?: 'NGN');
    }

    /**
     * The fee, for anywhere that "no price yet" is a real answer.
     *
     * displayFee() renders an unpriced request as ₦0.00, which is fine on an
     * admin screen next to an empty notary column and actively misleading in
     * a message to a client, who would read it as free.
     */
    public function displayFeeOrPending(): string
    {
        return $this->isPriced() ? $this->displayFee() : 'not set yet';
    }

    /** Minor units to a readable figure. One place, so the symbols cannot drift. */
    /*
    |--------------------------------------------------------------------------
    | Hard-copy delivery
    |--------------------------------------------------------------------------
    | Its own money, kept apart from feeMinor() on purpose: payouts and partner
    | commission are computed from request_fee payments, and a courier fee is
    | nobody's earnings. See App\Support\Delivery.
    */

    public function wantsPost(): bool
    {
        return $this->delivery_method === \App\Support\Delivery::POST;
    }

    public function wantsCollect(): bool
    {
        return $this->delivery_method === \App\Support\Delivery::COLLECT;
    }

    /** Posted, and nobody has priced it yet. */
    public function deliveryAwaitingQuote(): bool
    {
        return $this->wantsPost() && $this->delivery_fee_minor === null;
    }

    public function deliveryPaidMinor(): int
    {
        return (int) $this->payments()
            ->where('type', 'delivery_fee')
            ->where('status', 'successful')
            ->sum('amount');
    }

    /** What is still owed for delivery; zero when unpriced, collected or none. */
    public function deliveryBalanceMinor(): int
    {
        if (! $this->wantsPost() || $this->delivery_fee_minor === null) {
            return 0;
        }

        return max(0, $this->delivery_fee_minor - $this->deliveryPaidMinor());
    }

    /**
     * May the copy leave the building? Only a posted copy waits on money:
     * unpriced or unpaid stays here. Requests from before delivery was priced
     * (no delivery_method) are never held back by this.
     */
    public function deliveryCleared(): bool
    {
        return ! $this->wantsPost()
            || ($this->delivery_fee_minor !== null && $this->deliveryBalanceMinor() === 0);
    }

    public function displayDeliveryFee(): string
    {
        return static::money((int) $this->delivery_fee_minor, $this->currency ?? 'NGN');
    }

    public function displayDeliveryBalance(): string
    {
        return static::money($this->deliveryBalanceMinor(), $this->currency ?? 'NGN');
    }

    public static function money(int $minor, string $currency = 'NGN'): string
    {
        return ($currency === 'USD' ? '$' : '₦') . number_format($minor / 100, 2);
    }

    /**
     * Scope: paid requests the assigned notary has not answered inside the
     * response window, and that nobody has been alerted about yet.
     *
     * This used to feed an automatic reassignment. It no longer does — the
     * window is an SLA clock, not a transfer of the job. ProcessFallbacks
     * uses this to raise the request on the admin desk exactly once.
     */
    public function scopeOverdueForResponse($query)
    {
        return $query->where('is_offsite', false)
                     ->where('status', RequestStatus::Paid->value)
                     ->whereNotNull('fallback_due_at')
                     ->where('fallback_due_at', '<=', now())
                     ->whereNull('fallback_alerted_at');
    }

    /**
     * Scope: everything still in flight, anywhere on the platform.
     *
     * The admin may notarize on any notary's behalf, so their desk is not
     * limited to what has been handed to them — see scopeOnDeskOf() for the
     * narrower "assigned to me" set.
     */
    public function scopeInFlight($query)
    {
        return $query->where('is_offsite', false)->whereIn('status', array_map(
            fn (RequestStatus $s) => $s->value,
            RequestStatus::active(),
        ));
    }

    /**
     * Scope: everything sitting on one person's notary desk.
     *
     * Two ways a request lands there. Normally it is assigned to their notary
     * profile. But when a partner declines or times out, RequestFulfillmentService
     * leaves notary_id pointing at the original notary — so the client's invoice
     * and price stay intact — and records the person actually doing the work in
     * handled_by. Filtering on notary_id alone would hide every fallback job from
     * the admin who has to notarize it.
     */
    public function scopeOnDeskOf($query, User $user)
    {
        $profileId = $user->notaryProfile?->id;

        // An offsite job is assigned to the notary's own profile and would
        // otherwise queue up under "awaiting your response" alongside real
        // client work — with nobody waiting and no response to give. It has its
        // own screen; see scopeOffsite().
        return $query->where('is_offsite', false)->where(function ($q) use ($profileId, $user) {
            if ($profileId) {
                $q->where('notary_id', $profileId);
            }

            $q->orWhere('handled_by', $user->id);
        });
    }

    /**
     * The notary profile whose signature, stamp and seal go on the document.
     *
     * Always the notary the client selected. When the platform notarizes on a
     * partner's behalf it does so under that partner's commission, name and
     * seal — the client picked them, paid their price, and the certificate has
     * to say so. The only time the platform's own seal is used is when the
     * client selected the platform's own notary in the first place, which this
     * returns naturally because notary_id points at the system-native profile.
     */
    public function sealingProfile(): ?NotaryProfile
    {
        return $this->notary;
    }

    /** True once the platform is doing the work instead of the assigned notary. */
    public function isCoveredByPlatform(): bool
    {
        return $this->handled_by !== null
            && $this->notary !== null
            && ! $this->notary->is_system_native;
    }

    /** Past the response window and still unanswered. */
    public function isOverdue(): bool
    {
        return $this->status === RequestStatus::Paid
            && $this->fallback_due_at !== null
            && $this->fallback_due_at->isPast();
    }

    /** Has the sealed document been produced? */
    public function isNotarized(): bool
    {
        return $this->completed_at !== null;
    }
}
