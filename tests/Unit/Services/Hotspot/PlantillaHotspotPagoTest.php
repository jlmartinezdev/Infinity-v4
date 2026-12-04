<?php

namespace Tests\Unit\Services\Hotspot;

use App\Services\Hotspot\HotspotVentaWhatsapp;
use App\Services\WhatsApp\PlantillaHotspotPago;
use App\Services\WhatsApp\WhatsAppPhoneNormalizer;
use App\Services\WhatsApp\WhatsAppService;
use Tests\TestCase;

class PlantillaHotspotPagoTest extends TestCase
{
    public function test_el_alias_sale_del_link_de_tpago(): void
    {
        $this->assertSame(
            'ABC12345',
            PlantillaHotspotPago::aliasDe('https://www.tpago.com.py/links?alias=ABC12345')
        );
        $this->assertSame(
            'ABC12345',
            PlantillaHotspotPago::aliasDe('https://comercios.bancard.com.py/links?alias=ABC12345')
        );
        $this->assertNull(PlantillaHotspotPago::aliasDe('https://www.tpago.com.py/links'));
        $this->assertNull(PlantillaHotspotPago::aliasDe('https://www.tpago.com.py/links?alias=a'));
    }

    public function test_acepta_celulares_de_paraguay_argentina_brasil_y_espana(): void
    {
        $avisos = new HotspotVentaWhatsapp(new WhatsAppService(new WhatsAppPhoneNormalizer));

        $this->assertSame('595981123456', $avisos->telefonoValido('0981 123 456'));
        $this->assertSame('0981123456', $avisos->formatoLocal('595981123456'));

        $this->assertSame('5491112345678', $avisos->telefonoValido('+54 9 11 1234 5678'));
        $this->assertSame('5491112345678', $avisos->telefonoValido('54 11 1234 5678'));
        $this->assertSame('+54 9 1112345678', $avisos->formatoLocal('5491112345678'));

        $this->assertSame('5511912345678', $avisos->telefonoValido('+55 11 91234 5678'));
        $this->assertSame('5511912345678', $avisos->telefonoValido('11 91234-5678'));
        $this->assertSame('+55 11 912345678', $avisos->formatoLocal('5511912345678'));

        $this->assertSame('34612345678', $avisos->telefonoValido('+34 612 345 678'));
        $this->assertSame('34612345678', $avisos->telefonoValido('612 345 678'));
        $this->assertSame('+34 612345678', $avisos->formatoLocal('34612345678'));

        $this->assertNull($avisos->telefonoValido('12345'));
        $this->assertNull($avisos->telefonoValido('021123456'));
    }
}
