<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feedback_entrevistas', function (Blueprint $table) {
            $table->longText('transcripcion')->nullable();
            $table->string('transcripcion_estado', 20)->nullable();
            $table->unsignedInteger('transcripcion_cursor_segundos')->default(0);
            $table->timestamp('transcripcion_iniciada_at')->nullable();
            $table->timestamp('transcripcion_finalizada_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('feedback_entrevistas', function (Blueprint $table) {
            $table->dropColumn([
                'transcripcion', 'transcripcion_estado', 'transcripcion_cursor_segundos',
                'transcripcion_iniciada_at', 'transcripcion_finalizada_at',
            ]);
        });
    }
};
