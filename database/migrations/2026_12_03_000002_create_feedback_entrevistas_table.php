<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback_entrevistas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->string('clave', 24);
            $table->date('fecha_realizada')->nullable();
            $table->text('resumen')->nullable();
            $table->foreignId('registrado_por_id')->nullable()->constrained('users');
            $table->string('audio_ruta')->nullable();
            $table->string('audio_mime', 60)->nullable();
            $table->unsignedBigInteger('audio_tamano')->nullable();
            $table->timestamp('consentimiento_confirmado_at')->nullable();
            $table->timestamps();

            $table->unique(['empleado_id', 'clave']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback_entrevistas');
    }
};
