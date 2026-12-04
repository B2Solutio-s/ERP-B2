<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Transcribe tramos cortos en el propio servidor, sin enviar audio a terceros. */
class TranscriptorFeedback
{
    public const SEGMENTO_SEGUNDOS = 20;

    public function __construct(private DiarizadorFeedback $diarizador)
    {
    }

    public function disponible(): bool
    {
        return is_executable($this->binario())
            && is_readable($this->modelo())
            && is_readable($this->modeloVoz())
            && $this->diarizador->disponible()
            && is_executable('/usr/bin/ffmpeg')
            && is_executable('/usr/bin/ffprobe');
    }

    private function binario(): string
    {
        return Storage::disk('local')->path('feedback/motor/whisper-cli');
    }

    private function modelo(): string
    {
        return Storage::disk('local')->path('feedback/motor/ggml-small.bin');
    }

    private function modeloVoz(): string
    {
        return Storage::disk('local')->path('feedback/motor/ggml-silero-v6.2.0.bin');
    }

    /** @return array{texto: string, segmentos: array, turnos: array, siguiente: int, completada: bool} */
    public function transcribirSegmento(string $rutaAudio, int $inicio, array $referencia = []): array
    {
        if (! $this->disponible()) {
            throw new RuntimeException('El motor local de transcripción no está disponible.');
        }
        if (! str_starts_with($rutaAudio, 'feedback/') || str_contains($rutaAudio, '..')) {
            throw new RuntimeException('La ruta de la grabación no es válida.');
        }

        $audio = Storage::disk('local')->path($rutaAudio);
        if (! is_file($audio)) {
            throw new RuntimeException('La grabación ya no está disponible.');
        }

        $temporal = Storage::disk('local')->path('feedback/temporal/'.Str::uuid());
        File::ensureDirectoryExists($temporal, 0700);

        try {
            $segundos = $this->duracionAudio($audio);

            $total = (int) ceil($segundos);
            if ($inicio >= $total) {
                return ['texto' => '', 'segmentos' => [], 'turnos' => [], 'siguiente' => $total, 'completada' => true];
            }

            $wav = $temporal.'/fragmento.wav';
            $convertir = new Process([
                '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
                '-ss', (string) $inicio, '-i', $audio, '-t', (string) self::SEGMENTO_SEGUNDOS,
                '-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le', $wav,
            ]);
            $convertir->setTimeout(15);
            $convertir->disableOutput();
            $convertir->run();
            if (! $convertir->isSuccessful() || ! is_file($wav)) {
                throw new RuntimeException('No se pudo preparar el audio para transcripción.');
            }

            $salida = $temporal.'/transcripcion';
            $transcribir = new Process([
                $this->binario(), '-m', $this->modelo(), '-f', $wav,
                '-l', 'es', '-t', '4', '-otxt', '-oj', '-of', $salida,
                '-nf', '-sns', '-mc', '0', '--vad', '-vm', $this->modeloVoz(),
            ]);
            $transcribir->setTimeout(60);
            $transcribir->disableOutput();
            $transcribir->run();
            if (! $transcribir->isSuccessful() || ! is_file($salida.'.txt') || ! is_file($salida.'.json')) {
                throw new RuntimeException('El motor local no pudo transcribir el audio.');
            }

            $respuesta = json_decode((string) file_get_contents($salida.'.json'), true);
            if (! is_array($respuesta) || ! is_array($respuesta['transcription'] ?? null)) {
                throw new RuntimeException('El motor local devolvió tiempos inválidos.');
            }

            $turnos = $this->diarizador->identificar($audio, $inicio, $referencia);
            $segmentos = [];
            foreach ($respuesta['transcription'] as $fragmento) {
                $texto = trim((string) ($fragmento['text'] ?? ''));
                $desdeMs = $inicio * 1000 + (int) ($fragmento['offsets']['from'] ?? 0);
                $hastaMs = $inicio * 1000 + (int) ($fragmento['offsets']['to'] ?? 0);
                if ($texto === '' || $hastaMs <= $desdeMs) {
                    continue;
                }
                $segmentos[] = [
                    'desde_ms' => $desdeMs,
                    'hasta_ms' => $hastaMs,
                    'voz' => $this->diarizador->vozDelTramo($desdeMs, $hastaMs, $turnos),
                    'texto' => $texto,
                ];
            }

            $siguiente = min($total, $inicio + self::SEGMENTO_SEGUNDOS);

            return [
                'texto' => trim((string) file_get_contents($salida.'.txt')),
                'segmentos' => $segmentos,
                'turnos' => $turnos,
                'siguiente' => $siguiente,
                'completada' => $siguiente >= $total,
            ];
        } finally {
            File::deleteDirectory($temporal);
        }
    }

    private function duracionAudio(string $audio): float
    {
        $duracion = new Process([
            '/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1', $audio,
        ]);
        $duracion->setTimeout(10);
        $duracion->run();
        $valor = trim($duracion->getOutput());
        if ($duracion->isSuccessful() && is_numeric($valor) && (float) $valor > 0) {
            return (float) $valor;
        }

        // MediaRecorder puede crear WebM sin duración en el encabezado. Las marcas
        // de tiempo de sus paquetes sí permiten calcularla sin decodificar el audio.
        $paquetes = new Process([
            '/usr/bin/ffprobe', '-v', 'error', '-select_streams', 'a:0',
            '-show_entries', 'packet=pts_time,duration_time', '-of', 'csv=p=0', $audio,
        ]);
        $paquetes->setTimeout(30);
        $paquetes->disableOutput();
        $pendiente = '';
        $maximo = 0.0;
        $procesarLinea = static function (string $linea) use (&$maximo): void {
            $campos = explode(',', trim($linea));
            if (! isset($campos[0]) || ! is_numeric($campos[0])) {
                return;
            }

            $fin = (float) $campos[0]
                + (isset($campos[1]) && is_numeric($campos[1]) ? (float) $campos[1] : 0);
            $maximo = max($maximo, $fin);
        };
        $paquetes->run(static function (string $tipo, string $datos) use (&$pendiente, $procesarLinea): void {
            if ($tipo !== Process::OUT) {
                return;
            }

            $pendiente .= $datos;
            while (($salto = strpos($pendiente, "\n")) !== false) {
                $procesarLinea(substr($pendiente, 0, $salto));
                $pendiente = substr($pendiente, $salto + 1);
            }
        });
        if ($pendiente !== '') {
            $procesarLinea($pendiente);
        }
        if (! $paquetes->isSuccessful() || ! is_finite($maximo) || $maximo <= 0) {
            throw new RuntimeException('No se pudo leer la duración del audio.');
        }

        return $maximo;
    }
}
