<?php

namespace App\Http\Controllers;

use App\Models\IntercambioRegalo;
use App\Services\IntercambioRegalos;
use App\Services\EnvioInvitacionFicha;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;
use Illuminate\Validation\ValidationException;

class IntercambioRegalosController extends Controller
{
    public function publico(Request $request, IntercambioRegalos $intercambio)
    {
        if ($request->expectsJson()) {
            return response()->json($intercambio->datos())->header('Cache-Control', 'private, no-store');
        }

        return response()->view('intercambio-regalos')
            ->header('Cache-Control', 'private, no-store');
    }

    public function foto(int $empleado, IntercambioRegalos $intercambio)
    {
        $ruta = $intercambio->rutaFoto($empleado);
        abort_unless($ruta !== null && $intercambio->trabajadores()->contains('id', $empleado), 404);

        return response()->file($ruta, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function identificar(Request $request, IntercambioRegalos $intercambio)
    {
        if (! $intercambio->registroAbierto()) {
            return $this->registroCerrado();
        }

        $datos = $request->validate(['documento' => ['required', 'string', 'min:5', 'max:30']]);
        $empleado = $intercambio->buscarPorDocumento($datos['documento']);
        if (! $empleado) {
            return response()->json(['message' => 'No encontramos un trabajador vigente con ese documento.'], 404);
        }

        return response()->json([
            'nombre' => $empleado->nombreCompleto(),
            'registrado' => IntercambioRegalo::where('empleado_id', $empleado->id)->exists(),
        ])
            ->header('Cache-Control', 'private, no-store');
    }

    public function guardar(Request $request, IntercambioRegalos $intercambio)
    {
        if (! $intercambio->registroAbierto()) {
            return $this->registroCerrado();
        }

        $datos = $request->validate([
            'documento' => ['required', 'string', 'min:5', 'max:30'],
            'opciones' => ['required', 'array', 'size:3'],
            'opciones.*' => ['required', 'string', 'max:180'],
        ]);
        $empleado = $intercambio->buscarPorDocumento($datos['documento']);
        if (! $empleado) {
            return response()->json(['message' => 'No encontramos un trabajador vigente con ese documento.'], 404);
        }
        $opciones = array_map(fn (string $opcion) => trim($opcion), $datos['opciones']);
        if (in_array('', $opciones, true) || count(array_unique(array_map('mb_strtolower', $opciones))) !== 3) {
            throw ValidationException::withMessages(['opciones' => 'Escribe tres opciones distintas antes de guardar.']);
        }

        try {
            IntercambioRegalo::query()->create([
                'empleado_id' => $empleado->id,
                'opcion_1' => $opciones[0],
                'opcion_2' => $opciones[1],
                'opcion_3' => $opciones[2],
            ]);
        } catch (QueryException $error) {
            if ($error->getCode() === '23000' && ($error->errorInfo[1] ?? null) === 1062) {
                return response()->json(['message' => 'Estas opciones ya fueron guardadas y no se pueden reemplazar.'], 409);
            }

            throw $error;
        }

        return response()->json(['message' => 'Tus tres opciones quedaron guardadas.'], 201);
    }

    public function datosAdmin(IntercambioRegalos $intercambio)
    {
        abort_unless(Auth::user()?->esAdmin(), 403);

        return response()->json(array_merge($intercambio->datos(), ['correos' => $intercambio->resumenCorreos()]))
            ->header('Cache-Control', 'private, no-store');
    }

    public function cambiarRegistro(Request $request, IntercambioRegalos $intercambio)
    {
        abort_unless(Auth::user()?->esAdmin(), 403);

        $datos = $request->validate(['abierto' => ['required', 'boolean']]);
        $intercambio->cambiarRegistro((bool) $datos['abierto']);

        return response()->json(['registro' => $intercambio->estadoRegistro()])->header('Cache-Control', 'private, no-store');
    }

    private function registroCerrado()
    {
        return response()->json(['message' => 'El registro de ideas de regalo ya está cerrado.'], 403);
    }

    public function enviarCorreos(IntercambioRegalos $intercambio)
    {
        abort_unless(Auth::user()?->esAdmin(), 403);

        if (! EnvioInvitacionFicha::configurado()) {
            return response()->json(['message' => 'El envío de correos no está configurado en el servidor.'], 503);
        }

        if (trim((string) config('ficha.url_publica')) === '') {
            return response()->json(['message' => 'Falta configurar el enlace público del túnel.'], 503);
        }

        try {
            $encolados = $intercambio->encolarInvitaciones();
        } catch (Throwable $error) {
            report($error);

            return response()->json(['message' => 'No se pudieron encolar todos los correos. Revisa la cola antes de reintentar para evitar duplicados.'], 500);
        }

        return response()->json([
            'message' => "Se encolaron {$encolados} correos individuales.",
            'encolados' => $encolados,
            'correos' => $intercambio->resumenCorreos(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
