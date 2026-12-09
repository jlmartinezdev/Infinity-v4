<?php

namespace Tests\Unit\Services\GenieAcs;

use App\Services\GenieAcs\CwmpValues;
use PHPUnit\Framework\TestCase;

class CwmpTpLinkWifiTest extends TestCase
{
    public function test_tp_link_usa_pre_shared_key_aunque_enable_no_vino(): void
    {
        $redes = CwmpValues::wifiNetworks($this->dispositivoTpLink(enable: null));

        $this->assertCount(1, $redes);
        $this->assertTrue($redes[0]['enabled']);
        $this->assertSame('Casa', $redes[0]['ssid']);
        $this->assertSame(
            'InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.X_TP_PreSharedKey',
            $redes[0]['passphrase_path']
        );
    }

    public function test_tp_link_apagado_no_se_ofrece(): void
    {
        $redes = CwmpValues::wifiNetworks($this->dispositivoTpLink(enable: false));

        $this->assertFalse($redes[0]['enabled']);
    }

    public function test_key_passphrase_sigue_primero_si_el_cpe_la_publica(): void
    {
        $device = $this->dispositivoTpLink(enable: true);
        $device['InternetGatewayDevice']['LANDevice']['1']['WLANConfiguration']['1']['KeyPassphrase'] = [
            '_writable' => true,
        ];

        $redes = CwmpValues::wifiNetworks($device);

        $this->assertSame(
            'InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.KeyPassphrase',
            $redes[0]['passphrase_path']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function dispositivoTpLink(mixed $enable): array
    {
        $nodoEnable = ['_writable' => true];
        if ($enable !== null) {
            $nodoEnable['_value'] = $enable;
        }

        return [
            'InternetGatewayDevice' => [
                'LANDevice' => [
                    '1' => [
                        'WLANConfiguration' => [
                            '1' => [
                                'Enable' => $nodoEnable,
                                'SSID' => ['_value' => 'Casa', '_writable' => true],
                                'X_TP_PreSharedKey' => ['_writable' => true],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
