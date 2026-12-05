<?php

namespace Tests\Unit\Services\Huawei;

use App\Services\Huawei\HuaweiOnuWeb;
use PHPUnit\Framework\TestCase;

class HuaweiOnuWebParseTest extends TestCase
{
    public function test_decode_js_hex(): void
    {
        $this->assertSame(' 2.30', HuaweiOnuWeb::decodeJs('\x202\x2e30'));
        $this->assertSame('-15.56', HuaweiOnuWeb::decodeJs('\x2d15\x2e56'));
        $this->assertSame('3A:8B:33:82:AB:21', HuaweiOnuWeb::decodeJs('3A\x3a8B\x3a33\x3a82\x3aAB\x3a21'));
    }

    public function test_parse_optic_html_eg8145(): void
    {
        $html = 'var opticInfos = new Array(new stOpticInfo("InternetGatewayDevice.X_HW_DEBUG.AMP.Optic","\x202\x2e30","\x2d15\x2e56","3330","40","9","\x2d\x2d","\x2d\x2d"),null);';
        $optic = HuaweiOnuWeb::parseOpticHtml($html);

        $this->assertSame(2.3, $optic['tx_power_dbm']);
        $this->assertSame(-15.56, $optic['rx_power_dbm']);
        $this->assertSame(40.0, $optic['temperatura_c']);
    }

    public function test_parse_ssids_html(): void
    {
        $html = 'var WlanWifiArr = new Array(new stWlanWifi("InternetGatewayDevice\x2eLANDevice\x2e1\x2eWLANConfiguration\x2e1","ath0","1","Fliatorres\x20","11bgn","0","100","CN","1","0"),new stWlanWifi("InternetGatewayDevice\x2eLANDevice\x2e1\x2eWLANConfiguration\x2e5","ath8","1","Fliatorres\x205G","11ac","0","100","CN","1","3"),null);';
        $ssids = HuaweiOnuWeb::parseSsidsHtml($html);

        $this->assertSame(['Fliatorres', 'Fliatorres 5G'], $ssids);
    }

    public function test_parse_asociados_html(): void
    {
        $raw = 'new Array(new stAssociatedDevice("InternetGatewayDevice\x2eLANDevice\x2e1\x2eWLANConfiguration\x2e1\x2eAssociatedDevice\x2e1","3A\x3a8B\x3a33\x3a82\x3aAB\x3a21","19521","24","144"),null);';
        $rows = HuaweiOnuWeb::parseAsociadosHtml($raw, [1 => 'Fliatorres']);

        $this->assertCount(1, $rows);
        $this->assertSame('3A:8B:33:82:AB:21', $rows[0]['mac']);
        $this->assertSame('Fliatorres', $rows[0]['ssid']);
        $this->assertSame('19521', $rows[0]['tiempo']);
    }

    public function test_parse_wan_ppp_ipv6_flags(): void
    {
        $html = 'var PPPWanList = new Array(new WanPPP("InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1","AlwaysOn","00\x3a11\x3a41\x3a1F\x3a59\x3a55","Connected","ERROR\x5fNONE","","1\x5fINTERNET\x5fR\x5fVID\x5f199","1","","","Connected","IP\x5fRouted","10\x2e7\x2e8\x2e46","172\x2e255\x2e255\x2e15","1","0","1\x2e1\x2e1\x2e1","user","hash","AlwaysOn","4294967295","199","4294967295","0","0","INTERNET","","0","180","1","1","0","-1","Specified","0","1492","","0","100","0","","1","1","","0","",""),null);';
        $wans = HuaweiOnuWeb::parseWanPppHtml($html);

        $this->assertCount(1, $wans);
        $this->assertSame('INTERNET', $wans[0]['service']);
        $this->assertTrue($wans[0]['ipv4']);
        $this->assertFalse($wans[0]['ipv6']);
        $this->assertSame($wans[0], HuaweiOnuWeb::wanInternet($wans));
    }

    public function test_parse_prefix_acquire_vacio_queda_none(): void
    {
        $html = 'var PrefixAcquirePPP = new Array(null); var IPAddressAcquirePPP = new Array(null);';
        $this->assertSame([], HuaweiOnuWeb::parsePrefixAcquire($html));
        $this->assertSame([], HuaweiOnuWeb::parseAddressAcquire($html));

        $wan = [
            'domain' => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1',
            'name' => 'wan1',
            'service' => 'INTERNET',
            'ipv4' => true,
            'ipv6' => true,
        ];
        $cruzado = HuaweiOnuWeb::cruzarWansConAcquire([$wan], $html)[0];
        $this->assertSame('None', $cruzado['prefix_origin']);
        $this->assertSame('None', $cruzado['address_origin']);
        $this->assertNull($cruzado['prefix_domain']);
        $this->assertFalse(HuaweiOnuWeb::ipv6ConPd($cruzado));
    }

    public function test_parse_prefix_acquire_dhcpv6_pd(): void
    {
        $html = 'var PrefixAcquirePPP = new Array(new PrefixAcquireItem("InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1.X_HW_IPv6.IPv6Prefix.1","","PrefixDelegation",""),null);'
            .'var IPAddressAcquirePPP = new Array(new IPAddressAcquirePPPItem("InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1.X_HW_IPv6.IPv6Address.1","","AutoConfigured","","","0",""),null);';
        $prefixes = HuaweiOnuWeb::parsePrefixAcquire($html);
        $addrs = HuaweiOnuWeb::parseAddressAcquire($html);

        $this->assertSame('PrefixDelegation', $prefixes[0]['origin']);
        $this->assertSame('AutoConfigured', $addrs[0]['origin']);

        $wan = [
            'domain' => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1',
            'ipv6' => true,
        ];
        $cruzado = HuaweiOnuWeb::cruzarWansConAcquire([$wan], $html)[0];
        $this->assertTrue(HuaweiOnuWeb::ipv6ConPd($cruzado));
        $this->assertSame('PrefixDelegation', $cruzado['prefix_origin']);
        $this->assertSame('AutoConfigured', $cruzado['address_origin']);
        $this->assertStringContainsString('IPv6Prefix.1', (string) $cruzado['prefix_domain']);
    }

    public function test_payload_ipv6_crea_instancias_con_add(): void
    {
        $wan = [
            'domain' => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1',
            'prefix_domain' => null,
            'address_domain' => null,
        ];
        $payload = HuaweiOnuWeb::payloadIpv6($wan, 'tok');

        $this->assertStringContainsString('Add_n=', $payload['path']);
        $this->assertStringContainsString('Add_m=', $payload['path']);
        $this->assertSame('PrefixDelegation', $payload['fields']['Add_n.Origin']);
        $this->assertSame('AutoConfigured', $payload['fields']['Add_m.Origin']);
        $this->assertSame('1', $payload['fields']['y.X_HW_IPv6Enable']);
        $this->assertSame('tok', $payload['fields']['x.X_HW_Token']);
    }

    public function test_payload_ipv6_edita_instancias_existentes(): void
    {
        $wan = [
            'domain' => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1',
            'prefix_domain' => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1.X_HW_IPv6.IPv6Prefix.1',
            'address_domain' => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1.X_HW_IPv6.IPv6Address.1',
        ];
        $payload = HuaweiOnuWeb::payloadIpv6($wan, 'tok');

        $this->assertStringContainsString('n=', $payload['path']);
        $this->assertStringNotContainsString('Add_n=', $payload['path']);
        $this->assertSame('PrefixDelegation', $payload['fields']['n.Origin']);
        $this->assertSame('AutoConfigured', $payload['fields']['m.Origin']);
    }

    public function test_payload_apagar_ipv6_deja_ipv4(): void
    {
        $wan = [
            'domain' => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1',
        ];
        $payload = HuaweiOnuWeb::payloadApagarIpv6($wan, 'tok');

        $this->assertStringContainsString('WANPPPConnection.1', $payload['path']);
        $this->assertStringNotContainsString('Add_', $payload['path']);
        $this->assertSame('1', $payload['fields']['y.X_HW_IPv4Enable']);
        $this->assertSame('0', $payload['fields']['y.X_HW_IPv6Enable']);
        $this->assertSame('tok', $payload['fields']['x.X_HW_Token']);
    }

    public function test_html_es_huawei(): void
    {
        $this->assertTrue(HuaweiOnuWeb::htmlEsHuawei("var ProductName = 'EG8145V5';"));
        $this->assertFalse(HuaweiOnuWeb::htmlEsHuawei('<html><title>Router</title></html>'));
    }

    public function test_parse_wan_bridge_vlan_198(): void
    {
        $ppp = $this->wanJs('WanPPP', 26, [
            0 => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1',
            6 => '1_INTERNET_R_VID_199',
            11 => 'IP_Routed',
            21 => '199',
            25 => 'INTERNET',
        ]);
        $ip = $this->wanJs('WanIP', 25, [
            0 => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.2.WANIPConnection.1',
            6 => '2_INTERNET_B_VID_198',
            11 => 'IP_Bridged',
            19 => '198',
            24 => 'INTERNET',
        ]);
        $wans = HuaweiOnuWeb::parseWanConexiones('var PPPWanList = new Array('.$ppp.',null); var IPWanList = new Array('.$ip.',null);');

        $this->assertCount(2, $wans);
        $this->assertSame(199, $wans[0]['vlan']);
        $this->assertSame('IP_Routed', $wans[0]['mode']);
        $bridge = HuaweiOnuWeb::wanBridgeVlan($wans, 198);
        $this->assertNotNull($bridge);
        $this->assertSame('IP_Bridged', $bridge['mode']);
        $this->assertNull(HuaweiOnuWeb::wanBridgeVlan($wans, 199));
    }

    public function test_payload_hotspot_bridge_vlan_198_en_ssid1(): void
    {
        $payload = HuaweiOnuWeb::payloadHotspotBridge(198, 'tok');

        $this->assertSame('IP_Bridged', $payload['GROUP_a_y.ConnectionType']);
        $this->assertSame('198', $payload['GROUP_a_y.X_HW_VLAN']);
        $this->assertSame('2_INTERNET_B_VID_198', $payload['GROUP_a_y.Name']);
        $this->assertArrayNotHasKey('GROUP_a_y.X_HW_BindPhyPortInfo', $payload);
        $this->assertSame('tok', $payload['x.X_HW_Token']);
    }

    public function test_el_segundo_ssid_queda_abierto_en_ssid2(): void
    {
        $payload = HuaweiOnuWeb::payloadSsidAbierto('InterPlus Wi-Fi Zone', 'tok');

        $this->assertSame('1', $payload['y.Enable']);
        $this->assertSame('InterPlus Wi-Fi Zone', $payload['y.SSID']);
        $this->assertSame('None', $payload['y.BasicAuthenticationMode']);
        $this->assertSame('SSID2', HuaweiOnuWeb::puertoSsid(2));
        $this->assertSame('SSID1', HuaweiOnuWeb::puertoSsid(1));
    }

    public function test_el_alta_del_segundo_ssid_cuelga_del_radio_24(): void
    {
        $payload = HuaweiOnuWeb::payloadAltaSsidAbierto(
            'InterPlus Wi-Fi Zone',
            'InternetGatewayDevice.LANDevice.1.WiFi.Radio.1',
            'tok'
        );

        $this->assertSame('InterPlus Wi-Fi Zone', $payload['y.SSID']);
        $this->assertSame('None', $payload['y.BasicEncryptionModes']);
        $this->assertSame('InternetGatewayDevice.LANDevice.1.WiFi.Radio.1', $payload['y.LowerLayers']);
    }

    public function test_separa_la_red_24_de_la_de_5ghz(): void
    {
        $html = 'var WlanArr = new Array('
            .$this->wlanJs(1, 'Casa', 1).','
            .$this->wlanJs(5, 'Casa_5G', 2).',null);';
        $banda = HuaweiOnuWeb::instanciasRadio(HuaweiOnuWeb::parseWlanInstancias($html), 1);

        $this->assertCount(1, $banda);
        $this->assertSame(1, $banda[0]['indice']);
        $this->assertSame('Casa', $banda[0]['ssid']);
        $this->assertSame(1, $banda[0]['radio']);
    }

    public function test_certifica_el_segundo_ssid_abierto_en_la_vlan_198(): void
    {
        $wifi = 'var WlanArr = new Array('
            .$this->wlanJs(1, 'Casa', 1, 'WPAand11i').','
            .$this->wlanJs(2, 'InterPlus Wi-Fi Zone', 1, 'Basic').',null);';
        $ip = $this->wanJs('WanIP', 25, [
            0 => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.2.WANIPConnection.1',
            6 => '2_INTERNET_B_VID_198',
            11 => 'IP_Bridged',
            19 => '198',
            24 => 'INTERNET',
        ]);
        $politica = 'new PolicyRouteItem("d","SourcePhyPort","","wan1.2.ip1","","SSID2")';

        $cert = HuaweiOnuWeb::certificarSegundoSsid(
            HuaweiOnuWeb::parseWlanInstancias($wifi),
            HuaweiOnuWeb::parseWanConexiones('var IPWanList = new Array('.$ip.',null);'),
            HuaweiOnuWeb::parsePolicyRoutes($politica),
            'InterPlus Wi-Fi Zone',
            198,
            'Casa'
        );

        $this->assertTrue($cert['ok']);
        $this->assertSame('SSID2', $cert['puerto']);
        $this->assertSame('Casa', $cert['principal']);
    }

    public function test_no_certifica_si_el_ssid_1_cambio_o_la_vlan_ata_al_cliente(): void
    {
        $wifi = 'var WlanArr = new Array('
            .$this->wlanJs(1, 'InterPlus Wi-Fi Zone', 1, 'Basic').','
            .$this->wlanJs(2, 'InterPlus Wi-Fi Zone', 1, 'Basic').',null);';
        $pisado = HuaweiOnuWeb::certificarSegundoSsid(
            HuaweiOnuWeb::parseWlanInstancias($wifi),
            [],
            [],
            'InterPlus Wi-Fi Zone',
            198,
            'Casa'
        );
        $this->assertFalse($pisado['ok']);
        $this->assertSame('El SSID 1 quedó como la red del hotspot.', $pisado['mensaje']);

        $wifiCliente = 'var WlanArr = new Array('
            .$this->wlanJs(1, 'Casa', 1, 'WPAand11i').','
            .$this->wlanJs(2, 'InterPlus Wi-Fi Zone', 1, 'Basic').',null);';
        $ip = $this->wanJs('WanIP', 25, [
            0 => 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.2.WANIPConnection.1',
            11 => 'IP_Bridged',
            19 => '198',
        ]);
        $malPuerto = HuaweiOnuWeb::certificarSegundoSsid(
            HuaweiOnuWeb::parseWlanInstancias($wifiCliente),
            HuaweiOnuWeb::parseWanConexiones('var IPWanList = new Array('.$ip.',null);'),
            HuaweiOnuWeb::parsePolicyRoutes('new PolicyRouteItem("d","SourcePhyPort","","wan1.2.ip1","","SSID1")'),
            'InterPlus Wi-Fi Zone',
            198,
            'Casa'
        );
        $this->assertFalse($malPuerto['ok']);
        $this->assertSame('La VLAN 198 no quedó atada a SSID2.', $malPuerto['mensaje']);
    }

    public function test_alias_de_la_wan_bridge(): void
    {
        $this->assertSame(
            'wan1.2.ip1',
            HuaweiOnuWeb::aliasWan('InternetGatewayDevice.WANDevice.1.WANConnectionDevice.2.WANIPConnection.1')
        );
        $this->assertSame(
            'wan1.1.ppp1',
            HuaweiOnuWeb::aliasWan('InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1')
        );
    }

    private function wlanJs(int $indice, string $ssid, int $radio, string $beacon = ''): string
    {
        $valores = array_fill(0, 24, '');
        $valores[0] = 'InternetGatewayDevice.LANDevice.1.WLANConfiguration.'.$indice;
        $valores[3] = $ssid;
        $valores[7] = $beacon;
        $valores[23] = 'InternetGatewayDevice.LANDevice.1.WiFi.Radio.'.$radio;

        return $this->wanJs('stWlan', 24, $valores);
    }

    /**
     * @param  array<int, string>  $valores
     */
    private function wanJs(string $ctor, int $cantidad, array $valores): string
    {
        $args = [];
        for ($i = 0; $i < $cantidad; $i++) {
            $args[] = '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $valores[$i] ?? '').'"';
        }

        return 'new '.$ctor.'('.implode(',', $args).')';
    }
}
