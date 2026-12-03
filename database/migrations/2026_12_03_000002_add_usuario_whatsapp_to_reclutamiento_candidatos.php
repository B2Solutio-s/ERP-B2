<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Usuario de WhatsApp (@…) aparte del celular: hay quien oculta su número y solo se le puede escribir por usuario. */
    public function up(): void
    {
        Schema::table('reclutamiento_candidatos', function (Blueprint $table) {
            $table->string('usuario_whatsapp', 40)->nullable()->after('numero_celular')->index();
        });
    }

    public function down(): void
    {
        Schema::table('reclutamiento_candidatos', function (Blueprint $table) {
            $table->dropColumn('usuario_whatsapp');
        });
    }
};
