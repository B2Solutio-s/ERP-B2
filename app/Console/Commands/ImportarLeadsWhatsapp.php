<?php

namespace App\Console\Commands;

use App\Models\WhatsappExtraccion;
use App\Services\ExtraccionLeads;
use Illuminate\Console\Command;

/** Lo ejecuta el bot de WhatsApp (scripts/whatsapp-bot) al terminar una extracción. */
class ImportarLeadsWhatsapp extends Command
{
    protected $signature = 'whatsapp:importar {extraccion : Id de la extracción} {--error= : Marca la extracción como fallida con este mensaje}';

    protected $description = 'Carga en Gestión de candidatos el lote que dejó el bot de WhatsApp (o registra su error)';

    public function handle(ExtraccionLeads $servicio): int
    {
        $extraccion = WhatsappExtraccion::find($this->argument('extraccion'));

        if (! $extraccion || $extraccion->estado !== 'pendiente') {
            $this->error('La extracción no existe o ya fue procesada.');

            return self::FAILURE;
        }

        if (filled($this->option('error'))) {
            $servicio->marcarError($extraccion, (string) $this->option('error'));
            $this->line('Extracción marcada con error.');

            return self::SUCCESS;
        }

        try {
            $extraccion = $servicio->importar($extraccion);
        } catch (\Throwable $e) {
            $servicio->marcarError($extraccion, 'No se pudo cargar lo extraído: '.$e->getMessage());
            report($e);
            $this->error('Error al importar: '.$e->getMessage());

            return self::FAILURE;
        }

        // Una sola línea JSON: el bot la lee para su registro (sin datos personales).
        $this->line(json_encode([
            'nuevos' => $extraccion->nuevos,
            'existentes' => $extraccion->existentes,
            'archivos' => $extraccion->archivos,
            'omitidos' => $extraccion->omitidos,
        ]));

        return self::SUCCESS;
    }
}
