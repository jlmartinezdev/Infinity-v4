<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\PlantillaHotspotAcceso;
use App\Services\WhatsApp\PlantillaHotspotPago;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Console\Command;

class WhatsAppPlantillasHotspotCommand extends Command
{
    protected $signature = 'whatsapp:plantillas-hotspot';

    protected $description = 'Crea en Meta las plantillas del link de pago y del acceso del pack Wi-Fi';

    public function handle(WhatsAppService $whatsapp): int
    {
        if (! $whatsapp->isConfigured() && ! filled(config('whatsapp.token'))) {
            $this->error('WhatsApp no está configurado.');

            return self::FAILURE;
        }

        $ok = $this->crear($whatsapp, PlantillaHotspotPago::nombre(), PlantillaHotspotPago::idioma(), PlantillaHotspotPago::definicion());
        $ok = $this->crear($whatsapp, PlantillaHotspotAcceso::nombre(), PlantillaHotspotAcceso::idioma(), PlantillaHotspotAcceso::definicion()) && $ok;

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $definicion
     */
    private function crear(WhatsAppService $whatsapp, string $nombre, string $idioma, array $definicion): bool
    {
        $existente = $whatsapp->buscarPlantilla($nombre);
        if (is_array($existente) && strtoupper((string) ($existente['status'] ?? '')) === 'REJECTED') {
            $this->warn(sprintf('«%s» fue rechazada (%s). Se vuelve a enviar.', $nombre, $existente['rejected_reason'] ?? 'sin motivo'));
            if (! $whatsapp->eliminarPlantilla($nombre)) {
                $this->error('No se pudo borrar la plantilla rechazada «'.$nombre.'».');

                return false;
            }
            $existente = null;
        }
        if (is_array($existente)) {
            $this->info(sprintf(
                'Ya existe «%s» (%s · %s).',
                $nombre,
                $existente['status'] ?? '-',
                $existente['language'] ?? $idioma
            ));

            return true;
        }

        $creada = $whatsapp->crearPlantilla($definicion);
        if (! ($creada['ok'] ?? false)) {
            $this->error('No se pudo crear «'.$nombre.'»: '.($creada['error'] ?? 'error Meta'));

            return false;
        }

        $this->info(sprintf(
            'Plantilla «%s» enviada a Meta. Estado: %s.',
            $nombre,
            $creada['status'] ?? 'PENDING'
        ));

        return true;
    }
}
