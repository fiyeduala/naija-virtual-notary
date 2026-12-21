<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\AuditLog;
use App\Models\DocumentPlacement;
use App\Models\Message;
use App\Models\NotarizationRequest;
use App\Models\RequestDocument;
use App\Models\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * The uploader swaps a wrong file for the right one, up to the seal.
 *
 * Paid or not, the person who uploaded a document can replace it until it is
 * notarized. What must hold: nobody else can, a sealed or closed request
 * cannot be changed, an ID cannot be swapped once it has been verified, the
 * marks placed on the old file do not survive onto the new one, and the
 * notary is told.
 */
class DocumentReplacementTest extends TestCase
{
    use Fixtures, RefreshDatabase;

    private function job(string $status = 'paid'): array
    {
        Storage::fake('private');

        $notary = $this->makeNotary();
        $client = $this->makeClient();

        $request = NotarizationRequest::create([
            'reference'  => 'NVN-REP-' . uniqid(),
            'client_id'  => $client->id,
            'notary_id'  => $notary->id,
            'status'     => $status,
            'currency'   => 'NGN',
            'is_offsite' => false,
        ]);

        Storage::disk('private')->put('request-documents/old.pdf', 'old');

        $document = RequestDocument::create([
            'request_id'        => $request->id,
            'uploaded_by'       => $client->id,
            'file_url'          => 'request-documents/old.pdf',
            'original_filename' => 'old.pdf',
            'file_hash_sha256'  => hash('sha256', 'old'),
            'file_type'         => 'document',
            'page_rotations'    => [1 => 90],
        ]);

        return compact('notary', 'client', 'request', 'document');
    }

    private function replace(RequestDocument $document, string $name = 'new.pdf')
    {
        return $this->post(route('documents.replace', $document), [
            'file' => UploadedFile::fake()->create($name, 20, 'application/pdf'),
        ]);
    }

    public function test_the_uploader_can_replace_a_paid_document(): void
    {
        $j = $this->job();

        DocumentPlacement::create([
            'document_id' => $j['document']->id, 'type' => 'text', 'text_value' => 'x',
            'page' => 1, 'x' => .1, 'y' => .1, 'width' => .2, 'height' => .05,
            'placed_by' => $j['notary']->user_id,
        ]);

        $this->actingAs($j['client'])
            ->replace($j['document'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $doc = $j['document']->fresh();

        // Same row, so every id that points at it still does.
        $this->assertSame('new.pdf', $doc->original_filename);
        $this->assertNotSame(hash('sha256', 'old'), $doc->file_hash_sha256);
        $this->assertNotNull($doc->replaced_at);
        $this->assertNull($doc->page_rotations);
        Storage::disk('private')->assertExists($doc->file_url);

        // The old file is kept: the audit names it.
        Storage::disk('private')->assertExists('request-documents/old.pdf');

        // Marks placed on the old pages mean nothing on the new ones.
        $this->assertSame(0, DocumentPlacement::where('document_id', $doc->id)->count());

        $this->assertTrue(AuditLog::where('action', 'document.replaced')->exists());

        // The notary is told in the thread.
        $this->assertTrue(Message::where('request_id', $j['request']->id)->exists());
    }

    public function test_nobody_but_the_uploader_can_replace_it(): void
    {
        $j = $this->job();

        $this->actingAs($j['notary']->user)->replace($j['document'])->assertForbidden();
        $this->actingAs($this->makeClient())->replace($j['document'])->assertForbidden();

        $this->assertSame('old.pdf', $j['document']->fresh()->original_filename);
    }

    public function test_a_notarized_request_cannot_be_changed(): void
    {
        $j = $this->job(RequestStatus::Notarizing->value);
        $j['request']->forceFill(['completed_at' => now()])->save();

        $this->actingAs($j['client'])
            ->replace($j['document'])
            ->assertSessionHasErrors('replacement_' . $j['document']->id);

        $this->assertSame('old.pdf', $j['document']->fresh()->original_filename);
    }

    public function test_a_closed_request_cannot_be_changed(): void
    {
        foreach ([RequestStatus::Cancelled, RequestStatus::Refunded, RequestStatus::Completed] as $status) {
            $j = $this->job($status->value);

            $this->actingAs($j['client'])
                ->replace($j['document'])
                ->assertSessionHasErrors('replacement_' . $j['document']->id);
        }
    }

    public function test_an_id_cannot_be_swapped_once_it_was_verified(): void
    {
        $j = $this->job(RequestStatus::InVerification->value);
        $j['document']->update(['file_type' => 'identification']);

        Session::create([
            'request_id'        => $j['request']->id,
            'status'            => 'in_progress',
            'identity_verified' => true,
        ]);

        $this->actingAs($j['client'])
            ->replace($j['document'], 'passport.pdf')
            ->assertSessionHasErrors('replacement_' . $j['document']->id);
    }

    public function test_the_file_type_is_checked(): void
    {
        $j = $this->job();

        $this->actingAs($j['client'])
            ->post(route('documents.replace', $j['document']), [
                'file' => UploadedFile::fake()->create('run.exe', 20, 'application/octet-stream'),
            ])
            ->assertSessionHasErrors('file');

        $this->assertSame('old.pdf', $j['document']->fresh()->original_filename);
    }

    public function test_the_documents_page_lists_them_for_the_client_only(): void
    {
        $j = $this->job();

        $this->actingAs($j['client'])
            ->get(route('client.request.documents', $j['request']))
            ->assertOk()
            ->assertSee('old.pdf');

        $this->actingAs($this->makeClient())
            ->get(route('client.request.documents', $j['request']))
            ->assertForbidden();
    }

    /** An editor open on the old file must not save marks onto the new one. */
    public function test_an_editor_open_on_the_old_file_cannot_save(): void
    {
        $j = $this->job(RequestStatus::Notarizing->value);

        $this->actingAs($j['notary']->user)
            ->postJson(
                route('session.placements', ['request' => $j['request']->id, 'document' => $j['document']->id]),
                ['placements' => [], 'document_version' => hash('sha256', 'something else')],
            )
            ->assertStatus(409);
    }
}
