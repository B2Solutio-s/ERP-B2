<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntercambioRegalo extends Model
{
    protected $table = 'intercambio_regalos';

    protected $fillable = ['empleado_id', 'opcion_1', 'opcion_2', 'opcion_3'];

    public function empleado()
    {
        return $this->belongsTo(Empleado::class);
    }
}
