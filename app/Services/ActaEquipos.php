<?php

namespace App\Services;

use App\Models\Empleado;
use App\Models\InventarioItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * Cargo (acta de entrega) de los equipos que un trabajador tiene asignados, sobre la plantilla Word de la empresa.
 * El chip puesto en un celular sale como NUMERO de la fila del celular; un chip suelto tiene su propia fila.
 */
class ActaEquipos
{
    private const PLANTILLA = 'plantillas/acta-entrega-equipos.docx';

    private const DESCRIPCION = [
        'celular' => 'CELULAR', 'audifono' => 'AUDÍFONOS', 'laptop' => 'COMPUTADORA (LAPTOP)',
        'cpu' => 'COMPUTADORA (CPU)', 'monitor' => 'MONITOR', 'teclado' => 'TECLADO', 'chip' => 'CHIP',
    ];

    /** Líneas de costo del acta: etiqueta => tipos que suma. Solo salen las que el trabajador realmente tiene. */
    private const GRUPOS = [
        'Costo del celular' => ['celular'],
        'Costo de computadora' => ['laptop', 'cpu'],
        'Costo audífonos' => ['audifono'],
        'Accesorios' => ['monitor', 'teclado', 'chip'],
    ];

    /** Equipos asignados al trabajador, en el orden en que salen en el acta. */
    public function equipos(int $empleadoId): Collection
    {
        $orden = array_flip(array_keys(self::DESCRIPCION));

        return InventarioItem::with(['chip', 'celular'])
            ->where('estado', 'asignado')->where('empleado_id', $empleadoId)->orderBy('id')->get()
            ->sortBy(fn (InventarioItem $i) => $orden[$i->tipo] ?? 99)->values();
    }

    /** @return array<int, array{cantidad: string, descripcion: string, modelo: string, interno: string, numero: string}> */
    public function filas(Collection $equipos): array
    {
        $celulares = $equipos->where('tipo', 'celular')->pluck('id')->flip();

        return $equipos
            // El chip que va dentro de un celular de esta misma persona no se repite en otra fila.
            ->reject(fn (InventarioItem $i) => $i->tipo === 'chip' && $celulares->has($i->celular_id))
            ->map(fn (InventarioItem $i) => [
                'cantidad' => '1',
                'descripcion' => self::DESCRIPCION[$i->tipo] ?? mb_strtoupper($i->tipo),
                'modelo' => trim($i->marca.' '.$i->modelo) ?: '-',
                'interno' => $i->codigo(),
                'numero' => (string) ($i->tipo === 'chip' ? $i->numero : ($i->tipo === 'celular' ? $i->chip?->numero : '')) ?: '-',
            ])->values()->all();
    }

    /**
     * Una línea por grupo que el trabajador tiene, más el costo total de todo. El total de una línea es null si a
     * algún equipo le falta el costo (no se muestra un importe incompleto); un chip sin costo no cuenta.
     *
     * @return array<int, array{etiqueta: string, total: ?float, resaltar: bool}>
     */
    public function costos(Collection $equipos): array
    {
        $lineas = [];

        foreach (self::GRUPOS as $etiqueta => $tipos) {
            $grupo = $equipos->whereIn('tipo', $tipos)->reject(fn ($i) => $i->tipo === 'chip' && $i->costo === null);

            if ($grupo->isNotEmpty()) {
                $lineas[] = ['etiqueta' => $etiqueta, 'total' => $grupo->contains(fn ($i) => $i->costo === null) ? null : (float) $grupo->sum(fn ($i) => (float) $i->costo), 'resaltar' => false];
            }
        }

        if ($lineas) {
            $completo = collect($lineas)->every(fn (array $l) => $l['total'] !== null);
            $lineas[] = ['etiqueta' => 'Costo total', 'total' => $completo ? (float) collect($lineas)->sum('total') : null, 'resaltar' => true];
        }

        return $lineas;
    }

    /** Equipos a los que les falta el costo (los chips no cuentan). */
    public function sinCosto(Collection $equipos): Collection
    {
        return $equipos->filter(fn ($i) => $i->tipo !== 'chip' && $i->costo === null)->values();
    }

    /** Genera el Word en un archivo temporal. @return array{ruta: string, nombre: string} */
    public function generar(Empleado $empleado, string $fecha): array
    {
        $equipos = $this->equipos($empleado->id);
        $nombre = trim("{$empleado->apellido_paterno} {$empleado->apellido_materno} {$empleado->nombres}");
        $dni = (string) $empleado->documento_identidad;
        $seguro = fn (string $texto) => htmlspecialchars($texto, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $word = new TemplateProcessor(resource_path(self::PLANTILLA));
        $word->cloneRowAndSetValues('cantidad', array_map(fn (array $f) => array_map($seguro, $f), $this->filas($equipos)));
        $word->setValue('nombre', $seguro(mb_strtoupper($nombre)));
        $word->setValue('dni', $seguro($dni));
        $word->setValue('fecha', Carbon::parse($fecha)->locale('es')->translatedFormat('d \d\e F \d\e Y'));

        // Importe en blanco (para escribirlo a mano) si a algún equipo le falta el costo.
        $lineas = array_map(fn (array $l) => [
            'texto' => $l['etiqueta'].': S/. '.($l['total'] !== null ? number_format($l['total'], 2) : '__________'),
            'negrita' => $l['resaltar'],
        ], $this->costos($equipos));
        $mitad = (int) ceil(count($lineas) / 2);

        $ruta = tempnam(sys_get_temp_dir(), 'acta_');
        $word->saveAs($ruta);
        $this->repartirCostos($ruta, array_slice($lineas, 0, $mitad), array_slice($lineas, $mitad));

        return ['ruta' => $ruta, 'nombre' => 'A.E.E - '.preg_replace('/[\\\\\/:*?"<>|]/', '', $nombre)." ({$dni}).docx"];
    }

    /**
     * Repite el párrafo con viñeta de cada columna de costos una vez por línea (TemplateProcessor no repite párrafos).
     *
     * @param  array<int, array{texto: string, negrita: bool}>  $izquierda
     * @param  array<int, array{texto: string, negrita: bool}>  $derecha
     */
    private function repartirCostos(string $ruta, array $izquierda, array $derecha): void
    {
        $zip = new \ZipArchive;
        $zip->open($ruta);
        $xml = $zip->getFromName('word/document.xml');

        foreach (['${costos_izq}' => $izquierda, '${costos_der}' => $derecha] as $marca => $lineas) {
            if (! preg_match('/<w:p>(?:(?!<\/w:p>).)*'.preg_quote($marca, '/').'.*?<\/w:p>/s', $xml, $m)) {
                continue;
            }

            $parrafos = '';
            foreach ($lineas as $l) {
                $p = str_replace($marca, htmlspecialchars($l['texto'], ENT_XML1 | ENT_QUOTES, 'UTF-8'), $m[0]);
                $parrafos .= $l['negrita'] ? str_replace('<w:color ', '<w:b/><w:bCs/><w:color ', $p) : $p;
            }

            // Una columna sin líneas queda con un párrafo vacío (toda celda necesita uno).
            $xml = str_replace($m[0], $parrafos ?: '<w:p/>', $xml);
        }

        $zip->addFromString('word/document.xml', $xml);
        $zip->close();
    }
}
