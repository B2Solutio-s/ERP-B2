<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intercambio_regalos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empleado_id')->unique()->constrained('empleados');
            $table->string('opcion_1', 180);
            $table->string('opcion_2', 180);
            $table->string('opcion_3', 180);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intercambio_regalos');
    }
};
