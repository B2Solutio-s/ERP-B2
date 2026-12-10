<?php

namespace App\Http\Controllers;

use App\Models\AsistenciaDescuento;
use App\Models\AsistenciaMarcacion;
use App\Models\CrmEjecutivo;
use App\Models\Empleado;
use App\Services\MatrizAsistencia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Asistencia mensual de los ejecutivos que pide el CRM (solo lectura, token Bearer compartido con el CRM).
 * Nunca entrega sueldos, descuentos, montos, DNI ni comentarios de RRHH.
 */
class CrmAsistenciaController extends Controller
{
    private const ZONA = 'America/Lima';

    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.crm.token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);

        $datos = $request->validate([
            'mes' => ['required', 'date_format:Y-m'],
            'ejecutivos' => ['required', 'array', 'max:300'],
            'ejecutivos.*.id' => ['required', 'integer'],
            'ejecutivos.*.correo' => ['nullable', 'string', 'max:190'],
        ]);

        $inicio = Carbon::createFromFormat('!Y-m', $datos['mes'], self::ZONA);
        $matriz = MatrizAsistencia::delMes($inicio, now(self::ZONA)->toDateString());
        $filas = $matriz['filas']->keyBy('id');
        $vinculos = $this->empleadosPorEjecutivo(collect($datos['ejecutivos']));
        $primera = AsistenciaMarcacion::min('marcado_at');

        return response()->json([
            'primer_mes' => $primera ? substr((string) $primera, 0, 7) : null,
            'hoy' => $matriz['hoy'],
            'dias' => array_map(fn (Carbon $dia) => [
                'fecha' => $dia->toDateString(),
                'laborable' => $matriz['calendario'][$dia->toDateString()]['laborable'],
                'feriado' => $matriz['calendario'][$dia->toDateString()]['feriado'],
            ], $matriz['dias']),
            'ejecutivos' => $vinculos->map(fn (?int $empleadoId) => [
                'vinculado' => $empleadoId !== null,
                'asistencia' => $filas->has($empleadoId) ? $this->resumir($filas->get($empleadoId)) : null,
            ])->all(),
        ]);
    }

    /**
     * Trabajador de cada ejecutivo: el vínculo de «Delivery de ejecutivos» y, si no lo hay, el correo corporativo.
     *
     * @return Collection<int, ?int> id de usuario del CRM => empleado_id
     */
    private function empleadosPorEjecutivo(Collection $ejecutivos): Collection
    {
        $vinculos = CrmEjecutivo::whereIn('crm_user_id', $ejecutivos->pluck('id'))->whereNotNull('empleado_id')
            ->pluck('empleado_id', 'crm_user_id');

        $porCorreo = Empleado::whereNotNull('email_corporativo')->where('email_corporativo', '!=', '')
            ->get(['id', 'email_corporativo'])
            ->groupBy(fn (Empleado $empleado) => mb_strtolower(trim($empleado->email_corporativo)));

        return $ejecutivos->mapWithKeys(function (array $ejecutivo) use ($vinculos, $porCorreo) {
            $coincidencias = $porCorreo->get(mb_strtolower(trim((string) ($ejecutivo['correo'] ?? ''))));
            $empleadoId = $vinculos->get($ejecutivo['id']) ?? ($coincidencias?->count() === 1 ? $coincidencias->first()->id : null);

            return [(int) $ejecutivo['id'] => $empleadoId !== null ? (int) $empleadoId : null];
        });
    }

    private function resumir(array $fila): array
    {
        return [
            'asistio' => $fila['asistio'],
            'tardanzas' => $fila['tardanzas'],
            'faltas' => $fila['faltas'],
            'dias' => array_map(fn (array $celda) => [
                'estado' => $celda['estado'],
                'entrada' => $celda['entrada'] ?? null,
                'salida' => $celda['salida'] ?? null,
                'tarde' => $celda['tarde'] ?? false,
                'justificada' => ($celda['descuento']['estado'] ?? null) === AsistenciaDescuento::JUSTIFICADA,
            ], $fila['celdas']),
        ];
    }
}
