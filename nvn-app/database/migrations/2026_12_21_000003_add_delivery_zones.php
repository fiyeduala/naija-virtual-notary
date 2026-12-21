<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hard-copy delivery: priced by area where a price is known, quoted by hand
 * where it is not, and never mixed into the notary's money.
 *
 * - delivery_zones: an area with a flat price ("Lagos", "Rest of Nigeria",
 *   "UK & Europe"). A zone can name Nigerian states, which is how Lagos is
 *   priced apart from the rest of the country it sits in.
 * - delivery_countries: every country in the world, each switched on or off
 *   by an admin. Only switched-on countries appear on the intake form. A
 *   country with no zone is still deliverable; its fee is quoted after.
 * - notarization_requests gains how the client wants the copy (post or
 *   collect) and the fee frozen at intake, for the same reason the unit fee
 *   is frozen: changing a price tomorrow must not change what a client
 *   already agreed to.
 * - payments.type was an enum of the three types that existed in January.
 *   'offsite_fee' was added in code later but never to the column, so on
 *   MariaDB (strict mode) recording one fails with error 1265; SQLite never
 *   noticed because it does not enforce the enum. Widened to a string here,
 *   which also makes room for 'delivery_fee'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            // Minor units, like every other amount. Null means "no price in
            // this currency": a client paying in it is quoted by hand.
            $table->unsignedBigInteger('fee_ngn')->nullable();
            $table->unsignedBigInteger('fee_usd')->nullable();
            $table->json('nigerian_states')->nullable();
            $table->timestamps();
        });

        Schema::create('delivery_countries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->boolean('enabled')->default(false);
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->nullOnDelete();
            $table->timestamps();
        });

        // Every country starts listed but switched off, except the ones the
        // form already offered, so nothing a client could choose yesterday
        // disappears today.
        $wasOffered = ['Nigeria', 'Ghana', 'United Kingdom', 'United States', 'Canada'];
        $now = now();
        DB::table('delivery_countries')->insert(array_map(fn (string $name) => [
            'name'       => $name,
            'enabled'    => in_array($name, $wasOffered, true),
            'created_at' => $now,
            'updated_at' => $now,
        ], \App\Support\Delivery::ALL_COUNTRIES));

        Schema::table('notarization_requests', function (Blueprint $table) {
            // 'post' or 'collect'; null for no hard copy and for every request
            // made before this existed. A string, not an enum: see above.
            $table->string('delivery_method', 16)->nullable()->after('hard_copy_requested');
            // Null with method 'post' means "to be quoted".
            $table->unsignedBigInteger('delivery_fee_minor')->nullable()->after('delivery_method');
            $table->string('delivery_zone', 80)->nullable()->after('delivery_fee_minor');
            $table->timestamp('delivery_quoted_at')->nullable()->after('delivery_zone');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE payments MODIFY type VARCHAR(32) NOT NULL");
        }
    }

    public function down(): void
    {
        // payments.type is left wide: narrowing it back would truncate every
        // offsite and delivery payment already recorded.
        Schema::table('notarization_requests', function (Blueprint $table) {
            $table->dropColumn(['delivery_method', 'delivery_fee_minor', 'delivery_zone', 'delivery_quoted_at']);
        });
        Schema::dropIfExists('delivery_countries');
        Schema::dropIfExists('delivery_zones');
    }
};
