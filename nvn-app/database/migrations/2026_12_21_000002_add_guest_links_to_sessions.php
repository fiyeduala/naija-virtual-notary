<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shareable link into the verification call, for the people who are not on
 * the booking: a second signatory, a witness, an interpreter.
 *
 * The link is a bearer secret — whoever holds it can join while the request is
 * live — so it is revocable (clearing guest_token kills every copy at once) and
 * it opens the call only, never the documents.
 *
 * Guests have no account, so they are not session_participants (user_id there
 * is a required foreign key, and a guest is not a user). session_guests is the
 * record of who came in on the link: the name they typed, the address they came
 * from, and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            $table->string('guest_token', 64)->nullable()->unique();
            $table->foreignId('guest_link_created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('guest_link_created_at')->nullable();
        });

        Schema::create('session_guests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('joined_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_guests');

        Schema::table('sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('guest_link_created_by');
            $table->dropUnique(['guest_token']);
            $table->dropColumn(['guest_token', 'guest_link_created_at']);
        });
    }
};
