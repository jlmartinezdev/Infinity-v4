<?php

namespace App\Services\WhatsApp;

/**
 * Plantilla Meta para retomar el chat de un ticket y abrir la ventana de 24 h.
 * Categoría utilidad: continúa una solicitud existente, no ofrece un plan.
 */
class PlantillaTicketSeguimiento
{
    public static function nombre(): string
    {
        $nombre = trim((string) config('whatsapp.templates.ticket_seguimiento', 'ticket_seguimiento_v2'));

        return $nombre !== '' ? $nombre : 'ticket_seguimiento_v2';
    }

    public static function idioma(): string
    {
        $idioma = trim((string) config('whatsapp.template_languages.ticket_seguimiento', 'es'));

        return $idioma !== '' ? $idioma : 'es';
    }

    public static function cuerpo(): string
    {
        return "Hola {{1}}.\n\n"
            .'Le escribimos de Interplus para retomar la conversación de su solicitud #{{2}} sobre {{3}}. '
            .'Puede responder este mensaje y continuamos por aquí.';
    }

    /**
     * @return list<array{type: string, text: string}>
     */
    public static function parametros(string $nombre, string $ticket, string $asunto): array
    {
        return [
            ['type' => 'text', 'text' => self::nombreCliente($nombre)],
            ['type' => 'text', 'text' => self::numeroTicket($ticket)],
            ['type' => 'text', 'text' => self::asunto($asunto)],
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
                        'body_text' => [['Ana', '1842', 'sin internet']],
                    ],
                ],
                [
                    'type' => 'BUTTONS',
                    'buttons' => [
                        ['type' => 'QUICK_REPLY', 'text' => 'Sí, retomemos'],
                        ['type' => 'QUICK_REPLY', 'text' => 'Más tarde'],
                    ],
                ],
            ],
        ];
    }

    private static function nombreCliente(string $nombre): string
    {
        $nombre = self::limpio($nombre, 80);
        $letras = preg_match_all('/\p{L}/u', $nombre);

        return $letras >= 2 ? $nombre : 'cliente';
    }

    private static function numeroTicket(string $ticket): string
    {
        $digitos = preg_replace('/\D+/', '', $ticket) ?? '';

        return $digitos !== '' ? mb_substr($digitos, 0, 12) : '0';
    }

    private static function asunto(string $asunto): string
    {
        $asunto = self::limpio($asunto, 80);

        return $asunto !== '' ? $asunto : 'soporte';
    }

    private static function limpio(string $texto, int $max): string
    {
        $texto = trim((string) (preg_replace('/\s+/u', ' ', $texto) ?? ''));

        return mb_substr($texto, 0, $max);
    }
}
