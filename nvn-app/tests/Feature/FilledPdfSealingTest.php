<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Exceptions\DocumentHasFilledLayerException;
use App\Models\DocumentPlacement;
use App\Models\NotarizationRequest;
use App\Models\RequestDocument;
use App\Notifications\DocumentReadyNotification;
use App\Services\PdfNormalizer;
use App\Services\PdfNotarizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * A PDF filled in with a PDF app keeps what was typed as a layer on top of the
 * page. The editor showed it; FPDI dropped it, so the sealed copy went out
 * with the client's details missing. It must now be merged into the page
 * before sealing, or the seal refused — never silently lost.
 */
class FilledPdfSealingTest extends TestCase
{
    use Fixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        PdfNormalizer::flush();
    }

    protected function tearDown(): void
    {
        PdfNormalizer::flush();
        parent::tearDown();
    }

    private function tcpdf(): \TCPDF
    {
        $pdf = new \TCPDF('P', 'mm', [210, 297]);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 12);
        $pdf->Write(0, 'APPLICATION FORM');

        return $pdf;
    }

    private function filledForm(): string
    {
        $pdf = $this->tcpdf();
        $pdf->Ln(10);
        $pdf->TextField('full_name', 80, 8, [], ['v' => 'Ada Obi']);

        return $pdf->Output('', 'S');
    }

    private function plain(): string
    {
        return $this->tcpdf()->Output('', 'S');
    }

    private function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'nvn_test_') . '.pdf';
        file_put_contents($path, $bytes);

        return $path;
    }

    /** A request ready to seal, carrying the given PDF and one text mark. */
    private function desk(string $bytes, RequestStatus $status = RequestStatus::Notarizing): array
    {
        $notary = $this->makeNotary();
        $client = $this->makeClient();

        $request = NotarizationRequest::create([
            'reference'  => 'NVN-FORM-' . uniqid(),
            'client_id'  => $client->id,
            'notary_id'  => $notary->id,
            'status'     => $status->value,
            'currency'   => 'NGN',
            'is_offsite' => false,
        ]);

        Storage::disk('private')->put('request-documents/form.pdf', $bytes);

        $document = RequestDocument::create([
            'request_id'        => $request->id,
            'uploaded_by'       => $client->id,
            'file_url'          => 'request-documents/form.pdf',
            'original_filename' => 'form.pdf',
            'file_hash_sha256'  => hash('sha256', $bytes),
            'file_type'         => 'document',
        ]);

        DocumentPlacement::create([
            'document_id' => $document->id, 'placed_by' => $notary->user_id,
            'type' => 'text', 'text_value' => 'Sworn before me', 'page' => 1,
            'x' => 0.3, 'y' => 0.6, 'width' => 0.3, 'height' => 0.05,
        ]);

        $this->actingAs($notary->user);

        return compact('notary', 'client', 'request', 'document');
    }

    /** Pretend one tool is installed, and have its "rewrite" copy the input. */
    private function fakeTool(string $tool): void
    {
        config(['nvn.pdf.qpdf' => $tool === 'qpdf' ? 'qpdf' : '', 'nvn.pdf.ghostscript' => $tool === 'gs' ? 'gs' : '']);

        Process::fake(function (PendingProcess $process) {
            $args = $process->command;

            if (in_array('--version', $args, true)) {
                return Process::result('1.0');
            }

            $output = null;
            foreach ($args as $arg) {
                if (str_starts_with($arg, '-sOutputFile=')) {
                    $output = substr($arg, 13);
                }
            }
            $output ??= end($args);
            $input = $args[count($args) - ($output === end($args) ? 2 : 1)];

            copy($input, $output);

            return Process::result('');
        });
    }

    // ------------------------------------------------------------- detection

    public function test_a_filled_form_is_seen_and_a_plain_page_is_not(): void
    {
        $normalizer = app(PdfNormalizer::class);

        $this->assertTrue($normalizer->hasOverlay($this->file($this->filledForm())));
        $this->assertFalse($normalizer->hasOverlay($this->file($this->plain())));
    }

    public function test_a_link_alone_is_not_a_layer_worth_rewriting_for(): void
    {
        $pdf = $this->tcpdf();
        $pdf->Write(0, 'see our site', 'https://example.test');

        $this->assertFalse(app(PdfNormalizer::class)->hasOverlay($this->file($pdf->Output('', 'S'))));
    }

    public function test_a_typed_text_box_is_seen(): void
    {
        $pdf = $this->tcpdf();
        $pdf->Annotation(30, 40, 60, 10, 'Ada Obi, 12 Marina', ['Subtype' => 'FreeText']);

        $this->assertTrue(app(PdfNormalizer::class)->hasOverlay($this->file($pdf->Output('', 'S'))));
    }

    public function test_a_layer_packed_inside_a_compressed_object_stream_is_seen(): void
    {
        // PDF 1.5+ may compress the very dictionaries a byte search looks for.
        $packed = gzcompress('5 0 << /Type /Annot /Subtype /Widget /V (Ada Obi) >>');
        $bytes  = "%PDF-1.7\n1 0 obj\n<< /Type /ObjStm /N 1 /First 4 /Filter /FlateDecode /Length "
            . strlen($packed) . " >>\nstream\n" . $packed . "\nendstream\nendobj\n%%EOF";

        $this->assertTrue(app(PdfNormalizer::class)->hasOverlay($this->file($bytes)));
    }

    // ------------------------------------------------------------- sealing

    public function test_a_plain_pdf_is_sealed_as_it_stands_with_no_rewrite(): void
    {
        $this->fakeTool('gs');
        $d = $this->desk($this->plain());

        app(PdfNotarizationService::class)->generate($d['request']);

        Process::assertNotRan(fn (PendingProcess $p) => ! in_array('--version', $p->command, true));
    }

    public function test_a_filled_form_is_flattened_by_ghostscript_before_sealing(): void
    {
        $this->fakeTool('gs');
        $d = $this->desk($this->filledForm());

        $this->assertCount(1, app(PdfNotarizationService::class)->generate($d['request']));

        Process::assertRan(fn (PendingProcess $p) => in_array('-dPreserveAnnots=false', $p->command, true)
            && in_array('-dShowAcroForm=true', $p->command, true));
    }

    public function test_a_filled_form_is_flattened_by_qpdf_when_it_is_there(): void
    {
        $this->fakeTool('qpdf');
        $d = $this->desk($this->filledForm());

        app(PdfNotarizationService::class)->generate($d['request']);

        Process::assertRan(fn (PendingProcess $p) => in_array('--flatten-annotations=all', $p->command, true)
            && in_array('--generate-appearances', $p->command, true));
    }

    public function test_with_nothing_to_flatten_with_the_seal_is_refused_not_issued_without_the_details(): void
    {
        config(['nvn.pdf.qpdf' => '', 'nvn.pdf.ghostscript' => '']);
        $d = $this->desk($this->filledForm());

        try {
            app(PdfNotarizationService::class)->generate($d['request']);
            $this->fail('A filled form was sealed without its details.');
        } catch (DocumentHasFilledLayerException $e) {
            $this->assertStringContainsString('filled in with a PDF app', $e->getMessage());
        }

        $this->assertSame(0, RequestDocument::where('is_final_notarized', true)->count());
    }

    public function test_the_editor_tells_the_notary_and_keeps_the_request_open(): void
    {
        config(['nvn.pdf.qpdf' => '', 'nvn.pdf.ghostscript' => '']);
        $d = $this->desk($this->filledForm());
        \App\Models\Session::create(['request_id' => $d['request']->id, 'status' => 'in_progress', 'identity_verified' => true]);
        $this->giveSealingAssets($d['notary']);

        $this->from(route('session.notarize', $d['request']))
            ->post(route('session.finalize', $d['request']))
            ->assertSessionHasErrors('document');

        $this->assertNotSame(RequestStatus::Completed, $d['request']->fresh()->status);
    }

    // ------------------------------------------------------------- re-sealing

    public function test_a_finished_request_can_be_sealed_again_and_the_old_copy_is_replaced(): void
    {
        Notification::fake();
        $this->fakeTool('gs');
        $d = $this->desk($this->filledForm(), RequestStatus::Completed);

        $first = app(PdfNotarizationService::class)->generate($d['request'])->sole();

        $this->artisan('nvn:reseal', ['reference' => $d['request']->reference])->assertSuccessful();

        $this->assertFalse($first->fresh()->is_final_notarized);
        $this->assertSame(1, RequestDocument::where('request_id', $d['request']->id)->where('is_final_notarized', true)->count());
        Notification::assertNothingSent();

        $this->artisan('nvn:reseal', ['reference' => $d['request']->reference, '--notify' => true])->assertSuccessful();
        Notification::assertSentTo($d['client'], DocumentReadyNotification::class);
    }

    public function test_the_admin_can_withdraw_a_sealed_copy_and_issue_a_new_one(): void
    {
        Notification::fake();
        $this->fakeTool('gs');
        $d = $this->desk($this->filledForm(), RequestStatus::Completed);
        $first = app(PdfNotarizationService::class)->generate($d['request'])->sole();

        $admin = $this->makeClient(['role' => \App\Enums\UserRole::Admin->value]);
        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $page = \App\Filament\Resources\NotarizationRequestResource\Pages\ViewNotarizationRequest::class;

        \Livewire\Livewire::test($page, ['record' => $d['request']->getRouteKey()])
            ->assertActionVisible('view_notarized')
            ->callAction('withdrawSealed', ['reason' => 'Typed details missing']);

        // Gone from the client: no button, and the link no longer serves it.
        $this->assertFalse($first->fresh()->is_final_notarized);
        $this->assertTrue(Storage::disk('private')->exists($first->file_url), 'withdrawing must not delete the file');
        $this->actingAs($d['client']);
        $this->get(route('client.dashboard'))->assertSee('being corrected');
        $this->assertNotSame(200, $this->get(route('client.documents.download', $d['request']))->status());

        $this->actingAs($admin);
        \Livewire\Livewire::test($page, ['record' => $d['request']->getRouteKey()])
            ->callAction('resealCopy', ['notify' => true]);

        $new = RequestDocument::where('request_id', $d['request']->id)->where('is_final_notarized', true)->sole();
        $this->assertNotSame($first->id, $new->id);
        // Recorded under the notary who sealed it, not the admin who pressed the button.
        $this->assertSame($d['notary']->user_id, $new->uploaded_by);
        Notification::assertSentTo($d['client'], DocumentReadyNotification::class);

        $this->actingAs($d['client']);
        $this->get(route('client.documents.download', $d['request']))->assertOk();
    }

    public function test_an_unfinished_request_is_not_resealed_from_the_command_line(): void
    {
        $d = $this->desk($this->plain());

        $this->artisan('nvn:reseal', ['reference' => $d['request']->reference])->assertFailed();
        $this->assertSame(0, RequestDocument::where('is_final_notarized', true)->count());
    }
}
