<?php

namespace App\Services;

use App\Models\CandidatoDocumento;
use App\Models\CandidatoReclutamiento;
use App\Models\User;
use App\Models\WhatsappExtraccion;
use App\Observers\CandidatoReclutamientoObserver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Extracción de leads del WhatsApp Business de RRHH.
 *
 * El bot (scripts/whatsapp-bot, corre en el servidor fuera de Docker) y el ERP se hablan por archivos en
 * storage/app/private/whatsapp/:
 *   solicitud.json        ← el ERP pide una extracción (id y desde cuándo)
 *   estado.json           ← el bot informa su estado cada pocos segundos (fase, QR si hace falta vincular)
 *   lotes/{id}.json       ← el bot deja lo que encontró (números, mensajes, archivos)
 *   archivos/{id}/…       ← documentos e imágenes que envió cada persona
 * Al terminar, el bot ejecuta `php artisan whatsapp:importar {id}`, que llama a importar().
 */
class ExtraccionLeads
{
    public const CARPETA = 'whatsapp';

    public const FUENTE = 'WHATSAPP';

    /** Prefijo del «tipo» de los documentos que llegan por WhatsApp (uno por mensaje, para no repetirlos). */
    public const TIPO_DOCUMENTO = 'whatsapp-';

    /** Una extracción pendiente más antigua que esto se da por perdida (el bot se cayó a mitad). */
    private const MINUTOS_VIGENCIA = 40;

    /** Segundos sin latido para dar el servicio por apagado. */
    private const SEGUNDOS_LATIDO = 30;

    private const MAXIMO_OBSERVACIONES = 1900;

    private const NOTA_DEL_CV = 'Celular tomado de su CV (WhatsApp no lo comparte)';

    private function disco()
    {
        return Storage::disk('local');
    }

    // ---------------------------------------------------------------
    // Estado del bot y solicitudes
    // ---------------------------------------------------------------

    /**
     * @return array{activo: bool, fase: string, mensaje: string, qr: ?string, sesion: string, extraccionId: ?int, progreso: ?array}
     */
    public function estadoBot(): array
    {
        $ruta = self::CARPETA.'/estado.json';
        $estado = $this->disco()->exists($ruta) ? json_decode((string) $this->disco()->get($ruta), true) : null;
        $latido = isset($estado['latido']) ? Carbon::parse($estado['latido']) : null;

        return [
            'activo' => $latido !== null && $latido->diffInSeconds(now(), true) <= self::SEGUNDOS_LATIDO,
            'fase' => (string) ($estado['fase'] ?? 'inactivo'),
            'mensaje' => (string) ($estado['mensaje'] ?? ''),
            'qr' => isset($estado['qr']) && str_starts_with((string) $estado['qr'], 'data:image/png;base64,') ? $estado['qr'] : null,
            'sesion' => (string) ($estado['sesion'] ?? 'desconocida'),
            'extraccionId' => isset($estado['extraccion_id']) ? (int) $estado['extraccion_id'] : null,
            'progreso' => $estado['progreso'] ?? null,
        ];
    }

    public function activa(): ?WhatsappExtraccion
    {
        return WhatsappExtraccion::where('estado', 'pendiente')
            ->where('created_at', '>=', now()->subMinutes(self::MINUTOS_VIGENCIA))
            ->latest('id')
            ->first();
    }

    /** Desde cuándo revisar por defecto: el día de la última extracción terminada, o ayer. */
    public function desdeSugerido(): string
    {
        $ultima = WhatsappExtraccion::where('estado', 'terminado')->latest('id')->first();

        return ($ultima?->created_at ?? now()->subDay())->copy()->timezone('America/Lima')->toDateString();
    }

    /** Registra la solicitud y se la deja al bot. $fecha: día (America/Lima) desde cuyo inicio se revisan los chats. */
    public function solicitar(User $usuario, string $fecha): WhatsappExtraccion
    {
        if ($this->activa()) {
            throw new RuntimeException('Ya hay una extracción en curso. Espera a que termine.');
        }

        if (! $this->estadoBot()['activo']) {
            throw new RuntimeException('El servicio del bot de WhatsApp no está encendido en el servidor. Avisa a sistemas.');
        }

        $desde = Carbon::parse($fecha, 'America/Lima')->startOfDay();

        if ($desde->isFuture()) {
            throw new RuntimeException('La fecha «desde» no puede ser futura.');
        }

        // Pendientes viejas que el bot nunca cerró: se marcan para que no queden colgadas en el historial.
        WhatsappExtraccion::where('estado', 'pendiente')
            ->where('created_at', '<', now()->subMinutes(self::MINUTOS_VIGENCIA))
            ->update(['estado' => 'error', 'error' => 'El bot no respondió.', 'terminado_at' => now()]);

        $extraccion = WhatsappExtraccion::create([
            'solicitado_por_id' => $usuario->id,
            'desde' => $desde->copy()->utc(),
            'estado' => 'pendiente',
        ]);

        $this->disco()->put(self::CARPETA.'/solicitud.json', json_encode([
            'extraccion_id' => $extraccion->id,
            'desde' => $desde->copy()->utc()->toIso8601String(),
        ]));

        return $extraccion;
    }

    public function marcarError(WhatsappExtraccion $extraccion, string $mensaje): void
    {
        $extraccion->update(['estado' => 'error', 'error' => Str::limit($mensaje, 500), 'terminado_at' => now()]);
    }

    // ---------------------------------------------------------------
    // Importación del lote que dejó el bot
    // ---------------------------------------------------------------

    /**
     * Crea los candidatos nuevos (fuente WHATSAPP) y adjunta sus archivos; a los que ya existían solo se les suman los
     * archivos nuevos. No se crea a quien no tiene número visible ni a quien es trabajador de la empresa.
     */
    public function importar(WhatsappExtraccion $extraccion): WhatsappExtraccion
    {
        $rutaLote = self::CARPETA."/lotes/{$extraccion->id}.json";

        if (! $this->disco()->exists($rutaLote)) {
            throw new RuntimeException("No existe el lote {$rutaLote}.");
        }

        $lote = json_decode((string) $this->disco()->get($rutaLote), true, 512, JSON_THROW_ON_ERROR);
        $trabajadores = $this->celularesDeTrabajadores();
        $detalle = [];
        $cuenta = ['nuevos' => 0, 'existentes' => 0, 'archivos' => 0, 'omitidos' => 0];

        CandidatoReclutamientoObserver::$origen = 'Extracción de leads (WhatsApp)';

        try {
            foreach ($lote['leads'] ?? [] as $lead) {
                $fila = DB::transaction(fn () => $this->importarLead($lead, $trabajadores, $extraccion));
                $detalle[] = $fila;
                $cuenta[match ($fila['resultado']) {
                    'nuevo' => 'nuevos',
                    'existente' => 'existentes',
                    default => 'omitidos',
                }]++;
                $cuenta['archivos'] += $fila['archivos_nuevos'];
            }
        } finally {
            CandidatoReclutamientoObserver::$origen = null;
        }

        // Contactos guardados en la agenda del celular de RRHH: el bot no los toma como leads.
        $cuenta['omitidos'] += (int) ($lote['omitidos_agenda'] ?? 0);

        $extraccion->update($cuenta + [
            'estado' => 'terminado',
            'terminado_at' => now(),
            'chats_revisados' => (int) ($lote['chats_revisados'] ?? count($detalle)),
            'detalle' => $detalle,
            'error' => null,
        ]);

        // Los archivos ya quedaron copiados en la carpeta de cada candidato: no se guarda una segunda copia.
        $this->disco()->deleteDirectory(self::CARPETA."/archivos/{$extraccion->id}");

        return $extraccion->refresh();
    }

    /** @return array<string, mixed> fila del resumen */
    private function importarLead(array $lead, array $trabajadores, WhatsappExtraccion $extraccion): array
    {
        $celular = $this->celular((string) ($lead['numero'] ?? ''));
        $usuario = $this->usuario((string) ($lead['usuario'] ?? ''));

        // Si WhatsApp no comparte su número, sirve el que la persona puso en su CV. Si ese número es de un trabajador
        // (suele ser una referencia) se descarta, para no dejar fuera al postulante.
        $delCv = false;

        if ($celular === '') {
            $celularCv = $this->celular((string) ($lead['numero_cv'] ?? ''));

            if ($celularCv !== '' && ! in_array($this->clave($celularCv), $trabajadores, true)) {
                $celular = $celularCv;
                $delCv = true;
            }
        }

        $fila = [
            'celular' => $celular,
            'del_cv' => $delCv,
            'usuario' => $usuario,
            'perfil' => Str::limit((string) ($lead['nombre_perfil'] ?? ''), 60, ''),
            'mensajes' => count($lead['mensajes'] ?? []),
            'archivos' => count($this->archivosValidos($lead, $extraccion)),
            'archivos_nuevos' => 0,
            'candidato_id' => null,
        ];

        // Sin número visible se usa el nombre de usuario (@…), como ya se registra a mano en «Celular o usuario».
        if ($celular === '' && $usuario === '') {
            return $fila + ['resultado' => 'sin_numero'];
        }

        if ($celular !== '' && in_array($this->clave($celular), $trabajadores, true)) {
            return $fila + ['resultado' => 'trabajador'];
        }

        $porCelular = fn () => $celular !== '' ? $this->buscarPorCelular($celular) : null;
        $porUsuario = fn () => $usuario !== '' ? $this->buscarPorUsuario($usuario) : null;
        $candidato = $delCv ? ($porUsuario() ?? $porCelular()) : ($porCelular() ?? $porUsuario());
        $resultado = $candidato ? 'existente' : 'nuevo';

        if (! $candidato) {
            $servicio = app(GestionCandidatos::class);
            $primer = Carbon::parse($lead['primer_mensaje'] ?? now())->timezone('America/Lima');
            $payload = $servicio->payload([
                'fecha_gestion' => $primer->toDateString(),
                'numero_celular' => $celular,
                'usuario_whatsapp' => $usuario,
                'observaciones' => $this->observaciones($lead, $primer, count($this->archivosValidos($lead, $extraccion)), $delCv),
            ]);
            $candidato = CandidatoReclutamiento::create($payload + ['fuente' => self::FUENTE]);
        } else {
            $this->completarContacto($candidato, $celular, $usuario, $delCv);
        }

        $fila['candidato_id'] = $candidato->id;
        $fila['archivos_nuevos'] = $this->adjuntarArchivos($candidato, $this->archivosValidos($lead, $extraccion), $extraccion);

        return $fila + ['resultado' => $resultado];
    }

    /** Observaciones del candidato nuevo: de dónde vino, su nombre de perfil y lo que escribió. */
    private function observaciones(array $lead, Carbon $primer, int $archivos, bool $delCv): string
    {
        $partes = ['WhatsApp '.$primer->format('d/m/Y H:i')];

        if ($delCv) {
            $partes[] = self::NOTA_DEL_CV;
        }

        if (filled($lead['nombre_perfil'] ?? null)) {
            $partes[] = 'Perfil: '.$lead['nombre_perfil'];
        }

        $textos = collect($lead['mensajes'] ?? [])
            ->pluck('texto')
            ->map(fn ($t) => trim(preg_replace('/\s+/u', ' ', (string) $t)))
            ->filter()
            ->map(fn ($t) => '«'.$t.'»');

        if ($textos->isNotEmpty()) {
            $partes[] = 'Escribió: '.$textos->implode(' ');
        }

        if ($archivos > 0) {
            $partes[] = "Envió {$archivos} ".($archivos === 1 ? 'archivo' : 'archivos').' (ver «Archivos de WhatsApp»)';
        }

        return Str::limit(implode(' · ', $partes), self::MAXIMO_OBSERVACIONES);
    }

    /** Copia los archivos del lote a la carpeta del candidato; los que ya estaban (mismo mensaje) no se repiten. */
    private function adjuntarArchivos(CandidatoReclutamiento $candidato, array $archivos, WhatsappExtraccion $extraccion): int
    {
        $nuevos = 0;

        foreach ($archivos as $archivo) {
            $origen = (string) $archivo['ruta'];
            $tipo = self::TIPO_DOCUMENTO.substr(sha1((string) ($archivo['mensaje_id'] ?? $origen)), 0, 16);

            if (CandidatoDocumento::where('reclutamiento_candidato_id', $candidato->id)->where('tipo', $tipo)->exists()) {
                continue;
            }

            $extension = Str::lower(pathinfo($origen, PATHINFO_EXTENSION)) ?: 'bin';
            $destino = "candidato-documentos/{$candidato->id}/{$tipo}.{$extension}";
            $this->disco()->copy($origen, $destino);

            $fecha = Carbon::parse($archivo['fecha'] ?? now())->timezone('America/Lima');
            $nombre = filled($archivo['nombre_original'] ?? null)
                ? Str::limit((string) $archivo['nombre_original'], 180, '')
                : (($archivo['tipo'] ?? '') === 'image' ? 'Imagen' : 'Documento').' de WhatsApp '.$fecha->format('d-m-Y H.i').'.'.$extension;

            CandidatoDocumento::create([
                'reclutamiento_candidato_id' => $candidato->id,
                'tipo' => $tipo,
                'nombre_original' => $nombre,
                'ruta' => $destino,
                'mime_type' => $archivo['mime'] ?? null,
                'tamano' => $this->disco()->size($destino),
                'subido_por_id' => $extraccion->solicitado_por_id,
            ]);
            $nuevos++;
        }

        return $nuevos;
    }

    /** Archivos del lead que de verdad se pueden adjuntar: descargados por el bot dentro de la carpeta de esta extracción. */
    private function archivosValidos(array $lead, WhatsappExtraccion $extraccion): array
    {
        return array_values(array_filter($lead['archivos'] ?? [], function ($a) use ($extraccion) {
            $ruta = (string) ($a['ruta'] ?? '');

            return $ruta !== '' && ! str_contains($ruta, '..')
                && str_starts_with($ruta, self::CARPETA."/archivos/{$extraccion->id}/")
                && $this->disco()->exists($ruta);
        }));
    }

    /** Archivos de WhatsApp de un candidato, en el orden en que llegaron. */
    public function archivosDe(int $candidatoId): array
    {
        return CandidatoDocumento::where('reclutamiento_candidato_id', $candidatoId)
            ->where('tipo', 'like', self::TIPO_DOCUMENTO.'%')
            ->orderBy('id')
            ->get()
            ->values()
            ->map(fn (CandidatoDocumento $d, int $i) => [
                'id' => $d->id,
                'titulo' => 'CV '.($i + 1),
                'nombre' => $d->nombre_original,
                'esImagen' => str_starts_with((string) $d->mime_type, 'image/'),
                'esWord' => in_array(Str::lower(pathinfo($d->ruta, PATHINFO_EXTENSION)), ['doc', 'docx'], true),
                'tamano' => $d->tamano ? max(1, (int) round($d->tamano / 1024)).' KB' : '',
                'fecha' => $d->created_at?->copy()->timezone('America/Lima')->format('d/m/Y H:i'),
            ])
            ->all();
    }

    // ---------------------------------------------------------------
    // Números
    // ---------------------------------------------------------------

    /** Número de WhatsApp (51987654321) → celular como lo guarda el ERP (987654321); los extranjeros quedan completos. */
    public function celular(string $numero): string
    {
        $digitos = preg_replace('/\D+/', '', $numero);

        if (preg_match('/^51(9\d{8})$/', $digitos, $m)) {
            return $m[1];
        }

        return $digitos;
    }

    private function clave(string $celular): string
    {
        return substr(preg_replace('/\D+/', '', $celular), -9);
    }

    public function usuario(string $valor): string
    {
        return app(GestionCandidatos::class)->usuarioWhatsapp($valor);
    }

    /** Candidato con ese usuario en su columna, o registrado antes con el usuario en «Celular o usuario». */
    private function buscarPorUsuario(string $usuario): ?CandidatoReclutamiento
    {
        return CandidatoReclutamiento::query()
            ->where(fn ($q) => $q->where('usuario_whatsapp', $usuario)
                ->orWhereRaw('LOWER(TRIM(COALESCE(numero_celular, ""))) IN (?, ?)', [$usuario, ltrim($usuario, '@')]))
            ->oldest('id')
            ->first();
    }

    /**
     * A un candidato que ya existía se le completa lo que falte para contactarlo (nunca se borra lo que tiene): el
     * usuario si no lo tenía, y el celular si estaba vacío o si en su lugar habían anotado el usuario.
     */
    private function completarContacto(CandidatoReclutamiento $candidato, string $celular, string $usuario, bool $delCv): void
    {
        $cambios = [];
        $actual = trim((string) $candidato->numero_celular);
        $usuarioEnCelular = app(GestionCandidatos::class)->usuarioWhatsapp($actual);
        $celularEsUsuario = $actual !== '' && ! preg_match('/\d{6,}/', $actual) && $usuarioEnCelular !== '';

        if (blank($candidato->usuario_whatsapp) && ($usuario !== '' || $celularEsUsuario)) {
            $cambios['usuario_whatsapp'] = $usuario !== '' ? $usuario : $usuarioEnCelular;
        }

        if ($celular !== '' && ($actual === '' || $celularEsUsuario)) {
            $cambios['numero_celular'] = $celular;

            if ($delCv) {
                $cambios['observaciones'] = Str::limit(
                    collect([$candidato->observaciones, self::NOTA_DEL_CV])->filter()->implode(' · '),
                    self::MAXIMO_OBSERVACIONES,
                );
            }
        }

        if ($cambios) {
            $candidato->update($cambios);
        }
    }

    private function buscarPorCelular(string $celular): ?CandidatoReclutamiento
    {
        return CandidatoReclutamiento::query()
            ->whereRaw("RIGHT(REGEXP_REPLACE(COALESCE(numero_celular, ''), '[^0-9]', ''), 9) = ?", [$this->clave($celular)])
            ->oldest('id')
            ->first();
    }

    /** @return list<string> últimos 9 dígitos de los celulares de los trabajadores */
    private function celularesDeTrabajadores(): array
    {
        return DB::table('empleados')
            ->select(['celular_llamadas', 'celular_whatsapp'])
            ->get()
            ->flatMap(fn ($e) => [$e->celular_llamadas, $e->celular_whatsapp])
            ->map(fn ($c) => substr(preg_replace('/\D+/', '', (string) $c), -9))
            ->filter(fn ($c) => strlen($c) === 9)
            ->unique()
            ->values()
            ->all();
    }
}
