<?php

namespace App\Services\WhatsApp\Soporte;

/** Saca datos personales de un chat antes de estudiarlo. */
class AnonimizadorChat
{
    /** Palabras que siguen a "hola" y no son nombres. */
    private const NO_NOMBRES = 'buen|buenos|buenas|que|qué|como|cómo|si|sí|no|me|mi|le|les|te|se|por|para|quiero|quería|queria|necesito|tengo|disculpe|disculpa|señor|señora|un|una|el|la|los|las|gracias|muy|ya|estoy|soy|bienvenido|bienvenida|interplus|amigo|amiga';

    /**
     * @param  list<string>  $nombres  nombres conocidos del contacto
     */
    public static function limpiar(string $texto, array $nombres = []): string
    {
        $t = preg_replace('/\s+/u', ' ', trim($texto)) ?? '';
        $reglas = [
            '~https?://\S+|www\.\S+~iu' => '[enlace]',
            '~[\w.+-]+@[\w-]+(?:\.[\w-]+)+~u' => '[correo]',
            // Clave escrita después de "clave:" o "contraseña es".
            '~((?:clave|contrase[nñ]a|password)\b[^.:=\n]{0,30}?(?::|=|\b(?:es|sea|ser[ií]a|quede)\b))\s*["“]?\S+~iu' => '$1 [clave]',
            // Letras y números mezclados: claves, usuarios, series. No toca "150mil" ni "20mbps".
            '~(?<![\w@])(?!\d+(?:mil|mb|mbps|megas?|gs|hs|hrs|am|pm|gb)\b)(?=[\w@#*!$%.-]*\d)(?=[\w@#*!$%.-]*\p{L})[\w@#*!$%-]{5,}~iu' => '[código]',
            // Teléfonos, cédulas y cuentas, con o sin separadores. Deja montos como 150.000.
            '~\+?\d[\d\s.\-/]{5,}\d~u' => fn (array $m) => self::esMonto($m[0]) ? $m[0] : '[número]',
            '~\d{6,}~u' => '[número]',
            '~\b(sr|sra|srta|se[nñ]or|se[nñ]ora|se[nñ]orita|don|do[nñ]a)\b\.?\s+\p{Lu}[\p{L}]+(?:\s+\p{Lu}[\p{L}]+){0,3}~u' => '$1. [nombre]',
            '~\b(Sr|Sra|Srta|Se[nñ]or|Se[nñ]ora|Se[nñ]orita|Don|Do[nñ]a)\b\.?\s+\p{Lu}[\p{L}]+(?:\s+\p{Lu}[\p{L}]+){0,3}~u' => '$1. [nombre]',
            '~\b((?:hola|soy|me llamo|a nombre de|mi nombre es)[,!]?\s+)(?!(?:'.self::NO_NOMBRES.')\b)\p{L}{3,}(?:\s+\p{Lu}\p{L}+){0,3}~iu' => '$1[nombre]',
        ];
        foreach ($reglas as $patron => $cambio) {
            $t = (is_string($cambio) ? preg_replace($patron, $cambio, $t) : preg_replace_callback($patron, $cambio, $t)) ?? $t;
        }

        // Nombre completo suelto: tres o más palabras con mayúscula, o un mensaje que solo trae dos.
        $t = preg_replace('~\b\p{Lu}\p{Ll}+(?:\s+\p{Lu}\p{Ll}+){2,}\b~u', '[nombre]', $t) ?? $t;
        $t = preg_replace('~(^|/ )(?!Buen|Muy|Hola|Ok|Plan)\p{Lu}\p{Ll}{2,}\s+\p{Lu}\p{Ll}{2,}(?=\s*(?:/|\[número\]|$))~u', '$1[nombre]', $t) ?? $t;
        // Hablando de claves, una palabra sola en un mensaje suele ser la clave.
        if (preg_match('/contrase[nñ]a|\bclave\b/iu', $t)) {
            $t = preg_replace('~(^|/ )(?!(?:gracias|buen|perfecto|listo|dale|claro|correcto|hola|okay|entiendo|comprendo|contrase|clave)[\p{L}]*\W*(?:/|$))[^\s/\[\]]{5,}(?=\s*(?:/|$))~iu', '$1[clave]', $t) ?? $t;
        }

        foreach ($nombres as $nombre) {
            foreach (preg_split('/[^\p{L}]+/u', $nombre) ?: [] as $parte) {
                if (mb_strlen($parte) >= 4) {
                    $t = preg_replace('~\b'.preg_quote($parte, '~').'\b~iu', '[nombre]', $t) ?? $t;
                }
            }
        }

        return trim(preg_replace('/\[nombre\](?:\s+\[nombre\])+/u', '[nombre]', $t) ?? $t);
    }

    private static function esMonto(string $n): bool
    {
        return (bool) preg_match('/^\d{1,3}(?:\.\d{3}){1,2}$/', trim($n)) && (int) str_replace('.', '', $n) % 500 === 0;
    }
}
