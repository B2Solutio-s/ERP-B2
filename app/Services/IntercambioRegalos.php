<?php

namespace App\Services;

use App\Mail\InvitacionIntercambioRegalos;
use App\Models\Ajuste;
use App\Models\Empleado;
use App\Models\IntercambioRegalo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class IntercambioRegalos
{
    /** Trabajadores que en la lista usan su segundo nombre: 17 = Telmo José Octavio Vilchez → «José Vilchez». */
    private const NOMBRE_PREFERIDO = [17 => 1];

    /** Trabajadores que en la lista usan el apellido materno: 26 = Francescoli Mantarí Castro → «Francescoli Castro». */
    private const USA_APELLIDO_MATERNO = [26];

    /** Ajuste del registro de ideas: «abierto», «cerrado» o la fecha y hora (ISO 8601) hasta la que está abierto. */
    public const CLAVE_REGISTRO = 'intercambio_registro';

    public function registroAbierto(): bool
    {
        $valor = Ajuste::obtener(self::CLAVE_REGISTRO, 'abierto');

        return match ($valor) {
            'abierto' => true,
            'cerrado' => false,
            default => now()->lessThanOrEqualTo(Carbon::parse($valor)),
        };
    }

    /** @return array{abierto: bool, hasta: ?string} «hasta» solo cuando hay un cierre programado que aún no llega. */
    public function estadoRegistro(): array
    {
        $valor = Ajuste::obtener(self::CLAVE_REGISTRO, 'abierto');
        $abierto = $this->registroAbierto();

        return [
            'abierto' => $abierto,
            'hasta' => $abierto && $valor !== 'abierto'
                ? Carbon::parse($valor)->timezone('America/Lima')->locale('es')->translatedFormat('l j \\d\\e F, H:i')
                : null,
        ];
    }

    /** Reactivar deja el registro abierto sin fecha de cierre, hasta que Administración lo cierre. */
    public function cambiarRegistro(bool $abierto): void
    {
        Ajuste::guardar(self::CLAVE_REGISTRO, $abierto ? 'abierto' : 'cerrado');
    }

    public function trabajadores()
    {
        return Empleado::query()
            ->select('id', 'nombres', 'apellido_paterno', 'apellido_materno', 'documento_identidad', 'email', 'email_corporativo')
            ->with('periodosContrato:id,empleado_id,fecha_inicio,fecha_fin,cese,cese_tipo,cese_fecha')
            ->orderBy('apellido_paterno')->orderBy('apellido_materno')->orderBy('nombres')
            ->get()
            ->filter(fn (Empleado $empleado) => $this->esElegible($empleado))
            ->values();
    }

    public function esElegible(Empleado $empleado): bool
    {
        return $empleado->tieneContratoVigente();
    }

    public function enlacePublico(): string
    {
        return $this->urlTunel(URL::signedRoute('intercambio.publico', [], null, false));
    }

    public function buscarPorDocumento(string $documento): ?Empleado
    {
        $normalizar = static fn (string $valor) => preg_replace('/[\s-]+/u', '', mb_strtoupper(trim($valor)));
        $buscado = $normalizar($documento);
        if (mb_strlen($buscado) < 5) {
            return null;
        }

        return $this->trabajadores()->first(fn (Empleado $empleado) => $normalizar((string) $empleado->documento_identidad) === $buscado);
    }

    public function datos(): array
    {
        $trabajadores = $this->trabajadores();
        $guardados = IntercambioRegalo::query()
            ->whereIn('empleado_id', $trabajadores->pluck('id'))
            ->get()
            ->keyBy('empleado_id');

        // Orden por el apellido que se muestra en la lista.
        $trabajadores = $trabajadores
            ->sortBy(fn (Empleado $empleado) => Str::ascii(mb_strtoupper($this->apellidoParaLista($empleado).' '.$empleado->nombres)))
            ->values();

        return [
            'enlace_lista' => $this->enlacePublico(),
            'registro' => $this->estadoRegistro(),
            'trabajadores' => $trabajadores->map(function (Empleado $empleado) use ($guardados) {
                $registro = $guardados->get($empleado->id);
                return [
                    'id' => $empleado->id,
                    'nombre' => $this->nombreParaLista($empleado),
                    'foto' => $this->rutaFoto($empleado->id) !== null
                        ? URL::signedRoute('intercambio.foto', ['empleado' => $empleado->id, 'v' => filemtime($this->rutaFoto($empleado->id))], null, false)
                        : null,
                    'opciones' => $registro ? [$registro->opcion_1, $registro->opcion_2, $registro->opcion_3] : null,
                ];
            })->all(),
        ];
    }

    /** Foto del trabajador (JPEG optimizado) en el disco privado; null si no tiene. */
    public function rutaFoto(int $empleadoId): ?string
    {
        $ruta = storage_path("app/private/intercambio-fotos/{$empleadoId}.jpg");

        return is_file($ruta) ? $ruta : null;
    }

    public function resumenCorreos(): array
    {
        $trabajadores = $this->trabajadores();

        return [
            'vigentes' => $trabajadores->count(),
            'disponibles' => $trabajadores->filter(fn (Empleado $empleado) => $this->correoDe($empleado) !== null)->count(),
            'sin_correo' => $trabajadores->filter(fn (Empleado $empleado) => $this->correoDe($empleado) === null)
                ->map(fn (Empleado $empleado) => $empleado->nombreCompleto())->values()->all(),
        ];
    }

    public function encolarInvitaciones(): int
    {
        $enlace = $this->enlacePublico();
        $encolados = 0;

        foreach ($this->trabajadores() as $empleado) {
            $correo = $this->correoDe($empleado);
            if ($correo === null) {
                continue;
            }

            Mail::to($correo)->queue(new InvitacionIntercambioRegalos($empleado->nombreCompleto(), $enlace));
            $encolados++;
        }

        return $encolados;
    }

    private function nombreParaLista(Empleado $empleado): string
    {
        $nombres = preg_split('/\s+/u', trim((string) $empleado->nombres));
        // Excepción: quien se identifica con su segundo nombre (id => posición del nombre a mostrar).
        $posicion = self::NOMBRE_PREFERIDO[$empleado->id] ?? 0;

        return trim(($nombres[$posicion] ?? $nombres[0] ?? '').' '.$this->apellidoParaLista($empleado));
    }

    private function apellidoParaLista(Empleado $empleado): string
    {
        return (string) (in_array($empleado->id, self::USA_APELLIDO_MATERNO, true) ? $empleado->apellido_materno : $empleado->apellido_paterno);
    }

    private function correoDe(Empleado $empleado): ?string
    {
        foreach ([$empleado->email_corporativo, $empleado->email] as $valor) {
            $correo = trim((string) $valor);
            if (filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                return $correo;
            }
        }

        return null;
    }

    private function urlTunel(string $ruta): string
    {
        $base = rtrim((string) config('ficha.url_publica'), '/');

        return $base !== '' ? $base.$ruta : url($ruta);
    }
}
