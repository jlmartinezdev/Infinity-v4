<?php

namespace Tests\Unit\Services;

use App\Services\Hotspot\HotspotCompraTrialService;
use InvalidArgumentException;
use Tests\TestCase;

class HotspotCompraTrialServiceTest extends TestCase
{
    public function test_el_usuario_sale_de_la_mac(): void
    {
        $this->assertSame('CAABBCCDDEEFF', HotspotCompraTrialService::username('aa:bb:cc:dd:ee:ff'));
        $this->assertSame('CAABBCCDDEEFF', HotspotCompraTrialService::username('AA-BB-CC-DD-EE-FF'));
    }

    public function test_una_mac_invalida_no_arma_usuario(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HotspotCompraTrialService::username('no-es-mac');
    }

    public function test_lee_el_tiempo_del_router(): void
    {
        $this->assertSame(180, HotspotCompraTrialService::segundos('3m'));
        $this->assertSame(200, HotspotCompraTrialService::segundos('3m20s'));
        $this->assertSame(180, HotspotCompraTrialService::segundos('00:03:00'));
    }

    public function test_reutiliza_si_todavia_quedan_los_tres_minutos(): void
    {
        $ahora = 1_700_000_000;

        $this->assertSame('reutilizar', HotspotCompraTrialService::decision($ahora - 30, 10, false, $ahora));
        $this->assertSame('reutilizar', HotspotCompraTrialService::decision($ahora - 60, 170, true, $ahora));
    }

    public function test_no_renueva_antes_de_los_veinte_minutos(): void
    {
        $ahora = 1_700_000_000;

        $this->assertSame('agotado', HotspotCompraTrialService::decision($ahora - 60, 180, false, $ahora));
        $this->assertSame('renovar', HotspotCompraTrialService::decision($ahora - 1300, 180, false, $ahora));
    }

    public function test_la_clave_es_estable(): void
    {
        $una = HotspotCompraTrialService::password('CAABBCCDDEEFF', 4);
        $otra = HotspotCompraTrialService::password('CAABBCCDDEEFF', 4);

        $this->assertSame($una, $otra);
        $this->assertSame(12, strlen($una));
        $this->assertNotSame($una, HotspotCompraTrialService::password('CAABBCCDDEEFF', 5));
    }
}
