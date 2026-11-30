<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waitlist_offers', function (Blueprint $table) {
            $table->id();
            $table->dateTime('slot_starts_at');
            $table->string('status', 10)->default('abierta'); // abierta | tomada | vencida
            $table->unsignedBigInteger('taken_entry_id')->nullable();
            $table->timestamps();

            $table->index(['status', 'slot_starts_at']);
        });

        Schema::table('waitlist_entries', function (Blueprint $table) {
            $table->foreignId('offer_id')->nullable()->after('appointment_id')->constrained('waitlist_offers')->nullOnDelete();
            $table->dateTime('notified_at')->nullable()->after('offer_id');
        });
    }

    public function down(): void
    {
        Schema::table('waitlist_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('offer_id');
            $table->dropColumn('notified_at');
        });
        Schema::dropIfExists('waitlist_offers');
    }
};
