<?php

namespace App\Services;

use PhpOffice\PhpWord\Shared\OLERead;
use RuntimeException;

/**
 * Texto de un Word antiguo («.doc», Word 97-2003), para verlo dentro del ERP. PhpWord devuelve caracteres sin sentido
 * con estos archivos, así que se sigue la «tabla de fragmentos» del formato, que dice dónde está cada trozo de texto.
 */
class TextoWordAntiguo
{
    public function extraer(string $ruta): string
    {
        $ole = new OLERead();
        $ole->read($ruta);

        $documento = (string) $ole->getStream($ole->wrkdocument);

        if (strlen($documento) < 0x01AA || $this->entero16($documento, 0) !== 0xA5EC) {
            throw new RuntimeException('No es un documento de Word 97-2003.');
        }

        $nombreTabla = ($this->entero16($documento, 0x0A) & 0x0200) ? '1TABLE' : '0TABLE';
        $indice = collect($ole->props)->search(fn ($p) => strtoupper($p['name']) === $nombreTabla);

        if ($indice === false) {
            throw new RuntimeException('El documento está incompleto.');
        }

        $clx = substr((string) $ole->getStream($indice), $this->entero32($documento, 0x01A2), $this->entero32($documento, 0x01A6));
        $posicion = 0;

        // Antes de la tabla de fragmentos pueden venir bloques de formato (marca 0x01): se saltan.
        while (isset($clx[$posicion]) && $clx[$posicion] === "\x01") {
            $posicion += 3 + $this->entero16($clx, $posicion + 1);
        }

        if (($clx[$posicion] ?? '') !== "\x02") {
            throw new RuntimeException('No se encontró el texto del documento.');
        }

        $tabla = substr($clx, $posicion + 5, $this->entero32($clx, $posicion + 1));
        $fragmentos = intdiv(strlen($tabla) - 4, 12);
        $restantes = $this->entero32($documento, 0x4C); // caracteres del cuerpo (sin notas ni encabezados)
        $texto = '';

        for ($i = 0; $i < $fragmentos && $restantes > 0; $i++) {
            $largo = min($restantes, $this->entero32($tabla, ($i + 1) * 4) - $this->entero32($tabla, $i * 4));
            $fc = $this->entero32($tabla, ($fragmentos + 1) * 4 + $i * 8 + 2);

            $texto .= ($fc & 0x40000000)
                ? mb_convert_encoding(substr($documento, ($fc & 0x3FFFFFFF) >> 1, $largo), 'UTF-8', 'Windows-1252')
                : mb_convert_encoding(substr($documento, $fc, $largo * 2), 'UTF-8', 'UTF-16LE');

            $restantes -= $largo;
        }

        // Campos (enlaces, números de página): se quita la instrucción y queda lo que se ve.
        $texto = preg_replace('/\x13[^\x13\x14\x15]*\x14?/u', '', $texto);
        $texto = strtr($texto, ["\r" => "\n", "\x07" => "\t", "\x0B" => "\n", "\x0C" => "\n"]);

        return trim(preg_replace('/[\x00-\x08\x0E-\x1F]/u', '', $texto));
    }

    private function entero16(string $datos, int $posicion): int
    {
        return (int) (unpack('v', substr($datos, $posicion, 2))[1] ?? 0);
    }

    private function entero32(string $datos, int $posicion): int
    {
        return (int) (unpack('V', substr($datos, $posicion, 4))[1] ?? 0);
    }
}
