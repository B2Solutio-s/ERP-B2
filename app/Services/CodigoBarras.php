<?php

namespace App\Services;

use InvalidArgumentException;

/** Código de barras Code 128 (juego B) en PNG, con el texto debajo de las barras. */
class CodigoBarras
{
    /** Anchos barra/espacio de cada símbolo, del 0 al 106 (el 106 es el de parada). */
    private const PATRONES = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    private const INICIO_B = 104;

    private const PARADA = 106;

    /** Contenido binario de un PNG listo para copiar, descargar o imprimir. */
    public function png(string $texto): string
    {
        if (! preg_match('/^[\x20-\x7E]{1,30}$/', $texto)) {
            throw new InvalidArgumentException('El código solo admite hasta 30 letras, números y signos simples.');
        }

        $valores = [self::INICIO_B];
        $suma = self::INICIO_B;
        foreach (str_split($texto) as $i => $letra) {
            $valor = ord($letra) - 32;
            $valores[] = $valor;
            $suma += $valor * ($i + 1);
        }
        $valores[] = $suma % 103;
        $valores[] = self::PARADA;

        $anchos = implode('', array_map(fn (int $v) => self::PATRONES[$v], $valores));

        $modulo = 4;              // píxeles de la barra más delgada
        $margen = 10 * $modulo;   // zona en blanco que necesita el lector
        $altoBarras = 150;
        $ancho = array_sum(str_split($anchos)) * $modulo + 2 * $margen;
        $alto = $altoBarras + 90;

        $imagen = imagecreatetruecolor($ancho, $alto);
        $blanco = imagecolorallocate($imagen, 255, 255, 255);
        $negro = imagecolorallocate($imagen, 0, 0, 0);
        imagefill($imagen, 0, 0, $blanco);

        $x = $margen;
        foreach (str_split($anchos) as $i => $unidades) {
            $paso = (int) $unidades * $modulo;
            if ($i % 2 === 0) {
                imagefilledrectangle($imagen, $x, 20, $x + $paso - 1, 20 + $altoBarras - 1, $negro);
            }
            $x += $paso;
        }

        $fuente = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono-Bold.ttf');
        $caja = imagettfbbox(30, 0, $fuente, $texto);
        imagettftext($imagen, 30, 0, (int) (($ancho - ($caja[2] - $caja[0])) / 2), $altoBarras + 68, $negro, $fuente, $texto);

        ob_start();
        imagepng($imagen);

        return (string) ob_get_clean();
    }
}
