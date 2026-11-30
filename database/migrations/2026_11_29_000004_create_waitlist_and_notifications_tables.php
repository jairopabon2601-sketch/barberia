<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 20);
            $table->date('date');                              // vence al terminar este día
            $table->string('slot', 12)->default('cualquiera'); // manana | tarde | cualquiera
            $table->json('service_ids');
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('status', 12)->default('esperando'); // esperando | avisado | atendido | vencido
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['date', 'status']);
            $table->index('phone');
        });

        Schema::create('notifications_log', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);
            $table->string('channel', 20);
            $table->string('recipient', 30);
            $table->text('message');
            $table->string('status', 10)->default('pendiente'); // pendiente | enviado | fallido
            $table->text('error')->nullable();
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->index(['appointment_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications_log');
        Schema::dropIfExists('waitlist_entries');
    }
};
