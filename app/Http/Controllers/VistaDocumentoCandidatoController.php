<?php

namespace App\Http\Controllers;

use App\Models\CandidatoDocumento;
use App\Services\TextoWordAntiguo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Settings;
use Throwable;

/** Muestra un archivo de un candidato dentro del ERP: PDF e imágenes tal cual, Word convertido a página. */
class VistaDocumentoCandidatoController extends Controller
{
    public function __invoke(CandidatoDocumento $documento)
    {
        abort_unless(Auth::user()->esAdmin() || Auth::user()->esGth(), 403);

        $disco = Storage::disk('local');
        abort_unless($disco->exists($documento->ruta), 404);

        $extension = Str::lower(pathinfo($documento->ruta, PATHINFO_EXTENSION));

        if (in_array($extension, ['docx', 'doc'], true)) {
            return $this->word($disco->path($documento->ruta), $extension);
        }

        return $disco->response($documento->ruta, $documento->nombre_original);
    }

    /** El archivo lo envió un tercero: la página resultante va aislada, sin scripts ni recursos externos. */
    private function word(string $ruta, string $extension)
    {
        $nivel = ob_get_level();

        // El lector de Word lanza avisos menores que Laravel convertiría en error: aquí se ignoran.
        set_error_handler(fn () => true);

        try {
            $html = $extension === 'doc' ? $this->paginaDeTexto($ruta) : $this->paginaDeDocx($ruta);
        } catch (Throwable) {
            while (ob_get_level() > $nivel) {
                ob_end_clean();
            }
            $html = $this->pagina('<p>Este archivo de Word no se puede mostrar aquí. Usa «Descargar».</p>');
        } finally {
            restore_error_handler();
        }

        $estilo = '<style>body{font-family:system-ui,sans-serif;max-width:820px;margin:24px auto;padding:0 20px;background:#fff}img{max-width:100%;height:auto}table{max-width:100%}pre{white-space:pre-wrap;font:inherit;line-height:1.5}small{color:#64748b}</style>';

        return response(str_replace('</head>', $estilo.'</head>', $html))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "sandbox; default-src 'none'; img-src data:; style-src 'unsafe-inline'")
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'private, no-store');
    }

    private function paginaDeDocx(string $ruta): string
    {
        Settings::setOutputEscapingEnabled(true);
        $escritor = IOFactory::createWriter(IOFactory::load($ruta, 'Word2007'), 'HTML');
        ob_start();
        $escritor->save('php://output');

        return (string) ob_get_clean();
    }

    /** Word 97-2003: solo el texto (el diseño original se ve al descargarlo). */
    private function paginaDeTexto(string $ruta): string
    {
        return $this->pagina('<p><small>Word antiguo (.doc): se muestra solo el texto. Para ver su diseño usa «Descargar».</small></p>'
            .'<pre>'.e(app(TextoWordAntiguo::class)->extraer($ruta)).'</pre>');
    }

    private function pagina(string $cuerpo): string
    {
        return '<html><head><meta charset="UTF-8"></head><body>'.$cuerpo.'</body></html>';
    }
}
