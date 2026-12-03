<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappExtraccion extends Model
{
    protected $table = 'whatsapp_extracciones';

    protected $fillable = [
        'solicitado_por_id', 'desde', 'estado', 'terminado_at', 'chats_revisados', 'nuevos', 'existentes', 'archivos',
        'omitidos', 'detalle', 'error',
    ];

    protected function casts(): array
    {
        return [
            'desde' => 'datetime',
            'terminado_at' => 'datetime',
            'detalle' => 'array',
        ];
    }

    public function solicitadoPor()
    {
        return $this->belongsTo(User::class, 'solicitado_por_id');
    }
}
