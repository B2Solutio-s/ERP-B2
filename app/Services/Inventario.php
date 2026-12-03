<?php

namespace App\Services;

use App\Models\Empleado;
use App\Models\InventarioItem;
use App\Models\InventarioMovimiento;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Reglas del inventario. Todo cambio deja una línea en el historial.
 *  - Chips: el IDSIM y el número son obligatorios y no se repiten.
 *  - Solo se asigna lo disponible; para pasarlo a otra persona primero se devuelve.
 *  - En reparación, extraviado o de baja se libera al trabajador (queda en el historial quién lo tenía).
 *  - Un celular lleva como máximo un chip. Mientras están unidos, el chip tiene la misma situación y el mismo
 *    trabajador que el celular: se asigna, se devuelve y cambia de estado con él.
 */
class Inventario
{
    public const TIPOS = [
        'chip' => 'Chips', 'celular' => 'Celulares', 'laptop' => 'Laptops',
        'monitor' => 'Monitores', 'teclado' => 'Teclados', 'cpu' => 'CPUs', 'audifono' => 'Audífonos',
    ];

    public const SINGULAR = [
        'chip' => 'Chip', 'celular' => 'Celular', 'laptop' => 'Laptop',
        'monitor' => 'Monitor', 'teclado' => 'Teclado', 'cpu' => 'CPU', 'audifono' => 'Audífonos',
    ];

    public const ESTADOS = [
        'disponible' => 'Disponible', 'asignado' => 'Asignado', 'reparacion' => 'En reparación',
        'extraviado' => 'Extraviado', 'baja' => 'De baja',
    ];

    public const TONOS = [
        'disponible' => 'green', 'asignado' => 'blue', 'reparacion' => 'amber', 'extraviado' => 'rose', 'baja' => 'slate',
    ];

    public const OPERADORES = ['CLARO', 'ENTEL', 'MOVISTAR', 'BITEL', 'OTRO'];

    public const MASIVO_MAXIMO = 300;

    private const ETIQUETAS = [
        'identificador' => 'Identificador', 'numero' => 'Número', 'operador' => 'Operador', 'marca' => 'Marca',
        'modelo' => 'Modelo', 'costo' => 'Costo S/', 'observacion' => 'Observación', 'fecha_ingreso' => 'Fecha de ingreso',
    ];

    public static function etiquetaIdentificador(string $tipo): string
    {
        return match ($tipo) {
            'chip' => 'IDSIM',
            'celular' => 'IMEI o serie',
            default => 'Número de serie',
        };
    }

    /** Solo dígitos para IDSIM y número; texto en mayúsculas para series. */
    public static function limpiarIdentificador(string $tipo, ?string $valor): string
    {
        $valor = trim((string) $valor);

        return $tipo === 'chip'
            ? strtoupper(preg_replace('/[\s\-.]/', '', $valor))
            : mb_strtoupper(preg_replace('/\s+/', ' ', $valor));
    }

    public static function limpiarNumero(?string $valor): string
    {
        $n = preg_replace('/\D/', '', (string) $valor);

        return strlen($n) === 11 && str_starts_with($n, '51') ? substr($n, 2) : $n;
    }

    /** Importe en soles como "1250.50"; '' si está vacío; null si no se entiende. */
    public static function limpiarCosto(?string $valor): ?string
    {
        $v = preg_replace('/^S\/\.?|\s/i', '', trim((string) $valor));

        if ($v === '') {
            return '';
        }

        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $v)) {
            $v = str_replace(',', '', $v);
        }

        $v = str_replace(',', '.', $v);

        return preg_match('/^\d{1,6}(\.\d{1,2})?$/', $v) ? number_format((float) $v, 2, '.', '') : null;
    }

    /** Motivo por el que un IDSIM no es válido, o null. */
    public static function errorIdsim(string $original, string $limpio): ?string
    {
        if (preg_match('/\d[.,]?\d*E\+?\d+/i', trim($original))) {
            return 'Excel lo convirtió a notación científica: pon la columna como Texto y vuelve a copiar.';
        }

        if ($limpio === '') {
            return 'Falta el IDSIM.';
        }

        if (! preg_match('/^\d{10,22}F?$/', $limpio)) {
            return 'El IDSIM debe tener solo números (entre 10 y 22 dígitos).';
        }

        if (strlen($limpio) >= 16 && str_ends_with($limpio, '0000')) {
            return 'Termina en 0000: probablemente Excel lo redondeó. Cópialo como Texto.';
        }

        return null;
    }

    public static function errorNumero(string $limpio): ?string
    {
        if ($limpio === '') {
            return 'Falta el número.';
        }

        return preg_match('/^9\d{8}$/', $limpio) ? null : 'El número debe ser un celular de 9 dígitos que empiece con 9.';
    }

    /**
     * Crea o actualiza. @return array{ok: bool, errores: array<string, string>, item: ?InventarioItem}
     */
    public function guardar(array $datos, ?int $id = null): array
    {
        $item = $id ? InventarioItem::find($id) : null;
        $tipo = $item?->tipo ?? (string) ($datos['tipo'] ?? '');

        if (! isset(self::TIPOS[$tipo])) {
            return ['ok' => false, 'errores' => ['tipo' => 'Elige el tipo.'], 'item' => null];
        }

        $errores = [];
        $identificador = self::limpiarIdentificador($tipo, $datos['identificador'] ?? '');
        $numero = $tipo === 'chip' ? self::limpiarNumero($datos['numero'] ?? '') : '';
        $operador = mb_strtoupper(trim((string) ($datos['operador'] ?? '')));
        $fecha = trim((string) ($datos['fecha_ingreso'] ?? '')) ?: Carbon::now('America/Lima')->toDateString();

        if ($tipo === 'chip') {
            if ($e = self::errorIdsim((string) ($datos['identificador'] ?? ''), $identificador)) {
                $errores['identificador'] = $e;
            }
            if ($e = self::errorNumero($numero)) {
                $errores['numero'] = $e;
            }
        }

        if (! isset($errores['identificador']) && $identificador !== ''
            && InventarioItem::where('tipo', $tipo)->where('identificador', $identificador)->when($item, fn ($q) => $q->where('id', '!=', $item->id))->exists()) {
            $errores['identificador'] = 'Ya está registrado en el inventario.';
        }

        if (! isset($errores['numero']) && $numero !== ''
            && InventarioItem::where('tipo', 'chip')->where('numero', $numero)->where('estado', '!=', 'baja')->when($item, fn ($q) => $q->where('id', '!=', $item->id))->exists()) {
            $errores['numero'] = 'Ese número ya está en otro chip del inventario.';
        }

        if ($operador !== '' && ! in_array($operador, self::OPERADORES, true)) {
            $errores['operador'] = 'Operador no válido.';
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            $errores['fecha_ingreso'] = 'Fecha no válida.';
        }

        $costo = self::limpiarCosto($datos['costo'] ?? '');
        if ($costo === null) {
            $errores['costo'] = 'Escribe solo el importe en soles, por ejemplo 350 o 1250.50.';
        }

        if ($errores) {
            return ['ok' => false, 'errores' => $errores, 'item' => $item];
        }

        $texto = fn (string $campo, int $max) => mb_substr(trim((string) ($datos[$campo] ?? '')), 0, $max) ?: null;

        $valores = [
            'identificador' => $identificador !== '' ? $identificador : null,
            'numero' => $numero !== '' ? $numero : null,
            'operador' => $tipo === 'chip' && $operador !== '' ? $operador : null,
            'marca' => $texto('marca', 60),
            'modelo' => $texto('modelo', 80),
            'costo' => $costo ?: null,
            'observacion' => $texto('observacion', 500),
            'fecha_ingreso' => $fecha,
        ];

        $item = DB::transaction(function () use ($item, $tipo, $valores) {
            if (! $item) {
                $nuevo = InventarioItem::create($valores + ['tipo' => $tipo, 'estado' => 'disponible']);
                $this->anotar($nuevo, 'alta', 'Ingresó al inventario'.($nuevo->identificador ? ' · '.self::etiquetaIdentificador($tipo).' '.$nuevo->identificador : '').($nuevo->numero ? ' · número '.$nuevo->numero : ''));

                return $nuevo;
            }

            $cambios = [];
            foreach (self::ETIQUETAS as $campo => $etiqueta) {
                $antes = $campo === 'fecha_ingreso' ? $item->fecha_ingreso?->toDateString() : $item->{$campo};
                if ((string) $antes !== (string) $valores[$campo]) {
                    $nombre = $campo === 'identificador' ? self::etiquetaIdentificador($tipo) : $etiqueta;
                    $cambios[] = $nombre.': '.($antes ?: '—').' → '.($valores[$campo] ?: '—');
                }
            }

            if ($cambios) {
                $item->update($valores);
                $this->anotar($item, 'edicion', implode(' · ', $cambios));
            }

            return $item;
        });

        return ['ok' => true, 'errores' => [], 'item' => $item];
    }

    /** @return array{ok: bool, mensaje: string} */
    public function asignar(int $id, int $empleadoId, string $nota = ''): array
    {
        $empleado = Empleado::find($empleadoId);

        return DB::transaction(function () use ($id, $empleado, $nota) {
            $item = InventarioItem::lockForUpdate()->find($id);

            if (! $item || ! $empleado) {
                return ['ok' => false, 'mensaje' => 'Elige el equipo y el trabajador.'];
            }

            if ($item->celular_id) {
                return ['ok' => false, 'mensaje' => 'Este chip está puesto en el celular '.$item->celular->codigo().': asigna el celular (el chip va con él) o retíralo primero.'];
            }

            if ($item->estado !== 'disponible') {
                return ['ok' => false, 'mensaje' => 'Solo se puede asignar algo disponible (ahora está: '.mb_strtolower(self::ESTADOS[$item->estado]).').'];
            }

            $this->entregar($item, $empleado, $nota);

            $chip = $item->tipo === 'celular' ? InventarioItem::where('celular_id', $item->id)->lockForUpdate()->first() : null;
            if ($chip) {
                $this->entregar($chip, $empleado, $nota);
            }

            return ['ok' => true, 'mensaje' => 'Asignado a '.$empleado->nombreCompleto().($chip ? ', junto con su chip '.$chip->numero : '').'.'];
        });
    }

    /**
     * Devolución, o cambio de estado (reparación, extraviado, baja, disponible).
     * $retirarChip solo aplica a un celular con chip: al devolverlo, el chip vuelve a stock ya separado;
     * en reparación o extraviado, el chip se separa y sigue como estaba. Al dar de baja siempre se separa.
     *
     * @return array{ok: bool, mensaje: string}
     */
    public function cambiarEstado(int $id, string $estado, string $nota = '', bool $retirarChip = false): array
    {
        $nota = trim($nota);

        if (! isset(self::ESTADOS[$estado]) || $estado === 'asignado') {
            return ['ok' => false, 'mensaje' => 'Estado no válido.'];
        }

        if (in_array($estado, ['extraviado', 'baja'], true) && mb_strlen($nota) < 5) {
            return ['ok' => false, 'mensaje' => 'Escribe en la nota el motivo (mínimo 5 letras).'];
        }

        return DB::transaction(function () use ($id, $estado, $nota, $retirarChip) {
            $item = InventarioItem::with('empleado')->lockForUpdate()->find($id);

            if (! $item || $item->estado === $estado) {
                return ['ok' => false, 'mensaje' => 'No hay nada que cambiar.'];
            }

            $celular = $item->celular_id ? InventarioItem::lockForUpdate()->find($item->celular_id) : null;

            if ($celular && $estado === 'disponible') {
                return ['ok' => false, 'mensaje' => 'Este chip está puesto en el celular '.$celular->codigo().': hazlo desde el celular, o retíralo primero.'];
            }

            // Volver a usar un chip dado de baja no puede dejar dos con el mismo número.
            if ($item->estado === 'baja' && $item->numero && InventarioItem::where('tipo', 'chip')->where('numero', $item->numero)->where('estado', '!=', 'baja')->where('id', '!=', $item->id)->exists()) {
                return ['ok' => false, 'mensaje' => 'Su número ya está en otro chip: corrige el número antes.'];
            }

            // Un chip que se malogra, se pierde o se da de baja sale del celular.
            if ($celular) {
                $this->separar($item, $celular, $nota);
            }

            $chip = $item->tipo === 'celular' ? InventarioItem::with('empleado')->where('celular_id', $item->id)->lockForUpdate()->first() : null;
            $extra = '';

            if ($chip && ($retirarChip || $estado === 'baja')) {
                $this->separar($chip, $item, $nota);
                if ($estado === 'disponible' && $chip->estado !== 'disponible') {
                    $this->pasarA($chip, 'disponible', $nota);
                }
                $extra = ' El chip '.$chip->numero.' se retiró del celular'.($chip->empleado ? ' y sigue a nombre de '.$chip->empleado->nombreCompleto() : '').'.';
            } elseif ($chip) {
                if ($chip->estado !== $estado) {
                    $this->pasarA($chip, $estado, $nota);
                }
                $extra = ' Su chip '.$chip->numero.' quedó igual.'.($estado === 'extraviado' ? ' Bloquea la línea con el operador.' : '');
            }

            $devolucion = $item->estado === 'asignado' && $estado === 'disponible';
            $this->pasarA($item, $estado, $nota);

            if ($estado === 'extraviado' && $item->tipo === 'chip') {
                $extra = ' Bloquea la línea '.$item->numero.' con el operador.';
            }

            return ['ok' => true, 'mensaje' => ($devolucion ? 'Devuelto: quedó disponible.' : 'Quedó como '.mb_strtolower(self::ESTADOS[$estado]).'.').$extra];
        });
    }

    /** Pone un chip en un celular. @return array{ok: bool, mensaje: string} */
    public function vincular(int $chipId, int $celularId, string $nota = ''): array
    {
        return DB::transaction(function () use ($chipId, $celularId, $nota) {
            $chip = InventarioItem::with('empleado')->where('tipo', 'chip')->lockForUpdate()->find($chipId);
            $celular = InventarioItem::with('empleado')->where('tipo', 'celular')->lockForUpdate()->find($celularId);
            $no = fn (string $mensaje) => ['ok' => false, 'mensaje' => $mensaje];

            if (! $chip || ! $celular) {
                return $no('Elige el chip y el celular.');
            }
            if ($chip->celular_id) {
                return $no('Ese chip ya está puesto en un celular: retíralo primero.');
            }
            if (InventarioItem::where('celular_id', $celular->id)->exists()) {
                return $no('Ese celular ya tiene un chip: retíralo primero.');
            }
            if (! in_array($chip->estado, ['disponible', 'asignado'], true) || ! in_array($celular->estado, ['disponible', 'asignado'], true)) {
                return $no('Solo se pueden unir equipos disponibles o asignados.');
            }
            if ($chip->estado === 'asignado' && $celular->estado === 'disponible') {
                return $no('El chip lo tiene '.$chip->empleado?->nombreCompleto().': asigna primero el celular a esa persona o registra la devolución del chip.');
            }
            if ($chip->estado === 'asignado' && $chip->empleado_id !== $celular->empleado_id) {
                return $no('El chip lo tiene '.$chip->empleado?->nombreCompleto().' y el celular '.$celular->empleado?->nombreCompleto().'.');
            }

            $chip->update(['celular_id' => $celular->id]);
            $this->anotar($chip, 'vinculo', 'Puesto en el celular '.$celular->codigo(), $nota, $celular->empleado_id);
            $this->anotar($celular, 'vinculo', 'Se le puso el chip '.$chip->codigo().' · número '.$chip->numero, $nota, $celular->empleado_id);

            // Chip de stock puesto en un celular ya entregado: pasa a la misma persona.
            if ($celular->estado === 'asignado' && $chip->estado === 'disponible' && $celular->empleado) {
                $this->entregar($chip, $celular->empleado, $nota);
            }

            return ['ok' => true, 'mensaje' => 'Chip '.$chip->numero.' puesto en el celular '.$celular->codigo().'.'];
        });
    }

    /** Retira el chip de su celular; ambos conservan su situación. @return array{ok: bool, mensaje: string} */
    public function desvincular(int $chipId, string $nota = ''): array
    {
        return DB::transaction(function () use ($chipId, $nota) {
            $chip = InventarioItem::with('empleado')->lockForUpdate()->find($chipId);
            $celular = $chip?->celular_id ? InventarioItem::lockForUpdate()->find($chip->celular_id) : null;

            if (! $chip || ! $celular) {
                return ['ok' => false, 'mensaje' => 'No hay ningún chip que retirar.'];
            }

            $this->separar($chip, $celular, $nota);

            return ['ok' => true, 'mensaje' => 'Chip '.$chip->numero.' retirado del celular '.$celular->codigo().'.'
                .($chip->empleado ? ' Sigue a nombre de '.$chip->empleado->nombreCompleto().': si lo devolvió, registra su devolución en el chip.' : '')];
        });
    }

    private function entregar(InventarioItem $item, Empleado $empleado, string $nota): void
    {
        $item->update(['estado' => 'asignado', 'empleado_id' => $empleado->id, 'asignado_at' => now()]);
        $item->setRelation('empleado', $empleado);
        $this->anotar($item, 'asignacion', 'Asignado a '.$empleado->nombreCompleto(), $nota, $empleado->id);
    }

    /** Libera al trabajador y deja el nuevo estado, anotando quién lo tenía. */
    private function pasarA(InventarioItem $item, string $estado, string $nota): void
    {
        $tenia = $item->empleado;
        $antes = $item->estado;
        $item->update(['estado' => $estado, 'empleado_id' => null, 'asignado_at' => null]);
        $item->setRelation('empleado', null);

        $devolucion = $antes === 'asignado' && $estado === 'disponible';
        $detalle = $devolucion
            ? 'Devuelto'.($tenia ? ' por '.$tenia->nombreCompleto() : '')
            : self::ESTADOS[$antes].' → '.self::ESTADOS[$estado].($tenia ? ' (lo tenía '.$tenia->nombreCompleto().')' : '');
        $this->anotar($item, $devolucion ? 'devolucion' : 'estado', $detalle, $nota, $tenia?->id);
    }

    private function separar(InventarioItem $chip, InventarioItem $celular, string $nota): void
    {
        $chip->update(['celular_id' => null]);
        $this->anotar($chip, 'desvinculo', 'Retirado del celular '.$celular->codigo(), $nota, $chip->empleado_id);
        $this->anotar($celular, 'desvinculo', 'Se le retiró el chip '.$chip->codigo().' · número '.$chip->numero, $nota, $chip->empleado_id);
    }

    private function anotar(InventarioItem $item, string $accion, string $detalle, string $nota = '', ?int $empleadoId = null): void
    {
        InventarioMovimiento::create([
            'item_id' => $item->id,
            'accion' => $accion,
            'empleado_id' => $empleadoId,
            'detalle' => mb_substr($detalle, 0, 600),
            'nota' => mb_substr(trim($nota), 0, 500) ?: null,
            'user_id' => Auth::id(),
        ]);
    }

    // ---------------------------------------------------------------
    // Registro masivo de chips
    // ---------------------------------------------------------------

    /**
     * Una línea por chip: el IDSIM y el número en cualquier orden, separados por tabulación (copiado de Excel),
     * coma, punto y coma o espacios.
     *
     * @return Collection<int, array{linea: int, texto: string, identificador: string, numero: string, error: ?string}>
     */
    public function analizarChips(string $texto): Collection
    {
        $vistos = [];
        $numeros = [];
        $filas = collect();

        foreach (preg_split('/\r\n|\r|\n/', $texto) as $i => $linea) {
            if (trim($linea) === '') {
                continue;
            }

            $piezas = preg_split('/[\t,;|]+/', trim($linea), -1, PREG_SPLIT_NO_EMPTY);
            if (count($piezas) === 1) {
                $piezas = preg_split('/\s+/', trim($linea), -1, PREG_SPLIT_NO_EMPTY);
            }

            $numeroCrudo = '';
            $idCrudo = '';
            foreach ($piezas as $pieza) {
                $digitos = self::limpiarNumero($pieza);
                if ($numeroCrudo === '' && preg_match('/^9\d{8}$/', $digitos) && ! preg_match('/E\+/i', $pieza)) {
                    $numeroCrudo = $pieza;
                } elseif ($idCrudo === '' || strlen($pieza) > strlen($idCrudo)) {
                    $idCrudo = $pieza;
                }
            }

            $identificador = self::limpiarIdentificador('chip', $idCrudo);
            $numero = self::limpiarNumero($numeroCrudo);
            $error = self::errorIdsim($idCrudo, $identificador) ?? self::errorNumero($numero);

            if (! $error && isset($vistos[$identificador])) {
                $error = 'IDSIM repetido en la lista (línea '.$vistos[$identificador].').';
            }
            if (! $error && isset($numeros[$numero])) {
                $error = 'Número repetido en la lista (línea '.$numeros[$numero].').';
            }

            $vistos[$identificador] ??= $i + 1;
            if ($numero !== '') {
                $numeros[$numero] ??= $i + 1;
            }

            $filas->push(['linea' => $i + 1, 'texto' => trim($linea), 'identificador' => $identificador, 'numero' => $numero, 'error' => $error]);

            if ($filas->count() >= self::MASIVO_MAXIMO) {
                break;
            }
        }

        $existentesId = InventarioItem::where('tipo', 'chip')->whereIn('identificador', $filas->pluck('identificador')->filter()->all())->pluck('identificador')->flip();
        $existentesNum = InventarioItem::where('tipo', 'chip')->where('estado', '!=', 'baja')->whereIn('numero', $filas->pluck('numero')->filter()->all())->pluck('numero')->flip();

        return $filas->map(function (array $f) use ($existentesId, $existentesNum) {
            $f['error'] ??= $existentesId->has($f['identificador']) ? 'Ese IDSIM ya está registrado.'
                : ($existentesNum->has($f['numero']) ? 'Ese número ya está en otro chip.' : null);

            return $f;
        });
    }

    /** Registra las líneas correctas. @return array{creados: int, omitidos: int} */
    public function crearChips(string $texto, array $comunes): array
    {
        $creados = 0;
        $filas = $this->analizarChips($texto);

        foreach ($filas->whereNull('error') as $f) {
            $r = $this->guardar(['tipo' => 'chip', 'identificador' => $f['identificador'], 'numero' => $f['numero']] + $comunes);
            $creados += $r['ok'] ? 1 : 0;
        }

        return ['creados' => $creados, 'omitidos' => $filas->count() - $creados];
    }
}
