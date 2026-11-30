<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 20)->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10)->default('cita');      // cita | fila
            $table->string('origin', 10)->default('web');     // web | telefono | local
            $table->foreignId('barber_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');                       // fin del servicio (sin limpieza)
            $table->string('status', 20)->default('agendado');
            $table->string('canceled_by', 20)->nullable();
            $table->string('cancel_reason')->nullable();
            $table->unsignedInteger('amount_charged')->nullable();
            $table->dateTime('arrived_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['barber_id', 'starts_at']);
            $table->index(['status', 'starts_at']);
        });

        Schema::create('appointment_service', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained();
            $table->string('name');                            // copia al reservar
            $table->unsignedSmallInteger('duration_minutes');  // copia al reservar
            $table->unsignedInteger('price');                  // copia al reservar
        });

        Schema::create('gap_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barber_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->boolean('is_automatic')->default(false);
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->index(['barber_id', 'starts_at']);
        });

        Schema::create('contingencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barber_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);                        // pausa | posponer | cancelar_dia
            $table->string('reason')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();           // null = sigue activa
            $table->timestamps();

            $table->index(['barber_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contingencies');
        Schema::dropIfExists('gap_openings');
        Schema::dropIfExists('appointment_service');
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('customers');
    }
};
