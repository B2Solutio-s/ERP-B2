<?php

use App\Models\WhatsappExtraccion;
use App\Services\ExtraccionLeads;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Extracción de leads del WhatsApp Business de RRHH: botón para que el bot cargue a Gestión de candidatos a quienes
 * escribieron (con sus CV), QR cuando la sesión de WhatsApp se cerró y resumen de cada extracción. Solo administrador.
 */
new #[Layout('layouts.panel', ['title' => 'Extracción de leads'])] class extends Component
{
    public string $desde = '';

    /** Extracción que se está siguiendo para abrir su resumen apenas termine. */
    public ?int $siguiendoId = null;

    /** Extracción cuyo resumen está abierto. */
    public ?int $resumenId = null;

    public string $aviso = '';

    public function mount(): void
    {
        $this->exigirAcceso();
        $this->desde = $this->servicio()->desdeSugerido();
        $this->siguiendoId = $this->servicio()->activa()?->id;
    }

    private function exigirAcceso(): void
    {
        abort_unless(Auth::user()?->esAdmin(), 403);
    }

    private function servicio(): ExtraccionLeads
    {
        return app(ExtraccionLeads::class);
    }

    public function extraer(): void
    {
        $this->exigirAcceso();
        $this->aviso = '';
        $this->validate(['desde' => ['required', 'date', 'before_or_equal:today']], [], ['desde' => 'fecha desde']);

        try {
            $this->siguiendoId = $this->servicio()->solicitar(Auth::user(), $this->desde)->id;
        } catch (\RuntimeException $e) {
            $this->aviso = $e->getMessage();
        }
    }

    /** Se llama cada pocos segundos mientras hay una extracción en curso. */
    public function revisar(): void
    {
        if ($this->siguiendoId && WhatsappExtraccion::whereKey($this->siguiendoId)->where('estado', '!=', 'pendiente')->exists()) {
            $this->resumenId = $this->siguiendoId;
            $this->siguiendoId = null;
        }
    }

    public function verResumen(int $id): void
    {
        $this->exigirAcceso();
        $this->resumenId = $id;
    }

    public function cerrarResumen(): void
    {
        $this->resumenId = null;
    }

    public function datos(): array
    {
        $servicio = $this->servicio();
        $bot = $servicio->estadoBot();
        $activa = $servicio->activa();
        $resumen = $this->resumenId ? WhatsappExtraccion::with('solicitadoPor')->find($this->resumenId) : null;

        return [
            'bot' => $bot,
            'activa' => $activa,
            // El estado del bot solo describe la extracción en curso si habla de ella.
            'enCurso' => $activa && $bot['extraccionId'] === $activa->id ? $bot : null,
            'historial' => WhatsappExtraccion::with('solicitadoPor')->latest('id')->limit(15)->get(),
            'resumen' => $resumen,
            'filas' => collect($resumen?->detalle ?? [])->sortBy(fn ($f) => ['nuevo' => 0, 'existente' => 1][$f['resultado']] ?? 2)->values(),
        ];
    }
};
?>

<div class="space-y-5">
    @php($d = $this->datos())
    @php($bot = $d['bot'])

    @if ($siguiendoId)
        <div wire:poll.3s="revisar" class="hidden" aria-hidden="true"></div>
    @endif

    <div class="grid gap-5 lg:grid-cols-3">
        {{-- Estado de la conexión con WhatsApp --}}
        <section class="card-panel-compact space-y-3" aria-label="Estado de WhatsApp">
            <h2 class="form-section-title">WhatsApp de RRHH</h2>
            <div class="flex flex-wrap gap-2">
                @if ($bot['activo'])
                    <x-ui.badge color="green">Servicio encendido</x-ui.badge>
                @else
                    <x-ui.badge color="rose">Servicio apagado</x-ui.badge>
                @endif
                @if ($bot['sesion'] === 'vinculada')
                    <x-ui.badge color="green">Sesión vinculada</x-ui.badge>
                @elseif ($bot['sesion'] === 'sin_vincular')
                    <x-ui.badge color="amber">Sesión cerrada</x-ui.badge>
                @endif
            </div>
            @if (! $bot['activo'])
                <p class="text-sm text-slate-500">El bot no está corriendo en el servidor. Se enciende solo en unos minutos; si sigue así, avisa a sistemas.</p>
            @elseif ($bot['sesion'] === 'sin_vincular')
                <p class="text-sm text-slate-500">Pulsa «Extraer leads» y escanea el QR que aparecerá con el celular de RRHH: WhatsApp Business › ⋮ › Dispositivos vinculados.</p>
            @else
                <p class="text-sm text-slate-500">Solo lee: no envía mensajes ni marca chats como leídos. Revisa los chats con calma, así que puede tardar unos minutos.</p>
            @endif
        </section>

        {{-- Solicitar una extracción --}}
        <section class="card-panel-compact space-y-4 lg:col-span-2" aria-label="Extraer leads">
            <h2 class="form-section-title">Extraer leads</h2>

            @if ($d['activa'])
                @php($ec = $d['enCurso'])
                <div class="el-progreso" role="status">
                    <svg class="h-5 w-5 shrink-0 animate-spin text-primary" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                    <div class="min-w-0">
                        <p class="font-semibold text-slate-800">Extracción en curso</p>
                        <p class="text-sm text-slate-500">{{ $ec['mensaje'] ?? 'Esperando al bot…' }}</p>
                        @if (! empty($ec['progreso']['total']))
                            <div class="gth-bar-track mt-2 w-64 max-w-full">
                                <div class="gth-bar-fill" style="width: {{ round(100 * $ec['progreso']['hechos'] / $ec['progreso']['total']) }}%"></div>
                            </div>
                        @endif
                    </div>
                </div>

                @if ($ec && $ec['fase'] === 'qr' && $ec['qr'])
                    <div class="el-qr">
                        <img src="{{ $ec['qr'] }}" alt="Código QR para vincular WhatsApp" class="h-64 w-64">
                        <div class="space-y-2 text-sm text-slate-600">
                            <p class="font-semibold text-slate-800">La sesión de WhatsApp se cerró</p>
                            <ol class="list-decimal space-y-1 pl-5">
                                <li>En el celular de RRHH abre <strong>WhatsApp Business</strong>.</li>
                                <li>Toca <strong>⋮ › Dispositivos vinculados › Vincular un dispositivo</strong>.</li>
                                <li>Apunta la cámara a este código. Se renueva solo cada pocos segundos.</li>
                            </ol>
                            <p class="text-xs text-slate-400">Al vincular, la extracción continúa sola.</p>
                        </div>
                    </div>
                @endif
            @else
                <div class="flex flex-wrap items-end gap-3">
                    <div class="w-48">
                        <x-forms.field label="Revisar mensajes desde" name="desde" type="date" />
                    </div>
                    <button type="button" wire:click="extraer" wire:loading.attr="disabled" wire:target="extraer" class="gc-btn gc-btn-primary" @disabled(! $bot['activo'])>
                        <span wire:loading.remove wire:target="extraer">Extraer leads</span>
                        <span wire:loading wire:target="extraer">Enviando…</span>
                    </button>
                </div>
                <p class="text-xs text-slate-400">Toma a quienes escribieron desde esa fecha (no a los contactos guardados en el celular), los carga en Gestión de candidatos con fuente WHATSAPP y guarda los documentos e imágenes que enviaron. Si alguien ya estaba registrado, solo se le suman los archivos nuevos.</p>
            @endif

            @if ($aviso !== '')
                <div class="gc-aviso bg-rose-50 text-rose-700" role="alert">{{ $aviso }}</div>
            @endif
        </section>
    </div>

    {{-- Historial --}}
    <section class="card-panel-compact" aria-label="Extracciones anteriores">
        <h2 class="form-section-title mb-3">Extracciones anteriores</h2>
        @if ($d['historial']->isEmpty())
            <p class="text-sm text-slate-400">Todavía no se ha hecho ninguna extracción.</p>
        @else
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Fecha</th><th>Desde</th><th>Pedida por</th><th>Estado</th>
                            <th class="text-right">Nuevos</th><th class="text-right">Ya existían</th><th class="text-right">Archivos</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($d['historial'] as $e)
                            <tr wire:key="ext-{{ $e->id }}">
                                <td>{{ $e->created_at->timezone('America/Lima')->format('d/m/Y H:i') }}</td>
                                <td>{{ $e->desde->timezone('America/Lima')->format('d/m/Y') }}</td>
                                <td>{{ $e->solicitadoPor?->name ?? '—' }}</td>
                                <td>
                                    @if ($e->estado === 'terminado')
                                        <x-ui.badge color="green">Terminada</x-ui.badge>
                                    @elseif ($e->estado === 'error')
                                        <x-ui.badge color="rose">Error</x-ui.badge>
                                    @else
                                        <x-ui.badge color="amber">En curso</x-ui.badge>
                                    @endif
                                </td>
                                <td class="text-right">{{ $e->nuevos }}</td>
                                <td class="text-right">{{ $e->existentes }}</td>
                                <td class="text-right">{{ $e->archivos }}</td>
                                <td class="text-right">
                                    @if ($e->estado !== 'pendiente')
                                        <button type="button" wire:click="verResumen({{ $e->id }})" class="gc-btn gc-btn-ghost gc-btn-mini">Ver</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Resumen de una extracción (se abre solo al terminar) --}}
    @if ($d['resumen'])
        @php($r = $d['resumen'])
        <div class="el-modal" wire:key="el-resumen-{{ $r->id }}" wire:click.self="cerrarResumen" wire:keydown.escape.window="cerrarResumen">
            <div class="el-modal-panel" role="dialog" aria-modal="true" aria-labelledby="el-resumen-titulo">
                <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-6 py-4">
                    <div>
                        <h2 id="el-resumen-titulo" class="text-lg font-bold text-slate-900">
                            {{ $r->estado === 'error' ? 'La extracción no terminó' : 'Extracción terminada' }}
                        </h2>
                        <p class="text-sm text-slate-500">
                            {{ $r->created_at->timezone('America/Lima')->format('d/m/Y H:i') }} · mensajes desde el {{ $r->desde->timezone('America/Lima')->format('d/m/Y') }}
                        </p>
                    </div>
                    <button type="button" wire:click="cerrarResumen" class="gc-btn gc-btn-ghost gc-btn-mini" aria-label="Cerrar">✕</button>
                </div>

                <div class="min-h-0 flex-1 space-y-5 overflow-y-auto px-6 py-5">
                    @if ($r->estado === 'error')
                        <div class="gc-aviso bg-rose-50 text-rose-700" role="alert">{{ $r->error }}</div>
                    @else
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <div class="stat-tile"><p class="stat-tile-value">{{ $r->nuevos }}</p><p class="stat-tile-label">Candidatos nuevos</p></div>
                            <div class="stat-tile"><p class="stat-tile-value">{{ $r->existentes }}</p><p class="stat-tile-label">Ya registrados</p></div>
                            <div class="stat-tile"><p class="stat-tile-value">{{ $r->archivos }}</p><p class="stat-tile-label">Archivos guardados</p></div>
                            <div class="stat-tile"><p class="stat-tile-value">{{ $r->omitidos }}</p><p class="stat-tile-label">No se cargaron</p></div>
                        </div>
                        <p class="text-xs text-slate-400">Se revisaron {{ $r->chats_revisados }} {{ $r->chats_revisados === 1 ? 'chat' : 'chats' }}. «No se cargaron»: contactos guardados en el celular, trabajadores de la empresa o personas que ocultan su número y no tienen usuario. Si alguien oculta su número pero tiene usuario (@…), se registra con su usuario; y si envió su CV en PDF, el celular se toma de ahí.</p>

                        @if ($d['filas']->isEmpty())
                            <p class="text-sm text-slate-500">No había mensajes nuevos de postulantes en ese periodo.</p>
                        @else
                            <div class="overflow-x-auto">
                                <table class="data-table">
                                    <thead>
                                        <tr><th>Celular</th><th>Usuario</th><th>Perfil de WhatsApp</th><th>Resultado</th><th class="text-right">Mensajes</th><th class="text-right">Documentos</th><th></th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($d['filas'] as $i => $f)
                                            <tr wire:key="el-fila-{{ $i }}">
                                                <td class="font-medium">{{ $f['celular'] ?: 'Oculto' }}@if ($f['del_cv'] ?? false) <span class="text-xs font-normal text-slate-400">(del CV)</span>@endif</td>
                                                <td>{{ ($f['usuario'] ?? '') ?: '—' }}</td>
                                                <td>{{ $f['perfil'] ?: '—' }}</td>
                                                <td>
                                                    @switch($f['resultado'])
                                                        @case('nuevo') <x-ui.badge color="green">Nuevo</x-ui.badge> @break
                                                        @case('existente') <x-ui.badge color="slate">Ya registrado</x-ui.badge> @break
                                                        @case('trabajador') <x-ui.badge color="amber">Es trabajador</x-ui.badge> @break
                                                        @default <x-ui.badge color="amber">Sin número ni usuario</x-ui.badge>
                                                    @endswitch
                                                </td>
                                                <td class="text-right">{{ $f['mensajes'] }}</td>
                                                <td class="text-right">
                                                    @if ($f['archivos'] > 0)
                                                        <span class="font-semibold text-slate-800">{{ $f['archivos'] }}</span>
                                                        @if ($f['resultado'] === 'existente')
                                                            <span class="text-xs text-slate-400">({{ $f['archivos_nuevos'] }} nuevos)</span>
                                                        @endif
                                                    @else
                                                        <span class="text-slate-400">No</span>
                                                    @endif
                                                </td>
                                                <td class="text-right">
                                                    @if ($f['candidato_id'])
                                                        <a href="{{ route('gestion-candidatos', ['abrir' => $f['candidato_id']]) }}" class="gc-btn gc-btn-ghost gc-btn-mini">Abrir</a>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    @endif
                </div>

                <div class="gc-drawer-pie justify-end">
                    <a href="{{ route('gestion-candidatos') }}" class="gc-btn gc-btn-ghost">Ir a Gestión de candidatos</a>
                    <button type="button" wire:click="cerrarResumen" class="gc-btn gc-btn-primary">Cerrar</button>
                </div>
            </div>
        </div>
    @endif
</div>
