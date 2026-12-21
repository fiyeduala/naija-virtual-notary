<?php

namespace App\Http\Controllers;

use App\Models\NotarizationRequest;
use App\Models\RequestDocument;
use App\Services\DocumentReplacementRefused;
use App\Services\DocumentReplacementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Replacing an upload with a corrected file.
 *
 * One endpoint for everyone who uploads — a client on their request, a notary
 * on their offsite job — because the rule is the same for both and lives in
 * DocumentReplacementService::refusal(): the uploader, until it is sealed.
 */
class DocumentReplacementController extends Controller
{
    public function __construct(private DocumentReplacementService $replacements)
    {
    }

    /** The client's list of what they sent on one request. */
    public function index(NotarizationRequest $request): View
    {
        abort_unless((int) $request->client_id === (int) Auth::id(), 403);

        $documents = $request->uploadedDocuments()
            ->whereIn('file_type', array_keys(DocumentReplacementService::RULES))
            ->get();

        return view('client.request.documents', [
            'request'   => $request,
            'documents' => $documents,
            'refusals'  => $documents->mapWithKeys(fn (RequestDocument $d) => [
                $d->id => $this->replacements->refusal($d, Auth::user()),
            ]),
        ]);
    }

    public function store(RequestDocument $document, Request $http): RedirectResponse
    {
        $user = Auth::user();

        // Asked before validating the file, so a document the user has no
        // business touching answers 403 rather than a helpful list of the
        // file types it would have accepted.
        if ((int) $document->uploaded_by !== (int) $user->id) {
            abort(403);
        }

        if ($reason = $this->replacements->refusal($document, $user)) {
            return back()->withErrors(['replacement_' . $document->id => $reason]);
        }

        $http->validate(
            ['file' => DocumentReplacementService::RULES[$document->file_type]],
            ['file.mimes' => $document->file_type === 'identification'
                ? 'An ID must be a PDF, JPG or PNG.'
                : 'Please upload a PDF, Word document, JPG or PNG.'],
        );

        try {
            $this->replacements->replace($document, $http->file('file'), $user);
        } catch (DocumentReplacementRefused $e) {
            return back()->withErrors(['replacement_' . $document->id => $e->getMessage()]);
        }

        return back()->with('status', 'Replaced. ' . $document->fresh()->original_filename . ' is now the file on this request.');
    }
}
