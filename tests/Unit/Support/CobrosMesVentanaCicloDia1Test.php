<?php

namespace Tests\Unit\Support;

use App\Models\FacturaInterna;
use App\Support\CobrosMesVentana;
use Carbon\Carbon;
use Tests\TestCase;

class CobrosMesVentanaCicloDia1Test extends TestCase
{
    public function test_lo_creado_el_1_de_diciembre_cuenta_en_diciembre(): void
    {
        $mes = CobrosMesVentana::mesCicloDeFactura(Carbon::parse('2026-12-01 01:00:42'));

        $this->assertSame('2026-12-01', $mes->toDateString());
    }

    public function test_la_factura_de_noviembre_creada_el_1_sigue_en_diciembre(): void
    {
        $mes = CobrosMesVentana::mesCicloDeFactura(
            Carbon::parse('2026-12-01 01:00:42'),
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
        );

        $this->assertSame('2026-12-01', $mes->toDateString());
    }

    public function test_la_factura_del_mes_en_curso_suma_en_el_mes_siguiente(): void
    {
        $mes = CobrosMesVentana::mesCicloDeFactura(
            Carbon::parse('2026-12-01 09:30:00'),
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-31'),
        );

        $this->assertSame('2027-01-01', $mes->toDateString());
    }

    public function test_la_especial_creada_en_diciembre_suma_en_diciembre(): void
    {
        $mes = CobrosMesVentana::mesCicloDeFactura(
            Carbon::parse('2026-12-05 12:48:54'),
            null,
            null,
            FacturaInterna::TIPO_SERVICIO_ESPECIAL,
        );

        $this->assertSame('2026-12-01', $mes->toDateString());
    }

    public function test_la_especial_de_noviembre_sigue_en_diciembre(): void
    {
        $mes = CobrosMesVentana::mesCicloDeFactura(
            Carbon::parse('2026-11-15 10:00:00'),
            null,
            null,
            FacturaInterna::TIPO_SERVICIO_ESPECIAL,
        );

        $this->assertSame('2026-12-01', $mes->toDateString());
    }

    public function test_lo_creado_el_20_sigue_en_el_mes_siguiente(): void
    {
        $mes = CobrosMesVentana::mesCicloDeFactura(Carbon::parse('2026-10-20 01:00:00'));

        $this->assertSame('2026-11-01', $mes->toDateString());
    }

    public function test_diciembre_incluye_el_lote_del_dia_1_y_noviembre_no_cambia(): void
    {
        [$desdeDic, $hastaDic] = CobrosMesVentana::rangoCreacionFacturasDelCiclo(Carbon::parse('2026-12-01'));
        [$desdeNov, $hastaNov] = CobrosMesVentana::rangoCreacionFacturasDelCiclo(Carbon::parse('2026-11-01'));
        [$desdeEne, $hastaEne] = CobrosMesVentana::rangoCreacionFacturasDelCiclo(Carbon::parse('2027-01-01'));

        $this->assertSame('2026-11-01', $desdeDic->toDateString());
        $this->assertSame('2026-12-01', $hastaDic->toDateString());
        $this->assertSame('2026-10-01', $desdeNov->toDateString());
        $this->assertSame('2026-10-31', $hastaNov->toDateString());
        $this->assertSame('2026-12-02', $desdeEne->toDateString());
        $this->assertSame('2027-01-01', $hastaEne->toDateString());
    }

    public function test_el_cobrado_por_ciclo_de_factura_empieza_en_diciembre(): void
    {
        $this->assertFalse(CobrosMesVentana::usaCobradoPorCicloDeFactura(Carbon::parse('2026-11-01')));
        $this->assertTrue(CobrosMesVentana::usaCobradoPorCicloDeFactura(Carbon::parse('2026-12-01')));
        $this->assertTrue(CobrosMesVentana::usaCobradoPorCicloDeFactura(Carbon::parse('2027-01-01')));
    }

    public function test_el_cobro_de_la_factura_del_dia_1_del_mes_en_curso_suma_en_el_mes_siguiente(): void
    {
        $ciclo = CobrosMesVentana::mesCicloDeFactura(
            Carbon::parse('2026-12-01 09:30:00'),
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-31'),
        );
        $sql = CobrosMesVentana::sqlPagoEnVentanaDeFactura('cobros', 'fi_ciclo', Carbon::parse('2027-01-01'));

        $this->assertSame('2027-01-01', $ciclo->toDateString());
        $this->assertStringContainsString('2027-01-31', $sql);
        $this->assertStringContainsString('%Y-%m-20', $sql);
    }

    public function test_el_cobro_adelantado_desde_el_dia_20_suma_en_el_mes_siguiente(): void
    {
        $this->assertSame('2026-12-01', CobrosMesVentana::mesDeCobroAdelantado(Carbon::parse('2026-11-30'))->toDateString());
        $this->assertSame('2026-12-01', CobrosMesVentana::mesDeCobroAdelantado(Carbon::parse('2026-11-20'))->toDateString());
        $this->assertSame('2026-11-01', CobrosMesVentana::mesDeCobroAdelantado(Carbon::parse('2026-11-19'))->toDateString());
    }
}
