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

    /** Incluye sábados, domingos y feriados registrados como días no hábiles. */
    public function primerVencimiento(Carbon $ingreso): Carbon
    {
        $fecha = $ingreso->copy();
        $feriados = Feriado::query()
            ->whereBetween('fecha', [$fecha->toDateString(), $fecha->copy()->addDays(24)->toDateString()])
            ->pluck('fecha')
            ->map(fn ($dia) => Carbon::parse($dia)->toDateString())
            ->all();

        $contados = 0;
        while ($contados < 7) {
            $fecha->addDay();
            if (! $fecha->isWeekend() && ! in_array($fecha->toDateString(), $feriados, true)) {
                $contados++;
            }
        }

        return $fecha;
    }

    /** Cada entrevista tiene una clave estable, aunque se registre otro día. */
    public function periodos(Empleado $empleado, ?Carbon $hasta = null): array
    {
        $ingreso = $this->fechaIngreso($empleado);
        if (! $ingreso) {
            return [];
        }

        $segunda = $ingreso->copy()->addDays(14);
        $periodos = [
            ['clave' => 'primera', 'titulo' => 'Primer feedback', 'desde' => $this->primerVencimiento($ingreso), 'hasta' => null],
            ['clave' => 'segunda', 'titulo' => 'Segundo feedback', 'desde' => $segunda, 'hasta' => null],
        ];

        $limite = ($hasta ?? Carbon::now(self::ZONA))->copy()->startOfMonth();
        for ($mes = $segunda->copy()->addMonthNoOverflow()->startOfMonth(); $mes->lte($limite); $mes->addMonth()) {
            $periodos[] = [
                'clave' => 'mensual-'.$mes->format('Y-m'),
                'titulo' => 'Feedback mensual · '.ucfirst($mes->copy()->locale('es')->isoFormat('MMMM YYYY')),
                'desde' => $mes->copy(),
                'hasta' => $mes->copy()->addDays(6),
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
