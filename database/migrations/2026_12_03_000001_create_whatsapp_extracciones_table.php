<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Cada vez que alguien pide «Extraer leads» del WhatsApp de RRHH: qué se pidió, cómo terminó y qué se cargó. */
    public function up(): void
    {
        Schema::create('whatsapp_extracciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('desde');
            $table->string('estado', 20)->default('pendiente'); // pendiente | terminado | error
            $table->timestamp('terminado_at')->nullable();
            $table->unsignedInteger('chats_revisados')->default(0);
            $table->unsignedInteger('nuevos')->default(0);
            $table->unsignedInteger('existentes')->default(0);
            $table->unsignedInteger('archivos')->default(0);
            $table->unsignedInteger('omitidos')->default(0);
            $table->json('detalle')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_extracciones');
    }
};
