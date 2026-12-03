<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Celular en el que está puesto un chip. Único: un chip por celular.
        Schema::table('inventario_items', function (Blueprint $table) {
            $table->foreignId('celular_id')->nullable()->after('empleado_id')->unique()
                ->constrained('inventario_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventario_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('celular_id');
        });
    }
};
