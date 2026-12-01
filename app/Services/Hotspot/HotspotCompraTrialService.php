<?php

namespace App\Services\Hotspot;

use App\Models\Router;
use App\Services\MikroTikService;
use InvalidArgumentException;
use RouterOS\Query;
use Throwable;

class HotspotCompraTrialService
{
    public const PERFIL = 'compra-3m';

    public const SEGUNDOS = 180;

    public const ESPERA_SEG = 20 * 60;

    public function __construct(private readonly MikroTikService $mikrotik) {}

    /**
     * Crea o reutiliza un usuario local de 3 minutos en el hotspot, para pagar el paquete.
     *
     * @return array{username: string, password: string, segundos: int}
     */
    public function abrir(Router $router, string $mac): array
    {
        $username = self::username($mac);
        $password = self::password($username, (int) $router->router_id);
        $client = null;

        try {
            $client = $this->mikrotik->connect($router);
            $this->asegurarPerfil($client);
            $user = $this->usuario($client, $username);
            $ahora = time();

            if ($user !== null) {
                $marca = self::marcaDesdeComentario((string) ($user['comment'] ?? ''));
                $decision = self::decision(
                    $marca ?? 0,
                    self::segundos((string) ($user['uptime'] ?? '0s')),
                    $this->estaActivo($client, $username),
                    $ahora
                );
                if ($decision === 'agotado') {
                    throw new CompraTrialAgotadoException('Ya usaste los 3 minutos para comprar. Podés intentar de nuevo en 20 minutos.');
                }
                if ($decision === 'renovar') {
                    $this->leer($client, (new Query('/ip/hotspot/user/remove'))->equal('.id', (string) $user['.id']));
                    $user = null;
                }
            }

            if ($user === null) {
                $this->leer($client, (new Query('/ip/hotspot/user/add'))
                    ->equal('name', $username)
                    ->equal('password', $password)
                    ->equal('profile', self::PERFIL)
                    ->equal('limit-uptime', '3m')
                    ->equal('comment', 'Infinity compra '.$ahora));
            }

            return [
                'username' => $username,
                'password' => $password,
                'segundos' => self::SEGUNDOS,
            ];
        } catch (CompraTrialAgotadoException $e) {
            throw $e;
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new \RuntimeException('No se pudo activar el internet para la compra.', 0, $e);
        } finally {
            if ($client !== null) {
                $this->mikrotik->disconnect();
            }
        }
    }

    public static function username(string $mac): string
    {
        $hex = strtoupper(str_replace([':', '-'], '', trim($mac)));
        if (! preg_match('/^[0-9A-F]{12}$/', $hex)) {
            throw new InvalidArgumentException('La MAC no es válida.');
        }

        return 'C'.$hex;
    }

    public static function password(string $username, int $routerId): string
    {
        return substr(hash_hmac('sha256', $username.'|'.$routerId, (string) config('app.key')), 0, 12);
    }

    public static function segundos(string $uptime): int
    {
        $uptime = strtolower(trim($uptime));
        if (preg_match('/^(\d+):(\d+):(\d+)$/', $uptime, $reloj)) {
            return ((int) $reloj[1]) * 3600 + ((int) $reloj[2]) * 60 + (int) $reloj[3];
        }

        $total = 0;
        if (preg_match_all('/(\d+)([wdhms])/', $uptime, $partes, PREG_SET_ORDER)) {
            foreach ($partes as $parte) {
                $n = (int) $parte[1];
                $total += match ($parte[2]) {
                    'w' => $n * 604800,
                    'd' => $n * 86400,
                    'h' => $n * 3600,
                    'm' => $n * 60,
                    default => $n,
                };
            }
        }

        return $total;
    }

    public static function marcaDesdeComentario(string $comment): ?int
    {
        if (preg_match('/Infinity compra (\d{10})/', $comment, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * @return 'reutilizar'|'renovar'|'agotado'
     */
    public static function decision(int $comentarioEn, int $uptimeSeg, bool $activo, int $ahora): string
    {
        $restante = self::SEGUNDOS - $uptimeSeg;
        if ($activo || $restante > 20) {
            return 'reutilizar';
        }
        if ($ahora - $comentarioEn < self::ESPERA_SEG) {
            return 'agotado';
        }

        return 'renovar';
    }

    /**
     * @param  mixed  $client
     */
    protected function asegurarPerfil($client): void
    {
        $filas = $this->leer($client, (new Query('/ip/hotspot/user/profile/print'))->where('name', self::PERFIL));
        $id = null;
        foreach ($filas as $fila) {
            if (is_array($fila) && (string) ($fila['name'] ?? '') === self::PERFIL && ! empty($fila['.id'])) {
                $id = (string) $fila['.id'];
            }
        }

        $query = $id
            ? (new Query('/ip/hotspot/user/profile/set'))->equal('.id', $id)
            : (new Query('/ip/hotspot/user/profile/add'))->equal('name', self::PERFIL);

        $this->leer($client, $query
            ->equal('session-timeout', '3m')
            ->equal('shared-users', '1')
            ->equal('rate-limit', '10M/10M')
            ->equal('idle-timeout', 'none'));
    }

    /**
     * @param  mixed  $client
     * @return array<string, mixed>|null
     */
    protected function usuario($client, string $username): ?array
    {
        foreach ($this->leer($client, (new Query('/ip/hotspot/user/print'))->where('name', $username)) as $fila) {
            if (is_array($fila) && (string) ($fila['name'] ?? '') === $username && ! empty($fila['.id'])) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * @param  mixed  $client
     */
    protected function estaActivo($client, string $username): bool
    {
        foreach ($this->leer($client, (new Query('/ip/hotspot/active/print'))->where('user', $username)) as $fila) {
            if (is_array($fila) && (string) ($fila['user'] ?? '') === $username) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  mixed  $client
     * @return list<array<string, mixed>>
     */
    protected function leer($client, Query $query): array
    {
        $res = $client->query($query)->read();
        $filas = [];
        foreach (is_array($res) ? $res : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }
            if (isset($fila['!trap']) || (($fila['type'] ?? '') === 'trap')) {
                throw new \RuntimeException((string) ($fila['message'] ?? 'El router no aceptó el acceso.'));
            }
            $filas[] = $fila;
        }

        return $filas;
    }
}
