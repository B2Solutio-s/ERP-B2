<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limita el intercambio de regalos a quienes están en la oficina:
 * la IP pública de la oficina (detrás del túnel de ficha.b2s.pe, nginx entrega la IP real
 * del visitante en X-Forwarded-For) o la red interna (acceso directo al ERP por LAN).
 */
class SoloRedOficina
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->permitida((string) $request->ip())) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Página no disponible.'], 403);
            }

            return response($this->paginaNoDisponible(), 403)
                ->header('Content-Type', 'text/html; charset=UTF-8')
                ->header('Cache-Control', 'private, no-store');
        }

        return $next($request);
    }

    private function paginaNoDisponible(): string
    {
        return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<meta name="robots" content="noindex"><title>Página no disponible</title></head>'
            .'<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            .'background:#f2f4f3;font-family:Arial,Helvetica,sans-serif;color:#172341;text-align:center;">'
            .'<main style="padding:24px;"><h1 style="margin:0 0 8px;font-size:28px;">Página no disponible</h1>'
            .'<p style="margin:0;color:#4b5363;">La página que buscas no está disponible.</p></main></body></html>';
    }

    private function permitida(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (in_array($ip, (array) config('ficha.ips_oficina', []), true)) {
            return true;
        }

        // Rangos privados, loopback y reservados (LAN de la oficina / contenedores): acceso directo, sin pasar por internet.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
