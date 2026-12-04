<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feedback_entrevistas', function (Blueprint $table) {
            $table->foreignId('transcripcion_corregida_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('transcripcion_corregida_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('feedback_entrevistas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transcripcion_corregida_por_id');
            $table->dropColumn('transcripcion_corregida_at');
        });
    }
};
