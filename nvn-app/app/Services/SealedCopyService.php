<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\NotarizationRequest;
use App\Models\RequestDocument;
use App\Models\User;
use App\Notifications\DocumentReadyNotification;
use App\Support\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Taking a sealed copy back, and issuing a corrected one.
 *
 * Withdrawing does not delete anything. The sealed file stays on disk and in
 * the audit trail as what was first issued; it simply stops being offered —
 * the client's download button disappears and the download link stops
 * answering. Sealing again builds a fresh copy from the client's original
 * upload and the marks already placed, neither of which sealing ever changes.
 */
class SealedCopyService
{
    public function __construct(private PdfNotarizationService $pdf) {}

    /** Stop offering the sealed copies to the client. Returns how many. */
    public function withdraw(NotarizationRequest $request, ?string $reason = null): int
    {
        return DB::transaction(function () use ($request, $reason) {
            $ids = $request->finalDocuments()->pluck('id');

            RequestDocument::whereIn('id', $ids)->update(['is_final_notarized' => false]);

            AuditLogger::record('document.withdrawn', 'notarization_request', $request->id, [
                'document_ids' => $ids->all(),
                'reason'       => $reason,
            ], Auth::id());

            return $ids->count();
        });
    }

    /**
     * Seal a completed request again. Recorded under whoever sealed it first,
     * so the new copy is attributed to the same person as the one it replaces.
     *
     * @return Collection<int, RequestDocument>
     *
     * @throws \App\Exceptions\DocumentNotImportableException
     */
    public function reseal(NotarizationRequest $request, bool $notify = false): Collection
    {
        abort_unless($request->status === RequestStatus::Completed, 422, 'Only a completed request can be sealed again.');

        $previous = RequestDocument::where('request_id', $request->id)
            ->where('file_type', 'final_notarized')
            ->latest('id')
            ->first();

        $actor  = Auth::user();
        $sealer = User::find($previous?->uploaded_by) ?? $actor;

        if ($sealer) {
            Auth::setUser($sealer);
        }

        try {
            $finals = $this->pdf->generate($request);
        } finally {
            if ($actor) {
                Auth::setUser($actor);
            }
        }

        AuditLogger::record('request.resealed', 'notarization_request', $request->id, [
            'replaced_document_id' => $previous?->id,
            'final_document_ids'   => $finals->pluck('id')->all(),
            'notified'             => $notify,
            'sealed_as'            => $sealer?->id,
        ], $actor?->id ?? $sealer?->id);

        if ($notify && ! $request->is_offsite) {
            $request->client?->notify(new DocumentReadyNotification($request));
        }

        return $finals;
    }
}
