<?php

namespace App\Models;

use App\Observers\CandidatoReclutamientoObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

#[ObservedBy(CandidatoReclutamientoObserver::class)]
class CandidatoReclutamiento extends Model
{
    protected $table = 'reclutamiento_candidatos';

    protected array $nullableDateFields = [
        'fecha_gestion',
        'fecha_nacimiento',
        'fecha_entrevista',
        'fecha_reprogramada',
        'capacitacion_1',
        'capacitacion_1_reprogramada',
        'capacitacion_2',
        'capacitacion_2_reprogramada',
        'entrevista_2',
        'entrevista_2_reprogramada',
        'fecha_ingreso',
        'volver_a_llamar_fecha',
    ];

    protected $fillable = [
        'anio',
        'mes_tipologia',
        'mes',
        'dia',
        'fecha_gestion',
        'base',
        'agente_reclutador',
        'area',
        'puesto',
        'campana',
        'cargo',
        'dni_ce',
        'fecha_nacimiento',
        'edad',
        'nombres',
        'apellidos',
        'numero_celular',
        'usuario_whatsapp',
        'distrito',
        'direccion',
        'email',
        'email_corporativo',
        'cuenta_sueldo',
        'cuenta_free',
        'cuenta_cts',
        'cci',
        'experiencia',
        'observaciones',
        'tipificacion',
        'subtipificacion_rechazo',
        'fuente',
        'aceptacion_entrevista',
        'fecha_entrevista',
        'hora_entrevista',
        'asistio_entrevista',
        'fecha_reprogramada',
        'asistio_entrevista_reprogramada',
        'capacitacion_1',
        'asistio_cap_1',
        'obs_1',
        'capacitacion_1_reprogramada',
        'asistio_cap_1_reprogramada',
        'obs_1_reprogramada',
        'capacitacion_2',
        'asistio_cap_2',
        'obs_2',
        'capacitacion_2_reprogramada',
        'asistio_cap_2_reprogramada',
        'obs_2_reprogramada',
        'entrevista_2',
        'hora_entrevista_2',
        'asistio_entrevista_2',
        'obs_entrevista_2',
        'entrevista_2_reprogramada',
        'asistio_entrevista_2_reprogramada',
        'obs_entrevista_2_reprogramada',
        'apto',
        'fecha_apto',
        'fecha_ingreso',
        'periodos_iniciales',
        'bloqueado_por_id',
        'bloqueado_hasta',
        'intentos_contacto',
        'ultimo_contacto_at',
        'volver_a_llamar_fecha',
        'volver_a_llamar_hora',
    ];

    protected $casts = [
        'fecha_gestion' => 'date',
        'fecha_nacimiento' => 'date',
        'fecha_entrevista' => 'date',
        'fecha_reprogramada' => 'date',
        'capacitacion_1' => 'date',
        'capacitacion_1_reprogramada' => 'date',
        'capacitacion_2' => 'date',
        'capacitacion_2_reprogramada' => 'date',
        'entrevista_2' => 'date',
        'entrevista_2_reprogramada' => 'date',
        'fecha_ingreso' => 'date',
        'apto' => 'boolean',
        'periodos_iniciales' => 'array',
        'fecha_apto' => 'datetime',
        'bloqueado_hasta' => 'datetime',
        'ultimo_contacto_at' => 'datetime',
        'volver_a_llamar_fecha' => 'date',
    ];

    public function setAttribute($key, $value)
    {
        if (in_array($key, $this->nullableDateFields, true) && $value === '') {
            $value = null;
        }

        parent::setAttribute($key, $value);
    }

    public function nombreCompleto(): string
    {
        return trim("{$this->nombres} {$this->apellidos}");
    }

    public function nombreCorto(): string
    {
        $nombre = trim((string) $this->nombres);
        $apellido = trim((string) $this->apellidos);

        $primerNombre = explode(' ', $nombre)[0] ?? '';
        $primerApellido = explode(' ', $apellido)[0] ?? '';

        return trim("{$primerNombre} {$primerApellido}");
    }

    public function detalleNoAptoCapacitacion(): ?string
    {
        if ($this->asistio_entrevista_2_reprogramada === 'SI, NO APTO') {
            return '2.ª entrevista (reprogramada): '.($this->obs_entrevista_2_reprogramada ?: 'sin observación');
        }

        if ($this->asistio_entrevista_2 === 'SI, NO APTO') {
            return '2.ª entrevista: '.($this->obs_entrevista_2 ?: 'sin observación');
        }

        if ($this->asistio_cap_2_reprogramada === 'SI, NO APTO') {
            return 'Capacitación 2 (reprogramada): '.($this->obs_2_reprogramada ?: 'sin observación');
        }

        if ($this->asistio_cap_2 === 'SI, NO APTO') {
            return 'Capacitación 2: '.($this->obs_2 ?: 'sin observación');
        }

        if ($this->asistio_cap_1_reprogramada === 'SI, NO APTO') {
            return 'Capacitación 1 (reprogramada): '.($this->obs_1_reprogramada ?: 'sin observación');
        }

        if ($this->asistio_cap_1 === 'SI, NO APTO') {
            return 'Capacitación 1: '.($this->obs_1 ?: 'sin observación');
        }

        return null;
    }

    /**
     * Situación de quien todavía no está marcado apto, según el último resultado registrado (de la capacitación 2 hacia atrás).
     * Es definitiva cuando no asistió (NO) o asistió y fue «SI, NO APTO»: quien no asiste debe quedar REPROGRAMADO para seguir en el proceso.
     *
     * @return array{definitivo: bool, motivo: string}|null  null si ya es apto
     */
    public function situacionSinApto(): ?array
    {
        if ($this->apto) {
            return null;
        }

        $etapas = [
            'Capacitación 2' => [$this->asistio_cap_2, $this->asistio_cap_2_reprogramada],
            'Capacitación 1' => [$this->asistio_cap_1, $this->asistio_cap_1_reprogramada],
            '2.ª entrevista' => [$this->asistio_entrevista_2, $this->asistio_entrevista_2_reprogramada],
            'Entrevista' => [$this->asistio_entrevista, $this->asistio_entrevista_reprogramada],
        ];

        foreach ($etapas as $etapa => [$original, $reprogramada]) {
            $original = mb_strtoupper(trim((string) $original));
            $reprogramada = mb_strtoupper(trim((string) $reprogramada));

            if ($original === 'REPROGRAMADO') {
                if ($reprogramada === '') {
                    return ['definitivo' => false, 'motivo' => $etapa.': reprogramada, aún sin resultado'];
                }

                $etapa .= ' (reprogramada)';
                $resultado = $reprogramada;
            } else {
                $resultado = $original;
            }

            if ($resultado === '') {
                continue;
            }

            return match (true) {
                str_contains($resultado, 'NO APTO') => ['definitivo' => true, 'motivo' => $etapa.': asistió, no apto'],
                str_starts_with($resultado, 'SI') => ['definitivo' => false, 'motivo' => $etapa.': asistió, pero falta completar el proceso y marcar apto'],
                $resultado === 'NO' => ['definitivo' => true, 'motivo' => $etapa.': no asistió'],
                default => ['definitivo' => false, 'motivo' => $etapa.': '.mb_strtolower($resultado)],
            };
        }

        return ['definitivo' => false, 'motivo' => 'Sin avance registrado en el proceso'];
    }

    public function motivoSinApto(): ?string
    {
        return $this->situacionSinApto()['motivo'] ?? null;
    }

    public function noAptoEnCapacitacion(): bool
    {
        return $this->detalleNoAptoCapacitacion() !== null;
    }

    public function findDuplicateByIdentity(): ?self
    {
        $dni = trim((string) ($this->dni_ce ?? ''));
        $nombreCompleto = trim($this->nombreCompleto());
        $telefono = preg_replace('/\D+/', '', (string) ($this->numero_celular ?? ''));

        if ($dni !== '') {
            $duplicate = static::query()
                ->whereRaw('LOWER(TRIM(COALESCE(dni_ce, ""))) = ?', [mb_strtolower($dni)])
                ->first();

            if ($duplicate) {
                return $duplicate;
            }
        }

        if ($nombreCompleto !== '' && $telefono !== '') {
            $duplicate = static::query()
                ->whereRaw('LOWER(TRIM(CONCAT(COALESCE(nombres, ""), " ", COALESCE(apellidos, "")))) = ?', [mb_strtolower($nombreCompleto)])
                ->whereRaw('REPLACE(REPLACE(REPLACE(numero_celular, " ", ""), "-", ""), "+", "") = ?', [$telefono])
                ->first();

            if ($duplicate) {
                return $duplicate;
            }
        }

        return null;
    }

    public function eventos()
    {
        return $this->hasMany(CandidatoEvento::class, 'reclutamiento_candidato_id');
    }

    public function bloqueadoPor()
    {
        return $this->belongsTo(User::class, 'bloqueado_por_id');
    }

    public function invitacionesOnboarding()
    {
        return $this->hasMany(OnboardingInvitation::class, 'reclutamiento_candidato_id');
    }

    /** El trabajador (ficha completada) de este candidato, si ya existe. */
    public function empleadoVinculado(): ?Empleado
    {
        return Empleado::whereIn(
            'onboarding_invitation_id',
            OnboardingInvitation::where('reclutamiento_candidato_id', $this->id)->select('id'),
        )->first();
    }

    /** Correo corporativo: del trabajador cuando ya existe; mientras no llena su ficha, el que espera en el candidato. */
    public function correoCorporativo(): ?string
    {
        return $this->empleadoVinculado()?->email_corporativo ?: $this->email_corporativo;
    }
}
