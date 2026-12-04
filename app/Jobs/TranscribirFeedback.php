<?php

namespace App\Jobs;

use App\Models\FeedbackEntrevista;
use App\Services\TranscriptorFeedback;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class TranscribirFeedback implements ShouldQueue
{
    use Queueable;

    // Cada trabajo procesa 20 segundos; se mantiene por debajo del retry_after de 90 s.
    public int $timeout = 80;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $registroId)
    {
    }

    public function handle(TranscriptorFeedback $motor): void
    {
        $registro = FeedbackEntrevista::find($this->registroId);
        if (! $registro || $registro->transcripcion_estado !== 'pendiente') {
            return;
        }

        $inicio = (int) $registro->transcripcion_cursor_segundos;
        $registro->update(['transcripcion_estado' => 'procesando', 'transcripcion_iniciada_at' => now()]);

        try {
            $resultado = $motor->transcribirSegmento((string) $registro->audio_ruta, $inicio, $registro->diarizacion_turnos ?? []);

            DB::transaction(function () use ($inicio, $resultado) {
                $actual = FeedbackEntrevista::whereKey($this->registroId)->lockForUpdate()->first();
                if (! $actual || $actual->transcripcion_estado !== 'procesando' || (int) $actual->transcripcion_cursor_segundos !== $inicio) {
                    return;
                }

                $fragmento = $resultado['texto'];
                if ($fragmento !== '') {
                    $actual->transcripcion = trim(($actual->transcripcion ? $actual->transcripcion."\n" : '').$fragmento);
                }
                $actual->transcripcion_segmentos = array_merge($actual->transcripcion_segmentos ?? [], $resultado['segmentos']);
                $actual->diarizacion_turnos = $resultado['turnos'];
                $actual->transcripcion_cursor_segundos = $resultado['siguiente'];
                $actual->transcripcion_estado = $resultado['completada'] ? 'completada' : 'pendiente';
                $actual->transcripcion_finalizada_at = $resultado['completada'] ? now() : null;
                $actual->save();

                if (! $resultado['completada']) {
                    self::dispatch($actual->id)->afterCommit();
                }
            });
        } catch (Throwable $error) {
            Log::warning('Falló la transcripción local de feedback.', [
                'registro_id' => $this->registroId,
                'tipo' => $error::class,
                'motivo' => $error::class === RuntimeException::class ? $error->getMessage() : 'Error interno',
            ]);
            FeedbackEntrevista::whereKey($this->registroId)
                ->where('transcripcion_estado', 'procesando')
                ->where('transcripcion_cursor_segundos', $inicio)
                ->update(['transcripcion_estado' => 'error']);
        }
    }

    public function failed(Throwable $error): void
    {
        FeedbackEntrevista::whereKey($this->registroId)
            ->where('transcripcion_estado', 'procesando')
            ->update(['transcripcion_estado' => 'error']);
    }
}
