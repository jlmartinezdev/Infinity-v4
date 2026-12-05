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
}
