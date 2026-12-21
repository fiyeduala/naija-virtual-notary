<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rotation in the notarize editor, and replacing an upload before it is sealed.
 *
 * document_placements.rotation — degrees clockwise, as the browser draws it
 * (CSS rotate). The sealer turns it into TCPDF's counter-clockwise convention;
 * nothing else should need to know there are two.
 *
 * request_documents.page_rotations — {"<page>": 90|180|270} for pages the notary
 * turned. A page not named is upright as uploaded. Placements are stored
 * against the page as shown after the turn, so the sealer must apply the same
 * turn before it draws them — see PdfNotarizationService::placePage().
 *
 * request_documents.replaced_at — when the uploader last swapped the file for a
 * corrected one. The row keeps its id so every reference to it stays valid;
 * the history of what it used to be lives in the audit log
 * (document.replaced), and the old file is kept on disk as evidence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_placements', function (Blueprint $table) {
            $table->float('rotation')->default(0)->after('height');
        });

        Schema::table('request_documents', function (Blueprint $table) {
            $table->json('page_rotations')->nullable();
            $table->timestamp('replaced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('document_placements', function (Blueprint $table) {
            $table->dropColumn('rotation');
        });

        Schema::table('request_documents', function (Blueprint $table) {
            $table->dropColumn(['page_rotations', 'replaced_at']);
        });
    }
};
