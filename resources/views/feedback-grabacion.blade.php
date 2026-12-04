<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Grabación de feedback · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/feedback-grabacion.js'])
</head>
<body class="bg-app">
    <main class="feedback-sala" data-feedback-sala data-url-subida="{{ route('feedback.subir', ['empleado' => $empleado, 'clave' => $periodo['clave']]) }}">
        <div class="feedback-sala-cabecera">
            <a href="{{ rtrim(config('app.url'), '/') . route('feedback-trabajadores', [], false) }}" class="feedback-enlace">← Volver al registro (red local)</a>
            <span class="text-xs text-slate-500">Acceso solo para RRHH</span>
        </div>
        <div class="feedback-sala-tarjeta">
            <span class="badge badge-slate">Entrevista de RRHH</span>
            <h1 class="mt-3 text-xl font-semibold text-slate-900">{{ $periodo['titulo'] }}</h1>
            <p class="mt-1 text-sm text-slate-600">{{ $empleado->nombreCompleto() }} · {{ $empleado->puesto }}</p>
            <p class="mt-2 text-xs text-slate-500">Programada para {{ $periodo['desde']->format('d/m/Y') }}@if ($periodo['hasta']) a {{ $periodo['hasta']->format('d/m/Y') }}@endif.</p>

            @if ($registro?->audio_ruta)
                <div class="feedback-sala-guardado">
                    <p class="font-semibold text-emerald-800">La grabación ya está guardada.</p>
                    <p class="mt-1 text-xs text-emerald-700">Este registro conserva su audio y no permite reemplazarlo.</p>
                    <audio controls preload="none" src="{{ route('feedback.audio', $registro) }}" class="mt-3 w-full"></audio>
                </div>
            @else
                <div class="feedback-consentimiento">
                    <p class="font-semibold text-slate-800">Antes de comenzar</p>
                    <p class="mt-1 text-sm text-slate-600">Explica al trabajador que la conversación se grabará y se guardará en el ERP para su seguimiento. Pide su consentimiento antes de activar el micrófono.</p>
                    <label class="feedback-consentimiento-check"><input type="checkbox" data-consentimiento> Confirmo que el trabajador y RRHH aceptan la grabación de esta entrevista.</label>
                </div>
                <div class="feedback-grabador">
                    <p class="text-sm text-slate-600">El audio se envía al servidor al detener la grabación. Mantén esta página abierta hasta ver la confirmación de guardado.</p>
                    <p class="feedback-tiempo" data-tiempo>00:00</p>
                    <p data-estado role="status" aria-live="polite" class="text-sm text-slate-600">Micrófono apagado</p>
                    <div class="feedback-controles">
                        <button type="button" data-iniciar class="btn-primary">Iniciar grabación</button>
                        <button type="button" data-detener class="btn-secondary" disabled>Detener y guardar</button>
                        <button type="button" data-reintentar class="btn-secondary" hidden>Reintentar envío</button>
                    </div>
                    <p class="text-xs text-slate-500">Tamaño máximo: 90 MB. Usa una conexión estable; si falla el envío, puedes reintentarlo sin salir de esta página.</p>
                </div>
            @endif
        </div>
    </main>
</body>
</html>
