<?php

namespace Tests\Unit\Support;

use App\Support\FinanzasParametros;
use PHPUnit\Framework\TestCase;

class FinanzasComisionTpagoTest extends TestCase
{
    public function test_tpago_descuenta_el_cuatro_por_ciento(): void
    {
        $this->assertTrue(FinanzasParametros::esReciboTpago('TPAGO-123', null));
        $this->assertTrue(FinanzasParametros::esReciboTpago(null, 'Pago TPago alias x'));
        $this->assertFalse(FinanzasParametros::esReciboTpago('TRF-1', 'Pago transferencia'));
        $this->assertSame(4000.0, FinanzasParametros::comisionDeRecibo(100000, 'TPAGO-1', null, 2.5));
    }

    public function test_el_resto_usa_el_porcentaje_de_bancard(): void
    {
        $cobros = [
            (object) ['monto' => 100000, 'referencia' => 'TPAGO-9', 'observaciones' => 'Pago TPago'],
            (object) ['monto' => 100000, 'referencia' => null, 'observaciones' => null],
        ];

        $this->assertSame(6500.0, FinanzasParametros::comisionDeCobros($cobros, 2.5));
        $this->assertSame(4000.0, FinanzasParametros::comisionDeCobros($cobros, null));
    }
}
