<?php

namespace Tests\Unit\Models;

use App\Models\Plan;
use App\Models\Servicio;
use PHPUnit\Framework\TestCase;

class ServicioFacturacionDolarTest extends TestCase
{
    public function test_el_servicio_factura_segun_la_moneda_del_plan(): void
    {
        $plan = new Plan([
            'moneda' => 'USD',
            'precio' => 15,
        ]);
        $servicio = new Servicio;
        $servicio->setRelation('plan', $plan);

        $precio = $servicio->precioMensualFacturable(7300);

        $this->assertTrue($servicio->facturaEnDolares());
        $this->assertSame(109500.0, $precio['guaranies']);
        $this->assertSame(15.0, $precio['usd']);
        $this->assertSame(7300.0, $precio['tipo_cambio']);
    }

    public function test_un_plan_en_guaranies_no_convierte(): void
    {
        $servicio = new Servicio;
        $servicio->setRelation('plan', new Plan([
            'moneda' => 'PYG',
            'precio' => 150000,
        ]));

        $precio = $servicio->precioMensualFacturable();

        $this->assertFalse($servicio->facturaEnDolares());
        $this->assertSame(150000.0, $precio['guaranies']);
        $this->assertNull($precio['tipo_cambio']);
    }

    public function test_en_dolares_sin_cambio_no_factura(): void
    {
        $servicio = new Servicio;
        $servicio->setRelation('plan', new Plan([
            'moneda' => 'USD',
            'precio' => 10,
        ]));

        $this->expectException(\InvalidArgumentException::class);
        $servicio->precioMensualFacturable(0);
    }
};
