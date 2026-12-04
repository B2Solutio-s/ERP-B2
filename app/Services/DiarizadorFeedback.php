<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Identifica los turnos de dos voces en audio mono, sin salir del servidor. */
class DiarizadorFeedback
{
    private const SOLAPAMIENTO_SEGUNDOS = 20;

    public function disponible(): bool
    {
        return is_executable($this->binario())
            && is_readable($this->modeloSegmentacion())
            && is_readable($this->modeloVoces())
            && is_readable(Storage::disk('local')->path('feedback/motor/sherpa-onnx/lib/libonnxruntime.so'));
    }

    /** @return array<int, array{desde_ms: int, hasta_ms: int, voz: string}> */
    public function identificar(string $audio, int $inicio, array $referencia): array
    {
        if (! $this->disponible()) {
            throw new RuntimeException('El detector local de voces no está disponible.');
        }

        $desde = max(0, $inicio - self::SOLAPAMIENTO_SEGUNDOS);
        $temporal = Storage::disk('local')->path('feedback/temporal/voces-'.Str::uuid());
        File::ensureDirectoryExists($temporal, 0700);

        try {
            $wav = $temporal.'/voces.wav';
            $convertir = new Process([
                '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
                '-ss', (string) $desde, '-i', $audio,
                '-t', (string) (TranscriptorFeedback::SEGMENTO_SEGUNDOS + $inicio - $desde),
                '-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le', $wav,
            ]);
            $convertir->setTimeout(20);
            $convertir->disableOutput();
            $convertir->run();
            if (! $convertir->isSuccessful() || ! is_file($wav)) {
                throw new RuntimeException('No se pudo preparar el audio para distinguir voces.');
            }

            $proceso = new Process([
                $this->binario(), '--clustering.num-clusters=2',
                '--segmentation.pyannote-model='.$this->modeloSegmentacion(),
                '--embedding.model='.$this->modeloVoces(), $wav,
            ]);
            $proceso->setTimeout(35);
            $proceso->run();
            if (! $proceso->isSuccessful()) {
                throw new RuntimeException('El detector local no pudo distinguir las voces.');
            }

            preg_match_all('/^([0-9.]+) -- ([0-9.]+) speaker_([0-9]+)$/m', $proceso->getOutput(), $coincidencias, PREG_SET_ORDER);
            $turnos = [];
            foreach ($coincidencias as $fila) {
                $turnos[] = [
                    'desde_ms' => (int) round(($desde + (float) $fila[1]) * 1000),
                    'hasta_ms' => (int) round(($desde + (float) $fila[2]) * 1000),
                    'local' => $fila[3],
                ];
            }

            $equivalencias = $this->equivalencias($turnos, $referencia);
            $limite = $inicio * 1000;
            $actuales = [];
            foreach ($turnos as $turno) {
                if ($turno['hasta_ms'] <= $limite || ! isset($equivalencias[$turno['local']])) {
                    continue;
                }
                $actuales[] = [
                    'desde_ms' => max($limite, $turno['desde_ms']),
                    'hasta_ms' => $turno['hasta_ms'],
                    'voz' => $equivalencias[$turno['local']],
                ];
            }

            return $actuales;
        } finally {
            File::deleteDirectory($temporal);
        }
    }

    /** @param array<int, array{desde_ms: int, hasta_ms: int, local: string}> $turnos */
    private function equivalencias(array $turnos, array $referencia): array
    {
        $locales = array_values(array_unique(array_column($turnos, 'local')));
        if ($locales === []) {
            return [];
        }

        $puntos = [];
        foreach ($locales as $local) {
            $puntos[$local] = ['A' => 0, 'B' => 0];
            foreach ($turnos as $turno) {
                if ($turno['local'] !== $local) {
                    continue;
                }
                foreach ($referencia as $anterior) {
                    $voz = $anterior['voz'] ?? null;
                    if (! in_array($voz, ['A', 'B'], true)) {
                        continue;
                    }
                    $puntos[$local][$voz] += max(0, min($turno['hasta_ms'], $anterior['hasta_ms']) - max($turno['desde_ms'], $anterior['desde_ms']));
                }
            }
        }

        if (count($locales) === 1) {
            $local = $locales[0];

            return [$local => $puntos[$local]['B'] > $puntos[$local]['A'] ? 'B' : 'A'];
        }

        [$primero, $segundo] = $locales;
        $directa = $puntos[$primero]['A'] + $puntos[$segundo]['B'];
        $inversa = $puntos[$primero]['B'] + $puntos[$segundo]['A'];

        return $inversa > $directa
            ? [$primero => 'B', $segundo => 'A']
            : [$primero => 'A', $segundo => 'B'];
    }

    /** @param array<int, array{desde_ms: int, hasta_ms: int, voz: string}> $turnos */
    public function vozDelTramo(int $desdeMs, int $hastaMs, array $turnos): ?string
    {
        $duracion = ['A' => 0, 'B' => 0];
        foreach ($turnos as $turno) {
            if (! isset($duracion[$turno['voz']])) {
                continue;
            }
            $duracion[$turno['voz']] += max(0, min($hastaMs, $turno['hasta_ms']) - max($desdeMs, $turno['desde_ms']));
        }

        $mayor = max($duracion);
        $menor = min($duracion);
        if ($mayor < 200) {
            return null;
        }
        if ($menor >= 200 && $menor >= $mayor * 0.45) {
            return 'AB';
        }

        return $duracion['A'] >= $duracion['B'] ? 'A' : 'B';
    }

    private function binario(): string
    {
        return Storage::disk('local')->path('feedback/motor/sherpa-onnx/bin/sherpa-onnx-offline-speaker-diarization');
    }

    private function modeloSegmentacion(): string
    {
        return Storage::disk('local')->path('feedback/motor/sherpa-onnx/model.onnx');
    }

    private function modeloVoces(): string
    {
        return Storage::disk('local')->path('feedback/motor/sherpa-onnx/embeddings.onnx');
    }
}
