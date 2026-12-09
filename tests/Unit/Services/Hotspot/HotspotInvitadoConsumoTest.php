<?php

namespace Tests\Unit\Services\Hotspot;

use App\Services\Hotspot\HotspotInvitadoConsumoService;
use App\Services\MikroTikService;
use PHPUnit\Framework\TestCase;

class HotspotInvitadoConsumoTest extends TestCase
{
    public function test_suma_el_crecimiento_de_la_sesion_y_empieza_de_nuevo_si_el_contador_vuelve_a_cero(): void
    {
        $primero = HotspotInvitadoConsumoService::sumar(0, 0, 1500);
        $this->assertSame(1500, $primero['total']);
        $this->assertSame(1500, $primero['visto']);

        $sigue = HotspotInvitadoConsumoService::sumar($primero['total'], $primero['visto'], 4000);
        $this->assertSame(4000, $sigue['total']);

        $nueva = HotspotInvitadoConsumoService::sumar($sigue['total'], $sigue['visto'], 200);
        $this->assertSame(4200, $nueva['total']);
        $this->assertSame(200, $nueva['visto']);
    }

    public function test_el_hostname_vacio_o_una_mac_no_se_muestra(): void
    {
        $this->assertNull(MikroTikService::hostnameDhcpVisible(''));
        $this->assertNull(MikroTikService::hostnameDhcpVisible('*'));
        $this->assertNull(MikroTikService::hostnameDhcpVisible('02:9B:5A:84:98:5F'));
        $this->assertSame('Galaxy-A14', MikroTikService::hostnameDhcpVisible(' Galaxy-A14 '));
    }

    public function test_el_texto_de_consumo_no_redondea_a_cero_un_uso_chico(): void
    {
        $this->assertSame('512 B', HotspotInvitadoConsumoService::texto(512));
        $this->assertSame('2,5 KB', HotspotInvitadoConsumoService::texto(2560));
        $this->assertSame('1013 MB', HotspotInvitadoConsumoService::texto(1013 * 1024 * 1024));
        $this->assertSame('1,8 GB', HotspotInvitadoConsumoService::texto((int) round(1.8 * 1024 * 1024 * 1024)));
    }
}
