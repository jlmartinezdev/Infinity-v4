<?php

namespace App\Services\WhatsApp;

/**
 * Plantilla Meta para mandar el link de pago de un pack Wi-Fi.
 * El botón abre https://www.tpago.com.py/links?alias={alias}.
 */
class PlantillaHotspotPago
{
    public static function nombre(): string
    {
        $nombre = trim((string) config('whatsapp.templates.hotspot_pago', 'hotspot_wifi_pago'));

        return $nombre !== '' ? $nombre : 'hotspot_wifi_pago';
    }

    public static function idioma(): string
    {
        $idioma = trim((string) config('whatsapp.template_languages.hotspot_pago', 'es'));

        return $idioma !== '' ? $idioma : 'es';
    }

    public static function cuerpo(): string
    {
        return "Hola. Le escribimos de Interplus.\n\n"
            ."El link para pagar su Wi-Fi ya está listo.\n"
            ."Plan: {{1}}\n"
            ."Monto: {{2}}\n\n"
            .'Cuando el pago se confirme, le enviamos el usuario y el PIN por este mismo WhatsApp.';
    }

    public static function urlBase(): string
    {
        return 'https://www.tpago.com.py/links?alias=';
    }

    public static function aliasDe(string $checkoutUrl): ?string
    {
        $url = trim($checkoutUrl);
        if ($url === '') {
            return null;
        }

        $partes = parse_url($url);
        $query = [];
        parse_str((string) ($partes['query'] ?? ''), $query);
        $alias = trim((string) ($query['alias'] ?? ''));
        if ($alias === '' || preg_match('/^[A-Za-z0-9_-]{4,40}$/', $alias) !== 1) {
            return null;
        }

        return $alias;
    }

    /**
     * @return list<array{type: string, text: string}>
     */
    public static function parametrosCuerpo(string $plan, string $monto): array
    {
        return [
            ['type' => 'text', 'text' => self::texto($plan, 'Wi-Fi')],
            ['type' => 'text', 'text' => self::texto($monto, '0 Gs.')],
        ];
    }

    /**
     * @return list<array{type: string, text: string}>
     */
    public static function parametroBoton(string $alias): array
    {
        return [['type' => 'text', 'text' => $alias]];
    }

    /**
     * @return array<string, mixed>
     */
    public static function definicion(): array
    {
        return [
            'name' => self::nombre(),
            'language' => self::idioma(),
            'category' => 'UTILITY',
            'components' => [
                [
                    'type' => 'BODY',
                    'text' => self::cuerpo(),
                    'example' => [
                        'body_text' => [['WiFi 2 GB', '10.000 Gs.']],
                    ],
                ],
                [
                    'type' => 'BUTTONS',
                    'buttons' => [
                        [
                            'type' => 'URL',
                            'text' => 'Pagar ahora',
                            'url' => self::urlBase().'{{1}}',
                            'example' => [self::urlBase().'ABC12345'],
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function texto(string $valor, string $siVacio): string
    {
        $valor = trim((string) (preg_replace('/\s+/u', ' ', $valor) ?? ''));
        if ($valor === '') {
            $valor = $siVacio;
        }

        return mb_substr($valor, 0, 80);
    }
}
