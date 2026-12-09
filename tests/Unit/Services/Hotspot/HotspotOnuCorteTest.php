<?php

namespace Tests\Unit\Services\Hotspot;

use App\Services\Hotspot\HotspotOnuMasivoService;
use Tests\TestCase;

class HotspotOnuCorteTest extends TestCase
{
    public function test_frena_solo_si_el_pppoe_estaba_en_linea_y_se_corto(): void
    {
        $this->assertNull(HotspotOnuMasivoService::cortePppoe(true, true));
        $this->assertNull(HotspotOnuMasivoService::cortePppoe(false, false));
        $this->assertNull(HotspotOnuMasivoService::cortePppoe(null, null));
        $this->assertSame(
            'El PPPoE estaba en línea y se cortó. Se frenó el lote.',
            HotspotOnuMasivoService::cortePppoe(true, false)
        );
        $this->assertNotNull(HotspotOnuMasivoService::cortePppoe(true, null));
    }

    public function test_un_timeout_de_la_web_no_es_un_corte_de_internet(): void
    {
        $this->assertTrue(HotspotOnuMasivoService::esFalloDeLlegada(
            'cURL error 28: Connection timed out after 15001 milliseconds for https://10.0.10.109:80/'
        ));
        $this->assertFalse(HotspotOnuMasivoService::esFalloDeLlegada(
            'El PPPoE estaba en línea y se cortó. Se frenó el lote.'
        ));
        $this->assertFalse(HotspotOnuMasivoService::esFalloDeLlegada(
            'El SSID 1 quedó como la red del hotspot.'
        ));
        $this->assertTrue(HotspotOnuMasivoService::sePuedeSeguirSinFreno(
            'La ONU no creó la WAN bridge VLAN 198.'
        ));
        $this->assertFalse(HotspotOnuMasivoService::sePuedeSeguirSinFreno(
            'El PPPoE estaba en línea y se cortó. Se frenó el lote.'
        ));
    }
}
