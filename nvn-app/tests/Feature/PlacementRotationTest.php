<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\DocumentPlacement;
use App\Models\NotarizationRequest;
use App\Models\RequestDocument;
use App\Services\PdfNotarizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Tcpdf\Fpdi;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * Turned marks and turned pages, from the editor's save to the sealed PDF.
 *
 * The editor stores a mark's unturned box and a clockwise turn about its
 * centre, and a page's clockwise turn per page number. What the notary saw is
 * what must be sealed: the page comes out turned, and the mark is drawn under
 * the matching rotation.
 */
class PlacementRotationTest extends TestCase
{
    use Fixtures, RefreshDatabase;

    private function desk(): array
    {
        Storage::fake('private');

        $notary = $this->makeNotary();
        $this->giveSealingAssets($notary);
        $client = $this->makeClient();

        $request = NotarizationRequest::create([
            'reference'  => 'NVN-ROT-' . uniqid(),
            'client_id'  => $client->id,
            'notary_id'  => $notary->id,
            'status'     => RequestStatus::Notarizing->value,
            'currency'   => 'NGN',
            'is_offsite' => false,
        ]);

        // A real A4 portrait PDF: the sealer opens it for true.
        $pdf = new \TCPDF('P', 'mm', [210, 297]);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 12);
        $pdf->Write(0, 'SIDEWAYS SCAN');
        Storage::disk('private')->put('request-documents/scan.pdf', $pdf->Output('', 'S'));

        $document = RequestDocument::create([
            'request_id'        => $request->id,
            'uploaded_by'       => $client->id,
            'file_url'          => 'request-documents/scan.pdf',
            'original_filename' => 'scan.pdf',
            'file_hash_sha256'  => hash('sha256', 'v1'),
            'file_type'         => 'document',
        ]);

        return compact('notary', 'request', 'document');
    }

    private function save(array $d, array $payload)
    {
        return $this->actingAs($d['notary']->user)->postJson(
            route('session.placements', ['request' => $d['request']->id, 'document' => $d['document']->id]),
            $payload,
        );
    }

    private function text(array $extra = []): array
    {
        return array_merge([
            'type' => 'text', 'text_value' => 'Sworn before me', 'page' => 1,
            'x' => 0.3, 'y' => 0.4, 'width' => 0.3, 'height' => 0.05,
        ], $extra);
    }

    public function test_a_turn_and_a_page_rotation_are_saved(): void
    {
        $d = $this->desk();

        $this->save($d, [
            'placements'       => [$this->text(['rotation' => -30])],
            'page_rotations'   => ['1' => 90],
            'document_version' => hash('sha256', 'v1'),
        ])->assertOk();

        // Stored in [0, 360): -30 is 330.
        $this->assertEqualsWithDelta(330.0, (float) DocumentPlacement::sole()->rotation, 0.01);
        $this->assertEquals([1 => 90], $d['document']->fresh()->page_rotations);
    }

    public function test_clearing_page_rotations_stores_nothing(): void
    {
        $d = $this->desk();
        $d['document']->update(['page_rotations' => [1 => 180]]);

        $this->save($d, ['placements' => [], 'page_rotations' => ['1' => 0]])->assertOk();

        $this->assertNull($d['document']->fresh()->page_rotations);
    }

    public function test_only_quarter_turns_are_accepted_for_pages(): void
    {
        $d = $this->desk();

        $this->save($d, ['placements' => [], 'page_rotations' => ['1' => 45]])
            ->assertStatus(422);
    }

    /** An older editor sends no rotation and no version, and still saves. */
    public function test_a_save_without_the_new_fields_still_works(): void
    {
        $d = $this->desk();

        $this->save($d, ['placements' => [$this->text()]])->assertOk();

        $this->assertEquals(0.0, (float) DocumentPlacement::sole()->rotation);
    }

    public function test_the_sealed_page_is_turned_and_the_mark_rotated(): void
    {
        $d = $this->desk();
        $d['document']->update(['page_rotations' => [1 => 90]]);

        DocumentPlacement::create($this->text([
            'document_id' => $d['document']->id,
            'rotation'    => 30,
            'placed_by'   => $d['notary']->user_id,
        ]));

        $this->actingAs($d['notary']->user);
        $sealed = Storage::disk('private')->get(
            app(PdfNotarizationService::class)->generate($d['request'])->sole()->file_url,
        );

        // The page is landscape now: A4 turned a quarter.
        $tmp = tempnam(sys_get_temp_dir(), 'rot');
        file_put_contents($tmp, $sealed);
        $reader = new Fpdi();
        $reader->setSourceFile($tmp);
        $size = $reader->getTemplateSize($reader->importPage(1));
        @unlink($tmp);

        $this->assertEqualsWithDelta(297, $size['width'], 0.5);
        $this->assertEqualsWithDelta(210, $size['height'], 0.5);

        $content = $this->contentStreams($sealed);

        // The page turn: a clockwise quarter is TCPDF's Rotate(-90).
        $this->assertStringContainsString('0.000000 -1.000000 1.000000 0.000000', $content);
        // The mark: 30° clockwise is Rotate(-30).
        $this->assertStringContainsString('0.866025 -0.500000 0.500000 0.866025', $content);
    }

    public function test_an_unturned_document_seals_as_before(): void
    {
        $d = $this->desk();

        DocumentPlacement::create($this->text([
            'document_id' => $d['document']->id,
            'placed_by'   => $d['notary']->user_id,
        ]));

        $this->actingAs($d['notary']->user);
        $sealed = Storage::disk('private')->get(
            app(PdfNotarizationService::class)->generate($d['request'])->sole()->file_url,
        );

        $this->assertStringNotContainsString('0.866025', $this->contentStreams($sealed));
        $this->assertStringNotContainsString('0.000000 -1.000000 1.000000 0.000000', $this->contentStreams($sealed));
    }

    /** The editor opens with the zoom bar, the saved turns and the file's version. */
    public function test_the_editor_page_carries_what_the_script_needs(): void
    {
        $d = $this->desk();
        $d['document']->update(['page_rotations' => [1 => 270]]);

        $this->actingAs($d['notary']->user)
            ->get(route('session.notarize', ['request' => $d['request']->id, 'document' => $d['document']->id]))
            ->assertOk()
            ->assertSee('id="pdf-viewer"', false)
            ->assertSee('id="sel-ctl"', false)
            ->assertSee('data-zoom="in"', false)
            ->assertSee('pageRotations: {"1":270}', false)
            ->assertSee(hash('sha256', 'v1'), false);
    }

    /** Every stream in the file, inflated where it was compressed. */
    private function contentStreams(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);

        return implode("\n", array_map(
            fn ($s) => @gzuncompress($s) ?: $s,
            $m[1],
        ));
    }
}
