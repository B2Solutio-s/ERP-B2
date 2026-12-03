<?php

use App\Models\Empleado;
use App\Models\InventarioItem;
use App\Models\InventarioMovimiento;
use App\Services\ActaEquipos;
use App\Services\CodigoBarras;
use App\Services\Inventario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Inventario de chips y equipos, con historial de cambios. Solo administrador. */
new #[Layout('layouts.panel', ['title' => 'Inventario'])] class extends Component
{
    private const MAXIMO_LISTA = 200;

    public string $tipo = 'chip';

    /** 'equipos' | 'cargo' | 'historial' */
    public string $vista = 'equipos';

    public string $buscar = '';

    public string $filtroEstado = '';

    // Panel (alta o detalle)
    public bool $panelAbierto = false;

    public ?int $itemId = null;

    /** @var array<string, string> */
    public array $f = [];

    public string $asignarA = '';

    public string $nota = '';

    /** Chip o celular elegido para unirlo con el que está abierto. */
    public string $vincularCon = '';

    /** Al devolver o mover un celular: sacarle el chip en vez de que vaya con él. */
    public bool $retirarChip = false;

    public string $mensaje = '';

    public bool $mensajeError = false;

    /** Equipo cuyo código de barras se está mostrando. */
    public ?int $barrasId = null;

    // Cargo de equipos por trabajador
    public string $cargoEmpleado = '';

    public string $cargoFecha = '';

    // Registro masivo de chips
    public bool $masivoAbierto = false;

    public string $masivoTexto = '';

    public string $masivoOperador = '';

    public string $masivoFecha = '';

    public string $masivoObservacion = '';

    public function mount(): void
    {
        $this->exigirAdmin();
        $this->cargoFecha = $this->hoy();
    }

    private function exigirAdmin(): void
    {
        abort_unless(Auth::user()?->esAdmin(), 403);
    }

    private function servicio(): Inventario
    {
        return app(Inventario::class);
    }

    private function hoy(): string
    {
        return Carbon::now('America/Lima')->toDateString();
    }

    private function avisar(string $texto, bool $error = false): void
    {
        $this->mensaje = $texto;
        $this->mensajeError = $error;
    }

    public function elegirTipo(string $tipo): void
    {
        if (isset(Inventario::TIPOS[$tipo])) {
            $this->tipo = $tipo;
            $this->reset(['buscar', 'filtroEstado', 'mensaje']);
        }
    }

    public function elegirEstado(string $estado): void
    {
        $this->filtroEstado = $this->filtroEstado === $estado ? '' : $estado;
    }

    private function formularioVacio(): array
    {
        return ['tipo' => $this->tipo, 'identificador' => '', 'numero' => '', 'operador' => '', 'marca' => '', 'modelo' => '', 'costo' => '', 'observacion' => '', 'fecha_ingreso' => $this->hoy()];
    }

    public function nuevo(): void
    {
        $this->exigirAdmin();
        $this->resetErrorBag();
        $this->reset(['itemId', 'asignarA', 'nota', 'mensaje', 'vincularCon', 'retirarChip']);
        $this->f = $this->formularioVacio();
        $this->panelAbierto = true;
    }

    public function abrir(int $id): void
    {
        $this->exigirAdmin();
        $item = InventarioItem::find($id);

        if (! $item) {
            return;
        }

        $this->resetErrorBag();
        $this->reset(['asignarA', 'nota', 'mensaje', 'vincularCon', 'retirarChip']);
        $this->itemId = $item->id;
        $this->tipo = $item->tipo;
        $this->cargar($item);
        $this->panelAbierto = true;
    }

    private function cargar(InventarioItem $item): void
    {
        $this->f = [
            'tipo' => $item->tipo,
            'identificador' => (string) $item->identificador,
            'numero' => (string) $item->numero,
            'operador' => (string) $item->operador,
            'marca' => (string) $item->marca,
            'modelo' => (string) $item->modelo,
            'costo' => (string) $item->costo,
            'observacion' => (string) $item->observacion,
            'fecha_ingreso' => (string) $item->fecha_ingreso?->toDateString(),
        ];
    }

    public function cerrar(): void
    {
        $this->panelAbierto = false;
        $this->reset(['itemId', 'f', 'asignarA', 'nota', 'vincularCon', 'retirarChip']);
        $this->resetErrorBag();
    }

    public function guardar(): void
    {
        $this->exigirAdmin();
        $this->resetErrorBag();
        $esNuevo = ! $this->itemId;
        $r = $this->servicio()->guardar($this->f, $this->itemId);

        foreach ($r['errores'] as $campo => $texto) {
            $this->addError("f.{$campo}", $texto);
        }

        if (! $r['ok']) {
            return;
        }

        $this->itemId = $r['item']->id;
        $this->cargar($r['item']);

        // Al registrar uno nuevo se puede asignar enseguida desde el mismo panel.
        $this->avisar($esNuevo ? 'Registrado como '.$r['item']->codigo().'. Ya puedes asignarlo aquí abajo.' : 'Cambios guardados.');
    }

    public function asignar(): void
    {
        $this->exigirAdmin();
        $r = $this->servicio()->asignar((int) $this->itemId, (int) $this->asignarA, $this->nota);
        $this->avisar($r['mensaje'], ! $r['ok']);

        if ($r['ok']) {
            $this->reset(['asignarA', 'nota']);
        }
    }

    public function cambiarEstado(string $estado): void
    {
        $this->exigirAdmin();
        $r = $this->servicio()->cambiarEstado((int) $this->itemId, $estado, $this->nota, $this->retirarChip);
        $this->avisar($r['mensaje'], ! $r['ok']);

        if ($r['ok']) {
            $this->reset(['nota', 'vincularCon', 'retirarChip']);
        }
    }

    public function vincular(): void
    {
        $this->exigirAdmin();
        $abierto = InventarioItem::find($this->itemId);
        $otro = (int) $this->vincularCon;
        $r = $abierto?->tipo === 'celular'
            ? $this->servicio()->vincular($otro, $abierto->id, $this->nota)
            : $this->servicio()->vincular((int) $abierto?->id, $otro, $this->nota);
        $this->avisar($r['mensaje'], ! $r['ok']);

        if ($r['ok']) {
            $this->reset(['vincularCon', 'nota']);
        }
    }

    public function desvincular(): void
    {
        $this->exigirAdmin();
        $abierto = InventarioItem::with('chip')->find($this->itemId);
        $r = $this->servicio()->desvincular((int) ($abierto?->tipo === 'celular' ? $abierto->chip?->id : $abierto?->id), $this->nota);
        $this->avisar($r['mensaje'], ! $r['ok']);

        if ($r['ok']) {
            $this->reset(['nota', 'retirarChip']);
        }
    }

    /** Chips o celulares que se pueden unir con el que está abierto. */
    private function candidatos(?InventarioItem $actual): \Illuminate\Support\Collection
    {
        if (! $actual || ! in_array($actual->tipo, ['chip', 'celular'], true) || ! in_array($actual->estado, ['disponible', 'asignado'], true)
            || ($actual->tipo === 'chip' ? $actual->celular_id : $actual->chip)) {
            return collect();
        }

        $mismaPersona = fn ($q) => $q->where('estado', 'asignado')->where('empleado_id', $actual->empleado_id);
        $consulta = InventarioItem::with('empleado');

        if ($actual->tipo === 'celular') {
            return $consulta->where('tipo', 'chip')->whereNull('celular_id')
                ->where(function ($q) use ($actual, $mismaPersona) {
                    $q->where('estado', 'disponible');
                    if ($actual->estado === 'asignado') {
                        $q->orWhere($mismaPersona);
                    }
                })->orderByRaw("estado = 'asignado' desc")->orderBy('numero')->get();
        }

        $consulta->where('tipo', 'celular')->whereDoesntHave('chip');
        $actual->estado === 'asignado'
            ? $consulta->where($mismaPersona)
            : $consulta->whereIn('estado', ['disponible', 'asignado']);

        return $consulta->orderBy('id')->get();
    }

    public function verBarras(int $id): void
    {
        $this->exigirAdmin();
        $this->barrasId = InventarioItem::whereKey($id)->exists() ? $id : null;
    }

    public function cerrarBarras(): void
    {
        $this->barrasId = null;
    }

    public function descargarBarras()
    {
        $this->exigirAdmin();
        $item = InventarioItem::findOrFail($this->barrasId);
        $png = app(CodigoBarras::class)->png($item->codigo());

        return response()->streamDownload(fn () => print($png), $item->codigo().'.png', ['Content-Type' => 'image/png']);
    }

    public function verCargo(int $empleadoId): void
    {
        $this->exigirAdmin();
        $this->cerrar();
        $this->cargoEmpleado = (string) $empleadoId;
        $this->vista = 'cargo';
    }

    public function descargarCargo()
    {
        $this->exigirAdmin();
        $this->resetErrorBag();
        $empleado = Empleado::find((int) $this->cargoEmpleado);

        if (! $empleado || app(ActaEquipos::class)->equipos($empleado->id)->isEmpty()) {
            $this->addError('cargoEmpleado', 'Elige un trabajador que tenga equipos asignados.');

            return null;
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->cargoFecha)) {
            $this->addError('cargoFecha', 'Elige la fecha del acta.');

            return null;
        }

        $acta = app(ActaEquipos::class)->generar($empleado, $this->cargoFecha);

        return response()->download($acta['ruta'], $acta['nombre'])->deleteFileAfterSend();
    }

    /** Datos de la vista "Cargo por trabajador". */
    private function datosCargo(\Illuminate\Support\Collection $empleados): array
    {
        $acta = app(ActaEquipos::class);
        $cantidades = InventarioItem::where('estado', 'asignado')->whereNotNull('empleado_id')
            ->selectRaw('empleado_id, count(*) as n')->groupBy('empleado_id')->pluck('n', 'empleado_id');
        $equipos = $this->cargoEmpleado !== '' ? $acta->equipos((int) $this->cargoEmpleado) : collect();

        return [
            'conEquipos' => $empleados->filter(fn ($e) => $cantidades->has($e->id))->values(),
            'cantidades' => $cantidades,
            'cargoFilas' => $acta->filas($equipos),
            'cargoCostos' => $acta->costos($equipos),
            'cargoSinCosto' => $acta->sinCosto($equipos),
        ];
    }

    public function abrirMasivo(): void
    {
        $this->exigirAdmin();
        $this->reset(['masivoTexto', 'masivoOperador', 'masivoObservacion', 'mensaje']);
        $this->masivoFecha = $this->hoy();
        $this->masivoAbierto = true;
    }

    public function cerrarMasivo(): void
    {
        $this->masivoAbierto = false;
        $this->masivoTexto = '';
    }

    public function registrarMasivo(): void
    {
        $this->exigirAdmin();
        $r = $this->servicio()->crearChips($this->masivoTexto, [
            'operador' => $this->masivoOperador,
            'fecha_ingreso' => $this->masivoFecha,
            'observacion' => $this->masivoObservacion,
        ]);

        if ($r['creados'] === 0) {
            $this->avisar('No se registró ningún chip: revisa las líneas en rojo.', true);

            return;
        }

        $this->tipo = 'chip';
        $this->masivoAbierto = false;
        $this->masivoTexto = '';
        $this->avisar($r['creados'].($r['creados'] === 1 ? ' chip registrado' : ' chips registrados').($r['omitidos'] ? ' · '.$r['omitidos'].' líneas con error no se registraron.' : '.'));
    }

    private function sinTildes(?string $texto): string
    {
        return Str::lower(Str::ascii(trim((string) $texto)));
    }

    /** El historial antiguo guardó códigos INV-0001: se muestran con el código actual del equipo. */
    private function conCodigosActuales(\Illuminate\Support\Collection $movimientos): \Illuminate\Support\Collection
    {
        $equipos = InventarioItem::get(['id', 'tipo', 'correlativo'])->keyBy('id');

        return $movimientos->each(function (InventarioMovimiento $m) use ($equipos) {
            $m->detalle = preg_replace_callback('/\bINV-(\d{4,})\b/', fn (array $c) => $equipos->get((int) $c[1])?->codigo() ?? $c[0], $m->detalle);
        });
    }

    public function with(): array
    {
        $porTipo = InventarioItem::query()->selectRaw('tipo, count(*) as n')->groupBy('tipo')->pluck('n', 'tipo');
        $porEstado = InventarioItem::where('tipo', $this->tipo)->selectRaw('estado, count(*) as n')->groupBy('estado')->pluck('n', 'estado');

        $empleados = Empleado::with('periodosContrato')->orderBy('apellido_paterno')->orderBy('apellido_materno')->orderBy('nombres')->get();
        // Cesado = su último periodo de contrato está cesado: sirve para avisar que todavía tiene equipos.
        $cesados = $empleados->filter(fn ($e) => (bool) $e->periodosContrato->first()?->cese)->pluck('id')->flip();

        $items = collect();
        $total = 0;

        if ($this->vista === 'equipos') {
            $palabras = array_filter(preg_split('/\s+/u', $this->sinTildes($this->buscar)));
            $filtrados = InventarioItem::with(['empleado', 'celular', 'chip'])->where('tipo', $this->tipo)
                ->when($this->filtroEstado !== '', fn ($q) => $this->filtroEstado === 'en_celular'
                    ? $q->whereNotNull('celular_id')
                    : $q->where('estado', $this->filtroEstado))
                ->orderByDesc('id')->get()
                ->filter(function (InventarioItem $i) use ($palabras) {
                    $texto = $this->sinTildes(implode(' ', [$i->codigo(), $i->identificador, $i->numero, $i->marca, $i->modelo, $i->operador, $i->empleado?->nombreCompleto(), $i->empleado?->documento_identidad, $i->celular?->codigo(), $i->chip?->numero]));

                    return collect($palabras)->every(fn ($p) => str_contains($texto, $p));
                });
            $total = $filtrados->count();
            $items = $filtrados->take(self::MAXIMO_LISTA)->values();
        }

        $actual = $this->panelAbierto && $this->itemId ? InventarioItem::with(['empleado', 'celular', 'chip', 'movimientos.usuario'])->find($this->itemId) : null;

        if ($actual) {
            $this->conCodigosActuales($actual->movimientos);
        }

        $barras = $this->barrasId ? InventarioItem::find($this->barrasId) : null;

        return ($this->vista === 'cargo' ? $this->datosCargo($empleados) : []) + [
            'barras' => $barras,
            'barrasImagen' => $barras ? 'data:image/png;base64,'.base64_encode(app(CodigoBarras::class)->png($barras->codigo())) : '',
            'porTipo' => $porTipo,
            'porEstado' => $porEstado,
            'enCelular' => $this->tipo === 'chip' ? InventarioItem::where('tipo', 'chip')->whereNotNull('celular_id')->count() : 0,
            'items' => $items,
            'total' => $total,
            'actual' => $actual,
            'candidatos' => $this->candidatos($actual),
            'conPareja' => in_array($this->tipo, ['chip', 'celular'], true),
            'empleados' => $empleados->reject(fn ($e) => $cesados->has($e->id)),
            'cesados' => $cesados,
            'movimientos' => $this->vista === 'historial'
                ? $this->conCodigosActuales(InventarioMovimiento::with(['item', 'usuario'])->orderByDesc('id')->limit(self::MAXIMO_LISTA)->get())
                : collect(),
            'analisis' => $this->masivoAbierto ? $this->servicio()->analizarChips($this->masivoTexto) : collect(),
            'esChip' => $this->tipo === 'chip',
            'etiquetaId' => Inventario::etiquetaIdentificador($this->tipo),
            'singular' => Inventario::SINGULAR[$this->tipo],
        ];
    }
};
?>

<div class="space-y-5">
    {{-- Tipos --}}
    <div class="flex flex-wrap items-center gap-3">
        <span class="inline-flex flex-wrap rounded-lg bg-slate-100 p-1 text-sm" role="group" aria-label="Tipo de equipo">
            @foreach (\App\Services\Inventario::TIPOS as $clave => $nombre)
                <button type="button" wire:click="elegirTipo('{{ $clave }}')" class="rounded-md px-3 py-1 font-semibold {{ $tipo === $clave ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500' }}" aria-pressed="{{ $tipo === $clave ? 'true' : 'false' }}">{{ $nombre }} <span class="text-xs text-slate-400">{{ $porTipo[$clave] ?? 0 }}</span></button>
            @endforeach
        </span>
        <span class="ml-auto inline-flex rounded-lg bg-slate-100 p-1 text-sm" role="group" aria-label="Vista">
            <button type="button" wire:click="$set('vista', 'equipos')" class="rounded-md px-3 py-1 font-semibold {{ $vista === 'equipos' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500' }}">Inventario</button>
            <button type="button" wire:click="$set('vista', 'cargo')" class="rounded-md px-3 py-1 font-semibold {{ $vista === 'cargo' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500' }}">Cargo por trabajador</button>
            <button type="button" wire:click="$set('vista', 'historial')" class="rounded-md px-3 py-1 font-semibold {{ $vista === 'historial' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500' }}">Historial de cambios</button>
        </span>
    </div>

    @if ($mensaje !== '' && ! $panelAbierto && ! $masivoAbierto)
        <div class="gc-aviso {{ $mensajeError ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-800' }}" role="status">{{ $mensaje }}</div>
    @endif

    @if ($vista === 'equipos')
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 {{ $esChip ? 'xl:grid-cols-7' : 'xl:grid-cols-6' }}">
            <button type="button" wire:click="elegirEstado('')" class="gc-etapa {{ $filtroEstado === '' ? 'gc-etapa-activa' : '' }}">
                <span class="block text-xs font-semibold text-slate-500">Total</span>
                <span class="mt-1 block text-2xl font-bold text-slate-900">{{ $porEstado->sum() }}</span>
            </button>
            @foreach (\App\Services\Inventario::ESTADOS as $clave => $nombre)
                <button type="button" wire:key="estado-{{ $clave }}" wire:click="elegirEstado('{{ $clave }}')" class="gc-etapa {{ $filtroEstado === $clave ? 'gc-etapa-activa' : '' }}">
                    <span class="block text-xs font-semibold text-slate-500">{{ $nombre }}</span>
                    <span class="mt-1 block text-2xl font-bold text-slate-900">{{ $porEstado[$clave] ?? 0 }}</span>
                </button>
            @endforeach
            @if ($esChip)
                <button type="button" wire:key="estado-en-celular" wire:click="elegirEstado('en_celular')" class="gc-etapa {{ $filtroEstado === 'en_celular' ? 'gc-etapa-activa' : '' }}">
                    <span class="block text-xs font-semibold text-slate-500">En un celular</span>
                    <span class="mt-1 block text-2xl font-bold text-slate-900">{{ $enCelular }}</span>
                </button>
            @endif
        </div>

        <div class="gc-filtros">
            <input type="search" wire:model.live.debounce.300ms="buscar" class="form-input min-w-[16rem] flex-1" placeholder="Buscar por {{ $etiquetaId }}{{ $esChip ? ', número' : ', marca' }}, trabajador o DNI" aria-label="Buscar">
            @if ($esChip)
                <button type="button" wire:click="abrirMasivo" class="gc-btn gc-btn-ghost">Registro masivo</button>
            @endif
            <button type="button" wire:click="nuevo" class="gc-btn gc-btn-primary">+ Registrar {{ mb_strtolower($singular) }}</button>
        </div>

        <div class="card-panel overflow-x-auto !p-0">
            <table class="data-table w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-left">Código</th>
                        <th class="text-left">{{ $etiquetaId }}</th>
                        <th class="text-left">{{ $esChip ? 'Número' : 'Marca y modelo' }}</th>
                        @if ($conPareja)
                            <th class="text-left">{{ $esChip ? '¿En un celular?' : 'Chip puesto' }}</th>
                        @endif
                        <th class="text-left">Estado</th>
                        <th class="text-left">Asignado a</th>
                        <th class="text-left">Ingreso</th>
                        <th class="text-right">Costo S/</th>
                        <th class="text-left">Código de barras</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $i)
                        <tr wire:key="item-{{ $i->id }}" wire:click="abrir({{ $i->id }})" class="cursor-pointer hover:bg-slate-50">
                            <td class="whitespace-nowrap font-semibold text-slate-500">{{ $i->codigo() }}</td>
                            <td class="whitespace-nowrap font-mono text-slate-900">{{ $i->identificador ?: '—' }}</td>
                            <td class="whitespace-nowrap">
                                @if ($esChip)
                                    <span class="font-semibold text-slate-900">{{ $i->numero }}</span>
                                    @if ($i->operador) <span class="text-xs text-slate-400">{{ $i->operador }}</span> @endif
                                @else
                                    {{ trim($i->marca.' '.$i->modelo) ?: '—' }}
                                @endif
                            </td>
                            @if ($conPareja)
                                <td class="whitespace-nowrap">
                                    @if ($esChip && $i->celular)
                                        <span class="badge badge-green">Sí</span>
                                    @elseif ($esChip)
                                        <span class="badge badge-slate">No</span>
                                    @elseif ($i->chip)
                                        <span class="font-semibold text-slate-900">{{ $i->chip->numero }}</span>
                                    @else
                                        <span class="text-slate-400">—</span>
                                    @endif
                                </td>
                            @endif
                            <td><span class="badge badge-{{ \App\Services\Inventario::TONOS[$i->estado] }}">{{ \App\Services\Inventario::ESTADOS[$i->estado] }}</span></td>
                            <td>
                                @if ($i->empleado)
                                    <span class="font-medium text-slate-800">{{ $i->empleado->nombreCompleto() }}</span>
                                    @if ($cesados->has($i->empleado_id))
                                        <span class="badge badge-rose ml-1" title="El trabajador está cesado y todavía figura con este equipo">Cesado</span>
                                    @endif
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-slate-500">{{ $i->fecha_ingreso?->format('d/m/Y') }}</td>
                            <td class="whitespace-nowrap text-right">{{ $i->costo !== null ? number_format((float) $i->costo, 2) : '—' }}</td>
                            <td><button type="button" wire:click.stop="verBarras({{ $i->id }})" class="gc-btn gc-btn-ghost gc-btn-mini">Ver</button></td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $conPareja ? 9 : 8 }}" class="py-8 text-center text-sm text-slate-400">No hay {{ mb_strtolower(\App\Services\Inventario::TIPOS[$tipo]) }} con estos filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($total > $items->count())
            <p class="text-center text-sm text-slate-500">Mostrando {{ $items->count() }} de {{ $total }}: usa el buscador para acotar.</p>
        @endif
    @elseif ($vista === 'cargo')
        <div class="gc-filtros">
            <select wire:model.live="cargoEmpleado" class="form-input min-w-[16rem] flex-1" aria-label="Trabajador">
                <option value="">Elige al trabajador…</option>
                @foreach ($conEquipos as $e)
                    <option value="{{ $e->id }}">{{ $e->nombreCompleto() }} · {{ $e->documento_identidad }} · {{ $cantidades[$e->id] }} asignado(s){{ $cesados->has($e->id) ? ' · CESADO' : '' }}</option>
                @endforeach
            </select>
            <label class="flex items-center gap-2 text-sm text-slate-600">Fecha del acta
                <input type="date" wire:model="cargoFecha" class="form-input">
            </label>
            <button type="button" wire:click="descargarCargo" class="gc-btn gc-btn-primary" wire:loading.attr="disabled" wire:target="descargarCargo,cargoEmpleado" @disabled($cargoFilas === [])>Descargar cargo (Word)</button>
        </div>
        @error('cargoEmpleado') <p class="form-error">{{ $message }}</p> @enderror
        @error('cargoFecha') <p class="form-error">{{ $message }}</p> @enderror

        @if ($cargoFilas === [])
            <div class="card-panel text-center text-sm text-slate-400">{{ $conEquipos->isEmpty() ? 'Todavía nadie tiene equipos asignados.' : 'Elige un trabajador para ver lo que saldrá en su cargo.' }}</div>
        @else
            @if ($cargoSinCosto->isNotEmpty())
                <div class="gc-aviso bg-amber-50 text-amber-800">
                    Falta el costo en:
                    @foreach ($cargoSinCosto as $s)
                        <button type="button" wire:key="sin-costo-{{ $s->id }}" wire:click="abrir({{ $s->id }})" class="font-semibold underline">{{ \App\Services\Inventario::SINGULAR[$s->tipo] }} {{ $s->codigo() }}</button>{{ $loop->last ? '.' : ',' }}
                    @endforeach
                    Si descargas así, ese importe quedará en blanco para escribirlo a mano.
                </div>
            @endif
            <div class="card-panel overflow-x-auto !p-0">
                <table class="data-table w-full text-sm">
                    <thead><tr><th class="text-left">Cantidad</th><th class="text-left">Descripción</th><th class="text-left">Modelo</th><th class="text-left">Nro. interno</th><th class="text-left">Número</th></tr></thead>
                    <tbody>
                        @foreach ($cargoFilas as $fila)
                            <tr wire:key="cargo-{{ $fila['interno'] }}"><td>{{ $fila['cantidad'] }}</td><td>{{ $fila['descripcion'] }}</td><td>{{ $fila['modelo'] }}</td><td class="font-semibold text-slate-700">{{ $fila['interno'] }}</td><td>{{ $fila['numero'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($cargoCostos as $linea)
                    <div class="card-panel" wire:key="costo-{{ $loop->index }}">
                        <span class="block text-xs font-semibold text-slate-500">{{ $linea['etiqueta'] }}</span>
                        <span class="mt-1 block text-lg font-bold text-slate-900">{{ $linea['total'] !== null ? 'S/ '.number_format($linea['total'], 2) : '—' }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    @else
        <div class="card-panel overflow-x-auto !p-0">
            <table class="data-table w-full text-sm">
                <thead>
                    <tr><th class="text-left">Fecha</th><th class="text-left">Equipo</th><th class="text-left">Qué pasó</th><th class="text-left">Nota</th><th class="text-left">Quién</th></tr>
                </thead>
                <tbody>
                    @forelse ($movimientos as $m)
                        <tr wire:key="mov-{{ $m->id }}" wire:click="abrir({{ $m->item_id }})" class="cursor-pointer hover:bg-slate-50">
                            <td class="whitespace-nowrap text-xs text-slate-500">{{ $m->created_at->timezone('America/Lima')->format('d/m/Y H:i') }}</td>
                            <td class="whitespace-nowrap"><span class="font-semibold text-slate-700">{{ $m->item?->codigo() }}</span> <span class="text-xs text-slate-400">{{ \App\Services\Inventario::SINGULAR[$m->item?->tipo] ?? '' }} {{ $m->item?->numero }}</span></td>
                            <td>{{ $m->detalle }}</td>
                            <td class="text-xs text-slate-500">{{ $m->nota }}</td>
                            <td class="whitespace-nowrap text-xs text-slate-500">{{ $m->usuario?->name ?? 'Sistema' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-8 text-center text-sm text-slate-400">Todavía no hay movimientos.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif

    {{-- Panel: alta o detalle --}}
    @if ($panelAbierto)
        <div class="gc-drawer" wire:key="panel-inventario" wire:click.self="cerrar" wire:keydown.escape.window="cerrar">
            <div class="gc-drawer-panel" role="dialog" aria-modal="true" aria-label="Equipo del inventario">
                <div class="flex shrink-0 items-start gap-4 border-b border-slate-200 px-6 py-4">
                    <div class="min-w-0 flex-1">
                        <h2 class="truncate text-lg font-bold text-slate-900">{{ $actual ? $singular.' '.$actual->codigo() : 'Registrar '.mb_strtolower($singular) }}</h2>
                        @if ($actual)
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <span class="badge badge-{{ \App\Services\Inventario::TONOS[$actual->estado] }}">{{ \App\Services\Inventario::ESTADOS[$actual->estado] }}</span>
                                @if ($actual->empleado)
                                    <span class="text-sm text-slate-600">{{ $actual->empleado->nombreCompleto() }} · desde el {{ $actual->asignado_at?->timezone('America/Lima')->format('d/m/Y') }}</span>
                                @endif
                            </div>
                        @endif
                    </div>
                    @if ($actual)
                        <button type="button" wire:click="verBarras({{ $actual->id }})" class="gc-btn gc-btn-ghost">Código de barras</button>
                        @if ($actual->empleado)
                            <button type="button" wire:click="verCargo({{ $actual->empleado_id }})" class="gc-btn gc-btn-ghost">Cargo de equipos</button>
                        @endif
                    @endif
                    <button type="button" wire:click="cerrar" class="gc-btn gc-btn-ghost" aria-label="Cerrar">Cerrar ✕</button>
                </div>

                <div class="gc-drawer-body">
                    @if ($mensaje !== '')
                        <div class="gc-aviso {{ $mensajeError ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-800' }}" role="status">{{ $mensaje }}</div>
                    @endif

                    <form wire:submit="guardar" class="space-y-4">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <x-forms.field :label="$etiquetaId.($esChip ? '' : ' (opcional)')" name="f.identificador" />
                            @if ($esChip)
                                <x-forms.field label="Número" name="f.numero" />
                                <x-forms.select label="Operador (opcional)" name="f.operador" :options="array_combine(\App\Services\Inventario::OPERADORES, \App\Services\Inventario::OPERADORES)" />
                            @else
                                <x-forms.field label="Marca" name="f.marca" />
                                <x-forms.field label="Modelo" name="f.modelo" />
                            @endif
                            <x-forms.field label="Costo S/ (opcional)" name="f.costo" />
                            <x-forms.field label="Fecha de ingreso" name="f.fecha_ingreso" type="date" />
                            <x-forms.textarea label="Observación (opcional)" name="f.observacion" :span="true" :rows="2" />
                        </div>
                        <button type="submit" class="gc-btn gc-btn-primary" wire:loading.attr="disabled" wire:target="guardar">{{ $actual ? 'Guardar cambios' : 'Registrar' }}</button>
                    </form>

                    @if ($actual)
                        @php($pareja = $actual->tipo === 'chip' ? $actual->celular : $actual->chip)
                        @php($chipDentro = $actual->tipo === 'chip' && $pareja)
                        @php($conChip = $actual->tipo === 'celular' && $pareja)

                        @if ($actual->tipo === 'chip' && $actual->estado === 'extraviado')
                            <div class="gc-aviso bg-amber-50 text-amber-800">Chip extraviado: confirma que la línea {{ $actual->numero }} esté bloqueada con el operador.</div>
                        @endif

                        @if (in_array($actual->tipo, ['chip', 'celular'], true) && ($pareja || in_array($actual->estado, ['disponible', 'asignado'], true)))
                            <section class="space-y-3 rounded-xl p-4 ring-1 ring-slate-200" wire:key="pareja-{{ $actual->id }}">
                                <h3 class="text-sm font-bold text-slate-900">{{ $actual->tipo === 'chip' ? 'Celular donde está puesto' : 'Chip puesto' }}</h3>

                                @if ($pareja)
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="min-w-0 flex-1 text-sm text-slate-700">
                                            <span class="font-semibold">{{ $pareja->codigo() }}</span>
                                            · {{ $pareja->tipo === 'chip' ? $pareja->numero.' '.$pareja->operador : (trim($pareja->marca.' '.$pareja->modelo) ?: 'Celular').($pareja->identificador ? ' · '.$pareja->identificador : '') }}
                                        </span>
                                        <button type="button" wire:click="abrir({{ $pareja->id }})" class="gc-btn gc-btn-ghost">Abrir</button>
                                        <button type="button" wire:click="desvincular" wire:confirm="¿Retirar el chip del celular? Los dos conservan su estado." class="gc-btn gc-btn-ghost">Retirar chip</button>
                                    </div>
                                @elseif ($candidatos->isEmpty())
                                    <p class="text-sm text-slate-400">{{ $actual->tipo === 'chip' ? 'No hay celulares libres de chip que le correspondan.' : 'No hay chips libres que le correspondan.' }}</p>
                                @else
                                    <div class="flex flex-wrap gap-2">
                                        <select wire:model="vincularCon" class="form-input min-w-[14rem] flex-1" aria-label="{{ $actual->tipo === 'chip' ? 'Celular' : 'Chip' }}">
                                            <option value="">{{ $actual->tipo === 'chip' ? 'Elige el celular…' : 'Elige el chip…' }}</option>
                                            @foreach ($candidatos as $c)
                                                <option value="{{ $c->id }}">{{ $c->codigo() }} · {{ $c->tipo === 'chip' ? $c->numero : (trim($c->marca.' '.$c->modelo) ?: 'Celular') }}{{ $c->empleado ? ' · '.$c->empleado->nombreCompleto() : ' · en stock' }}</option>
                                            @endforeach
                                        </select>
                                        <button type="button" wire:click="vincular" class="gc-btn gc-btn-primary">{{ $actual->tipo === 'chip' ? 'Poner en el celular' : 'Poner chip' }}</button>
                                    </div>
                                @endif
                            </section>
                        @endif

                        <section class="space-y-3 rounded-xl p-4 ring-1 ring-slate-200">
                            <h3 class="text-sm font-bold text-slate-900">{{ $actual->estado === 'disponible' && ! $chipDentro ? 'Asignar a un trabajador' : 'Cambiar su situación' }}</h3>

                            @if ($chipDentro)
                                <p class="text-sm text-slate-500">Se asigna y se devuelve junto con el celular {{ $pareja->codigo() }}. Si lo marcas en reparación, extraviado o de baja, sale del celular.</p>
                            @elseif ($actual->estado === 'disponible')
                                <select wire:model="asignarA" class="form-input" aria-label="Trabajador">
                                    <option value="">Elige al trabajador…</option>
                                    @foreach ($empleados as $e)
                                        <option value="{{ $e->id }}">{{ $e->nombreCompleto() }} · {{ $e->documento_identidad }}</option>
                                    @endforeach
                                </select>
                            @endif

                            <input type="text" wire:model="nota" maxlength="500" class="form-input" placeholder="Nota (obligatoria para extraviado o de baja)" aria-label="Nota">

                            @if ($conChip)
                                <label class="flex items-start gap-2 text-sm text-slate-700">
                                    <input type="checkbox" wire:model.live="retirarChip" class="mt-1">
                                    <span>Retirar el chip {{ $pareja->numero }} en este cambio
                                        <span class="block text-xs text-slate-400">Sin marcar, el chip va con el celular. Marcado: al devolver, el chip vuelve a stock por separado; en reparación o extraviado, el chip sigue como estaba. Al dar de baja siempre se retira.</span>
                                    </span>
                                </label>
                            @endif

                            @php($sufijo = $chipDentro ? ' El chip saldrá del celular.' : ($conChip ? ($retirarChip ? ' El chip se retirará del celular.' : ' El chip va con el celular.') : ''))

                            <div class="flex flex-wrap gap-2">
                                @if (! $chipDentro)
                                    @if ($actual->estado === 'disponible')
                                        <button type="button" wire:click="asignar" class="gc-btn gc-btn-primary">Asignar{{ $conChip ? ' con su chip' : '' }}</button>
                                    @elseif ($actual->estado === 'asignado')
                                        <button type="button" wire:click="cambiarEstado('disponible')" wire:confirm="¿Registrar la devolución? Quedará disponible.{{ $sufijo }}" class="gc-btn gc-btn-primary">Registrar devolución</button>
                                    @else
                                        <button type="button" wire:click="cambiarEstado('disponible')" class="gc-btn gc-btn-primary">Volver a disponible</button>
                                    @endif
                                @endif
                                @if ($actual->estado !== 'reparacion')
                                    <button type="button" wire:click="cambiarEstado('reparacion')" wire:confirm="¿Marcar en reparación?{{ $sufijo }}" class="gc-btn gc-btn-ghost">En reparación</button>
                                @endif
                                @if ($actual->estado !== 'extraviado')
                                    <button type="button" wire:click="cambiarEstado('extraviado')" wire:confirm="¿Marcar como extraviado?{{ $sufijo }}" class="gc-btn gc-btn-ghost">Extraviado</button>
                                @endif
                                @if ($actual->estado !== 'baja')
                                    <button type="button" wire:click="cambiarEstado('baja')" wire:confirm="¿Dar de baja?{{ $conChip ? ' El chip se retirará del celular.' : $sufijo }}" class="gc-btn gc-btn-danger">Dar de baja</button>
                                @endif
                            </div>
                        </section>

                        <section class="space-y-2">
                            <h3 class="text-sm font-bold text-slate-900">Historial</h3>
                            @foreach ($actual->movimientos->sortByDesc('id') as $m)
                                <div wire:key="hist-{{ $m->id }}" class="flex gap-3 text-sm">
                                    <span class="w-32 shrink-0 text-xs text-slate-400">{{ $m->created_at->timezone('America/Lima')->format('d/m/Y H:i') }}</span>
                                    <span class="min-w-0 flex-1 text-slate-700">
                                        {{ $m->detalle }} <span class="text-xs text-slate-400">· {{ $m->usuario?->name ?? 'Sistema' }}</span>
                                        @if ($m->nota)
                                            <span class="block text-xs text-slate-500">{{ $m->nota }}</span>
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                        </section>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Código de barras --}}
    @if ($barras)
        <div class="gc-drawer" wire:key="barras-{{ $barras->id }}" wire:click.self="cerrarBarras">
            <div class="gc-drawer-panel" role="dialog" aria-modal="true" aria-label="Código de barras">
                <div class="flex shrink-0 items-start gap-4 border-b border-slate-200 px-6 py-4">
                    <div class="min-w-0 flex-1">
                        <h2 class="text-lg font-bold text-slate-900">Código de barras {{ $barras->codigo() }}</h2>
                        <p class="mt-1 text-sm text-slate-500">{{ \App\Services\Inventario::SINGULAR[$barras->tipo] }} {{ $barras->tipo === 'chip' ? $barras->numero : trim($barras->marca.' '.$barras->modelo) }}</p>
                    </div>
                    <button type="button" wire:click="cerrarBarras" class="gc-btn gc-btn-ghost" aria-label="Cerrar">Cerrar ✕</button>
                </div>
                <div class="gc-drawer-body">
                    <img src="{{ $barrasImagen }}" alt="Código de barras {{ $barras->codigo() }}" class="mx-auto w-full max-w-sm rounded-lg ring-1 ring-slate-200">
                </div>
                <div class="gc-drawer-pie">
                    <button type="button" wire:click="descargarBarras" class="gc-btn gc-btn-primary">Descargar imagen</button>
                    <button type="button" wire:click="cerrarBarras" class="gc-btn gc-btn-ghost">Cerrar</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Registro masivo de chips --}}
    @if ($masivoAbierto)
        <div class="gc-drawer" wire:key="masivo-inventario" wire:click.self="cerrarMasivo" wire:keydown.escape.window="cerrarMasivo">
            <div class="gc-drawer-panel" role="dialog" aria-modal="true" aria-label="Registro masivo de chips">
                <div class="flex shrink-0 items-start gap-4 border-b border-slate-200 px-6 py-4">
                    <div class="min-w-0 flex-1">
                        <h2 class="text-lg font-bold text-slate-900">Registro masivo de chips</h2>
                        <p class="mt-1 text-sm text-slate-500">Una línea por chip con su IDSIM y su número. Puedes copiar las dos columnas desde Excel (con la columna IDSIM en formato Texto).</p>
                    </div>
                    <button type="button" wire:click="cerrarMasivo" class="gc-btn gc-btn-ghost" aria-label="Cerrar">Cerrar ✕</button>
                </div>

                <div class="gc-drawer-body">
                    @if ($mensaje !== '')
                        <div class="gc-aviso {{ $mensajeError ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-800' }}" role="status">{{ $mensaje }}</div>
                    @endif

                    <textarea wire:model.live.debounce.400ms="masivoTexto" rows="8" class="form-input font-mono text-sm" placeholder="8951101234567890123	987654321&#10;8951101234567890124	987654322" aria-label="Líneas de chips"></textarea>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <x-forms.select label="Operador de todos (opcional)" name="masivoOperador" :options="array_combine(\App\Services\Inventario::OPERADORES, \App\Services\Inventario::OPERADORES)" />
                        <x-forms.field label="Fecha de ingreso" name="masivoFecha" type="date" />
                        <x-forms.field label="Observación para todos (opcional)" name="masivoObservacion" :span="true" />
                    </div>

                    @if ($analisis->isNotEmpty())
                        @php($correctas = $analisis->whereNull('error')->count())
                        <p class="text-sm font-semibold text-slate-700">{{ $correctas }} listos para registrar @if ($analisis->count() > $correctas) · <span class="text-rose-600">{{ $analisis->count() - $correctas }} con error</span> @endif</p>
                        <div class="max-h-72 overflow-y-auto rounded-xl ring-1 ring-slate-200">
                            <table class="data-table w-full text-xs">
                                <thead><tr><th class="text-left">#</th><th class="text-left">IDSIM</th><th class="text-left">Número</th><th class="text-left">Revisión</th></tr></thead>
                                <tbody>
                                    @foreach ($analisis as $a)
                                        <tr wire:key="linea-{{ $a['linea'] }}" class="{{ $a['error'] ? 'bg-rose-50' : '' }}">
                                            <td>{{ $a['linea'] }}</td>
                                            <td class="font-mono">{{ $a['identificador'] ?: '—' }}</td>
                                            <td>{{ $a['numero'] ?: '—' }}</td>
                                            <td class="{{ $a['error'] ? 'text-rose-700' : 'text-emerald-700' }}">{{ $a['error'] ?: 'Correcto' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>

                <div class="gc-drawer-pie">
                    <button type="button" wire:click="registrarMasivo" wire:loading.attr="disabled" wire:target="registrarMasivo,masivoTexto" class="gc-btn gc-btn-primary">
                        <span wire:loading.remove wire:target="registrarMasivo">Registrar {{ $analisis->whereNull('error')->count() ?: '' }} chips</span>
                        <span wire:loading wire:target="registrarMasivo">Registrando…</span>
                    </button>
                    <button type="button" wire:click="cerrarMasivo" class="gc-btn gc-btn-ghost">Cancelar</button>
                </div>
            </div>
        </div>
    @endif
</div>
