<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedbackEntrevista extends Model
{
    protected $table = 'feedback_entrevistas';

    protected $hidden = ['transcripcion', 'transcripcion_segmentos', 'diarizacion_turnos'];

    protected $fillable = [
        'empleado_id', 'clave', 'fecha_realizada', 'resumen', 'registrado_por_id',
        'audio_ruta', 'audio_mime', 'audio_tamano', 'consentimiento_confirmado_at',
        'transcripcion', 'transcripcion_estado', 'transcripcion_cursor_segundos',
        'transcripcion_iniciada_at', 'transcripcion_finalizada_at',
        'transcripcion_segmentos', 'diarizacion_turnos',
    ];

    protected function casts(): array
    {
        return [
            'fecha_realizada' => 'date',
            'consentimiento_confirmado_at' => 'datetime',
            'transcripcion_iniciada_at' => 'datetime',
            'transcripcion_finalizada_at' => 'datetime',
            'transcripcion_segmentos' => 'array',
            'diarizacion_turnos' => 'array',
        ];
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class);
    }

    public function registradoPor()
    {
        return $this->belongsTo(User::class, 'registrado_por_id');
    }
}
