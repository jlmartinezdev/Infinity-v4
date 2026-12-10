<?php

namespace Tests\Unit\Services\WhatsApp;

use App\Services\WhatsApp\PlantillaTicketSeguimiento;
use Tests\TestCase;

class PlantillaTicketSeguimientoTest extends TestCase
{
    public function test_el_cuerpo_retoma_la_conversacion_sin_preguntar_el_inconveniente(): void
    {
        $cuerpo = PlantillaTicketSeguimiento::cuerpo();

        $this->assertStringContainsString('{{1}}', $cuerpo);
        $this->assertStringContainsString('#{{2}}', $cuerpo);
        $this->assertStringContainsString('{{3}}', $cuerpo);
        $this->assertStringContainsString('retomar la conversación', $cuerpo);
        $this->assertStringNotContainsString('inconveniente', $cuerpo);
        $this->assertStringNotContainsString('Premium', $cuerpo);
        $this->assertDoesNotMatchRegularExpression('/\b(podés|tenés|avisanos|puedes|tienes)\b/u', $cuerpo);

        $def = PlantillaTicketSeguimiento::definicion();
        $this->assertSame('ticket_seguimiento_v2', $def['name']);
        $this->assertSame('UTILITY', $def['category']);
        $this->assertSame('es', $def['language']);
        $this->assertSame('Sí, retomemos', $def['components'][1]['buttons'][0]['text']);
        $this->assertSame('Más tarde', $def['components'][1]['buttons'][1]['text']);
        $this->assertSame([['Ana', '1842', 'sin internet']], $def['components'][0]['example']['body_text']);
    }

    public function test_completa_nombre_ticket_y_asunto(): void
    {
        $this->assertSame(
            [
                ['type' => 'text', 'text' => 'Ana'],
                ['type' => 'text', 'text' => '1842'],
                ['type' => 'text', 'text' => 'sin internet'],
            ],
            PlantillaTicketSeguimiento::parametros('Ana', '1842', 'sin internet')
        );
        $this->assertSame(
            [
                ['type' => 'text', 'text' => 'cliente'],
                ['type' => 'text', 'text' => '0'],
                ['type' => 'text', 'text' => 'soporte'],
            ],
            PlantillaTicketSeguimiento::parametros('0981', '', '   ')
        );
    }
}
