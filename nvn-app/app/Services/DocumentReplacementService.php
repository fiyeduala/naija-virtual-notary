<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\DocumentPlacement;
use App\Models\RequestDocument;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Swapping an uploaded document for a corrected one, before it is sealed.
 *
 * The row is changed in place rather than a new one made. Everything that
 * points at a document points at its id — the editor's tabs, the fee count of
 * an offsite job, a placement that uses it as a client signature — and every
 * one of those should follow the correction without being told. What the row
 * used to hold is written to the audit log, and the old file stays on disk:
 * a notarial record has to be able to say what was swapped and when.
 *
 * Who may: only the person who uploaded it. A client cannot swap a notary's
 * offsite upload, and the notary cannot swap the client's — the notary's job is
 * to look at what they were given, not to quietly correct it.
 *
 * Until when: until a seal exists. After that the sealed PDF is the record,
 * and changing what it was made from would leave it attesting to a document
 * nobody can produce any more.
 */
class DocumentReplacementService
{
    /** File types an uploader may swap, and the rules a replacement must meet. */
    public const RULES = [
        'document'       => ['required', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:15360'],
        'additional'     => ['required', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:15360'],
        'identification' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
    ];

    public function __construct(private DocxRenderer $docx)
    {
    }

    /**
     * Why this user may not replace this document, or null if they may.
     *
     * A reason rather than a bool, because each of these is something the
     * uploader can understand and most are something they can act on.
     */
    public function refusal(RequestDocument $document, User $user): ?string
    {
        $request = $document->request;

        if ((int) $document->uploaded_by !== (int) $user->id) {
            return 'Only the person who uploaded this document can replace it.';
        }

        if (! array_key_exists((string) $document->file_type, self::RULES)) {
            return 'This kind of file cannot be replaced.';
        }

        if ($document->is_final_notarized || $document->source_document_id) {
            return 'A sealed document cannot be replaced.';
        }

        if ($document->sealedVersions()->exists() || $request?->isNotarized()) {
            return 'This document has already been notarized, so it can no longer be changed.';
        }

        $status = $request?->status instanceof RequestStatus
            ? $request->status
            : RequestStatus::tryFrom((string) $request?->status);

        if (in_array($status, [RequestStatus::Completed, RequestStatus::Cancelled, RequestStatus::Refunded], true)) {
            return 'This request is closed, so its documents can no longer be changed.';
        }

        // An identity document is what the notary checked the face on the call
        // against. Once they have recorded that check, swapping the card would
        // leave the record vouching for an ID nobody looked at.
        if ($document->file_type === 'identification' && $request?->session?->identity_verified) {
            return 'Your identity has already been verified against this ID, so it cannot be changed now.';
        }

        return null;
    }

    public function canReplace(RequestDocument $document, User $user): bool
    {
        return $this->refusal($document, $user) === null;
    }

    /**
     * Do the swap. The caller has already validated the file against RULES and
     * checked refusal(); this checks again, inside the lock, because a seal can
     * land between the page loading and the form arriving.
     */
    public function replace(RequestDocument $document, UploadedFile $file, User $user): RequestDocument
    {
        $newPath = $file->store('request-documents', 'private');
        $newHash = hash_file('sha256', $file->getRealPath());

        $old = DB::transaction(function () use ($document, $file, $user, $newPath, $newHash) {
            $locked = RequestDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();

            if ($reason = $this->refusal($locked, $user)) {
                throw new DocumentReplacementRefused($reason);
            }

            $old = [
                'file_url'          => $locked->file_url,
                'original_filename' => $locked->original_filename,
                'file_hash_sha256'  => $locked->file_hash_sha256,
            ];

            $locked->update([
                'file_url'          => $newPath,
                'original_filename' => $file->getClientOriginalName(),
                'file_hash_sha256'  => $newHash,
                'page_rotations'    => null,
                'replaced_at'       => now(),
            ]);

            // Marks placed on the old file were placed against its pages, which
            // may not exist in the new one, or say something different there.
            // Leaving them would seal a stamp over whatever happens to sit at
            // the same coordinates. The notary places them again.
            $removed = DocumentPlacement::where('document_id', $locked->id)->delete();

            // Placements elsewhere that drew this file as a client signature.
            $removed += DocumentPlacement::where('signature_document_id', $locked->id)->delete();

            $old['placements_removed'] = $removed;

            return $old;
        });

        $document->refresh();

        $this->docx->forget($document);

        AuditLogger::record('document.replaced', 'request_document', $document->id, [
            'request_id'        => $document->request_id,
            'file_type'         => $document->file_type,
            'old_file_url'      => $old['file_url'],
            'old_filename'      => $old['original_filename'],
            'old_sha256'        => $old['file_hash_sha256'],
            'new_filename'      => $document->original_filename,
            'new_sha256'        => $document->file_hash_sha256,
            'placements_removed' => $old['placements_removed'],
        ], $user->id);

        $this->tellTheOtherSide($document, $user, $old);

        return $document;
    }

    /**
     * Put a note in the request's thread, so the notary is not surprised to
     * find a different file — or their marks gone — when they open the editor.
     *
     * Only when there is someone on the other side to read it. A client's note
     * on a request with no notary yet would page the whole desk about a draft
     * correcting itself, and an offsite job's uploader is the notary already.
     */
    private function tellTheOtherSide(RequestDocument $document, User $user, array $old): void
    {
        $request = $document->request;

        if (! $request || $request->isOffsite() || ! ($request->notary_id || $request->handled_by)) {
            return;
        }

        $what = match ($document->file_type) {
            'identification' => 'my ID document',
            default          => '"' . ($old['original_filename'] ?: 'a document') . '"',
        };

        $body = "I have replaced {$what} with a corrected file"
            . ($document->file_type === 'identification' ? '' : ' ("' . $document->original_filename . '")')
            . '.';

        if ($old['placements_removed'] > 0) {
            $body .= ' Any marks already placed on it were cleared and will need to be placed again.';
        }

        try {
            app(MessagingService::class)->post($request, $user, $body);
        } catch (Throwable $e) {
            // The swap is done and audited; a failed notification must not
            // turn it into an error page for the person who made it.
            Log::warning('Could not post document replacement note', [
                'document_id' => $document->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}
