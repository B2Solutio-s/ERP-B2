<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feedback_entrevistas', function (Blueprint $table) {
            $table->json('transcripcion_segmentos')->nullable();
            $table->json('diarizacion_turnos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('feedback_entrevistas', function (Blueprint $table) {
            $table->dropColumn(['transcripcion_segmentos', 'diarizacion_turnos']);
        });
    }
};
