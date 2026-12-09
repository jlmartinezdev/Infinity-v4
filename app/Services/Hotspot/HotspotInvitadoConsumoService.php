<?php

namespace App\Services\Hotspot;

use App\Models\HotspotInvitadoConsumo;
use Illuminate\Support\Facades\DB;

class HotspotInvitadoConsumoService
{
    /**
     * El contador del router vuelve a cero cuando la sesión se reinicia.
     *
     * @return array{total: int, visto: int}
     */
    public static function sumar(int $guardado, int $visto, int $ahora): array
    {
        $guardado = max(0, $guardado);
        $visto = max(0, $visto);
        $ahora = max(0, $ahora);
        $delta = $ahora >= $visto ? $ahora - $visto : $ahora;

        return [
            'total' => $guardado + $delta,
            'visto' => $ahora,
        ];
    }

    public static function texto(int $bytes): string
    {
        $bytes = max(0, $bytes);
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            $kb = $bytes / 1024;

            return number_format($kb, $kb < 10 ? 1 : 0, ',', '').' KB';
        }
        $mb = $bytes / (1024 * 1024);
        if ($mb < 1024) {
            return number_format($mb, $mb >= 10 ? 0 : 1, ',', '').' MB';
        }
        $gb = $mb / 1024;

        return number_format($gb, $gb >= 10 ? 0 : 1, ',', '').' GB';
    }

    public function registrar(int $routerId, string $mac, ?string $hostname, ?string $ip, ?int $bajada, ?int $subida): HotspotInvitadoConsumo
    {
        return DB::transaction(function () use ($routerId, $mac, $hostname, $ip, $bajada, $subida) {
            $fila = HotspotInvitadoConsumo::query()->firstOrCreate(
                ['router_id' => $routerId, 'mac' => $mac],
                [
                    'bytes_bajada' => 0,
                    'bytes_subida' => 0,
                    'sesion_bajada' => 0,
                    'sesion_subida' => 0,
                ]
            );
            $fila = HotspotInvitadoConsumo::query()->whereKey($fila->getKey())->lockForUpdate()->first() ?? $fila;

            if ($bajada !== null) {
                $suma = self::sumar((int) $fila->bytes_bajada, (int) $fila->sesion_bajada, $bajada);
                $fila->bytes_bajada = $suma['total'];
                $fila->sesion_bajada = $suma['visto'];
            }
            if ($subida !== null) {
                $suma = self::sumar((int) $fila->bytes_subida, (int) $fila->sesion_subida, $subida);
                $fila->bytes_subida = $suma['total'];
                $fila->sesion_subida = $suma['visto'];
            }
            if ($hostname !== null && $hostname !== '') {
                $fila->hostname = $hostname;
            }
            if ($ip !== null && $ip !== '' && $ip !== '—') {
                $fila->ip = $ip;
            }
            $fila->save();

            return $fila;
        });
    }
}
