<?php

namespace App\Services;

use App\Exceptions\DocumentHasFilledLayerException;
use App\Exceptions\DocumentNotImportableException;
use App\Models\NotarizationRequest;
use App\Models\RequestDocument;
use App\Support\AuditLogger;
use App\Support\ImageOrientation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use setasign\Fpdi\FpdiException;
use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * Assembles the final notarized PDFs.
 *
 * Imports each of the client's uploaded documents, overlays the notary's
 * placements (signature / stamp / seal images and free text) at the coordinates
 * recorded by the editor, embeds notarization metadata, writes the result to
 * private storage, and computes a SHA-256 hash for the evidence trail.
 *
 * One sealed PDF per uploaded document, never a merged file: each document is
 * its own notarial act, is charged as one, and will be presented to a different
 * bank, registry or embassy from the others. Each output records the upload it
 * came from in source_document_id, which is what lets a single document be
 * re-sealed later without disturbing the finished versions of its siblings.
 *
 * Coordinates are stored NORMALIZED (0..1) relative to each page's width/height,
 * so they map correctly regardless of the PDF's actual point dimensions.
 *
 * Requires: composer require setasign/fpdi tecnickcom/tcpdf
 */
class PdfNotarizationService
{
    /** Rewritten copies made to get a modern PDF open; deleted before we return. */
    private array $scratch = [];

    public function __construct(
        private PdfNormalizer $normalizer,
        private DocxRenderer $docx,
    ) {}

    /**
     * Seal every document on the request.
     *
     * All or nothing: if the third document cannot be imported, the first two
     * are rolled back with it. A half-sealed request would otherwise show the
     * client a "your documents are ready" download containing some of what they
     * paid for, and there would be nothing on the record to say which.
     *
     * @return \Illuminate\Support\Collection<int, RequestDocument> in upload order
     */
    public function generate(NotarizationRequest $request): Collection
    {
        $request->loadMissing(['notarizableDocuments', 'notary.user', 'service', 'session.verificationRecord']);

        $sources = $request->notarizableDocuments;
        abort_unless($sources->isNotEmpty(), 422, 'No source document to notarize.');

        try {
            return DB::transaction(function () use ($request, $sources) {
                // Seals produced before documents were sealed one by one have no
                // source recorded, so the per-document supersession below cannot
                // see them. They were the whole request's single output, and
                // this run replaces them — leave them active and a re-sealed
                // request would offer the client the old file alongside the new.
                RequestDocument::where('request_id', $request->id)
                    ->where('is_final_notarized', true)
                    ->whereNull('source_document_id')
                    ->update(['is_final_notarized' => false]);

                $finals = $sources->map(fn (RequestDocument $source) => $this->build($request, $source));

                AuditLogger::record('document.notarized', 'notarization_request', $request->id, [
                    'documents' => $finals->map(fn (RequestDocument $d) => [
                        'document_id' => $d->id,
                        'source_id'   => $d->source_document_id,
                        'hash'        => $d->file_hash_sha256,
                    ])->all(),
                ]);

                return $finals;
            });
        } finally {
            foreach ($this->scratch as $file) {
                @unlink($file);
            }

            $this->scratch = [];
        }
    }

    /** Seal one uploaded document and record the result. */
    private function build(NotarizationRequest $request, RequestDocument $source): RequestDocument
    {
        $sourcePath = Storage::disk('private')->path($source->file_url);
        $ext        = strtolower(pathinfo($source->original_filename ?? $source->file_url, PATHINFO_EXTENSION));

        // A Word upload is sealed through the same PDF the editor showed, not
        // converted a second time here. Two conversions meant two different
        // sets of pages, and marks placed on one were drawn on the other.
        if ($rendition = $this->docx->renditionFor($source)) {
            $sourcePath = Storage::disk('private')->path($rendition);
            $ext        = 'pdf';
        }

        // Placements for this document, grouped by page
        $placements = \App\Models\DocumentPlacement::where('document_id', $source->id)
            ->orderBy('page')
            ->get()
            ->groupBy('page');

        $pdf = new Fpdi();
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetAutoPageBreak(false);

        // Pages the notary turned upright in the editor ("Turn page"): page
        // number => 90, 180 or 270 degrees clockwise. Their marks were placed
        // on the turned page, so the page is turned here before they go on.
        $turns = (array) ($source->page_rotations ?? []);

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
            // ── Image source: create a PDF page sized to the image ──────────
            //
            // Upright first: the browser honoured the photo's EXIF orientation
            // when the notary placed the marks, and TCPDF would not.
            $imagePath = ImageOrientation::upright($sourcePath, $this->scratch);
            $imageType = $imagePath !== $sourcePath ? 'JPEG' : strtoupper($ext === 'jpg' ? 'jpeg' : $ext);

            [$imgW, $imgH] = @getimagesize($imagePath) ?: [1, 1];
            $baseW = 210.0; // A4 width in mm
            $baseH = ($imgH / max($imgW, 1)) * $baseW;

            [$pageW, $pageH] = $this->addTurnedPage(
                $pdf, $baseW, $baseH, (int) ($turns[1] ?? $turns['1'] ?? 0),
                fn () => $pdf->Image($imagePath, 0, 0, $baseW, $baseH, $imageType),
            );

            foreach ($placements->get(1, []) as $placement) {
                $this->renderPlacement($pdf, $placement, $pageW, $pageH);
            }
        } elseif (in_array($ext, ['docx', 'doc'])) {
            // ── Word document that could not be rendered to a PDF first ─────
            //
            // Only .doc (the old binary format, which nothing here can read)
            // and a .docx whose conversion failed reach this. The text is laid
            // out on A4 and the marks go on afterwards.
            $pageW = DocxRenderer::PAGE_WIDTH;
            $pageH = DocxRenderer::PAGE_HEIGHT;
            $pdf->AddPage('P', [$pageW, $pageH]);
            $pdf->SetAutoPageBreak(true, 15);
            $pdf->SetFont('helvetica', '', 11);
            $pdf->SetTextColor(15, 23, 42);
            $html = $ext === 'docx'
                ? $this->docx->htmlFor($sourcePath)
                : '<p>[DOC content — finalized with placements only]</p>';
            $pdf->writeHTML($html, true, false, true, false, '');

            // writeHTML leaves the cursor on the LAST page it produced, so
            // drawing straight after it put every mark on the final page
            // whatever page it was placed on. Name the page each time instead.
            $this->renderPlacementsByPage($pdf, $placements, $pageW, $pageH);
        } else {
            // ── PDF source: import pages via FPDI ───────────────────────────
            $pageCount = $pdf->setSourceFile($this->importable($sourcePath));

            for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                $tplId = $pdf->importPage($pageNo);
                $size  = $pdf->getTemplateSize($tplId);

                [$pageW, $pageH] = $this->addTurnedPage(
                    $pdf, $size['width'], $size['height'],
                    (int) ($turns[$pageNo] ?? $turns[(string) $pageNo] ?? 0),
                    fn () => $pdf->useTemplate($tplId, 0, 0, $size['width'], $size['height']),
                );

                foreach ($placements->get($pageNo, []) as $placement) {
                    $this->renderPlacement($pdf, $placement, $pageW, $pageH);
                }
            }
        }

        // Embed metadata
        $pdf->SetTitle('Notarized · ' . $request->reference);
        $pdf->SetAuthor($this->sealAuthor($request, $placements));
        $pdf->SetSubject('Notarized via Naija Virtual Notary on ' . now()->toDateTimeString());

        // Write to a temp file, then store on the private disk
        $tmp = tempnam(sys_get_temp_dir(), 'nvn_sealed_') . '.pdf';
        $pdf->Output($tmp, 'F');

        // The source id is in the path as well as the timestamp: two documents
        // on the same request are sealed inside the same second, so the clock
        // alone would have them overwrite each other.
        $storedPath = 'notarized/' . $request->reference . '-' . $source->id . '-' . now()->format('YmdHis') . '.pdf';
        Storage::disk('private')->put($storedPath, file_get_contents($tmp));
        $hash = hash_file('sha256', $tmp);
        @unlink($tmp);

        // Supersede only the previous seal of THIS document. Its siblings are
        // finished work in their own right and re-sealing one must not retire
        // the others — which is exactly what the old request-wide update did.
        RequestDocument::where('request_id', $request->id)
            ->where('is_final_notarized', true)
            ->where('source_document_id', $source->id)
            ->update(['is_final_notarized' => false]);

        return RequestDocument::create([
            'request_id'         => $request->id,
            'uploaded_by'        => auth()->id(),
            'source_document_id' => $source->id,
            'file_url'           => $storedPath,
            'original_filename'  => $this->sealedName($request, $source),
            'file_hash_sha256'   => $hash,
            'file_type'          => 'final_notarized',
            'is_final_notarized' => true,
        ]);
    }

    /**
     * Whose marks are actually on this page, for the PDF's Author field.
     *
     * Read off the placements rather than off notary_id. Those two used to be
     * the same answer and no longer always are: the admin desk may seal a
     * partner's job with the platform's own signature, stamp and seal when the
     * partner's are wrong. Naming the partner on a document carrying the
     * platform's seal would be a worse record than naming neither — anyone
     * checking the file would find the metadata and the visible marks
     * contradicting each other, with nothing to say which was true.
     *
     * notary_id is untouched by any of this. The notary of record is still the
     * one the client booked and paid; this says only whose marks were pressed.
     *
     * @param  Collection<int, Collection<int, \App\Models\DocumentPlacement>>  $placements  keyed by page
     */
    private function sealAuthor(NotarizationRequest $request, Collection $placements): string
    {
        $fallback = $request->notary?->user?->full_name ?? 'Naija Virtual Notary';

        $assetIds = $placements->flatten(1)->pluck('asset_id')->filter()->unique();

        if ($assetIds->isEmpty()) {
            return $fallback; // text-only placements name nobody
        }

        $names = \App\Models\NotaryAsset::whereIn('id', $assetIds)
            ->with('notaryProfile.user')
            ->get()
            ->map(fn ($asset) => $asset->notaryProfile?->is_system_native
                ? 'Naija Virtual Notary'
                : $asset->notaryProfile?->user?->full_name)
            ->filter()
            ->unique()
            ->values();

        return $names->isEmpty() ? $fallback : $names->join(', ', ' and ');
    }

    /**
     * What the client sees when the sealed file lands in their downloads.
     *
     * Carries the original name through, because someone who sent three
     * documents needs to tell the sealed deed from the sealed affidavit
     * without opening both.
     */
    private function sealedName(NotarizationRequest $request, RequestDocument $source): string
    {
        $base = Str::slug(pathinfo($source->original_filename ?? '', PATHINFO_FILENAME));

        return $request->reference . '-' . ($base ?: 'document-' . $source->id) . '-notarized.pdf';
    }

    /**
     * A path to this PDF that FPDI will actually open.
     *
     * The bundled parser handles PDF 1.4. Word, Google Docs and Acrobat all
     * write 1.5 or later, where the cross-reference table is a compressed
     * stream — so the common case is a document that is in no way unusual and
     * still cannot be imported. Where the server can rewrite it we do, silently;
     * where it cannot we refuse with something a notary can act on, rather than
     * letting FPDI's own message reach the screen.
     *
     * The probe is a separate throwaway Fpdi on purpose: a failed
     * setSourceFile() leaves the parser half-initialised, and reusing that
     * instance for the real render invites a second, stranger failure.
     */
    private function importable(string $path): string
    {
        // Filled-in form fields and anything else drawn on top of the page
        // would be silently left behind by FPDI, so a file carrying them is
        // never imported as it stands, even when FPDI could open it. If the
        // layer cannot be merged in, the seal is refused: a sealed copy
        // missing the client's details is worse than no seal, because the
        // client is told it is done.
        $overlay = $this->normalizer->hasOverlay($path);

        if (! $overlay && $this->canImport($path)) {
            return $path;
        }

        $rewritten = $overlay
            ? $this->normalizer->flatten($path)
            : $this->normalizer->normalize($path);

        if ($rewritten === null) {
            throw $overlay ? new DocumentHasFilledLayerException() : new DocumentNotImportableException();
        }

        $this->scratch[] = $rewritten;

        if (! $this->canImport($rewritten)) {
            throw $overlay ? new DocumentHasFilledLayerException() : new DocumentNotImportableException();
        }

        Log::info('Sealed a PDF that needed rewriting first', [
            'tool' => $this->normalizer->tool(),
        ]);

        return $rewritten;
    }

    private function canImport(string $path): bool
    {
        try {
            (new Fpdi())->setSourceFile($path);

            return true;
        } catch (FpdiException) {
            return false;
        }
    }

    /**
     * Draw each page's marks on that page.
     *
     * A placement names the page it was made on, and TCPDF draws on whichever
     * page it happens to be sitting on — so the page has to be named before
     * every group. Marks for a page the document does not have are dropped:
     * that can only be a document re-uploaded shorter than the one the notary
     * worked on, and inventing a page for them would be worse than losing them.
     *
     * @param  Collection<int, Collection<int, \App\Models\DocumentPlacement>>  $placements  keyed by page
     */
    private function renderPlacementsByPage(Fpdi $pdf, Collection $placements, float $pageW, float $pageH): void
    {
        $lastPage = $pdf->getNumPages();

        foreach ($placements as $pageNo => $forPage) {
            if ($pageNo < 1 || $pageNo > $lastPage) {
                Log::warning('Notarization placements skipped: no such page', [
                    'page'  => $pageNo,
                    'pages' => $lastPage,
                    'count' => count($forPage),
                ]);

                continue;
            }

            $pdf->setPage($pageNo);

            foreach ($forPage as $placement) {
                $this->renderPlacement($pdf, $placement, $pageW, $pageH);
            }
        }

        $pdf->setPage($lastPage);
    }

    /**
     * Add a page and draw its content turned clockwise by $turn degrees.
     *
     * $draw puts the content down at (0, 0) at its own size, $w × $h. A
     * quarter turn either way swaps the page's width and height. The pivots
     * are the points that land the turned content exactly on the new page:
     * for a clockwise quarter turn of a $w × $h box about ($h/2, $h/2), its
     * top-left corner ends at ($h, 0) and its bottom-left at (0, 0).
     *
     * TCPDF's Rotate() is anticlockwise and the editor's turns are
     * clockwise, hence the negative angles.
     *
     * @return array{0: float, 1: float} the new page's width and height
     */
    private function addTurnedPage(Fpdi $pdf, float $w, float $h, int $turn, callable $draw): array
    {
        $turn = (($turn % 360) + 360) % 360;
        if (! in_array($turn, [90, 180, 270], true)) {
            $turn = 0;
        }

        [$pageW, $pageH] = ($turn === 90 || $turn === 270) ? [$h, $w] : [$w, $h];

        $pdf->AddPage($pageW > $pageH ? 'L' : 'P', [$pageW, $pageH]);

        if ($turn === 0) {
            $draw();

            return [$pageW, $pageH];
        }

        $pdf->StartTransform();
        match ($turn) {
            90  => $pdf->Rotate(-90, $h / 2, $h / 2),
            180 => $pdf->Rotate(180, $w / 2, $h / 2),
            270 => $pdf->Rotate(90, $w / 2, $w / 2),
        };
        $draw();
        $pdf->StopTransform();

        return [$pageW, $pageH];
    }

    /**
     * Render a single placement onto the current page, turned as the notary
     * turned it.
     *
     * The stored box is the mark's UNTURNED box, and the turn is clockwise
     * about its centre — the same as CSS rotate() in the editor — so the mark
     * is drawn unturned inside a rotation about that centre.
     */
    private function renderPlacement(Fpdi $pdf, $placement, float $pageW, float $pageH): void
    {
        $rotation = fmod((float) ($placement->rotation ?? 0), 360.0);

        if (abs($rotation) < 0.05) {
            $this->drawPlacement($pdf, $placement, $pageW, $pageH);

            return;
        }

        $cx = ($placement->x + ($placement->width ?? 0) / 2) * $pageW;
        $cy = ($placement->y + ($placement->height ?? 0) / 2) * $pageH;

        $pdf->StartTransform();
        $pdf->Rotate(-$rotation, $cx, $cy);

        try {
            $this->drawPlacement($pdf, $placement, $pageW, $pageH);
        } finally {
            $pdf->StopTransform();
        }
    }

    /**
     * Draw a single placement, unturned, onto the current page.
     *
     * x/y are the normalized TOP-LEFT corner and width/height the normalized size,
     * matching what the browser editor stores (see public/js/notarize-editor.js).
     * Both TCPDF's Image() and SetXY() anchor at the top-left, so they map directly.
     */
    private function drawPlacement(Fpdi $pdf, $placement, float $pageW, float $pageH): void
    {
        // Normalized (0..1) → page units (mm)
        $x = $placement->x * $pageW;
        $y = $placement->y * $pageH;
        $w = ($placement->width ?? 0) * $pageW;
        $h = ($placement->height ?? 0) * $pageH;

        // The client's own signature, placed by the notary because the client
        // sent it for exactly that. Checked before the notary's marks and it
        // never carries an asset_id, which is what keeps it out of
        // sealAuthor() — a client signature is not a notarial act and must
        // never name anybody as having sealed the document.
        if ($placement->signature_document_id) {
            $signature = \App\Models\RequestDocument::find($placement->signature_document_id);

            $imgPath = $signature?->file_url
                ? Storage::disk('private')->path($signature->file_url)
                : null;

            if (! $imgPath || ! is_file($imgPath)) {
                Log::warning('Notarization placement skipped: client signature missing', [
                    'placement_id'          => $placement->id,
                    'signature_document_id' => $placement->signature_document_id,
                ]);

                return;
            }

            // A signature photographed on a phone carries the same sideways
            // note as any other photo; the editor showed it upright.
            $imgPath = ImageOrientation::upright($imgPath, $this->scratch);

            $pdf->Image(
                $imgPath, $x, $y, $w ?: 0, $h ?: 0,
                '', '', '', false, 300, '', false, false, 0, 'CM',
            );

            return;
        }

        if ($placement->type === 'asset' && $placement->asset_id) {
            $asset = \App\Models\NotaryAsset::find($placement->asset_id);

            if (! $asset || ! $asset->file_url) {
                Log::warning('Notarization placement skipped: asset missing', [
                    'placement_id' => $placement->id,
                    'asset_id'     => $placement->asset_id,
                ]);

                return;
            }

            $imgPath = Storage::disk('private')->path($asset->file_url);
            if (! is_file($imgPath)) {
                Log::warning('Notarization placement skipped: asset file not on disk', [
                    'placement_id' => $placement->id,
                    'asset_id'     => $asset->id,
                    'path'         => $asset->file_url,
                ]);

                return;
            }

            // 'fitbox' keeps the aspect ratio inside the box the notary drew.
            $pdf->Image(
                $imgPath, $x, $y, $w ?: 0, $h ?: 0,
                '', '', '', false, 300, '', false, false, 0, 'CM',
            );
        } elseif ($placement->type === 'text' && $placement->text_value !== null) {
            // The editor scales text with its box, so derive the point size from the
            // box height rather than hard-coding 11pt. 1 mm = 2.83465 pt; the 0.58
            // factor matches the editor's font-size-to-box-height ratio.
            $fontSize = $h > 0
                ? max(6.0, min(48.0, $h * 2.83465 * 0.58))
                : 11.0;

            $pdf->SetFont('helvetica', '', $fontSize);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->SetXY($x, $y);
            $pdf->Cell($w ?: 0, $h ?: 0, $placement->text_value, 0, 0, 'L', false, '', 0, false, 'T', 'M');
        } else {
            // A saved mark that names nothing to draw. It used to fall out of
            // here in silence, which is the worst way for this to fail: the
            // notary sees the item in the editor, finalizes, and the document
            // comes out without it. Usually a browser running a cached copy of
            // notarize-editor.js that predates a field the row needs.
            Log::warning('Notarization placement skipped: nothing to draw', [
                'placement_id' => $placement->id,
                'type'         => $placement->type,
                'asset_id'     => $placement->asset_id,
                'signature_document_id' => $placement->signature_document_id,
                'has_text'     => $placement->text_value !== null,
            ]);
        }
    }
}
