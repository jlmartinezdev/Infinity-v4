<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Última falla del motor de sugerencias de WhatsApp. El panel la muestra para que
 * nadie se entere tarde de que la IA dejó de responder.
 */
class WaAgenteSalud
{
    private const CLAVE = 'wa_agente_salud';

    /** Fallas que no se arreglan solas: se avisan desde la primera. */
    private const INMEDIATAS = ['sin_credito', 'clave_invalida', 'sin_clave'];

    /** Un corte suelto no es noticia; tres seguidos sí. */
    private const MINIMO_TRANSITORIAS = 3;

    public static function registrarFalla(string $motor, string $motivo): void
    {
        try {
            $previa = self::leer();
            $misma = $previa !== null && $previa['motor'] === $motor;
            $ahora = now()->toIso8601String();
            Cache::put(self::CLAVE, [
                'motor' => $motor,
                'motivo' => $motivo,
                'desde' => $misma ? $previa['desde'] : $ahora,
                'ultima' => $ahora,
                'seguidas' => $misma ? $previa['seguidas'] + 1 : 1,
            ], now()->addDays(2));

            if (! $misma) {
                Log::error('[WA agent] El motor de sugerencias falla', ['motor' => $motor, 'motivo' => $motivo]);
            }
        } catch (\Throwable) {
            // El aviso no debe romper el agente.
        }
    }

    public static function registrarExito(): void
    {
        try {
            Cache::forget(self::CLAVE);
        } catch (\Throwable) {
            // El aviso no debe romper el agente.
        }
    }

    /**
     * @return array{motivo: string, mensaje: string, desde: string, seguidas: int}|null
     */
    public static function aviso(): ?array
    {
        $falla = self::leer();
        if ($falla === null) {
            return null;
        }
        if (! in_array($falla['motivo'], self::INMEDIATAS, true) && $falla['seguidas'] < self::MINIMO_TRANSITORIAS) {
            return null;
        }

        return [
            'motivo' => $falla['motivo'],
            'mensaje' => self::mensaje($falla['motor'], $falla['motivo']),
            'desde' => $falla['desde'],
            'seguidas' => $falla['seguidas'],
        ];
    }

    /** Error interno del motor en palabras para el asesor. */
    public static function explicar(?string $error): ?string
    {
        if ($error === null || ! str_starts_with($error, 'claude_')) {
            return $error;
        }
        $motivo = substr($error, strlen('claude_'));
        if (in_array($motivo, ['refusal', 'max_tokens', 'schema_enforcement_failed', 'json_invalido', 'sin_reply'], true)) {
            return 'La IA no pudo redactar esta respuesta. Pruebe de nuevo o escríbala a mano.';
        }

        return self::mensaje('claude', $motivo);
    }

    private static function mensaje(string $motor, string $motivo): string
    {
        $detalle = match ($motivo) {
            'sin_credito' => 'Se agotó el crédito de la API. Hay que recargarlo.',
            'clave_invalida' => 'La clave de la API no es válida o no tiene permiso.',
            'sin_clave' => 'Falta configurar la clave de la API.',
            'limite' => 'La API está rechazando pedidos por límite de uso.',
            'sobrecarga' => 'La API está sobrecargada.',
            default => $motor === 'langgraph'
                ? 'Gemini no responde; los textos que aparecen son genéricos.'
                : 'El servicio de IA no responde.',
        };

        return 'La IA no está generando sugerencias. '.$detalle;
    }

    /**
     * @return array{motor: string, motivo: string, desde: string, ultima: string, seguidas: int}|null
     */
    private static function leer(): ?array
    {
        try {
            $v = Cache::get(self::CLAVE);
        } catch (\Throwable) {
            return null;
        }

        return is_array($v) && isset($v['motor'], $v['motivo'], $v['desde'], $v['seguidas']) ? $v : null;
    }
}
