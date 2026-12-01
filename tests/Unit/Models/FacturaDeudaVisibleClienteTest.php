<?php

namespace Tests\Unit\Models;

use App\Models\FacturaInterna;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class FacturaDeudaVisibleClienteTest extends TestCase
{
    public function test_el_mes_completo_se_oculta_hasta_despues_del_dia_20(): void
    {
        $desde = Carbon::parse('2026-12-01');
        $hasta = Carbon::parse('2026-12-31');

        $this->assertFalse(FacturaInterna::deudaMensualVisibleParaCliente($desde, $hasta, false, Carbon::parse('2026-12-01')));
        $this->assertFalse(FacturaInterna::deudaMensualVisibleParaCliente($desde, $hasta, false, Carbon::parse('2026-12-20')));
        $this->assertTrue(FacturaInterna::deudaMensualVisibleParaCliente($desde, $hasta, false, Carbon::parse('2026-12-21')));
    }

    public function test_un_mes_anterior_ya_se_ve_el_dia_1_del_siguiente(): void
    {
        $this->assertTrue(FacturaInterna::deudaMensualVisibleParaCliente(
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
            false,
            Carbon::parse('2026-12-01'),
        ));
    }

    public function test_instalacion_prorrateo_y_especial_se_ven_en_seguida(): void
    {
        $hoy = Carbon::parse('2026-12-01');

        $this->assertTrue(FacturaInterna::deudaMensualVisibleParaCliente(
            Carbon::parse('2026-12-07'),
            Carbon::parse('2026-12-31'),
            false,
            $hoy,
        ));
        $this->assertTrue(FacturaInterna::deudaMensualVisibleParaCliente(null, null, true, $hoy));
    }
}
