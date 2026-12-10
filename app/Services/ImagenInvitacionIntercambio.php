<?php

namespace App\Services;

use Imagick;
use ImagickDraw;
use ImagickPixel;

final class ImagenInvitacionIntercambio
{
    public function generar(string $primerNombre): string
    {
        $imagen = new Imagick(resource_path('mail/intercambio-regalos-fondo.svg'));

        $this->texto($imagen, '¡Se acerca nuestro', 88, 240, 58, '#111d45', true);
        $this->texto($imagen, 'intercambio de regalos!', 88, 316, 58, '#b41f28', true);
        $this->papaNoel($imagen);
        $this->texto($imagen, "¡Hola, {$primerNombre}!", 88, 473, 43, '#172341', true);
        $this->texto($imagen, 'Registra tus tres opciones de regalo y facilita la elección', 88, 528, 30, '#3d4656');
        $this->texto($imagen, 'de tu compañero de intercambio.', 88, 567, 30, '#3d4656');

        $this->rectangulo($imagen, 478, 611, 850, 670, 28, '#f2dfb9');
        $this->texto($imagen, '¿Cómo participar?', 0, 651, 35, '#14563d', true, true);

        $this->texto($imagen, '1', 233, 738, 36, '#07583b', true);
        $this->texto($imagen, 'Ingresa con tu DNI o documento registrado.', 286, 738, 32, '#253047');
        $this->texto($imagen, '2', 233, 794, 36, '#07583b', true);
        $this->texto($imagen, 'Registra tus tres opciones de regalo.', 286, 794, 32, '#253047');
        $this->texto($imagen, '3', 233, 850, 36, '#07583b', true);
        $this->texto($imagen, 'Consulta las opciones de tus compañeros.', 286, 850, 32, '#253047');

        $this->rectangulo($imagen, 207, 878, 1121, 968, 18, '#b9242d');
        $this->texto($imagen, 'Registrar mis opciones de regalo  →', 0, 937, 38, '#ffffff', true, true);
        $this->texto($imagen, 'Recuerda que podrás registrar tus opciones una sola vez.', 0, 1010, 25, '#555d6a', false, true);
        $this->texto($imagen, 'Equipo B. Personas', 0, 1051, 31, '#172341', true, true);
        $this->texto($imagen, 'B2 | Tu momento es ahora.', 0, 1150, 30, '#ffffff', true, true);

        $imagen->setImageFormat('jpeg');
        $imagen->setImageCompressionQuality(88);

        $contenido = $imagen->getImageBlob();
        $imagen->clear();

        return $contenido;
    }

    private function papaNoel(Imagick $imagen): void
    {
        $papaNoel = new Imagick(resource_path('mail/papa-noel.png'));
        $papaNoel->resizeImage(0, 455, Imagick::FILTER_LANCZOS, 1);

        // Difumina el corte inferior para que el cuerpo se pierda suavemente.
        $desvanecido = new Imagick;
        $desvanecido->newPseudoImage($papaNoel->getImageWidth(), 70, 'gradient:white-black');
        $mascara = new Imagick;
        $mascara->newPseudoImage($papaNoel->getImageWidth(), $papaNoel->getImageHeight() - 70, 'canvas:white');
        $mascara->addImage($desvanecido);
        $mascara->resetIterator();
        $mascara = $mascara->appendImages(true);
        $mascara->setImageFormat('png');
        $transparencia = clone $papaNoel;
        $transparencia->setImageAlphaChannel(Imagick::ALPHACHANNEL_EXTRACT);
        $transparencia->compositeImage($mascara, Imagick::COMPOSITE_MULTIPLY, 0, 0);
        $papaNoel->compositeImage($transparencia, Imagick::COMPOSITE_COPYOPACITY, 0, 0);
        $transparencia->clear();
        $mascara->clear();
        $desvanecido->clear();

        // Asoma desde el borde derecho de la tarjeta, sin tapar el texto ni el botón.
        $imagen->compositeImage(
            $papaNoel,
            Imagick::COMPOSITE_OVER,
            $imagen->getImageWidth() - $papaNoel->getImageWidth() + 14,
            415,
        );
        $papaNoel->clear();
    }

    private function texto(
        Imagick $imagen,
        string $contenido,
        int $x,
        int $y,
        int $tamano,
        string $color,
        bool $negrita = false,
        bool $centrado = false,
    ): void {
        $trazo = new ImagickDraw;
        $trazo->setFont($negrita ? 'DejaVu-Sans-Bold' : 'DejaVu-Sans');
        $trazo->setFontSize($tamano);
        $trazo->setFillColor(new ImagickPixel($color));

        if ($centrado) {
            $medidas = $imagen->queryFontMetrics($trazo, $contenido);
            $x = (int) round(($imagen->getImageWidth() - $medidas['textWidth']) / 2);
        }

        $imagen->annotateImage($trazo, $x, $y, 0, $contenido);
    }

    private function rectangulo(
        Imagick $imagen,
        int $izquierda,
        int $arriba,
        int $derecha,
        int $abajo,
        int $radio,
        string $color,
    ): void {
        $trazo = new ImagickDraw;
        $trazo->setFillColor(new ImagickPixel($color));
        $trazo->roundRectangle($izquierda, $arriba, $derecha, $abajo, $radio, $radio);
        $imagen->drawImage($trazo);
    }
}
