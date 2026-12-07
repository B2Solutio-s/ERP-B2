<?php

return [
    // Dirección pública del formulario de ficha (p. ej. https://ficha.b2s.pe). Vacía = usa la dirección del propio sistema.
    'url_publica' => env('FICHA_PUBLIC_URL'),

    // IP(s) públicas de la oficina con acceso al intercambio de regalos (separadas por coma).
    'ips_oficina' => array_values(array_filter(array_map('trim', explode(',', (string) env('FICHA_IPS_OFICINA', '190.233.234.123'))))),
];
