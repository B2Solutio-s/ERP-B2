<?php

use App\Models\Empleado;
use App\Models\FeedbackEntrevista;
use App\Jobs\TranscribirFeedback;
use App\Services\CalendarioFeedback;
use App\Services\TranscriptorFeedback;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.panel', ['title' => 'Feedback de trabajadores'])] class extends Component
{
    public ?int $empleadoId = null;

    public string $clave = '';

    public string $fechaRealizada = '';

    public string $resumen = '';

    public string $buscar = '';

    public string $aviso = '';

    public string $mes = '';

    public bool $dialogoAbierto = false;


    public function mount(): void
    {
        $this->exigirAcceso();
        $this->mes = Carbon::now('America/Lima')->format('Y-m');
    }

    private function exigirAcceso(): void
    {
        abort_unless(Auth::user()?->esAdmin() || Auth::user()?->esGth(), 403);
    }

    private function calendario(): CalendarioFeedback
    {
        return app(CalendarioFeedback::class);
    }

    private function mesVisible(): Carbon
    {
        $hoy = Carbon::now('America/Lima')->startOfMonth();
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->mes)) {
            return $hoy;
        }

        $mes = Carbon::parse($this->mes.'-01', 'America/Lima')->startOfMonth();

        return $mes->betweenIncluded($hoy->copy()->subYears(30), $hoy->copy()->addYear()) ? $mes : $hoy;
    }

    public function tituloMes(): string
    {
        return ucfirst($this->mesVisible()->locale('es')->isoFormat('MMMM YYYY'));
    }

    public function moverMes(int $desplazamiento): void
    {
        $this->exigirAcceso();
        abort_unless(in_array($desplazamiento, [-1, 1], true), 404);
        $nuevo = $this->mesVisible()->addMonthsNoOverflow($desplazamiento);
        $hoy = Carbon::now('America/Lima')->startOfMonth();
        if ($nuevo->betweenIncluded($hoy->copy()->subYears(30), $hoy->copy()->addYear())) {
            $this->mes = $nuevo->format('Y-m');
        }
    }

    public function seleccionarEmpleado(int $empleadoId): void
    {
        $this->exigirAcceso();
        $this->empleadoElegible($empleadoId);
        $this->empleadoId = $empleadoId;
        $this->dialogoAbierto = false;
        $this->clave = '';
    }

    public function diasMes(array $periodos): array
    {
        $mes = $this->mesVisible();
        $inicio = $mes->copy()->startOfWeek(Carbon::MONDAY);
        $fin = $mes->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);
        $hoy = Carbon::now('America/Lima')->toDateString();
        $eventos = collect($periodos)->groupBy(fn (array $periodo) => $periodo['desde']->toDateString());
        $dias = [];

        for ($dia = $inicio; $dia->lte($fin); $dia->addDay()) {
            $dias[] = [
                'fecha' => $dia->toDateString(),
                'numero' => $dia->day,
                'delMes' => $dia->month === $mes->month && $dia->year === $mes->year,
                'hoy' => $dia->toDateString() === $hoy,
                'eventos' => $eventos->get($dia->toDateString(), collect())->all(),
            ];
        }

        return $dias;
    }

    private function empleadoElegible(int $id): Empleado
    {
        $empleado = Empleado::query()
            ->select('id', 'puesto', 'fecha_ingreso', 'apellido_paterno', 'apellido_materno', 'nombres')
            ->with('periodosContrato:id,empleado_id,fecha_inicio,fecha_fin,cese,cese_tipo,cese_fecha')
            ->findOrFail($id);

        abort_unless($this->calendario()->esElegible($empleado), 404);

        return $empleado;
    }

    public function datos(): array
    {
        $this->exigirAcceso();

        $empleados = Empleado::query()
            ->select('id', 'puesto', 'fecha_ingreso', 'apellido_paterno', 'apellido_materno', 'nombres')
            ->with('periodosContrato:id,empleado_id,fecha_inicio,fecha_fin,cese,cese_tipo,cese_fecha')
            ->orderBy('apellido_paterno')->orderBy('apellido_materno')->orderBy('nombres')
            ->get()
            ->filter(fn (Empleado $e) => $this->calendario()->esElegible($e));

        if ($this->buscar !== '') {
            $texto = mb_strtolower(trim($this->buscar));
            $empleados = $empleados->filter(fn (Empleado $e) => str_contains(mb_strtolower($e->nombreCompleto().' '.$e->puesto), $texto));
        }

        $consultaRegistros = FeedbackEntrevista::query();
        if (! Auth::user()->esAdmin()) {
            $consultaRegistros->select('id', 'empleado_id', 'clave', 'fecha_realizada', 'resumen', 'audio_ruta', 'audio_mime', 'audio_tamano');
        }

        $registros = $consultaRegistros
            ->whereIn('empleado_id', $empleados->pluck('id'))
            ->get()
            ->groupBy('empleado_id');

        $hasta = $this->mesVisible()->endOfMonth()->max(Carbon::now('America/Lima')->endOfMonth());

        return $empleados->map(function (Empleado $empleado) use ($registros, $hasta) {
            $guardados = $registros->get($empleado->id, collect())->keyBy('clave');
            $periodos = collect($this->calendario()->periodos($empleado, $hasta))
                ->map(function (array $periodo) use ($guardados) {
                    $periodo['registro'] = $guardados->get($periodo['clave']);

                    return $periodo;
                })->all();
            $pendiente = collect($periodos)->first(fn ($p) => ! $p['registro']?->fecha_realizada);

            return ['empleado' => $empleado, 'ingreso' => $this->calendario()->fechaIngreso($empleado), 'periodos' => $periodos, 'pendiente' => $pendiente];
        })->values()->all();
    }

    public function abrir(int $empleadoId, string $clave): void
    {
        $this->exigirAcceso();
        $empleado = $this->empleadoElegible($empleadoId);
        abort_unless($this->calendario()->periodo($empleado, $clave), 404);

        $registro = FeedbackEntrevista::where('empleado_id', $empleadoId)->where('clave', $clave)->first();
        $this->empleadoId = $empleadoId;
        $this->clave = $clave;
        $this->dialogoAbierto = true;
        $this->fechaRealizada = $registro?->fecha_realizada?->toDateString() ?? Carbon::now('America/Lima')->toDateString();
        $this->resumen = $registro?->resumen ?? '';
        $this->aviso = '';
        $this->resetErrorBag();
    }

    public function cerrar(): void
    {
        $this->reset('dialogoAbierto', 'clave', 'fechaRealizada', 'resumen', 'aviso');
    }

    public function guardar(): void
    {
        $this->exigirAcceso();
        abort_unless($this->empleadoId, 404);
        $empleado = $this->empleadoElegible($this->empleadoId);
        $periodo = $this->calendario()->periodo($empleado, $this->clave);
        abort_unless($periodo, 404);

        $this->validate([
            'fechaRealizada' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$this->calendario()->fechaIngreso($empleado)->toDateString(), 'before_or_equal:'.Carbon::now('America/Lima')->toDateString()],
            'resumen' => ['nullable', 'string', 'max:10000'],
        ], [], ['fechaRealizada' => 'fecha de entrevista', 'resumen' => 'resumen']);

        FeedbackEntrevista::updateOrCreate(
            ['empleado_id' => $empleado->id, 'clave' => $this->clave],
            ['fecha_realizada' => $this->fechaRealizada, 'resumen' => trim($this->resumen) ?: null, 'registrado_por_id' => Auth::id()],
        );

        $this->aviso = 'Feedback registrado.';
    }

    public function motorTranscripcionDisponible(): bool
    {
        return app(TranscriptorFeedback::class)->disponible();
    }

    public function etiquetaVoz(?string $voz): string
    {
        return match ($voz) {
            'A' => 'Persona A',
            'B' => 'Persona B',
            'AB' => 'Varias voces',
            default => 'Voz sin identificar',
        };
    }

    public function marcaTiempo(int $milisegundos): string
    {
        $segundos = intdiv(max(0, $milisegundos), 1000);

        return sprintf('%02d:%02d', intdiv($segundos, 60), $segundos % 60);
    }

    public function solicitarTranscripcion(): void
    {
        abort_unless(Auth::user()?->esAdmin(), 403);
        abort_unless($this->empleadoId && $this->clave, 404);

        $empleado = $this->empleadoElegible($this->empleadoId);
        abort_unless($this->calendario()->periodo($empleado, $this->clave), 404);

        if (! $this->motorTranscripcionDisponible()) {
            $this->addError('transcripcion', 'El motor local de transcripción no está disponible.');

            return;
        }

        DB::transaction(function () {
            $registro = FeedbackEntrevista::query()
                ->where('empleado_id', $this->empleadoId)
                ->where('clave', $this->clave)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($registro->audio_ruta && Storage::disk('local')->exists($registro->audio_ruta), 404);

            if ($registro->transcripcion_estado === 'completada' && $registro->transcripcion_segmentos) {
                return;
            }
            if (in_array($registro->transcripcion_estado, ['pendiente', 'procesando'], true)
                && $registro->transcripcion_iniciada_at?->gt(now()->subHours(2))) {
                return;
            }

            if ($registro->transcripcion_estado === 'completada') {
                $registro->transcripcion = null;
                $registro->transcripcion_segmentos = null;
                $registro->diarizacion_turnos = null;
                $registro->transcripcion_cursor_segundos = 0;
            }
            $registro->transcripcion_estado = 'pendiente';
            $registro->transcripcion_iniciada_at = now();
            $registro->transcripcion_finalizada_at = null;
            $registro->save();
            TranscribirFeedback::dispatch($registro->id)->afterCommit();
        });

        $this->aviso = 'Transcripción enviada a la cola. Actualiza su estado en unos minutos.';
    }

    public function urlSala(int $empleadoId, string $clave): string
    {
        $base = rtrim((string) config('ficha.url_publica'), '/');
        $ruta = route('feedback.grabar', ['empleado' => $empleadoId, 'clave' => $clave], false);

        return $base !== '' ? $base.$ruta : route('feedback.grabar', ['empleado' => $empleadoId, 'clave' => $clave]);
    }
};
?>

@php($filas = $this->datos())
@php($seleccionado = collect($filas)->first(fn ($fila) => $fila['empleado']->id === $empleadoId) ?? ($filas[0] ?? null))
<div class="feedback-modulo">
    <div class="feedback-intro">
        <div>
            <p class="text-sm text-slate-600">Entrevistas de RRHH para ejecutivos y supervisores con situación «Activo».</p>
            <p class="mt-1 text-xs text-slate-500">Primer feedback: 7.º día contando el ingreso. Segundo: 14.º día. Si caen en fin de semana o feriado, pasan al siguiente día hábil. Luego, durante los días hábiles de la primera semana de cada mes.</p>
        </div>
        <input type="search" wire:model.live.debounce.300ms="buscar" class="form-input feedback-buscar" placeholder="Buscar trabajador o puesto" aria-label="Buscar trabajador o puesto">
    </div>

    @if ($seleccionado)
        <div class="feedback-distribucion">
            <aside class="feedback-trabajadores" aria-label="Trabajadores activos">
                <div class="feedback-trabajadores-cabecera">
                    <h2>Trabajadores</h2>
                    <span>{{ count($filas) }}</span>
                </div>
                <div class="feedback-trabajadores-lista">
                    @foreach ($filas as $fila)
                        @php($empleado = $fila['empleado'])
                        <button type="button" wire:key="feedback-empleado-{{ $empleado->id }}" wire:click="seleccionarEmpleado({{ $empleado->id }})" class="feedback-trabajador {{ $seleccionado['empleado']->id === $empleado->id ? 'feedback-trabajador-activo' : '' }}" aria-current="{{ $seleccionado['empleado']->id === $empleado->id ? 'true' : 'false' }}">
                            <span class="feedback-trabajador-nombre">{{ $empleado->nombreCompleto() }}</span>
                            <span class="feedback-trabajador-puesto">{{ $empleado->puesto }} · Ingreso {{ $fila['ingreso']->format('d/m/Y') }}</span>
                            <span class="feedback-trabajador-estado">{{ collect($fila['periodos'])->filter(fn ($p) => $p['registro']?->fecha_realizada)->count() }} registrados · {{ $fila['pendiente'] ? 'Próximo: '.$fila['pendiente']['desde']->format('d/m/Y') : 'Al día' }}</span>
                        </button>
                    @endforeach
                </div>
            </aside>

            <section class="feedback-calendario" aria-label="Calendario de feedback">
                <div class="feedback-calendario-cabecera">
                    <div>
                        <p class="feedback-calendario-etiqueta">Calendario por trabajador</p>
                        <h2>{{ $seleccionado['empleado']->nombreCompleto() }}</h2>
                        <p class="feedback-calendario-subtitulo">Selecciona una entrevista para ver o guardar su registro.</p>
                    </div>
                    <div class="feedback-mes-navegacion" aria-label="Cambiar mes">
                        <button type="button" wire:click="moverMes(-1)" aria-label="Mes anterior">‹</button>
                        <span aria-live="polite">{{ $this->tituloMes() }}</span>
                        <button type="button" wire:click="moverMes(1)" aria-label="Mes siguiente">›</button>
                    </div>
                </div>
                <div class="feedback-calendario-desplazamiento">
                    <div class="feedback-calendario-cuadricula">
                        @foreach (['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'] as $nombreDia)
                            <div class="feedback-calendario-dia-semana">{{ $nombreDia }}</div>
                        @endforeach
                        @foreach ($this->diasMes($seleccionado['periodos']) as $dia)
                            <div wire:key="feedback-dia-{{ $dia['fecha'] }}" class="feedback-calendario-dia {{ $dia['delMes'] ? '' : 'feedback-calendario-dia-otro' }} {{ $dia['hoy'] ? 'feedback-calendario-dia-hoy' : '' }}">
                                <span class="feedback-calendario-numero">{{ $dia['numero'] }}</span>
                                @if ($dia['delMes'])
                                    @foreach ($dia['eventos'] as $periodo)
                                        <button type="button" wire:key="feedback-evento-{{ $seleccionado['empleado']->id }}-{{ $periodo['clave'] }}" wire:click="abrir({{ $seleccionado['empleado']->id }}, '{{ $periodo['clave'] }}')" class="feedback-evento {{ $periodo['registro']?->fecha_realizada ? 'feedback-evento-registrado' : 'feedback-evento-pendiente' }}">
                                            <span>{{ $periodo['titulo'] }}</span>
                                            <small>{{ $periodo['hasta'] ? 'Primera semana' : ($periodo['registro']?->fecha_realizada ? 'Registrado' : 'Pendiente') }}</small>
                                        </button>
                                    @endforeach
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="feedback-calendario-pie"><span class="feedback-leyenda-pendiente">Pendiente</span><span class="feedback-leyenda-registrado">Registrado</span><span>Los feedbacks mensuales se realizan en los días hábiles de la primera semana.</span></div>
            </section>
        </div>

        @php($actual = collect($seleccionado['periodos'])->first(fn ($p) => $p['clave'] === $clave))
        @if ($dialogoAbierto && $actual)
            <div class="feedback-dialogo-fondo" wire:click.self="cerrar">
                <section class="feedback-dialogo" role="dialog" aria-modal="true" aria-labelledby="feedback-dialogo-titulo">
                    <div class="feedback-dialogo-cabecera">
                        <div>
                            <p class="feedback-calendario-etiqueta">{{ $seleccionado['empleado']->nombreCompleto() }}</p>
                            <h2 id="feedback-dialogo-titulo">{{ $actual['titulo'] }}</h2>
                            <p>{{ $actual['desde']->format('d/m/Y') }}@if ($actual['hasta']) al {{ $actual['hasta']->format('d/m/Y') }}@endif · {{ $actual['registro']?->fecha_realizada ? 'Registrado' : 'Pendiente' }}</p>
                        </div>
                        <button type="button" wire:click="cerrar" class="feedback-dialogo-cerrar" aria-label="Cerrar registro">×</button>
                    </div>
                    <div class="feedback-dialogo-contenido">
                        <div class="feedback-dialogo-sala">
                            <div>
                                <h3>Sala de grabación</h3>
                                <p>Abre el enlace desde un celular. Requiere iniciar sesión como Admin o GTH.</p>
                            </div>
                            <a href="{{ $this->urlSala($seleccionado['empleado']->id, $clave) }}" target="_blank" rel="noopener" class="feedback-boton-sala">{{ $actual['registro']?->audio_ruta ? 'Abrir sala' : 'Abrir sala de grabación' }}</a>
                        </div>
                        @if ($actual['registro']?->audio_ruta)
                            <reproductor-feedback class="feedback-audio" wire:key="feedback-audio-{{ $actual['registro']->id }}" wire:ignore>
                                <audio preload="metadata" src="{{ route('feedback.audio', $actual['registro']) }}" hidden></audio>
                                <button type="button" class="feedback-audio-reproducir" data-audio-reproducir aria-label="Reproducir audio"><span aria-hidden="true"></span></button>
                                <div class="feedback-audio-progreso">
                                    <div class="feedback-audio-onda" data-audio-onda aria-hidden="true"></div>
                                    <input type="range" min="0" max="0" value="0" step="0.1" data-audio-posicion aria-label="Posición del audio" disabled>
                                </div>
                                <span class="feedback-audio-tiempo" data-audio-tiempo>0:00 / 0:00</span>
                                <button type="button" class="feedback-audio-velocidad" data-audio-velocidad aria-label="Velocidad de reproducción: 1×. Pulsar para cambiar">x1</button>
                                <span class="feedback-audio-error" data-audio-error role="status" hidden>No se pudo cargar el audio.</span>
                            </reproductor-feedback>
                            @if (Auth::user()->esAdmin())
                                <section class="feedback-transcripcion" aria-label="Transcripción del audio">
                                    <div class="feedback-transcripcion-cabecera">
                                        <div><h3>Transcripción del audio</h3><p>Se procesa en este servidor. Persona A es la primera voz detectada y Persona B la segunda. La identificación es estimada; revisa el texto con el audio.</p></div>
                                        @if (in_array($actual['registro']->transcripcion_estado, ['pendiente', 'procesando'], true))
                                            <button type="button" wire:click="$refresh" class="feedback-boton-actualizar">Actualizar estado</button>
                                        @elseif ($actual['registro']->transcripcion_estado === 'completada' && ! $actual['registro']->transcripcion_segmentos && $this->motorTranscripcionDisponible())
                                            <button type="button" wire:click="solicitarTranscripcion" wire:confirm="Se reemplazará la transcripción actual por una nueva transcripción automática con separación de voces. ¿Continuar?" wire:loading.attr="disabled" class="feedback-boton-actualizar">Procesar voces</button>
                                        @elseif ($actual['registro']->transcripcion_estado !== 'completada' && $this->motorTranscripcionDisponible())
                                            <button type="button" wire:click="solicitarTranscripcion" wire:loading.attr="disabled" class="feedback-boton-sala"><span wire:loading.remove wire:target="solicitarTranscripcion">{{ $actual['registro']->transcripcion_estado === 'error' ? 'Reintentar transcripción' : 'Transcribir audio' }}</span><span wire:loading wire:target="solicitarTranscripcion">Enviando…</span></button>
                                        @endif
                                    </div>
                                    @if (! $this->motorTranscripcionDisponible())
                                        <p class="feedback-transcripcion-estado">El motor local no está disponible en este servidor.</p>
                                    @elseif ($actual['registro']->transcripcion_estado === 'error')
                                        <p class="feedback-transcripcion-error" role="status">No se pudo completar la transcripción. Puedes reintentarla.</p>
                                    @elseif (in_array($actual['registro']->transcripcion_estado, ['pendiente', 'procesando'], true))
                                        <p class="feedback-transcripcion-estado" role="status">{{ $actual['registro']->transcripcion_estado === 'pendiente' ? 'En cola' : 'Procesando audio' }}. Pulsa «Actualizar estado» para ver el avance.</p>
                                    @elseif ($actual['registro']->transcripcion_estado === 'completada' && ! $actual['registro']->transcripcion)
                                        <p class="feedback-transcripcion-estado" role="status">La transcripción terminó, pero no se detectó voz en el audio.</p>
                                    @elseif (! $actual['registro']->transcripcion)
                                        <p class="feedback-transcripcion-estado">Pulsa «Transcribir audio» para generar el texto.</p>
                                    @endif
                                    @if ($actual['registro']->transcripcion)
                                        @if ($actual['registro']->transcripcion_segmentos)
                                            <div class="feedback-transcripcion-texto feedback-transcripcion-lista">
                                                @foreach ($actual['registro']->transcripcion_segmentos as $segmento)
                                                    <span class="feedback-transcripcion-turno"><span class="feedback-transcripcion-tiempo">{{ $this->marcaTiempo($segmento['desde_ms']) }}</span><strong class="feedback-transcripcion-voz">{{ $this->etiquetaVoz($segmento['voz'] ?? null) }}:</strong>{{ $segmento['texto'] }}</span>
                                                @endforeach
                                            </div>
                                        @else
                                            <div class="feedback-transcripcion-texto">{{ $actual['registro']->transcripcion }}</div>
                                        @endif
                                        @if ($actual['registro']->transcripcion_estado !== 'completada')<p class="feedback-transcripcion-estado">Texto parcial; faltan tramos por procesar.</p>@endif
                                    @endif
                                    @error('transcripcion')<p class="form-error">{{ $message }}</p>@enderror
                                </section>
                            @endif
                        @endif
                        <form wire:submit="guardar" class="feedback-form">
                            <div><label for="feedback-fecha" class="form-label">Fecha de la entrevista</label><input id="feedback-fecha" type="date" wire:model="fechaRealizada" class="form-input">@error('fechaRealizada')<p class="form-error">{{ $message }}</p>@enderror</div>
                            <div><label for="feedback-resumen" class="form-label">Resumen u observaciones</label><textarea id="feedback-resumen" wire:model="resumen" rows="4" class="form-input" placeholder="Acuerdos y puntos de seguimiento"></textarea>@error('resumen')<p class="form-error">{{ $message }}</p>@enderror</div>
                            <div class="feedback-form-pie"><button type="submit" class="feedback-boton-guardar" wire:loading.attr="disabled">Guardar registro</button><span class="text-sm text-emerald-700" role="status">{{ $aviso }}</span></div>
                        </form>
                    </div>
                </section>
            </div>
        @endif
    @else
        <div class="feedback-vacio">No hay trabajadores activos de puesto ejecutivo o supervisor que coincidan con la búsqueda.</div>
    @endif
</div>
