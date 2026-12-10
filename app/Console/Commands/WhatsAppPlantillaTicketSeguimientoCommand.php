<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\PlantillaTicketSeguimiento;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Console\Command;

class WhatsAppPlantillaTicketSeguimientoCommand extends Command
{
    protected $signature = 'whatsapp:plantilla-ticket-seguimiento';

    protected $description = 'Crea en Meta la plantilla de seguimiento de un ticket abierto';

    public function handle(WhatsAppService $whatsapp): int
    {
        $nombre = PlantillaTicketSeguimiento::nombre();
        $idioma = PlantillaTicketSeguimiento::idioma();

        if (! $whatsapp->isConfigured() && ! filled(config('whatsapp.token'))) {
            $this->error('WhatsApp no está configurado.');

            return self::FAILURE;
        }

        $existente = $whatsapp->buscarPlantilla($nombre);
        if (is_array($existente)) {
            $this->info(sprintf(
                'Ya existe «%s» (%s · %s).',
                $nombre,
                $existente['status'] ?? '-',
                $existente['language'] ?? $idioma
            ));

            return self::SUCCESS;
        }

        $creada = $whatsapp->crearPlantilla(PlantillaTicketSeguimiento::definicion());
        if (! ($creada['ok'] ?? false)) {
            $this->error('No se pudo crear la plantilla: '.($creada['error'] ?? 'error Meta'));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Plantilla «%s» enviada a Meta. Estado: %s.',
            $nombre,
            $creada['status'] ?? 'PENDING'
        ));
        $this->line('Hasta que quede APPROVED no se puede usar fuera de la ventana de 24 h.');

        return self::SUCCESS;
    }
}
