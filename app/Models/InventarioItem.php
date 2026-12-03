<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un equipo o chip del inventario. */
class InventarioItem extends Model
{
    protected $table = 'inventario_items';

    private const PREFIJOS = [
        'chip' => 'CHIP', 'celular' => 'CEL', 'laptop' => 'LAP', 'monitor' => 'MON',
        'teclado' => 'TEC', 'cpu' => 'CPU', 'audifono' => 'AUD',
    ];

    protected static function booted(): void
    {
        // Siguiente número de su tipo (el alta se hace dentro de una transacción).
        static::creating(function (self $item) {
            $item->correlativo ??= (int) static::where('tipo', $item->tipo)->lockForUpdate()->max('correlativo') + 1;
        });
    }

    protected $fillable = [
        'tipo', 'identificador', 'numero', 'operador', 'marca', 'modelo', 'costo', 'observacion',
        'fecha_ingreso', 'estado', 'empleado_id', 'asignado_at', 'celular_id',
    ];

    protected function casts(): array
    {
        return ['fecha_ingreso' => 'date', 'asignado_at' => 'datetime', 'costo' => 'decimal:2'];
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class);
    }

    /** En un chip: el celular en el que está puesto. */
    public function celular()
    {
        return $this->belongsTo(self::class, 'celular_id');
    }

    /** En un celular: el chip que tiene puesto. */
    public function chip()
    {
        return $this->hasOne(self::class, 'celular_id');
    }

    public function movimientos()
    {
        return $this->hasMany(InventarioMovimiento::class, 'item_id');
    }

    /** Código interno visible según el tipo (para pegar en el equipo o buscarlo): CHIP-001, CEL-001… */
    public function codigo(): string
    {
        return (self::PREFIJOS[$this->tipo] ?? 'INV').'-'.str_pad((string) $this->correlativo, 3, '0', STR_PAD_LEFT);
    }
}
