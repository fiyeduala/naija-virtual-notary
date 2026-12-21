<?php

namespace App\Console\Commands;

use App\Enums\RequestStatus;
use App\Exceptions\DocumentNotImportableException;
use App\Models\NotarizationRequest;
use App\Services\SealedCopyService;
use Illuminate\Console\Command;

/**
 * Seal a finished request again, from its original upload and the marks the
 * notary already placed. The same as the "Seal again" button on the admin
 * request page; see App\Services\SealedCopyService.
 */
class ResealRequest extends Command
{
    protected $signature = 'nvn:reseal
        {reference : The request reference, e.g. NVN-2026-00123}
        {--notify : Email the client that a corrected copy is ready}';

    protected $description = 'Seal a completed request again from its original upload and saved marks';

    public function handle(SealedCopyService $copies): int
    {
        $request = NotarizationRequest::where('reference', $this->argument('reference'))->first();

        if (! $request) {
            $this->error('No request has that reference.');

            return self::FAILURE;
        }

        if ($request->status !== RequestStatus::Completed) {
            $this->error('Only a completed request can be sealed again. This one is ' . $request->status->value . ' — finish it from the editor instead.');

            return self::FAILURE;
        }

        try {
            $finals = $copies->reseal($request, (bool) $this->option('notify'));
        } catch (DocumentNotImportableException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Sealed again: ' . $finals->pluck('original_filename')->join(', '));
        $this->line($this->option('notify')
            ? 'The client has been emailed.'
            : 'The client was not emailed. The new copy has replaced the old one in their downloads.');

        return self::SUCCESS;
    }
}
