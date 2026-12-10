<?php

namespace App\Services;

use App\Models\AsistenciaComentario;
use App\Models\AsistenciaComentarioDia;
use App\Models\AsistenciaDescuento;
use App\Models\AsistenciaMarcacion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Cálculo de «Asistencia mensual»: lo comparten el panel del ERP y la consulta de solo lectura del CRM. */
class MatrizAsistencia
{
    /**
     * Matriz completa del mes (todo el personal, sin filtros): una fila por persona en planilla y una celda por día.
     * Estados: marco (entrada y salida; 'tarde' y 'tramo' si pasó la hora límite de un día laborable), falta, sin_dia (día laborable en que nadie marcó: feriado
     * o falla del biométrico; no cuenta como falta), no_lab (día que no se trabaja: sábado sin turno o feriado), vacaciones (días corridos del módulo de Vacaciones), sin_huella (aún no podía marcar: sin ID o antes de su primera marcación;
     * no cuenta como falta), fuera (aún no ingresaba o ya estaba cesada) y futuro.
     * Cada tardanza y cada falta lleva su descuento sugerido y la decisión de Administración (pendiente hasta que la tome).
     */
    public static function delMes(Carbon $inicio, string $hoy): array
    {
        $fin = $inicio->copy()->endOfMonth()->startOfDay();
        $d0 = $inicio->toDateString();
        $d1 = $fin->toDateString();

        $dias = [];
        // Los domingos no se trabajan: no se muestran.
        for ($dia = $inicio->copy(); $dia->lte($fin); $dia->addDay()) {
            if (! $dia->isSunday()) {
                $dias[] = $dia->copy();
            }
        }

        $marcaciones = AsistenciaMarcacion::whereDate('marcado_at', '>=', $d0)->whereDate('marcado_at', '<=', $d1)
            ->orderBy('marcado_at')->get(['biometrico_id', 'marcado_at']);
        $porPersonaDia = $marcaciones->groupBy(fn ($m) => $m->biometrico_id.'|'.$m->marcado_at->toDateString());
        $marcasPorDia = $marcaciones->countBy(fn ($m) => $m->marcado_at->toDateString());

        $calendario = CalendarioLaboral::mes($inicio);
        $vacaciones = Vacaciones::mapaDias($d0, $d1);
        $primerasMarcaciones = PersonalAsistencia::primerasMarcaciones();

        $comentariosPersona = AsistenciaComentario::whereDate('fecha', '>=', $d0)->whereDate('fecha', '<=', $d1)->get()
            ->mapWithKeys(fn ($c) => [$c->fecha->toDateString().'|'.$c->biometrico_id => $c->comentario]);
        $comentariosDia = AsistenciaComentarioDia::whereDate('fecha', '>=', $d0)->whereDate('fecha', '<=', $d1)->get()
            ->mapWithKeys(fn ($c) => [$c->fecha->toDateString() => $c->comentario]);
        $decisiones = AsistenciaDescuento::whereDate('fecha', '>=', $d0)->whereDate('fecha', '<=', $d1)->get()
            ->keyBy(fn ($d) => $d->empleado_id.'|'.$d->fecha->toDateString());

        $filas = PersonalAsistencia::todos()
            ->filter(fn ($r) => collect($dias)->contains(fn ($dia) => PersonalAsistencia::activoEn($r, $dia->toDateString())))
            ->map(function (array $r) use ($dias, $hoy, $calendario, $vacaciones, $primerasMarcaciones, $porPersonaDia, $marcasPorDia, $comentariosPersona, $decisiones) {
                $e = $r['empleado'];
                $huella = $e->biometrico_id;
                $sueldo = $e->contrato_remuneracion !== null ? (float) $e->contrato_remuneracion : null;
                $primera = $huella ? $primerasMarcaciones->get($huella) : null;
                $celdas = [];
                $asistio = 0;
                $faltas = 0;
                $tardanzas = 0;
                $confirmado = 0.0;
                $confirmadoTardanzas = 0.0;
                $confirmadoFaltas = 0.0;
                $sugeridoPendiente = 0.0;
                $pendientes = 0;
                $pendientesSinSueldo = 0;

                foreach ($dias as $dia) {
                    $f = $dia->toDateString();
                    $marcas = $huella ? $porPersonaDia->get($huella.'|'.$f) : null;
                    $enVacaciones = $vacaciones[$e->id.'|'.$f] ?? null;
                    $entrada = $marcas?->first()->marcado_at->format('H:i');
                    $tramo = $marcas && $calendario[$f]['limite'] !== null ? DescuentosAsistencia::tramoTardanza($entrada, $dia->isSaturday()) : null;

                    $celda = match (true) {
                        $f > $hoy => $enVacaciones && PersonalAsistencia::activoEn($r, $f) ? ['estado' => 'vacaciones', 'vacaciones' => $enVacaciones] : ['estado' => 'futuro'],
                        ! PersonalAsistencia::activoEn($r, $f) => ['estado' => 'fuera'],
                        (bool) $marcas => [
                            'estado' => 'marco',
                            'entrada' => $entrada,
                            'salida' => $marcas->count() > 1 ? $marcas->last()->marcado_at->format('H:i') : null,
                            'tarde' => $tramo !== null,
                            'tramo' => $tramo,
                        ],
                        // De vacaciones (días corridos): no es falta ni genera descuento.
                        $enVacaciones !== null => ['estado' => 'vacaciones', 'vacaciones' => $enVacaciones],
                        ! $calendario[$f]['laborable'] => ['estado' => 'no_lab'],
                        // Sin huella, o antes de su primera marcación: todavía no podía marcar, no es falta.
                        ! $huella || ($primera !== null && $f < $primera) => ['estado' => 'sin_huella'],
                        ($marcasPorDia[$f] ?? 0) === 0 => ['estado' => 'sin_dia'],
                        default => ['estado' => 'falta'],
                    };

                    $celda['comentario'] = $huella && $comentariosPersona->has($f.'|'.$huella);

                    // Descuento sugerido (solo recomendación) y lo que Administración haya decidido.
                    $sugerencia = match (true) {
                        $celda['estado'] === 'marco' && $tramo !== null => ['tipo' => 'tardanza', 'tramo' => $tramo],
                        $celda['estado'] === 'falta' => ['tipo' => 'falta', 'tramo' => 'completo'],
                        default => null,
                    };

                    if ($sugerencia) {
                        $decision = $decisiones->get($e->id.'|'.$f);
                        $sugerido = DescuentosAsistencia::monto($sugerencia['tramo'], $sueldo);
                        $estadoDescuento = $decision?->estado ?? 'pendiente';

                        // Una tardanza que Administración marcó como «No aplicar» no cuenta como tardanza (la fila sigue en la tabla de descuentos para poder revertirla).
                        if ($sugerencia['tipo'] === 'tardanza' && $estadoDescuento === AsistenciaDescuento::NO_APLICADO) {
                            $celda['tarde'] = false;
                        }

                        $celda['descuento'] = $sugerencia + [
                            'sugerido' => $sugerido,
                            'justificable' => DescuentosAsistencia::puedeJustificar($sugerencia['tipo'], $sugerencia['tramo']),
                            'si_justifica' => $sugerencia['tipo'] === 'tardanza' ? DescuentosAsistencia::montoTardanzaJustificada($sueldo) : 0.0,
                            'estado' => $estadoDescuento,
                            'monto' => $decision ? (float) $decision->monto : null,
                            'decision_id' => $decision?->id,
                            'comentario' => $decision?->comentario,
                            'sustento_id' => $decision?->sustento_ruta ? $decision->id : null,
                            'sustento_nombre' => $decision?->sustento_nombre,
                            'sustento_tipo' => $decision?->tipoVista(),
                        ];

                        // Confirmado = aplicado, o tardanza justificada que igual descuenta medio día (una falta justificada vale 0).
                        $aplicado = in_array($estadoDescuento, [AsistenciaDescuento::APLICADO, AsistenciaDescuento::JUSTIFICADA], true) ? (float) $decision->monto : 0;
                        $confirmado += $aplicado;
                        $confirmadoTardanzas += $sugerencia['tipo'] === 'tardanza' ? $aplicado : 0;
                        $confirmadoFaltas += $sugerencia['tipo'] === 'falta' ? $aplicado : 0;
                        $pendientes += $estadoDescuento === 'pendiente' ? 1 : 0;
                        $sugeridoPendiente += $estadoDescuento === 'pendiente' ? (float) $sugerido : 0;
                        $pendientesSinSueldo += $estadoDescuento === 'pendiente' && $sugerido === null ? 1 : 0;
                    }

                    $asistio += $celda['estado'] === 'marco' ? 1 : 0;
                    $faltas += $celda['estado'] === 'falta' ? 1 : 0;
                    $tardanzas += ($celda['tarde'] ?? false) ? 1 : 0;
                    $celdas[$f] = $celda;
                }

                return [
                    'id' => $e->id,
                    'nombre' => trim("{$e->apellido_paterno} {$e->apellido_materno}, {$e->nombres}"),
                    'dni' => $e->documento_identidad,
                    'huella' => $huella,
                    'sueldo' => $sueldo,
                    'grupo' => $r['campana'] ?: $r['puestoBase'],
                    'celdas' => $celdas,
                    'asistio' => $asistio,
                    'faltas' => $faltas,
                    'tardanzas' => $tardanzas,
                    'desc_confirmado' => round($confirmado, 2),
                    'desc_tardanzas' => round($confirmadoTardanzas, 2),
                    'desc_faltas' => round($confirmadoFaltas, 2),
                    'desc_por_revisar' => round($sugeridoPendiente, 2),
                    'pendientes' => $pendientes,
                    'pendientes_sin_sueldo' => $pendientesSinSueldo,
                ];
            })
            // Orden alfabético por apellidos y nombres (sin distinguir tildes ni espacios repetidos).
            ->sortBy(fn ($fila) => Str::ascii(mb_strtoupper(preg_replace('/\s+/u', ' ', $fila['nombre']))))
            ->values();

        return compact('dias', 'filas', 'calendario', 'marcasPorDia', 'porPersonaDia', 'comentariosDia', 'hoy');
    }
}
