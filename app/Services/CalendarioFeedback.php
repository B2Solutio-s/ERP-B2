<?php

namespace App\Services;

use App\Models\Empleado;
use App\Models\Feriado;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Fechas y población del seguimiento de entrevistas de RRHH. */
class CalendarioFeedback
{
    private const ZONA = 'America/Lima';

    public function esElegible(Empleado $empleado): bool
    {
        $puesto = Str::ascii(mb_strtoupper(trim((string) $empleado->puesto)));

        return (bool) preg_match('/^(EJECUTIV[OA]|SUPERVISOR)(\b|\s|-)/u', $puesto)
            && $empleado->periodosContrato->first()?->estado() === 'activo'
            && $this->fechaIngreso($empleado) !== null;
    }

    public function fechaIngreso(Empleado $empleado): ?Carbon
    {
        $inicio = $empleado->periodosContrato->min('fecha_inicio');

        return $inicio ? Carbon::parse($inicio, self::ZONA)->startOfDay() : null;
    }

    /** El ingreso es el día 1; los hitos son los días 7 y 14, ajustados al siguiente día hábil. */
    private function vencimientosIniciales(Carbon $ingreso): array
    {
        $primera = $ingreso->copy()->addDays(6);
        $segunda = $ingreso->copy()->addDays(13);
        $feriados = Feriado::query()
            ->whereBetween('fecha', [$primera->toDateString(), $segunda->copy()->addMonth()->toDateString()])
            ->pluck('fecha')
            ->map(fn ($dia) => Carbon::parse($dia)->toDateString())
            ->all();

        foreach ([$primera, $segunda] as $fecha) {
            while ($fecha->isWeekend() || in_array($fecha->toDateString(), $feriados, true)) {
                $fecha->addDay();
            }
        }

        return [$primera, $segunda];
    }

    /** Cada entrevista tiene una clave estable, aunque se registre otro día. */
    public function periodos(Empleado $empleado, ?Carbon $hasta = null): array
    {
        $ingreso = $this->fechaIngreso($empleado);
        if (! $ingreso) {
            return [];
        }

        [$primera, $segunda] = $this->vencimientosIniciales($ingreso);
        $periodos = [
            ['clave' => 'primera', 'titulo' => 'Primer feedback', 'desde' => $primera, 'hasta' => null],
            ['clave' => 'segunda', 'titulo' => 'Segundo feedback', 'desde' => $segunda, 'hasta' => null],
        ];

        $limite = ($hasta ?? Carbon::now(self::ZONA))->copy()->startOfMonth();
        $primerMes = $segunda->copy()->addMonthNoOverflow()->startOfMonth();
        $feriadosMensuales = $primerMes->lte($limite)
            ? Feriado::query()
                ->whereBetween('fecha', [$primerMes->toDateString(), $limite->copy()->endOfMonth()->toDateString()])
                ->pluck('fecha')
                ->map(fn ($dia) => Carbon::parse($dia)->toDateString())
                ->flip()
                ->all()
            : [];

        for ($mes = $primerMes; $mes->lte($limite); $mes->addMonth()) {
            $diasHabiles = collect(range(0, 6))
                ->map(fn (int $dia) => $mes->copy()->addDays($dia))
                ->filter(fn (Carbon $dia) => $dia->isWeekday() && ! isset($feriadosMensuales[$dia->toDateString()]))
                ->values();
            $desde = $diasHabiles->first();
            $hastaSemana = $diasHabiles->last();
            if (! $desde) {
                $desde = $mes->copy()->addDays(7);
                while ($desde->isWeekend() || Feriado::query()->whereDate('fecha', $desde->toDateString())->exists()) {
                    $desde->addDay();
                }
                $hastaSemana = $desde->copy();
            }

            $periodos[] = [
                'clave' => 'mensual-'.$mes->format('Y-m'),
                'titulo' => 'Feedback mensual · '.ucfirst($mes->copy()->locale('es')->isoFormat('MMMM YYYY')),
                'desde' => $desde,
                'hasta' => $hastaSemana,
            ];
        }

        return $periodos;
    }

    public function periodo(Empleado $empleado, string $clave): ?array
    {
        $hasta = null;
        if (preg_match('/^mensual-(\d{4})-(0[1-9]|1[0-2])$/', $clave, $coincidencia)) {
            $hasta = Carbon::parse($coincidencia[1].'-'.$coincidencia[2].'-01', self::ZONA);
            if ($hasta->gt(Carbon::now(self::ZONA)->addYear()->startOfMonth())) {
                return null;
            }
        }

        foreach ($this->periodos($empleado, $hasta) as $periodo) {
            if ($periodo['clave'] === $clave) {
                return $periodo;
            }
        }

        return null;
    }
}
