<?php

namespace App\Services\WhatsApp;

/**
 * Plantilla Meta con el usuario y el PIN cuando el pack Wi-Fi ya está pago.
 */
class PlantillaHotspotAcceso
{
    public static function nombre(): string
    {
        $nombre = trim((string) config('whatsapp.templates.hotspot_acceso', 'hotspot_wifi_acceso_v3'));

        return $nombre !== '' ? $nombre : 'hotspot_wifi_acceso_v3';
    }

    public static function idioma(): string
    {
        $idioma = trim((string) config('whatsapp.template_languages.hotspot_acceso', 'es'));

        return $idioma !== '' ? $idioma : 'es';
    }

    public static function cuerpo(): string
    {
        return "Confirmamos su compra de Wi-Fi en Interplus.\n\n"
            ."Plan: {{1}}\n"
            ."En la pantalla del Wi-Fi Zone, el primer campo es {{2}} y el segundo campo es {{3}}.\n\n"
            .'Guarde este mensaje para volver a conectarse.';
    }

    /**
     * @return list<array{type: string, text: string}>
     */
    public static function parametros(string $usuario, string $pin, string $plan): array
    {
        return [
            ['type' => 'text', 'text' => self::texto($plan, 'Wi-Fi')],
            ['type' => 'text', 'text' => self::texto($usuario, 'usuario')],
            ['type' => 'text', 'text' => self::texto($pin, 'conexion')],
        ];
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
                        'body_text' => [['WiFi 2 GB', '9536145524', 'norteyuty']],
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
