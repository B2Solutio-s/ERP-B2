<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventarioMovimiento extends Model
{
    protected $table = 'inventario_movimientos';

    protected $fillable = ['item_id', 'accion', 'empleado_id', 'detalle', 'nota', 'user_id'];

    public function item()
    {
        return $this->belongsTo(InventarioItem::class, 'item_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
