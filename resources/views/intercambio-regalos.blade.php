<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>Intercambio de regalos · {{ config('app.name') }}</title>
    @vite('resources/js/intercambio-regalos.jsx')
</head>
<body>
    <div id="intercambio-regalos" data-modo="publico" data-datos-url="{{ request()->fullUrl() }}"></div>
</body>
</html>
