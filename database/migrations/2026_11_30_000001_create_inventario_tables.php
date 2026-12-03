<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Equipos y chips de la empresa. identificador = IDSIM en chips; serie o IMEI en los demás.
        Schema::create('inventario_items', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 12);               // chip | celular | laptop | monitor | teclado | cpu
            $table->string('identificador', 40)->nullable();
            $table->string('numero', 12)->nullable(); // número de la línea (chips)
            $table->string('operador', 20)->nullable();
            $table->string('marca', 60)->nullable();
            $table->string('modelo', 80)->nullable();
            $table->string('observacion', 500)->nullable();
            $table->date('fecha_ingreso');
            $table->string('estado', 14)->default('disponible'); // disponible | asignado | reparacion | extraviado | baja
            $table->foreignId('empleado_id')->nullable()->constrained('empleados')->nullOnDelete();
            $table->timestamp('asignado_at')->nullable();
            $table->timestamps();

            $table->unique(['tipo', 'identificador']);
            $table->index(['tipo', 'estado']);
        });

        // Historial: todo lo que le pasó a cada equipo, quién lo hizo y cuándo.
        Schema::create('inventario_movimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('inventario_items')->cascadeOnDelete();
            $table->string('accion', 14);             // alta | asignacion | devolucion | estado | edicion
            $table->foreignId('empleado_id')->nullable()->constrained('empleados')->nullOnDelete();
            $table->string('detalle', 600);
            $table->string('nota', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventario_movimientos');
        Schema::dropIfExists('inventario_items');
    }
};
