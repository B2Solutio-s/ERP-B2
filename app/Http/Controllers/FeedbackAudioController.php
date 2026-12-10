<?php

namespace App\Http\Controllers;

use App\Models\Empleado;
use App\Models\FeedbackEntrevista;
use App\Services\CalendarioFeedback;
use App\Services\TranscriptorFeedback;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FeedbackAudioController extends Controller
{
    private function autorizar(Empleado $empleado, string $clave): array
    {
        abort_unless(Auth::user()?->esAdmin() || Auth::user()?->esGth(), 403);

        $empleado->load('periodosContrato');
        $calendario = app(CalendarioFeedback::class);
        abort_unless($calendario->esElegible($empleado), 404);

        $periodo = $calendario->periodo($empleado, $clave);
        abort_unless($periodo, 404);

        return $periodo;
    }

    public function sala(Empleado $empleado, string $clave)
    {
        $periodo = $this->autorizar($empleado, $clave);
        $registro = FeedbackEntrevista::where('empleado_id', $empleado->id)->where('clave', $clave)->first();

        return view('feedback-grabacion', compact('empleado', 'periodo', 'registro'));
    }

    public function subir(Request $request, Empleado $empleado, string $clave)
    {
        $this->autorizar($empleado, $clave);

        $datos = $request->validate([
            'consentimiento' => ['accepted'],
            'audio' => ['required', 'file', 'max:92160', 'mimetypes:audio/webm,video/webm,audio/mp4,video/mp4,audio/x-m4a,audio/ogg,application/ogg'],
        ]);

        $registro = FeedbackEntrevista::firstOrNew(['empleado_id' => $empleado->id, 'clave' => $clave]);
        if ($registro->audio_ruta) {
            throw ValidationException::withMessages(['audio' => 'Esta entrevista ya tiene una grabación guardada.']);
        }

        $archivo = $datos['audio'];
        $mime = $archivo->getMimeType();
        $extension = match ($mime) {
            'audio/mp4', 'video/mp4', 'audio/x-m4a' => 'm4a',
            'audio/ogg', 'application/ogg' => 'ogg',
            default => 'webm',
        };
        $ruta = $archivo->storeAs('feedback/'.$empleado->id, Str::uuid().'.'.$extension, 'local');
        if (! $ruta) {
            throw ValidationException::withMessages(['audio' => 'No se pudo guardar la grabación. Inténtalo de nuevo.']);
        }

        try {
            $registro->audio_ruta = $ruta;
            $registro->audio_mime = $mime;
            $registro->audio_tamano = $archivo->getSize();
            $registro->consentimiento_confirmado_at = now();
            $registro->fecha_realizada ??= now('America/Lima')->toDateString();
            $registro->registrado_por_id ??= Auth::id();
            $registro->save();
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($ruta);
            throw $error;
        }

        return response()->json(['ok' => true, 'url' => route('feedback.audio', $registro)]);
    }

    public function escuchar(Request $request, FeedbackEntrevista $registro)
    {
        $this->autorizar($registro->empleado, $registro->clave);
        abort_unless($registro->audio_ruta && Storage::disk('local')->exists($registro->audio_ruta), 404);

        if ($request->boolean('duracion')) {
            try {
                $segundos = app(TranscriptorFeedback::class)
                    ->duracionAudio(Storage::disk('local')->path($registro->audio_ruta));
            } catch (\RuntimeException $error) {
                return response()->json(['message' => 'No se pudo calcular la duración del audio.'], 422)
                    ->header('Cache-Control', 'private, no-store');
            }

            return response()->json(['duracion_segundos' => round($segundos, 3)])
                ->header('Cache-Control', 'private, no-store');
        }

        return Storage::disk('local')->response($registro->audio_ruta, 'feedback-'.$registro->id.'.'.pathinfo($registro->audio_ruta, PATHINFO_EXTENSION), [
            'Content-Type' => $registro->audio_mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
