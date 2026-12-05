<?php

namespace App\Console\Commands;

use App\Services\Hotspot\HotspotOnuMasivoService;
use Illuminate\Console\Command;

class HotspotOnuSsid2Command extends Command
{
    protected $signature = 'hotspot:onu-ssid2
                            {--nodo= : nodo_id. Vacío recorre todas las ONU Huawei activas}
                            {--limite= : corta el lote, para probar}
                            {--lote : usa las ONU marcadas en el panel}';

    protected $description = 'Habilita el segundo SSID InterPlus Wi-Fi Zone y la VLAN 198 en las ONU Huawei.';

    public function handle(HotspotOnuMasivoService $masivo): int
    {
        if (! $this->option('lote')) {
            $this->error('La carga se hace desde el panel, de a una, hasta '.HotspotOnuMasivoService::MAX_SELECCION.' ONU.');

            return self::FAILURE;
        }
        $this->info('Habilitando el segundo SSID en las ONU marcadas, de a una…');
        $masivo->ejecutarLote();
        $estado = $masivo->estado();
        $this->info('Listo: '.$estado['ok'].' bien, '.$estado['fallos'].' con falla, de '.$estado['total'].'.');

        return ($estado['fallos'] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
