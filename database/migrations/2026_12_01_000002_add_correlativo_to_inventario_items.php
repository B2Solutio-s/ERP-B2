<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Número propio de cada tipo, base del código visible: CHIP-001, CEL-001, LAP-001…
        Schema::table('inventario_items', function (Blueprint $table) {
            $table->unsignedInteger('correlativo')->nullable()->after('tipo');
            $table->unique(['tipo', 'correlativo']);
        });

        // Lo ya registrado se numera en el orden en que ingresó.
        $ultimo = [];
        foreach (DB::table('inventario_items')->orderBy('id')->get(['id', 'tipo']) as $item) {
            $ultimo[$item->tipo] = ($ultimo[$item->tipo] ?? 0) + 1;
            DB::table('inventario_items')->where('id', $item->id)->update(['correlativo' => $ultimo[$item->tipo]]);
        }
    }

    public function down(): void
    {
        Schema::table('inventario_items', function (Blueprint $table) {
            $table->dropUnique(['tipo', 'correlativo']);
            $table->dropColumn('correlativo');
        });
    }
};
