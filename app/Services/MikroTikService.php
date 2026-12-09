<?php

namespace App\Services;

use App\Models\MikrotikOperacionPendiente;
use App\Models\PerfilPppoe;
use App\Models\Router;
use App\Models\RouterNetworkBackup;
use App\Models\RouterNetworkBackupAddress;
use App\Models\RouterNetworkBackupRoute;
use App\Models\RouterScheduler;
use App\Models\RouterScript;
use App\Models\Servicio;
use App\Models\ServicioHotspot;
use App\Support\HotspotLoginBy;
use App\Support\HotspotSesionOrigen;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RouterOS\Client;
use RouterOS\Config;
use RouterOS\Query;
use Throwable;

class MikroTikService
{
    protected ?Client $client = null;

    protected ?Router $router = null;

    /** @var resource|null */
    protected $routerLock = null;

    protected ?int $lockedRouterId = null;

    public function __construct(
        protected int $timeout = 30,
        protected int $socketTimeout = 60,
        protected bool $ssl = false
    ) {
        $this->timeout = (int) config('mikrotik.timeout', 30);
        $this->socketTimeout = (int) config('mikrotik.socket_timeout', 60);
        $this->ssl = (bool) config('mikrotik.ssl', false);
    }

    /**
     * Obtiene un cliente RouterOS conectado al router dado.
     */
    public function connect(Router $router): Client
    {
        $this->adquirirLockRouter($router);

        $port = (int) ($router->api_port ?: config('mikrotik.port', 8728));
        $ssl = $this->ssl || $port === 8729;

        Log::info('[MikroTik] Conectando', ['router' => $router->ip, 'port' => $port, 'ssl' => $ssl]);

        $config = new Config([
            'host' => $router->ip,
            'user' => $router->usuario,
            'pass' => $router->password ?? '',
            'port' => $port,
            'timeout' => $this->timeout,
            'socket_timeout' => $this->socketTimeout,
            'ssl' => $ssl,
        ]);

        $this->client = new Client($config);
        $this->router = $router;

        Log::info('[MikroTik] Conexión establecida', ['router' => $router->ip]);

        return $this->client;
    }

    /**
     * Cierra la conexión actual.
     */
    public function disconnect(bool $liberarLock = true): void
    {
        if ($this->client instanceof Client) {
            try {
                $ref = new \ReflectionObject($this->client);
                if ($ref->hasProperty('connector')) {
                    $prop = $ref->getProperty('connector');
                    $prop->setAccessible(true);
                    $connector = $prop->getValue($this->client);
                    if (is_object($connector) && method_exists($connector, 'close')) {
                        $connector->close();
                    }
                }
            } catch (Throwable) {
                // el socket puede estar ya cerrado
            }
        }
        $this->client = null;
        $this->router = null;
        if ($liberarLock) {
            $this->liberarLockRouter();
        }
    }

    private function adquirirLockRouter(Router $router): void
    {
        $id = (int) $router->router_id;
        if ($id > 0 && $this->lockedRouterId === $id && is_resource($this->routerLock)) {
            return;
        }
        $this->liberarLockRouter();
        if ($id <= 0) {
            return;
        }
        $dir = storage_path('framework/cache');
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $fp = @fopen($dir.'/mikrotik-api-'.$id.'.lock', 'c');
        if ($fp === false) {
            return;
        }
        flock($fp, LOCK_EX);
        $this->routerLock = $fp;
        $this->lockedRouterId = $id;
    }

    private function liberarLockRouter(): void
    {
        if (is_resource($this->routerLock)) {
            flock($this->routerLock, LOCK_UN);
            fclose($this->routerLock);
        }
        $this->routerLock = null;
        $this->lockedRouterId = null;
    }

    /**
     * Comprueba si la conexión al router responde.
     */
    public function testConnection(Router $router): array
    {
        try {
            $client = $this->connect($router);
            $query = new Query('/system/resource/print');
            $response = $client->query($query)->read();
            $this->disconnect();

            return ['success' => true, 'data' => $response];
        } catch (Throwable $e) {
            Log::warning('MikroTik testConnection failed', ['router' => $router->router_id, 'error' => $e->getMessage()]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Consulta leases DHCP y sesiones PPPoE activas (/ppp/active).
     * Si una consulta timeout, se reintenta la otra en una conexión nueva.
     *
     * @return array{
     *   success: bool,
     *   partial?: bool,
     *   dhcp_activos?: int,
     *   dhcp_total?: int,
     *   pppoe_activos?: int,
     *   dhcp_leases?: list<array{address: string, mac: string, hostname: string, status: string, server: string, expires: string, active: bool, static: bool}>,
     *   pppoe_sesiones?: list<array{name: string, address: string, uptime: string, caller_id: string, service: string}>,
     *   message?: string,
     *   error?: string
     * }
     */
    public function consultarDhcpYPppoeActivos(Router $router): array
    {
        @set_time_limit(120);
        $prevSocket = $this->socketTimeout;
        $this->socketTimeout = max($prevSocket, 90);

        try {
            $client = $this->connect($router);

            $dhcp = ['ok' => false, 'rows' => [], 'error' => null];
            $ppp = ['ok' => false, 'rows' => [], 'error' => null];

            try {
                $raw = $client->query(
                    (new Query('/ppp/active/print'))
                        ->equal('.proplist', '.id,name,address,uptime,caller-id,service')
                )->read();
                $ppp = ['ok' => true, 'rows' => is_array($raw) ? $raw : [], 'error' => null];
            } catch (Throwable $e) {
                Log::warning('MikroTik PPPoE print (proplist) failed', ['router' => $router->router_id, 'error' => $e->getMessage()]);
                $this->disconnect();
                $client = $this->connect($router);
                try {
                    $raw = $client->query(new Query('/ppp/active/print'))->read();
                    $ppp = ['ok' => true, 'rows' => is_array($raw) ? $raw : [], 'error' => null];
                } catch (Throwable $e2) {
                    $ppp['error'] = $e2->getMessage();
                    Log::warning('MikroTik PPPoE print failed', ['router' => $router->router_id, 'error' => $e2->getMessage()]);
                    $this->disconnect();
                    $client = $this->connect($router);
                }
            }

            try {
                $raw = $client->query(
                    (new Query('/ip/dhcp-server/lease/print'))
                        ->equal('.proplist', '.id,address,mac-address,host-name,status,server,expires-after,dynamic')
                )->read();
                $dhcp = ['ok' => true, 'rows' => is_array($raw) ? $raw : [], 'error' => null];
            } catch (Throwable $e) {
                $dhcp['error'] = $e->getMessage();
                Log::warning('MikroTik DHCP print failed', ['router' => $router->router_id, 'error' => $e->getMessage()]);
            }

            $dhcpLeases = $this->mapearDhcpLeases($dhcp['rows']);
            $pppoeSesiones = $this->mapearPppoeSesiones($ppp['rows']);

            $errores = [];
            if (! $dhcp['ok']) {
                $errores[] = 'DHCP: '.$dhcp['error'];
            }
            if (! $ppp['ok']) {
                $errores[] = 'PPPoE: '.$ppp['error'];
            }

            if ($errores !== [] && ! $dhcp['ok'] && ! $ppp['ok']) {
                $msg = implode(' · ', $errores);

                return [
                    'success' => false,
                    'error' => $msg,
                    'message' => $msg,
                ];
            }

            $dhcpActivos = count(array_filter($dhcpLeases, fn (array $l) => $l['active']));
            $dhcpTotal = count($dhcpLeases);
            $pppoeActivos = count($pppoeSesiones);

            $message = sprintf(
                'DHCP activos: %d%s · PPPoE activos: %d',
                $dhcpActivos,
                $dhcpTotal !== $dhcpActivos ? " (total {$dhcpTotal})" : '',
                $pppoeActivos
            );
            if ($errores !== []) {
                $message .= ' · '.implode(' · ', $errores);
            }

            return [
                'success' => true,
                'partial' => $errores !== [],
                'dhcp_activos' => $dhcpActivos,
                'dhcp_total' => $dhcpTotal,
                'pppoe_activos' => $pppoeActivos,
                'dhcp_leases' => $dhcpLeases,
                'pppoe_sesiones' => $pppoeSesiones,
                'message' => $message,
                'error' => $errores !== [] ? implode(' · ', $errores) : null,
            ];
        } finally {
            $this->socketTimeout = $prevSocket;
            $this->disconnect();
        }
    }

    /**
     * @param  list<mixed>  $leasesRaw
     * @return list<array{address: string, mac: string, hostname: string, status: string, server: string, expires: string, active: bool, static: bool}>
     */
    public static function mapearDhcpLeases(array $leasesRaw): array
    {
        $dhcpLeases = [];
        foreach ($leasesRaw as $lease) {
            if (! is_array($lease)) {
                continue;
            }
            $status = strtolower(trim((string) ($lease['status'] ?? '')));
            $activo = $status === 'bound' || $status === '';
            $dynRaw = strtolower(trim((string) ($lease['dynamic'] ?? 'true')));
            $esEstatico = ! in_array($dynRaw, ['true', 'yes', '1'], true);

            $dhcpLeases[] = [
                'address' => trim((string) ($lease['address'] ?? '')),
                'mac' => trim((string) ($lease['mac-address'] ?? $lease['mac_address'] ?? '')),
                'hostname' => trim((string) ($lease['host-name'] ?? $lease['host_name'] ?? '')),
                'status' => $status !== '' ? $status : 'bound',
                'server' => trim((string) ($lease['server'] ?? '')),
                'expires' => trim((string) ($lease['expires-after'] ?? $lease['expires_after'] ?? '')),
                'active' => $activo,
                'static' => $esEstatico,
            ];
        }

        usort($dhcpLeases, function (array $a, array $b): int {
            if ($a['active'] !== $b['active']) {
                return $a['active'] ? -1 : 1;
            }

            return strnatcmp($a['address'], $b['address']);
        });

        return $dhcpLeases;
    }

    /**
     * Hostname del lease DHCP, indexado por MAC. Vacío si el router no responde.
     *
     * @return array<string, string>
     */
    public function hostnamesDhcpPorMac(Router $router): array
    {
        try {
            $client = $this->connect($router);
            $raw = $client->query(
                (new Query('/ip/dhcp-server/lease/print'))
                    ->equal('.proplist', 'address,mac-address,host-name,status')
            )->read();
        } catch (Throwable $e) {
            Log::warning('MikroTik DHCP hostname failed', ['router' => $router->router_id, 'error' => $e->getMessage()]);

            return [];
        } finally {
            $this->disconnect();
        }

        $nombres = [];
        foreach (self::mapearDhcpLeases(is_array($raw) ? $raw : []) as $lease) {
            $nombre = self::hostnameDhcpVisible((string) ($lease['hostname'] ?? ''));
            $mac = HotspotSesionOrigen::macNormalizada((string) ($lease['mac'] ?? ''));
            if ($nombre === null || ! HotspotSesionOrigen::esMac($mac)) {
                continue;
            }
            $nombres[$mac] = $nombre;
        }

        return $nombres;
    }

    public static function hostnameDhcpVisible(string $valor): ?string
    {
        $valor = trim((string) (preg_replace('/[\x00-\x1F\x7F]/', '', $valor) ?? ''));
        if ($valor === '' || $valor === '*' || strcasecmp($valor, 'unknown') === 0) {
            return null;
        }
        if (HotspotSesionOrigen::esMac($valor)) {
            return null;
        }

        return mb_substr($valor, 0, 80);
    }

    /**
     * @param  list<mixed>  $pppActive
     * @return list<array{name: string, address: string, uptime: string, caller_id: string, service: string}>
     */
    public static function mapearPppoeSesiones(array $pppActive): array
    {
        $sesiones = [];
        foreach ($pppActive as $row) {
            if (! is_array($row)) {
                continue;
            }
            $service = strtolower(trim((string) ($row['service'] ?? 'pppoe')));
            if ($service !== '' && $service !== 'pppoe' && $service !== 'any') {
                continue;
            }
            $address = trim((string) ($row['address'] ?? ''));
            if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(?:\/\d{1,2})?$/', $address, $m)) {
                $address = $m[1];
            }
            $sesiones[] = [
                'name' => trim((string) ($row['name'] ?? '')),
                'address' => $address,
                'uptime' => trim((string) ($row['uptime'] ?? '')),
                'caller_id' => trim((string) ($row['caller-id'] ?? $row['caller_id'] ?? '')),
                'service' => $service !== '' ? $service : 'pppoe',
            ];
        }

        usort($sesiones, fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']));

        return $sesiones;
    }

    /**
     * Lista sesiones PPP activas (/ppp/active) indexadas por usuario e IP asignada.
     *
     * @return array{
     *   success: bool,
     *   by_name: array<string, array{name: string, address: string|null, uptime: string|null}>,
     *   by_address: array<string, array{name: string, address: string|null, uptime: string|null}>,
     *   total: int,
     *   error?: string
     * }
     */
    public function listarSesionesPppoeActivas(Router $router): array
    {
        @set_time_limit(90);
        $prevSocket = $this->socketTimeout;
        $this->socketTimeout = max($prevSocket, 90);
        $ultimoError = 'Sin respuesta del router';

        try {
            for ($intento = 1; $intento <= 3; $intento++) {
                try {
                    $client = $this->connect($router);
                    $pppActive = $client->query(
                        (new Query('/ppp/active/print'))->equal('.proplist', 'name,address,uptime,caller-id,service')
                    )->read();
                    $this->disconnect();

                    $pppActive = is_array($pppActive) ? $pppActive : [];
                    $byName = [];
                    $byAddress = [];
                    $total = 0;

                    foreach ($pppActive as $row) {
                        if (! is_array($row)) {
                            continue;
                        }
                        $service = strtolower(trim((string) ($row['service'] ?? 'pppoe')));
                        if ($service !== '' && $service !== 'pppoe' && $service !== 'any') {
                            continue;
                        }

                        $name = trim((string) ($row['name'] ?? ''));
                        $address = $this->extraerIpv4DeAddress((string) ($row['address'] ?? ''));
                        $session = [
                            'name' => $name,
                            'address' => $address,
                            'uptime' => (string) ($row['uptime'] ?? '') ?: null,
                        ];

                        if ($name !== '') {
                            $key = strtolower($name);
                            $byName[$key] = $session;
                            $byName[str_replace(' ', '_', $key)] = $session;
                            $byName[str_replace('_', ' ', $key)] = $session;
                        }
                        if ($address !== null) {
                            $byAddress[$address] = $session;
                        }
                        $total++;
                    }

                    return [
                        'success' => true,
                        'by_name' => $byName,
                        'by_address' => $byAddress,
                        'total' => $total,
                    ];
                } catch (Throwable $e) {
                    $ultimoError = $e->getMessage();
                    Log::warning('MikroTik listarSesionesPppoeActivas intento fallido', [
                        'router' => $router->router_id,
                        'intento' => $intento,
                        'error' => $ultimoError,
                    ]);
                    $this->disconnect(false);
                    if ($intento < 3) {
                        usleep(300000);
                    }
                }
            }

            return [
                'success' => false,
                'by_name' => [],
                'by_address' => [],
                'total' => 0,
                'error' => $ultimoError,
            ];
        } finally {
            $this->socketTimeout = $prevSocket;
            $this->disconnect();
        }
    }

    private function extraerIpv4DeAddress(string $address): ?string
    {
        $address = trim($address);
        if ($address === '') {
            return null;
        }
        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(?:\/\d{1,2})?$/', $address, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Lista los perfiles PPP en el router (/ppp/profile).
     */
    public function getPppProfiles(Router $router): array
    {
        $client = $this->connect($router);
        $query = new Query('/ppp/profile/print');
        $response = $client->query($query)->read();
        $this->disconnect();

        return is_array($response) ? $response : [];
    }

    /**
     * Lista los secretos PPP en el router (/ppp/secret).
     *
     * @param  string|null  $service  p.ej. pppoe; null = todos los servicios
     */
    public function getPppoeSecrets(Router $router, ?string $service = null): array
    {
        Log::info('[MikroTik] getPppoeSecrets: iniciando', ['router' => $router->ip, 'service' => $service]);
        $client = $this->connect($router);
        $query = new Query('/ppp/secret/print');
        if ($service !== null && $service !== '') {
            $query->where('service', $service);
        }
        Log::info('[MikroTik] getPppoeSecrets: enviando query, esperando respuesta...', ['router' => $router->ip]);
        $response = $client->query($query)->read();
        $count = is_array($response) ? count($response) : 0;
        Log::info('[MikroTik] getPppoeSecrets: OK', ['router' => $router->ip, 'secrets_count' => $count]);
        $this->disconnect();

        return is_array($response) ? $response : [];
    }

    /**
     * Obtiene un solo secreto PPPoE por nombre. Mucho más rápido que getPppoeSecrets
     * cuando el router tiene muchos usuarios (evita timeout al no listar todos).
     */
    public function getPppoeSecretByName(Router $router, string $name): ?array
    {
        Log::info('[MikroTik] getPppoeSecretByName: iniciando', ['router' => $router->ip, 'name' => $name]);
        $client = $this->connect($router);
        $query = (new Query('/ppp/secret/print'))->where('name', $name);
        Log::info('[MikroTik] getPppoeSecretByName: enviando query...', ['router' => $router->ip, 'name' => $name]);
        $response = $client->query($query)->read();
        $this->disconnect();
        $items = is_array($response) ? $response : [];
        $found = ! empty($items) ? $items[0] : null;
        Log::info('[MikroTik] getPppoeSecretByName: OK', ['router' => $router->ip, 'name' => $name, 'found' => (bool) $found]);

        return $found;
    }

    /**
     * Añade un usuario PPPoE en el router.
     *
     * @param  string  $name  usuario (name en RouterOS)
     * @param  string  $password  contraseña
     * @param  string|null  $remoteAddress  IP asignada al cliente (remote-address)
     * @param  string|null  $profile  nombre del perfil PPPoE en RouterOS
     * @param  string|null  $localAddress  IP loopback del router (local-address)
     * @param  string|null  $comment  comentario (ej: nombre del cliente)
     */
    public function addPppoeSecret(Router $router, string $name, string $password, ?string $remoteAddress = null, ?string $profile = null, ?string $localAddress = null, ?string $comment = null, bool $disabled = false): array
    {
        Log::info('[MikroTik] addPppoeSecret: iniciando', ['router' => $router->ip, 'name' => $name, 'disabled' => $disabled]);
        $client = $this->connect($router);
        $query = (new Query('/ppp/secret/add'))
            ->equal('name', $name)
            ->equal('password', $password)
            ->equal('service', 'pppoe')
            ->equal('disabled', $disabled ? 'yes' : 'no');
        if ($remoteAddress !== null && $remoteAddress !== '') {
            $query->equal('remote-address', $remoteAddress);
        }
        if ($profile !== null && $profile !== '') {
            $query->equal('profile', $profile);
        }
        if ($localAddress !== null && $localAddress !== '') {
            $query->equal('local-address', $localAddress);
        }
        if ($comment !== null && $comment !== '') {
            $query->equal('comment', $comment);
        }
        Log::info('[MikroTik] addPppoeSecret: enviando add, esperando respuesta...', ['router' => $router->ip, 'name' => $name]);
        $response = $client->query($query)->read();
        Log::info('[MikroTik] addPppoeSecret: OK', ['router' => $router->ip, 'name' => $name]);
        $this->disconnect();

        return ['success' => true, 'response' => $response];
    }

    /**
     * Actualiza un secreto PPPoE por .id.
     */
    public function setPppoeSecret(Router $router, string $rosId, array $attributes): array
    {
        Log::info('[MikroTik] setPppoeSecret: iniciando', ['router' => $router->ip, 'ros_id' => $rosId]);
        $client = $this->connect($router);
        $query = (new Query('/ppp/secret/set'))->equal('.id', $rosId);
        foreach ($attributes as $key => $value) {
            if ($value !== null && $value !== '') {
                $query->equal($key, (string) $value);
            }
        }
        Log::info('[MikroTik] setPppoeSecret: enviando set, esperando respuesta...', ['router' => $router->ip, 'ros_id' => $rosId]);
        $client->query($query)->read();
        Log::info('[MikroTik] setPppoeSecret: OK', ['router' => $router->ip, 'ros_id' => $rosId]);
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Elimina un secreto PPPoE por .id.
     */
    public function removePppoeSecret(Router $router, string $rosId): array
    {
        $client = $this->connect($router);
        $query = (new Query('/ppp/secret/remove'))->equal('.id', $rosId);
        $client->query($query)->read();
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Elimina un secreto PPPoE por nombre de usuario (consulta puntual, sin listar todos los secretos).
     *
     * @return array{success: bool, removed?: bool, message?: string, error?: string}
     */
    public function removePppoeSecretByName(Router $router, string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            return ['success' => true, 'removed' => false, 'message' => 'Sin nombre de usuario'];
        }

        try {
            $secret = $this->getPppoeSecretByName($router, $name);
            if (! $secret || empty($secret['.id'])) {
                Log::info('[MikroTik] removePppoeSecretByName: no existe en router', ['router' => $router->ip, 'name' => $name]);

                return ['success' => true, 'removed' => false, 'message' => 'Usuario no encontrado en el router'];
            }
            $this->removePppoeSecret($router, $secret['.id']);
            Log::info('[MikroTik] removePppoeSecretByName: eliminado', ['router' => $router->ip, 'name' => $name]);

            return ['success' => true, 'removed' => true];
        } catch (Throwable $e) {
            Log::warning('[MikroTik] removePppoeSecretByName failed', [
                'router' => $router->ip,
                'name' => $name,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'removed' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Al eliminar un servicio (o antes de borrar los servicios de un cliente): quita el secreto PPPoE en MikroTik.
     * Si falla la API, registra operación pendiente para reintento (payload por router + usuario).
     *
     * @return array{success: bool, aviso: string|null} aviso texto para flash si hubo fallo de red/API
     */
    public function quitarPppoeAlBorrarServicio(Servicio $servicio, string $origen = 'servicios.destroy'): array
    {
        $servicio->loadMissing('pool.router');
        $usuario = trim((string) ($servicio->usuario_pppoe ?? ''));
        if ($usuario === '' || ! $servicio->pool?->router) {
            return ['success' => true, 'aviso' => null];
        }

        $router = $servicio->pool->router;
        $quitar = $this->removePppoeSecretByName($router, $usuario);
        if (! $quitar['success']) {
            MikrotikOperacionPendiente::registrarSiFallo(
                MikrotikOperacionPendiente::TIPO_REMOVE_PPPOE_SECRET,
                ['router_id' => $router->router_id, 'usuario_pppoe' => $usuario],
                $quitar['error'] ?? 'Error al eliminar secreto',
                $origen
            );

            return [
                'success' => false,
                'aviso' => 'No se pudo eliminar el usuario PPPoE «'.$usuario.'» en MikroTik: '.($quitar['error'] ?? 'error desconocido').'.',
            ];
        }

        return ['success' => true, 'aviso' => null];
    }

    /**
     * Sincroniza los perfiles PPPoE de la BD al router MikroTik (/ppp/profile).
     */
    public function syncProfilesToRouter(Router $router): array
    {
        $added = 0;
        $updated = 0;
        $errors = [];

        $perfiles = PerfilPppoe::orderBy('nombre')->get();
        $existingProfiles = $this->getPppProfiles($router);
        $profilesByName = [];
        foreach ($existingProfiles as $p) {
            $name = $p['name'] ?? null;
            if ($name) {
                $profilesByName[$name] = $p;
            }
        }

        foreach ($perfiles as $perfil) {
            $name = $perfil->nombre ?: ('perfil-'.$perfil->perfil_pppoe_id);
            $localAddress = $router->ip_loopback ?: null;
            $remoteAddress = null;
            $rateLimit = $perfil->rate_limit_tx_rx ?: null;

            try {
                if (isset($profilesByName[$name])) {
                    $attrs = [];
                    if ($localAddress !== null && $localAddress !== '') {
                        $attrs['local-address'] = $localAddress;
                    }
                    if ($rateLimit !== null) {
                        $attrs['rate-limit'] = $rateLimit;
                    }
                    if (! empty($attrs)) {
                        $this->setPppProfile($router, $profilesByName[$name]['.id'] ?? null, $attrs);
                        $updated++;
                    }
                } else {
                    $this->addPppProfile($router, $name, $localAddress, $remoteAddress, $rateLimit);
                    $added++;
                }
            } catch (Throwable $e) {
                $errors[] = $name.': '.$e->getMessage();
                Log::error('MikroTik sync profile error', ['perfil' => $name, 'error' => $e->getMessage()]);
            }
        }

        return [
            'success' => empty($errors),
            'added' => $added,
            'updated' => $updated,
            'errors' => $errors,
        ];
    }

    /**
     * Añade un perfil PPP en el router.
     */
    public function addPppProfile(Router $router, string $name, ?string $localAddress, ?string $remoteAddress, ?string $rateLimit): array
    {
        $client = $this->connect($router);
        $query = (new Query('/ppp/profile/add'))->equal('name', $name);
        if ($localAddress !== null && $localAddress !== '') {
            $query->equal('local-address', $localAddress);
        }
        if ($remoteAddress !== null && $remoteAddress !== '') {
            $query->equal('remote-address', $remoteAddress);
        }
        if ($rateLimit !== null && $rateLimit !== '') {
            $query->equal('rate-limit', $rateLimit);
        }
        $client->query($query)->read();
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Actualiza un perfil PPP por .id.
     */
    public function setPppProfile(Router $router, ?string $rosId, array $attributes): array
    {
        if (! $rosId) {
            return ['success' => false, 'error' => 'ID de perfil no válido'];
        }
        $client = $this->connect($router);
        $query = (new Query('/ppp/profile/set'))->equal('.id', $rosId);
        foreach ($attributes as $key => $value) {
            if ($value !== null && $value !== '') {
                $query->equal($key, (string) $value);
            }
        }
        $client->query($query)->read();
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Sincroniza usuarios PPPoE desde la base de datos al router: servicios activos
     * y suspendidos del router (por pool) se añaden o actualizan; los suspendidos
     * quedan con disabled=yes. Usuarios que ya no están en BD se pueden eliminar
     * opcionalmente.
     */
    public function syncPppoeFromDatabase(Router $router, bool $removeOrphans = false): array
    {
        $added = 0;
        $updated = 0;
        $removed = 0;
        $errors = [];

        $servicios = $this->serviciosPppoeDelRouter($router);
        $usernamesFromDb = [];

        Log::info('[MikroTik] syncPppoeFromDatabase: iniciando', [
            'router' => $router->ip,
            'router_id' => $router->router_id,
            'servicios_count' => $servicios->count(),
            'activos' => $servicios->where('estado', Servicio::ESTADO_ACTIVO)->count(),
            'suspendidos' => $servicios->where('estado', Servicio::ESTADO_SUSPENDIDO)->count(),
        ]);

        foreach ($servicios as $servicio) {
            $usuario = trim((string) $servicio->usuario_pppoe);
            if ($usuario === '') {
                continue;
            }

            $usernamesFromDb[] = $usuario;

            $result = $this->syncPppoeServicioEnRouter($servicio, $router, true);
            if ($result['success'] ?? false) {
                if (($result['action'] ?? '') === 'added') {
                    $added++;
                } else {
                    $updated++;
                }

                continue;
            }

            $errors[] = $usuario.': '.($result['error'] ?? 'error desconocido');
        }

        if ($removeOrphans) {
            try {
                foreach ($this->getPppoeSecrets($router) as $s) {
                    $name = $s['name'] ?? null;
                    if ($name && ! in_array($name, $usernamesFromDb, true)) {
                        try {
                            $this->removePppoeSecret($router, $s['.id']);
                            $removed++;
                        } catch (Throwable $e) {
                            $errors[] = "remove {$name}: ".$e->getMessage();
                        }
                    }
                }
            } catch (Throwable $e) {
                $errors[] = 'listar secretos: '.$e->getMessage();
            }
        }

        $message = null;
        if ($servicios->isEmpty()) {
            $poolCount = $router->routerIpPools()->where(function ($q) {
                $q->where('activo', true)->orWhereNull('activo');
            })->count();
            $message = $poolCount === 0
                ? 'Este router no tiene pools de IP activos. Creá pools en Sistema → Pools de IP.'
                : 'No hay servicios activos/suspendidos con usuario PPPoE en los pools de este router.';
        }

        return [
            'success' => empty($errors),
            'servicios_total' => $servicios->count(),
            'added' => $added,
            'updated' => $updated,
            'removed' => $removed,
            'errors' => $errors,
            'message' => $message,
        ];
    }

    /**
     * Sincroniza un solo servicio PPPoE al router (añadir o actualizar).
     */
    public function syncPppoeServicio(Servicio $servicio): array
    {
        if (! $servicio->usuario_pppoe || ! $servicio->pool?->router) {
            return ['success' => false, 'error' => 'Servicio sin usuario PPPoE o sin router asociado.'];
        }

        return $this->syncPppoeServicioEnRouter($servicio, $servicio->pool->router);
    }

    /**
     * Sincroniza credenciales PPPoE del servicio en un router concreto (sin cambiar pool en BD).
     */
    public function syncPppoeServicioEnRouter(Servicio $servicio, Router $router, bool $actualizarEstadoServicio = true): array
    {
        if (! $servicio->usuario_pppoe) {
            return ['success' => false, 'error' => 'Servicio sin usuario PPPoE.'];
        }

        $servicio->loadMissing(['plan.perfilPppoe', 'cliente']);
        $profileName = $servicio->plan?->perfilPppoe?->nombre ?? $servicio->plan?->nombre ?? 'default';
        $password = $servicio->password_pppoe ?? '';
        $remoteAddress = $servicio->ip ?: null;
        $localAddress = $router->ip_loopback ?: null;
        $nombreCliente = trim(($servicio->cliente?->nombre ?? '').' '.($servicio->cliente?->apellido ?? ''));
        $disabled = $servicio->estado === Servicio::ESTADO_SUSPENDIDO
            || $servicio->estado === Servicio::ESTADO_CORTADO;

        Log::info('[MikroTik] syncPppoeServicio: iniciando', [
            'router' => $router->ip,
            'usuario' => $servicio->usuario_pppoe,
            'estado' => $servicio->estado,
            'disabled' => $disabled,
        ]);

        try {
            $existing = $this->getPppoeSecretByName($router, $servicio->usuario_pppoe);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            Log::error('[MikroTik] syncPppoeServicio: error en getPppoeSecretByName', [
                'router' => $router->ip,
                'usuario' => $servicio->usuario_pppoe,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            if (str_contains($msg, 'Error reading') || str_contains($msg, 'StreamException') || str_contains($msg, 'Stream timed out') || str_contains($msg, 'Connection')) {
                $msg = 'No se pudo conectar al router MikroTik. Verifica IP, puerto, SSL y que el router esté accesible en la red.';
            }

            return ['success' => false, 'error' => $msg];
        }
        Log::info('[MikroTik] syncPppoeServicio: consulta OK, procediendo a add/set', [
            'router' => $router->ip,
            'usuario' => $servicio->usuario_pppoe,
            'accion' => $existing ? 'set (actualizar)' : 'add (crear)',
        ]);

        try {
            if ($existing) {
                $attrs = [
                    'profile' => $profileName,
                    'service' => 'pppoe',
                    'disabled' => $disabled ? 'yes' : 'no',
                ];
                if ($localAddress !== null && $localAddress !== '') {
                    $attrs['local-address'] = $localAddress;
                }
                if ($remoteAddress !== null) {
                    $attrs['remote-address'] = $remoteAddress;
                }
                if ($password !== '') {
                    $attrs['password'] = $password;
                }
                if ($nombreCliente !== '') {
                    $attrs['comment'] = $nombreCliente;
                }
                $this->setPppoeSecret($router, $existing['.id'], $attrs);
            } else {
                $this->addPppoeSecret(
                    $router,
                    $servicio->usuario_pppoe,
                    $password,
                    $remoteAddress,
                    $profileName,
                    $localAddress,
                    $nombreCliente ?: null,
                    $disabled,
                );
            }
            if ($actualizarEstadoServicio) {
                $servicio->update(['pppoe_synced' => now(), 'pppoe_status' => 'synced']);
            }
            Log::info('[MikroTik] syncPppoeServicio: completado OK', [
                'router' => $router->ip,
                'usuario' => $servicio->usuario_pppoe,
                'disabled' => $disabled,
            ]);

            return ['success' => true, 'action' => $existing ? 'updated' : 'added'];
        } catch (Throwable $e) {
            Log::error('[MikroTik] syncPppoeServicio: error en add/set', [
                'router' => $router->ip,
                'usuario' => $servicio->usuario_pppoe,
                'accion' => $existing !== null ? 'set' : 'add',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Lista los usuarios hotspot en el router (/ip/hotspot/user).
     */
    public function getHotspotUsers(Router $router, ?string $server = null): array
    {
        $client = $this->connect($router);
        $query = new Query('/ip/hotspot/user/print');
        if ($server !== null && $server !== '') {
            $query->where('server', $server);
        }
        $response = $client->query($query)->read();
        $this->disconnect();

        return is_array($response) ? $response : [];
    }

    /**
     * Lista los hosts activos en hotspot.
     * Intenta /ip/hotspot/active/print (usuarios autenticados) y si falla usa /ip/hotspot/host/print.
     */
    public function getHotspotActiveHosts(Router $router, ?string $server = null): array
    {
        $client = $this->connect($router);
        try {
            $query = new Query('/ip/hotspot/active/print');
            if ($server !== null && $server !== '') {
                $query->where('server', $server);
            }
            $response = $client->query($query)->read();
        } catch (Throwable $e) {
            try {
                $query = new Query('/ip/hotspot/host/print');
                if ($server !== null && $server !== '') {
                    $query->where('server', $server);
                }
                $response = $client->query($query)->read();
            } catch (Throwable $e2) {
                $this->disconnect();
                throw $e;
            }
        }
        $this->disconnect();

        return is_array($response) ? $response : [];
    }

    /**
     * Bytes de la sesión viva en /ip/hotspot/active, agrupados por usuario.
     *
     * @param  list<string>  $usernames
     * @return array<string, int>
     */
    public function bytesHotspotActivosPorUsuarios(array $usernames): array
    {
        $wanted = [];
        foreach ($usernames as $username) {
            $user = trim((string) $username);
            if ($user !== '') {
                $wanted[$user] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }

        // Un router que el monitoreo ya da por caído solo aportaría la espera del timeout.
        $routers = Router::query()
            ->whereNotNull('hotspot_servidor')
            ->where('hotspot_servidor', '!=', '')
            ->where(function ($q) {
                $q->whereNull('estado')->orWhere('estado', '!=', Router::ESTADO_DESCONECTADO);
            })
            ->get();
        if ($routers->isEmpty()) {
            return [];
        }

        $out = [];
        foreach ($routers as $router) {
            try {
                $activos = $this->getHotspotActiveHosts($router, $router->hotspot_servidor);
            } catch (Throwable $e) {
                Log::warning('[MikroTik] no se pudo leer hosts hotspot activos', [
                    'router' => $router->router_id,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            foreach ($activos as $activo) {
                if (! is_array($activo)) {
                    continue;
                }
                $user = trim((string) ($activo['user'] ?? $activo['name'] ?? ''));
                if ($user === '' || ! isset($wanted[$user])) {
                    continue;
                }
                $bytesIn = $this->parseBytes($activo['bytes-in'] ?? $activo['bytes_in'] ?? null) ?? 0;
                $bytesOut = $this->parseBytes($activo['bytes-out'] ?? $activo['bytes_out'] ?? null) ?? 0;
                $out[$user] = ($out[$user] ?? 0) + max(0, $bytesIn) + max(0, $bytesOut);
            }
        }

        return $out;
    }

    /**
     * Cierra las sesiones hotspot autenticadas de esos usuarios para que vuelvan a pedir el límite a RADIUS.
     *
     * @param  list<string>  $usernames
     */
    public function cerrarSesionesHotspot(array $usernames): int
    {
        $wanted = [];
        foreach ($usernames as $username) {
            $user = trim((string) $username);
            if ($user !== '') {
                $wanted[$user] = true;
            }
        }
        if ($wanted === []) {
            return 0;
        }

        $routers = Router::query()
            ->whereNotNull('hotspot_servidor')
            ->where('hotspot_servidor', '!=', '')
            ->get();

        $cerradas = 0;
        foreach ($routers as $router) {
            try {
                $client = $this->connect($router);
                $query = new Query('/ip/hotspot/active/print');
                $servidor = trim((string) $router->hotspot_servidor);
                if ($servidor !== '') {
                    $query->where('server', $servidor);
                }
                $activos = $client->query($query)->read();
                foreach (is_array($activos) ? $activos : [] as $activo) {
                    if (! is_array($activo)) {
                        continue;
                    }
                    $user = trim((string) ($activo['user'] ?? ''));
                    $id = trim((string) ($activo['.id'] ?? ''));
                    if ($user === '' || $id === '' || ! isset($wanted[$user])) {
                        continue;
                    }
                    $this->assertRouterosOk(
                        $client->query((new Query('/ip/hotspot/active/remove'))->equal('.id', $id))->read(),
                        'cerrar sesión hotspot '.$user
                    );
                    $cerradas++;
                }
            } catch (Throwable $e) {
                Log::warning('[MikroTik] no se pudo cerrar la sesión hotspot', [
                    'router' => $router->router_id,
                    'error' => $e->getMessage(),
                ]);
            } finally {
                $this->disconnect();
            }
        }

        return $cerradas;
    }

    /**
     * Cierra la sesión viva de esa MAC en un router.
     */
    public function cerrarSesionHotspotPorMac(Router $router, string $mac): int
    {
        $mac = $this->macHotspotNormalizada($mac);
        $cerradas = 0;

        try {
            $client = $this->connect($router);
            $activos = $client->query(new Query('/ip/hotspot/active/print'))->read();
            foreach (is_array($activos) ? $activos : [] as $activo) {
                if (! is_array($activo)) {
                    continue;
                }
                $id = trim((string) ($activo['.id'] ?? ''));
                $activa = strtoupper(str_replace('-', ':', (string) ($activo['mac-address'] ?? '')));
                if ($id === '' || $activa !== $mac) {
                    continue;
                }
                $this->assertRouterosOk(
                    $client->query((new Query('/ip/hotspot/active/remove'))->equal('.id', $id))->read(),
                    'desconectar '.$mac
                );
                $cerradas++;
            }
        } finally {
            $this->disconnect();
        }

        return $cerradas;
    }

    /**
     * Impide que esa MAC vuelva a entrar al hotspot hasta que se desbloquee.
     *
     * @return array{ok: bool, ya: bool}
     */
    public function bloquearMacHotspot(Router $router, string $mac): array
    {
        $mac = $this->macHotspotNormalizada($mac);

        try {
            $client = $this->connect($router);
            $existente = $this->bindingHotspotPorMac($client, $mac);
            if ($existente && strtolower((string) ($existente['type'] ?? '')) === 'blocked') {
                return ['ok' => true, 'ya' => true];
            }
            if ($existente && ! empty($existente['.id'])) {
                $this->assertRouterosOk(
                    $client->query((new Query('/ip/hotspot/ip-binding/set'))
                        ->equal('.id', (string) $existente['.id'])
                        ->equal('type', 'blocked')
                        ->equal('comment', 'Sesiones hotspot'))->read(),
                    'bloquear '.$mac
                );

                return ['ok' => true, 'ya' => false];
            }
            $this->assertRouterosOk(
                $client->query((new Query('/ip/hotspot/ip-binding/add'))
                    ->equal('mac-address', $mac)
                    ->equal('type', 'blocked')
                    ->equal('comment', 'Sesiones hotspot'))->read(),
                'bloquear '.$mac
            );
        } finally {
            $this->disconnect();
        }

        return ['ok' => true, 'ya' => false];
    }

    public function desbloquearMacHotspot(Router $router, string $mac): bool
    {
        $mac = $this->macHotspotNormalizada($mac);
        $quito = false;

        try {
            $client = $this->connect($router);
            $existente = $this->bindingHotspotPorMac($client, $mac);
            if (! $existente || empty($existente['.id'])) {
                return false;
            }
            if (strtolower((string) ($existente['type'] ?? '')) !== 'blocked') {
                return false;
            }
            $this->assertRouterosOk(
                $client->query((new Query('/ip/hotspot/ip-binding/remove'))->equal('.id', (string) $existente['.id']))->read(),
                'desbloquear '.$mac
            );
            $quito = true;
        } finally {
            $this->disconnect();
        }

        return $quito;
    }

    /**
     * @return list<string>
     */
    public function macsBloqueadasHotspot(Router $router): array
    {
        try {
            $client = $this->connect($router);
            $filas = $client->query(new Query('/ip/hotspot/ip-binding/print'))->read();
        } finally {
            $this->disconnect();
        }

        $macs = [];
        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }
            if (strtolower((string) ($fila['type'] ?? '')) !== 'blocked') {
                continue;
            }
            $mac = strtoupper(str_replace('-', ':', trim((string) ($fila['mac-address'] ?? ''))));
            if ($mac !== '') {
                $macs[] = $mac;
            }
        }

        return array_values(array_unique($macs));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function bindingHotspotPorMac($client, string $mac): ?array
    {
        $filas = $client->query(new Query('/ip/hotspot/ip-binding/print'))->read();
        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }
            $actual = strtoupper(str_replace('-', ':', trim((string) ($fila['mac-address'] ?? ''))));
            if ($actual === $mac) {
                return $fila;
            }
        }

        return null;
    }

    private function macHotspotNormalizada(string $mac): string
    {
        $mac = strtoupper(str_replace('-', ':', trim($mac)));
        if (! preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
            throw new \InvalidArgumentException('La MAC no es válida.');
        }

        return $mac;
    }

    /**
     * Añade un usuario hotspot.
     */
    public function addHotspotUser(Router $router, string $name, string $password, ?string $profile = null, ?string $comment = null, ?string $server = null): array
    {
        $client = $this->connect($router);
        $query = (new Query('/ip/hotspot/user/add'))
            ->equal('name', $name)
            ->equal('password', $password);
        if ($profile !== null && $profile !== '') {
            $query->equal('profile', $profile);
        }
        if ($comment !== null && $comment !== '') {
            $query->equal('comment', $comment);
        }
        if ($server !== null && $server !== '') {
            $query->equal('server', $server);
        }
        $client->query($query)->read();
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Actualiza un usuario hotspot por .id.
     */
    public function setHotspotUser(Router $router, string $rosId, array $attributes): array
    {
        $client = $this->connect($router);
        $query = (new Query('/ip/hotspot/user/set'))->equal('.id', $rosId);
        foreach ($attributes as $key => $value) {
            if ($value !== null && $value !== '') {
                $query->equal($key, (string) $value);
            }
        }
        $client->query($query)->read();
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Elimina un usuario hotspot por .id.
     */
    public function removeHotspotUser(Router $router, string $rosId): array
    {
        $client = $this->connect($router);
        $query = (new Query('/ip/hotspot/user/remove'))->equal('.id', $rosId);
        $client->query($query)->read();
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Lista los perfiles de usuario hotspot (/ip/hotspot/user/profile).
     */
    public function getHotspotUserProfiles(Router $router): array
    {
        $client = $this->connect($router);
        $query = new Query('/ip/hotspot/user/profile/print');
        $response = $client->query($query)->read();
        $this->disconnect();

        return is_array($response) ? $response : [];
    }

    /**
     * Deja los perfiles hotspot del router iguales a los de Infinity: crea los que faltan y corrige
     * velocidad, tiempos y usuarios a la vez (también los que se vaciaron). No borra perfiles del router.
     *
     * @param  iterable<\App\Models\HotspotPerfil>  $perfiles
     * @return array{
     *     perfiles: list<array{nombre: string, accion: string, id: ?string, atributos: array<string, string>, cambios: list<string>, resultado: string, detalle: string}>,
     *     sobrantes: list<string>
     * }
     */
    public function sincronizarPerfilesHotspot(Router $router, iterable $perfiles): array
    {
        $client = $this->connect($router);
        try {
            $existentes = $client->query(new Query('/ip/hotspot/user/profile/print'))->read();
            $plan = \App\Support\HotspotPerfilesMikrotik::plan($perfiles, is_array($existentes) ? $existentes : []);

            foreach ($plan['perfiles'] as $i => $item) {
                $plan['perfiles'][$i]['resultado'] = 'sin-cambios';
                $plan['perfiles'][$i]['detalle'] = '';
                if ($item['accion'] === 'igual') {
                    continue;
                }
                try {
                    $query = $item['accion'] === 'crear'
                        ? (new Query('/ip/hotspot/user/profile/add'))->equal('name', $item['nombre'])
                        : (new Query('/ip/hotspot/user/profile/set'))->equal('.id', (string) $item['id']);
                    foreach ($item['atributos'] as $clave => $valor) {
                        $query->equal($clave, $valor);
                    }
                    $this->assertRouterosOk($client->query($query)->read(), $item['nombre']);
                    $plan['perfiles'][$i]['resultado'] = $item['accion'] === 'crear' ? 'creado' : 'actualizado';
                } catch (Throwable $e) {
                    $plan['perfiles'][$i]['resultado'] = 'error';
                    $plan['perfiles'][$i]['detalle'] = $e->getMessage();
                }
            }
        } finally {
            $this->disconnect();
        }

        return $plan;
    }

    /**
     * Añade un perfil de usuario hotspot.
     */
    public function addHotspotUserProfile(Router $router, string $name, ?string $rateLimit = null, ?string $sharedUsers = null): array
    {
        $client = $this->connect($router);
        $query = (new Query('/ip/hotspot/user/profile/add'))->equal('name', $name);
        if ($rateLimit !== null && $rateLimit !== '') {
            $query->equal('rate-limit', $rateLimit);
        }
        if ($sharedUsers !== null && $sharedUsers !== '') {
            $query->equal('shared-users', $sharedUsers);
        }
        $client->query($query)->read();
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Actualiza un perfil de usuario hotspot por .id.
     * Mapeo de atributos: rate_limit -> rate-limit, shared_users -> shared-users, etc.
     */
    public function setHotspotUserProfile(Router $router, string $rosId, array $attributes): array
    {
        $map = ['rate_limit' => 'rate-limit', 'shared_users' => 'shared-users', 'idle_timeout' => 'idle-timeout', 'session_timeout' => 'session-timeout'];
        $client = $this->connect($router);
        $query = (new Query('/ip/hotspot/user/profile/set'))->equal('.id', $rosId);
        foreach ($attributes as $key => $value) {
            if ($value !== null && $value !== '') {
                $rosKey = $map[$key] ?? str_replace('_', '-', $key);
                $query->equal($rosKey, (string) $value);
            }
        }
        $client->query($query)->read();
        $this->disconnect();

        return ['success' => true];
    }

    /**
     * Sincroniza un ServicioHotspot al router MikroTik.
     */
    public function syncHotspotServicio(ServicioHotspot $sh): array
    {
        $router = $sh->router;
        $server = $router->hotspot_servidor;
        $profileName = $sh->hotspotPerfil?->nombre ?? 'default';
        $users = $this->getHotspotUsers($router, $server);
        $existing = collect($users)->firstWhere('name', $sh->username);

        try {
            if ($existing) {
                $this->setHotspotUser($router, $existing['.id'], [
                    'password' => $sh->password,
                    'profile' => $profileName,
                    'comment' => $sh->comment ?? '',
                ]);
                $sh->update(['ros_id' => $existing['.id'], 'last_synced' => now()]);
            } else {
                $this->addHotspotUser($router, $sh->username, $sh->password, $profileName, $sh->comment, $server);
                $users = $this->getHotspotUsers($router, $server);
                $newUser = collect($users)->firstWhere('name', $sh->username);
                $sh->update(['ros_id' => $newUser['.id'] ?? null, 'last_synced' => now()]);
            }

            return ['success' => true];
        } catch (Throwable $e) {
            Log::error('[MikroTik] syncHotspotServicio error', ['servicio' => $sh->servicio_id, 'error' => $e->getMessage()]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Apunta el hotspot del router a FreeRADIUS (/radius + use-radius en perfiles).
     *
     * @return array{success: bool, actualizado?: bool, perfiles?: int, error?: string}
     */
    public function configurarRadiusHotspot(Router $router, string $address, string $secret, int $authPort = 1812, int $acctPort = 1813): array
    {
        try {
            $client = $this->connect($router);
            $existentes = $client->query(new Query('/radius/print'))->read();
            $existentes = is_array($existentes) ? $existentes : [];
            $id = null;
            foreach ($existentes as $fila) {
                if (($fila['address'] ?? '') === $address) {
                    $id = $fila['.id'] ?? null;
                    break;
                }
            }

            if ($id) {
                $query = (new Query('/radius/set'))
                    ->equal('.id', (string) $id)
                    ->equal('secret', $secret)
                    ->equal('service', 'hotspot')
                    ->equal('authentication-port', (string) $authPort)
                    ->equal('accounting-port', (string) $acctPort);
            } else {
                $query = (new Query('/radius/add'))
                    ->equal('address', $address)
                    ->equal('secret', $secret)
                    ->equal('service', 'hotspot')
                    ->equal('authentication-port', (string) $authPort)
                    ->equal('accounting-port', (string) $acctPort)
                    ->equal('comment', 'Infinity FreeRADIUS');
            }
            $client->query($query)->read();

            try {
                $client->query((new Query('/radius/incoming/set'))->equal('accept', 'yes'))->read();
            } catch (Throwable $e) {
                Log::warning('[MikroTik] radius incoming no se pudo activar', [
                    'router' => $router->router_id,
                    'error' => $e->getMessage(),
                ]);
            }

            $perfiles = $client->query(new Query('/ip/hotspot/profile/print'))->read();
            $perfiles = is_array($perfiles) ? $perfiles : [];
            $aplicados = 0;
            foreach ($perfiles as $perfil) {
                $perfilId = $perfil['.id'] ?? null;
                if (! $perfilId) {
                    continue;
                }
                $set = (new Query('/ip/hotspot/profile/set'))
                    ->equal('.id', (string) $perfilId)
                    ->equal('use-radius', 'yes')
                    ->equal('radius-accounting', 'yes')
                    ->equal('radius-interim-update', '00:01:00');
                $client->query($set)->read();
                $aplicados++;
            }

            $this->disconnect();

            return [
                'success' => true,
                'actualizado' => $id !== null,
                'perfiles' => $aplicados,
            ];
        } catch (Throwable $e) {
            Log::error('[MikroTik] configurarRadiusHotspot', [
                'router' => $router->router_id,
                'error' => $e->getMessage(),
            ]);
            $this->disconnect();

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Publica un nombre DNS local (wifi.interplus) hacia la IP del hotspot
     * para abrir login/estado desde el navegador del celular.
     *
     * @return array{success: bool, dns_name?: string, address?: string, url?: string, error?: string}
     */
    public function configurarDnsPortalHotspot(Router $router, ?string $dnsName = null): array
    {
        $dnsName = strtolower(trim((string) ($dnsName ?: config('hotspot.dns_name', 'wifi.interplus'))));
        if ($dnsName === '' || ! str_contains($dnsName, '.')) {
            return ['success' => false, 'error' => 'HOTSPOT_DNS_NAME tiene que ser un nombre con punto, por ejemplo wifi.interplus.'];
        }

        try {
            $client = $this->connect($router);
            $servidorNombre = trim((string) ($router->hotspot_servidor ?? ''));
            $servers = $client->query(new Query('/ip/hotspot/print'))->read();
            $servers = is_array($servers) ? $servers : [];
            $server = null;
            foreach ($servers as $fila) {
                if (! is_array($fila)) {
                    continue;
                }
                if ($servidorNombre !== '' && strcasecmp((string) ($fila['name'] ?? ''), $servidorNombre) === 0) {
                    $server = $fila;
                    break;
                }
            }
            if (! $server) {
                foreach ($servers as $fila) {
                    if (is_array($fila) && ($fila['disabled'] ?? 'false') !== 'true') {
                        $server = $fila;
                        break;
                    }
                }
            }
            if (! $server) {
                $this->disconnect();

                return ['success' => false, 'error' => 'El router no tiene un servidor hotspot activo.'];
            }

            $perfilNombre = trim((string) ($server['profile'] ?? ''));
            $perfiles = $client->query(new Query('/ip/hotspot/profile/print'))->read();
            $perfiles = is_array($perfiles) ? $perfiles : [];
            $perfil = null;
            foreach ($perfiles as $fila) {
                if (is_array($fila) && strcasecmp((string) ($fila['name'] ?? ''), $perfilNombre) === 0) {
                    $perfil = $fila;
                    break;
                }
            }
            if (! $perfil || empty($perfil['.id'])) {
                $this->disconnect();

                return ['success' => false, 'error' => 'No está el perfil hotspot '.$perfilNombre.'.'];
            }

            $address = trim((string) ($perfil['hotspot-address'] ?? ''));
            if ($address === '' || $address === '0.0.0.0') {
                $this->disconnect();

                return ['success' => false, 'error' => 'El perfil hotspot no tiene IP (hotspot-address).'];
            }

            $setPerfil = (new Query('/ip/hotspot/profile/set'))
                ->equal('.id', (string) $perfil['.id'])
                ->equal('dns-name', $dnsName);
            $this->assertRouterosOk($client->query($setPerfil)->read(), 'dns-name');

            $this->assertRouterosOk($client->query((new Query('/ip/hotspot/profile/set'))
                ->equal('.id', (string) $perfil['.id'])
                ->equal('login-by', HotspotLoginBy::paraRoaming((string) ($perfil['login-by'] ?? 'http-chap'))))->read(), 'login-by');

            $estaticos = $client->query(new Query('/ip/dns/static/print'))->read();
            $estaticos = is_array($estaticos) ? $estaticos : [];
            $dnsId = null;
            $dnsDinamico = false;
            foreach ($estaticos as $fila) {
                if (! is_array($fila)) {
                    continue;
                }
                if (strcasecmp((string) ($fila['name'] ?? ''), $dnsName) !== 0) {
                    continue;
                }
                $dnsId = $fila['.id'] ?? null;
                $dnsDinamico = ($fila['dynamic'] ?? 'false') === 'true';
                break;
            }
            if ($dnsId && ! $dnsDinamico) {
                $setDns = (new Query('/ip/dns/static/set'))
                    ->equal('.id', (string) $dnsId)
                    ->equal('address', $address)
                    ->equal('type', 'A');
                $this->assertRouterosOk($client->query($setDns)->read(), 'dns static');
            } elseif (! $dnsId) {
                $addDns = (new Query('/ip/dns/static/add'))
                    ->equal('name', $dnsName)
                    ->equal('address', $address)
                    ->equal('type', 'A')
                    ->equal('comment', 'Infinity portal hotspot');
                $this->assertRouterosOk($client->query($addDns)->read(), 'dns static');
            }

            $jardines = $client->query(new Query('/ip/hotspot/walled-garden/print'))->read();
            $jardines = is_array($jardines) ? $jardines : [];
            foreach ($jardines as $fila) {
                if (! is_array($fila) || empty($fila['.id'])) {
                    continue;
                }
                if (strcasecmp((string) ($fila['dst-host'] ?? ''), $dnsName) !== 0) {
                    continue;
                }
                $this->assertRouterosOk(
                    $client->query((new Query('/ip/hotspot/walled-garden/remove'))->equal('.id', (string) $fila['.id']))->read(),
                    'walled-garden'
                );
            }

            $this->disconnect();

            return [
                'success' => true,
                'dns_name' => $dnsName,
                'address' => $address,
                'url' => 'http://'.$dnsName,
            ];
        } catch (Throwable $e) {
            Log::error('[MikroTik] configurarDnsPortalHotspot', [
                'router' => $router->router_id,
                'error' => $e->getMessage(),
            ]);
            $this->disconnect();

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param  mixed  $res
     */
    protected function assertRouterosOk($res, string $contexto): void
    {
        foreach (is_array($res) ? $res : [] as $fila) {
            if (is_array($fila) && isset($fila['message'])) {
                throw new \RuntimeException($contexto.': '.$fila['message']);
            }
        }
    }

    /**
     * Deshabilita o habilita el usuario PPPoE en el router.
     * Si se pide habilitar y el secreto no existe, sincroniza (crea) el usuario desde la BD.
     */
    public function setPppoeDisabledEnRouter(Servicio $servicio, bool $disabled): array
    {
        if (! $servicio->usuario_pppoe || ! $servicio->pool?->router) {
            return ['success' => false, 'error' => 'Servicio sin usuario PPPoE o sin router asociado.'];
        }

        $router = $servicio->pool->router;

        try {
            $existing = $this->getPppoeSecretByName($router, $servicio->usuario_pppoe);
            if ($existing && isset($existing['.id'])) {
                $this->setPppoeSecret($router, $existing['.id'], ['disabled' => $disabled ? 'yes' : 'no']);

                return ['success' => true];
            }

            // Reactivación (cobro, activar manual, promesa): crear/sincronizar si falta el secreto.
            if (! $disabled) {
                Log::info('[MikroTik] setPppoeDisabledEnRouter: usuario ausente, sincronizando PPPoE', [
                    'servicio' => $servicio->servicio_id,
                    'usuario' => $servicio->usuario_pppoe,
                    'router' => $router->router_id,
                ]);

                return $this->syncPppoeServicio($servicio);
            }

            // Deshabilitar y no está en el router: ya queda “cortado” de facto.
            return ['success' => true, 'message' => 'Usuario no encontrado en el router (nada que deshabilitar).'];
        } catch (Throwable $e) {
            Log::error('[MikroTik] setPppoeDisabledEnRouter error', [
                'servicio' => $servicio->servicio_id,
                'usuario' => $servicio->usuario_pppoe,
                'router' => $router->router_id,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => $this->mensajeErrorConexion($e, $router)];
        }
    }

    /**
     * Mensaje legible cuando el router no responde (apagado, sin red, credenciales, etc.).
     */
    public function mensajeErrorConexion(Throwable $e, ?Router $router = null): string
    {
        $detalle = trim($e->getMessage());
        $routerEtiqueta = $router ? ($router->nombre ?: $router->ip) : 'router';

        if ($detalle === '') {
            return "No se pudo conectar al router «{$routerEtiqueta}». Verificá que esté encendido y accesible por API.";
        }

        $lower = strtolower($detalle);
        if (str_contains($lower, 'timed out') || str_contains($lower, 'timeout')) {
            return "El router «{$routerEtiqueta}» no respondió a tiempo (puede estar apagado o inaccesible).";
        }
        if (str_contains($lower, 'connection refused') || str_contains($lower, 'could not connect')) {
            return "No se pudo conectar al router «{$routerEtiqueta}» (conexión rechazada o sin respuesta).";
        }

        return "No se pudo conectar al router «{$routerEtiqueta}»: {$detalle}";
    }

    /**
     * Servicios activos con usuario PPPoE asociados a los pools del router.
     *
     * @param  list<int|string>  $poolIds
     * @return \Illuminate\Support\Collection<int, Servicio>
     */
    public function serviciosPppoeActivosDelRouter(Router $router, ?array $poolIds = null): \Illuminate\Support\Collection
    {
        return $this->serviciosPppoeDelRouter($router, $poolIds, [Servicio::ESTADO_ACTIVO]);
    }

    /**
     * Servicios PPPoE del router (por defecto activos + suspendidos).
     *
     * @param  list<int|string>|null  $poolIds
     * @param  list<string>|null  $estados
     * @return \Illuminate\Support\Collection<int, Servicio>
     */
    public function serviciosPppoeDelRouter(Router $router, ?array $poolIds = null, ?array $estados = null): \Illuminate\Support\Collection
    {
        $poolIds ??= $router->routerIpPools()
            ->where(function ($q) {
                $q->where('activo', true)->orWhereNull('activo');
            })
            ->pluck('pool_id')
            ->all();

        if ($poolIds === []) {
            return collect();
        }

        $estados ??= [Servicio::ESTADO_ACTIVO, Servicio::ESTADO_SUSPENDIDO];

        return Servicio::with(['plan.perfilPppoe', 'pool', 'cliente'])
            ->whereIn('pool_id', $poolIds)
            ->whereIn('estado', $estados)
            ->whereNotNull('usuario_pppoe')
            ->where('usuario_pppoe', '!=', '')
            ->orderBy('usuario_pppoe')
            ->get();
    }

    /**
     * Genera comandos RouterOS con usuarios PPPoE activos del router.
     *
     * @param  bool  $paraConsola  true: listo para pegar en terminal (sin comentarios, remove tolerante a error)
     */
    public function generarScriptPppoeExport(Router $router, bool $paraConsola = true): string
    {
        $router->loadMissing('nodo');
        $servicios = $this->serviciosPppoeActivosDelRouter($router);
        $localAddress = $router->ip_loopback ?: null;
        $lineas = [];

        if (! $paraConsola) {
            $lineas = [
                '# Infinity ISP - Export PPPoE',
                '# Router: '.($router->nombre ?? '—').' ('.($router->ip ?? '—').')',
                '# Nodo: '.($router->nodo?->descripcion ?? '—'),
                '# Generado: '.now()->format('Y-m-d H:i:s'),
                '# Usuarios: '.$servicios->count(),
                '#',
                '# Importar: /import file-name.rsc',
                '',
            ];
        }

        foreach ($servicios as $servicio) {
            $usuario = trim((string) $servicio->usuario_pppoe);
            if ($usuario === '') {
                continue;
            }

            $profileName = $servicio->plan?->perfilPppoe?->nombre ?? $servicio->plan?->nombre ?? 'default';
            $password = (string) ($servicio->password_pppoe ?? '');
            $remoteAddress = $servicio->ip ?: null;
            $nombreCliente = trim(($servicio->cliente?->nombre ?? '').' '.($servicio->cliente?->apellido ?? ''));

            if ($paraConsola) {
                $lineas[] = ':do { /ppp secret remove [find where name='.$this->escapeRouterOsValue($usuario).'] } on-error={}';
            } else {
                $lineas[] = '/ppp secret remove [find where name='.$this->escapeRouterOsValue($usuario).']';
            }

            $lineas[] = $this->construirComandoPppoeSecretAdd(
                $usuario,
                $password,
                $profileName,
                $remoteAddress,
                $localAddress,
                $nombreCliente !== '' ? $nombreCliente : null
            );

            if (! $paraConsola) {
                $lineas[] = '';
            }
        }

        return implode("\n", $lineas);
    }

    /**
     * Consulta MAC y tráfico del cliente en el router (ARP / PPP active / DHCP / queue).
     *
     * @return array{
     *   success: bool,
     *   message: string,
     *   router?: string,
     *   mac?: string|null,
     *   mac_fuente?: string|null,
     *   online?: bool,
     *   bytes_in?: int|null,
     *   bytes_out?: int|null,
     *   download_humano?: string|null,
     *   upload_humano?: string|null,
     *   trafico_fuente?: string|null,
     *   uptime?: string|null,
     *   detalle?: array<string, mixed>
     * }
     */
    public function consultarClienteRed(Router $router, ?string $ip, ?string $usuarioPppoe = null): array
    {
        $ip = trim((string) $ip);
        $usuarioPppoe = trim((string) $usuarioPppoe);

        if ($ip === '' && $usuarioPppoe === '') {
            return [
                'success' => false,
                'message' => 'El servicio no tiene IP ni usuario PPPoE para consultar en MikroTik.',
            ];
        }

        try {
            $client = $this->connect($router);

            $mac = null;
            $macFuente = null;
            $online = false;
            $bytesIn = null;
            $bytesOut = null;
            $traficoFuente = null;
            $uptime = null;
            $detalle = [];

            if ($usuarioPppoe !== '') {
                $query = (new Query('/ppp/active/print'))->where('name', $usuarioPppoe);
                $activos = $client->query($query)->read();
                $activo = is_array($activos) && $activos !== [] ? $activos[0] : null;

                if (is_array($activo)) {
                    $online = true;
                    $callerId = trim((string) ($activo['caller-id'] ?? ''));
                    if ($callerId !== '' && $this->pareceMac($callerId)) {
                        $mac = $this->normalizarMac($callerId);
                        $macFuente = 'ppp/active (caller-id)';
                    }
                    $bytesIn = $this->parseBytes($activo['bytes-in'] ?? $activo['bytes_in'] ?? null);
                    $bytesOut = $this->parseBytes($activo['bytes-out'] ?? $activo['bytes_out'] ?? null);
                    if ($bytesIn !== null || $bytesOut !== null) {
                        $traficoFuente = 'ppp/active (sesión actual)';
                    }
                    $uptime = (string) ($activo['uptime'] ?? '') ?: null;
                    $detalle['ppp_active'] = [
                        'name' => $activo['name'] ?? $usuarioPppoe,
                        'address' => $activo['address'] ?? null,
                        'caller-id' => $activo['caller-id'] ?? null,
                        'service' => $activo['service'] ?? null,
                        'uptime' => $uptime,
                        'bytes-in' => $activo['bytes-in'] ?? null,
                        'bytes-out' => $activo['bytes-out'] ?? null,
                    ];
                }
            }

            if ($ip !== '') {
                $queryArp = (new Query('/ip/arp/print'))->where('address', $ip);
                $arps = $client->query($queryArp)->read();
                $arp = is_array($arps) && $arps !== [] ? $arps[0] : null;
                if (is_array($arp)) {
                    $detalle['arp'] = [
                        'address' => $arp['address'] ?? $ip,
                        'mac-address' => $arp['mac-address'] ?? null,
                        'interface' => $arp['interface'] ?? null,
                        'complete' => $arp['complete'] ?? null,
                    ];
                    $macArp = trim((string) ($arp['mac-address'] ?? ''));
                    if ($mac === null && $macArp !== '' && $this->pareceMac($macArp)) {
                        $mac = $this->normalizarMac($macArp);
                        $macFuente = 'ip/arp';
                    }
                }

                try {
                    $queryDhcp = (new Query('/ip/dhcp-server/lease/print'))->where('address', $ip);
                    $leases = $client->query($queryDhcp)->read();
                    $lease = is_array($leases) && $leases !== [] ? $leases[0] : null;
                    if (is_array($lease)) {
                        $detalle['dhcp_lease'] = [
                            'address' => $lease['address'] ?? $ip,
                            'mac-address' => $lease['mac-address'] ?? null,
                            'status' => $lease['status'] ?? null,
                            'host-name' => $lease['host-name'] ?? null,
                        ];
                        $macDhcp = trim((string) ($lease['mac-address'] ?? ''));
                        if ($mac === null && $macDhcp !== '' && $this->pareceMac($macDhcp)) {
                            $mac = $this->normalizarMac($macDhcp);
                            $macFuente = 'dhcp-server/lease';
                        }
                    }
                } catch (Throwable $e) {
                    Log::debug('[MikroTik] dhcp lease omitido', ['error' => $e->getMessage()]);
                }
            }

            // Tráfico: colas dinámicas PPPoE se llaman <pppoe-USUARIO> (no por IP en target).
            if ($bytesIn === null && $bytesOut === null) {
                $trafico = $this->buscarTraficoCliente($client, $ip, $usuarioPppoe);
                if ($trafico !== null) {
                    $bytesIn = $trafico['bytes_in'];
                    $bytesOut = $trafico['bytes_out'];
                    $traficoFuente = $trafico['fuente'];
                    $detalle['queue'] = $trafico['detalle'];
                }
            }

            $this->disconnect();

            $partesMsg = [];
            if ($mac) {
                $partesMsg[] = 'MAC '.$mac;
            }
            if ($bytesOut !== null || $bytesIn !== null) {
                $partesMsg[] = 'tráfico leído';
            }
            if ($partesMsg === [] && ! $online) {
                return [
                    'success' => true,
                    'message' => 'No se encontró sesión activa ni ARP/DHCP para este cliente en el MikroTik.',
                    'router' => $router->ip,
                    'mac' => null,
                    'mac_fuente' => null,
                    'online' => false,
                    'bytes_in' => null,
                    'bytes_out' => null,
                    'download_humano' => null,
                    'upload_humano' => null,
                    'trafico_fuente' => null,
                    'uptime' => null,
                    'detalle' => $detalle,
                ];
            }

            return [
                'success' => true,
                'message' => $partesMsg !== []
                    ? 'Consulta MikroTik OK: '.implode(', ', $partesMsg).'.'
                    : 'Consulta MikroTik OK.',
                'router' => $router->ip,
                'mac' => $mac,
                'mac_fuente' => $macFuente,
                'online' => $online,
                'bytes_in' => $bytesIn,
                'bytes_out' => $bytesOut,
                // En PPP: bytes-out = hacia el cliente (download), bytes-in = desde el cliente (upload)
                'download_humano' => $bytesOut !== null ? $this->formatoBytes($bytesOut) : null,
                'upload_humano' => $bytesIn !== null ? $this->formatoBytes($bytesIn) : null,
                'trafico_fuente' => $traficoFuente,
                'uptime' => $uptime,
                'detalle' => $detalle,
            ];
        } catch (Throwable $e) {
            $this->disconnect();
            Log::warning('[MikroTik] consultarClienteRed failed', [
                'router' => $router->router_id,
                'ip' => $ip,
                'pppoe' => $usuarioPppoe,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Error al consultar MikroTik: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Busca tráfico en queue/simple dinámica (<pppoe-USER>) o interface PPPoE.
     *
     * @return array{bytes_in: ?int, bytes_out: ?int, fuente: string, detalle: array<string, mixed>}|null
     */
    private function buscarTraficoCliente(Client $client, string $ip, string $usuarioPppoe): ?array
    {
        $nombresQueue = [];
        if ($usuarioPppoe !== '') {
            $nombresQueue[] = '<pppoe-'.$usuarioPppoe.'>';
            $nombresQueue[] = 'pppoe-'.$usuarioPppoe;
            $nombresQueue[] = '<'.$usuarioPppoe.'>';
            $nombresQueue[] = $usuarioPppoe;
        }

        try {
            $queues = $client->query(new Query('/queue/simple/print'))->read();
            if (is_array($queues)) {
                foreach ($queues as $q) {
                    $name = (string) ($q['name'] ?? '');
                    $target = (string) ($q['target'] ?? '');
                    $match = false;

                    foreach ($nombresQueue as $candidato) {
                        if ($name === $candidato || strcasecmp($name, $candidato) === 0) {
                            $match = true;
                            break;
                        }
                    }

                    // Match flexible: nombre contiene pppoe-USUARIO o el usuario
                    if (! $match && $usuarioPppoe !== '') {
                        $nameNorm = strtolower($name);
                        $userNorm = strtolower($usuarioPppoe);
                        if (str_contains($nameNorm, 'pppoe-'.$userNorm) || str_contains($nameNorm, '<pppoe-'.$userNorm)) {
                            $match = true;
                        }
                    }

                    if (! $match && $ip !== '' && ($target !== '' && str_contains($target, $ip))) {
                        $match = true;
                    }

                    if (! $match) {
                        continue;
                    }

                    $bytesRaw = (string) ($q['bytes'] ?? '');
                    $bytesIn = null;
                    $bytesOut = null;
                    if (str_contains($bytesRaw, '/')) {
                        // En queue/simple: bytes = upload/download (desde→hacia / hacia→cliente)
                        [$up, $down] = array_pad(explode('/', $bytesRaw, 2), 2, '0');
                        $bytesIn = $this->parseBytes($up);
                        $bytesOut = $this->parseBytes($down);
                    } else {
                        $bytesOut = $this->parseBytes($bytesRaw);
                    }

                    if ($bytesIn === null && $bytesOut === null) {
                        continue;
                    }

                    return [
                        'bytes_in' => $bytesIn,
                        'bytes_out' => $bytesOut,
                        'fuente' => 'queue/simple ('.$name.')',
                        'detalle' => [
                            'name' => $name,
                            'target' => $target !== '' ? $target : null,
                            'bytes' => $bytesRaw,
                            'max-limit' => $q['max-limit'] ?? null,
                            'dynamic' => $q['dynamic'] ?? null,
                        ],
                    ];
                }
            }
        } catch (Throwable $e) {
            Log::debug('[MikroTik] queue simple omitido', ['error' => $e->getMessage()]);
        }

        // Respaldo: contadores de la interface dinámica <pppoe-USER>
        if ($usuarioPppoe !== '') {
            $ifNames = ['<pppoe-'.$usuarioPppoe.'>', 'pppoe-'.$usuarioPppoe];
            try {
                $ifs = $client->query(new Query('/interface/print'))->read();
                if (is_array($ifs)) {
                    foreach ($ifs as $iface) {
                        $ifName = (string) ($iface['name'] ?? '');
                        $ok = false;
                        foreach ($ifNames as $candidato) {
                            if ($ifName === $candidato || strcasecmp($ifName, $candidato) === 0) {
                                $ok = true;
                                break;
                            }
                        }
                        if (! $ok && str_contains(strtolower($ifName), 'pppoe-'.strtolower($usuarioPppoe))) {
                            $ok = true;
                        }
                        if (! $ok) {
                            continue;
                        }

                        // Interface: rx-byte = recibido del cliente (upload), tx-byte = enviado al cliente (download)
                        $bytesIn = $this->parseBytes($iface['rx-byte'] ?? $iface['rx-bytes'] ?? null);
                        $bytesOut = $this->parseBytes($iface['tx-byte'] ?? $iface['tx-bytes'] ?? null);
                        if ($bytesIn === null && $bytesOut === null) {
                            continue;
                        }

                        return [
                            'bytes_in' => $bytesIn,
                            'bytes_out' => $bytesOut,
                            'fuente' => 'interface ('.$ifName.')',
                            'detalle' => [
                                'name' => $ifName,
                                'type' => $iface['type'] ?? null,
                                'rx-byte' => $iface['rx-byte'] ?? null,
                                'tx-byte' => $iface['tx-byte'] ?? null,
                            ],
                        ];
                    }
                }
            } catch (Throwable $e) {
                Log::debug('[MikroTik] interface omitido', ['error' => $e->getMessage()]);
            }
        }

        return null;
    }

    private function pareceMac(string $value): bool
    {
        return (bool) preg_match('/^([0-9A-Fa-f]{2}[:-]){5}([0-9A-Fa-f]{2})$/', trim($value));
    }

    private function normalizarMac(string $mac): string
    {
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac) ?? '');
        if (strlen($hex) !== 12) {
            return strtoupper(str_replace('-', ':', $mac));
        }

        return implode(':', str_split($hex, 2));
    }

    private function parseBytes(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        $s = trim((string) $value);
        if (preg_match('/^(\d+)/', $s, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    private function formatoBytes(int $bytes): string
    {
        $bytes = max(0, $bytes);
        $unidades = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $n = (float) $bytes;
        while ($n >= 1024 && $i < count($unidades) - 1) {
            $n /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $n : number_format($n, 2, '.', '')).' '.$unidades[$i];
    }

    private function construirComandoPppoeSecretAdd(
        string $name,
        string $password,
        string $profile,
        ?string $remoteAddress,
        ?string $localAddress,
        ?string $comment
    ): string {
        $partes = [
            '/ppp secret add',
            'name='.$this->escapeRouterOsValue($name),
            'password='.$this->escapeRouterOsValue($password),
            'service=pppoe',
            'profile='.$this->escapeRouterOsValue($profile),
        ];

        if ($remoteAddress !== null && $remoteAddress !== '') {
            $partes[] = 'remote-address='.$remoteAddress;
        }
        if ($localAddress !== null && $localAddress !== '') {
            $partes[] = 'local-address='.$localAddress;
        }
        if ($comment !== null && $comment !== '') {
            $partes[] = 'comment='.$this->escapeRouterOsValue($comment);
        }

        return implode(' ', $partes);
    }

    /**
     * Lista scripts del router (/system/script).
     *
     * @return list<array<string, mixed>>
     */
    public function getSystemScripts(Router $router): array
    {
        $client = $this->connect($router);
        $query = new Query('/system/script/print');
        // read(false): el parser default de la lib corta valores multilínea (source) en el primer \n
        $raw = $client->query($query)->read(false);
        $this->disconnect();

        return $this->parseApiReply(is_array($raw) ? $raw : []);
    }

    /**
     * Obtiene un script por nombre en el router.
     *
     * @return array<string, mixed>|null
     */
    public function getSystemScriptByName(Router $router, string $name): ?array
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        $client = $this->connect($router);
        $query = (new Query('/system/script/print'))->where('name', $name);
        $raw = $client->query($query)->read(false);
        $this->disconnect();

        $items = $this->parseApiReply(is_array($raw) ? $raw : []);

        return $items[0] ?? null;
    }

    /**
     * Crea o actualiza un script en el router por nombre.
     *
     * @return array{success: bool, action?: string, error?: string}
     */
    public function upsertSystemScript(
        Router $router,
        string $name,
        string $source,
        ?string $policy = null,
        ?string $owner = null,
        bool $dontRequirePermissions = false
    ): array {
        $name = trim($name);
        if ($name === '') {
            return ['success' => false, 'error' => 'Nombre de script vacío'];
        }

        try {
            $existing = $this->getSystemScriptByName($router, $name);
            $client = $this->connect($router);

            if ($existing && ! empty($existing['.id'])) {
                $query = (new Query('/system/script/set'))
                    ->equal('.id', $existing['.id'])
                    ->equal('source', $source)
                    ->equal('dont-require-permissions', $dontRequirePermissions ? 'yes' : 'no');
                if ($policy !== null && $policy !== '') {
                    $query->equal('policy', $policy);
                }
                // owner no se envía: en muchos RouterOS no es seteable por API
                $raw = $client->query($query)->read(false);
                $this->disconnect();
                if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                    return ['success' => false, 'error' => $trap];
                }

                return ['success' => true, 'action' => 'updated'];
            }

            $query = (new Query('/system/script/add'))
                ->equal('name', $name)
                ->equal('source', $source)
                ->equal('dont-require-permissions', $dontRequirePermissions ? 'yes' : 'no');
            if ($policy !== null && $policy !== '') {
                $query->equal('policy', $policy);
            }
            $raw = $client->query($query)->read(false);
            $this->disconnect();
            if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                return ['success' => false, 'error' => $trap];
            }

            return ['success' => true, 'action' => 'added'];
        } catch (Throwable $e) {
            $this->disconnect();
            Log::warning('[MikroTik] upsertSystemScript failed', [
                'router' => $router->router_id,
                'name' => $name,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Lee scripts del router y los guarda/actualiza en la BD (por nombre).
     *
     * @param  list<string>|null  $nombres  null = todos
     * @return array{success: bool, imported: int, updated: int, errors: list<string>, scripts: list<RouterScript>}
     */
    public function importSystemScriptsToDatabase(Router $router, ?array $nombres = null): array
    {
        $imported = 0;
        $updated = 0;
        $errors = [];
        $scripts = [];

        try {
            $remotos = $this->getSystemScripts($router);
        } catch (Throwable $e) {
            return [
                'success' => false,
                'imported' => 0,
                'updated' => 0,
                'errors' => [$e->getMessage()],
                'scripts' => [],
            ];
        }

        $filtro = null;
        if ($nombres !== null) {
            $filtro = array_fill_keys(array_map(
                static fn ($n) => mb_strtolower(trim((string) $n)),
                $nombres
            ), true);
        }

        foreach ($remotos as $remoto) {
            $nombre = trim((string) ($remoto['name'] ?? ''));
            if ($nombre === '') {
                continue;
            }
            if ($filtro !== null && ! isset($filtro[mb_strtolower($nombre)])) {
                continue;
            }

            try {
                $source = (string) ($remoto['source'] ?? '');
                $policy = isset($remoto['policy']) ? (string) $remoto['policy'] : null;
                $owner = isset($remoto['owner']) ? (string) $remoto['owner'] : null;
                $dontReq = in_array(
                    strtolower((string) ($remoto['dont-require-permissions'] ?? 'no')),
                    ['yes', 'true', '1'],
                    true
                );

                $existente = RouterScript::where('nombre', $nombre)->first();
                $payload = [
                    'source' => $source,
                    'owner' => $owner,
                    'policy' => $policy,
                    'dont_require_permissions' => $dontReq,
                    'router_origen_id' => $router->router_id,
                    'leido_en' => now(),
                ];

                if ($existente) {
                    $existente->update($payload);
                    $scripts[] = $existente->fresh(['routerOrigen']);
                    $updated++;
                } else {
                    $scripts[] = RouterScript::create(array_merge($payload, ['nombre' => $nombre]))
                        ->load('routerOrigen');
                    $imported++;
                }
            } catch (Throwable $e) {
                $errors[] = $nombre.': '.$e->getMessage();
            }
        }

        return [
            'success' => $errors === [],
            'imported' => $imported,
            'updated' => $updated,
            'errors' => $errors,
            'scripts' => $scripts,
        ];
    }

    /**
     * Escribe un script de la BD en el router destino.
     *
     * @return array{success: bool, action?: string, error?: string}
     */
    public function syncScriptToRouter(RouterScript $script, Router $routerDestino): array
    {
        $result = $this->upsertSystemScript(
            $routerDestino,
            $script->nombre,
            (string) $script->source,
            $script->policy,
            $script->owner,
            (bool) $script->dont_require_permissions
        );

        if ($result['success'] ?? false) {
            $script->update(['sincronizado_en' => now()]);
        }

        return $result;
    }

    /**
     * Lista schedulers del router (/system/scheduler).
     *
     * @return list<array<string, mixed>>
     */
    public function getSystemSchedulers(Router $router): array
    {
        $client = $this->connect($router);
        $query = new Query('/system/scheduler/print');
        $raw = $client->query($query)->read(false);
        $this->disconnect();

        return $this->parseApiReply(is_array($raw) ? $raw : []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSystemSchedulerByName(Router $router, string $name): ?array
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        $client = $this->connect($router);
        $query = (new Query('/system/scheduler/print'))->where('name', $name);
        $raw = $client->query($query)->read(false);
        $this->disconnect();

        $items = $this->parseApiReply(is_array($raw) ? $raw : []);

        return $items[0] ?? null;
    }

    /**
     * Crea o actualiza un scheduler en el router por nombre.
     *
     * @param  array{
     *   on_event?: ?string,
     *   start_date?: ?string,
     *   start_time?: ?string,
     *   interval?: ?string,
     *   owner?: ?string,
     *   policy?: ?string,
     *   disabled?: bool,
     *   comment?: ?string
     * }  $attrs
     * @return array{success: bool, action?: string, error?: string}
     */
    public function upsertSystemScheduler(Router $router, string $name, array $attrs): array
    {
        $name = trim($name);
        if ($name === '') {
            return ['success' => false, 'error' => 'Nombre de scheduler vacío'];
        }

        try {
            $existing = $this->getSystemSchedulerByName($router, $name);
            $client = $this->connect($router);

            $applyEquals = function (Query $query) use ($attrs): void {
                // owner NO se envía: RouterOS responde !trap "unknown parameter owner"
                $map = [
                    'on_event' => 'on-event',
                    'start_date' => 'start-date',
                    'start_time' => 'start-time',
                    'interval' => 'interval',
                    'policy' => 'policy',
                    'comment' => 'comment',
                ];
                foreach ($map as $key => $rosKey) {
                    if (! array_key_exists($key, $attrs)) {
                        continue;
                    }
                    $value = $attrs[$key];
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $query->equal($rosKey, (string) $value);
                }
                if (array_key_exists('disabled', $attrs)) {
                    $query->equal('disabled', ! empty($attrs['disabled']) ? 'yes' : 'no');
                }
            };

            if ($existing && ! empty($existing['.id'])) {
                $query = (new Query('/system/scheduler/set'))->equal('.id', $existing['.id']);
                $applyEquals($query);
                $raw = $client->query($query)->read(false);
                $this->disconnect();
                if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                    return ['success' => false, 'error' => $trap];
                }

                return ['success' => true, 'action' => 'updated'];
            }

            $query = (new Query('/system/scheduler/add'))->equal('name', $name);
            $applyEquals($query);
            $raw = $client->query($query)->read(false);
            $this->disconnect();
            if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                return ['success' => false, 'error' => $trap];
            }

            return ['success' => true, 'action' => 'added'];
        } catch (Throwable $e) {
            $this->disconnect();
            Log::warning('[MikroTik] upsertSystemScheduler failed', [
                'router' => $router->router_id,
                'name' => $name,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Lee schedulers del router y los guarda/actualiza en la BD (por nombre).
     *
     * @param  list<string>|null  $nombres  null = todos
     * @return array{success: bool, imported: int, updated: int, errors: list<string>, schedulers: list<RouterScheduler>}
     */
    public function importSystemSchedulersToDatabase(Router $router, ?array $nombres = null): array
    {
        $imported = 0;
        $updated = 0;
        $errors = [];
        $schedulers = [];

        try {
            $remotos = $this->getSystemSchedulers($router);
        } catch (Throwable $e) {
            return [
                'success' => false,
                'imported' => 0,
                'updated' => 0,
                'errors' => [$e->getMessage()],
                'schedulers' => [],
            ];
        }

        $filtro = null;
        if ($nombres !== null) {
            $filtro = array_fill_keys(array_map(
                static fn ($n) => mb_strtolower(trim((string) $n)),
                $nombres
            ), true);
        }

        foreach ($remotos as $remoto) {
            $nombre = trim((string) ($remoto['name'] ?? ''));
            if ($nombre === '') {
                continue;
            }
            if ($filtro !== null && ! isset($filtro[mb_strtolower($nombre)])) {
                continue;
            }

            try {
                $disabled = in_array(
                    strtolower((string) ($remoto['disabled'] ?? 'no')),
                    ['yes', 'true', '1'],
                    true
                );

                $payload = [
                    'on_event' => isset($remoto['on-event']) ? (string) $remoto['on-event'] : null,
                    'start_date' => isset($remoto['start-date']) ? (string) $remoto['start-date'] : null,
                    'start_time' => isset($remoto['start-time']) ? (string) $remoto['start-time'] : null,
                    'interval' => isset($remoto['interval']) ? (string) $remoto['interval'] : null,
                    'owner' => isset($remoto['owner']) ? (string) $remoto['owner'] : null,
                    'policy' => isset($remoto['policy']) ? (string) $remoto['policy'] : null,
                    'disabled' => $disabled,
                    'comment' => isset($remoto['comment']) ? (string) $remoto['comment'] : null,
                    'router_origen_id' => $router->router_id,
                    'leido_en' => now(),
                ];

                $existente = RouterScheduler::where('nombre', $nombre)->first();
                if ($existente) {
                    $existente->update($payload);
                    $schedulers[] = $existente->fresh(['routerOrigen']);
                    $updated++;
                } else {
                    $schedulers[] = RouterScheduler::create(array_merge($payload, ['nombre' => $nombre]))
                        ->load('routerOrigen');
                    $imported++;
                }
            } catch (Throwable $e) {
                $errors[] = $nombre.': '.$e->getMessage();
            }
        }

        return [
            'success' => $errors === [],
            'imported' => $imported,
            'updated' => $updated,
            'errors' => $errors,
            'schedulers' => $schedulers,
        ];
    }

    /**
     * Escribe un scheduler de la BD en el router destino.
     *
     * @return array{success: bool, action?: string, error?: string}
     */
    public function syncSchedulerToRouter(RouterScheduler $scheduler, Router $routerDestino): array
    {
        $result = $this->upsertSystemScheduler($routerDestino, $scheduler->nombre, [
            'on_event' => $scheduler->on_event,
            'start_date' => $scheduler->start_date,
            'start_time' => $scheduler->start_time,
            'interval' => $scheduler->interval,
            'owner' => $scheduler->owner,
            'policy' => $scheduler->policy,
            'disabled' => (bool) $scheduler->disabled,
            'comment' => $scheduler->comment,
        ]);

        if ($result['success'] ?? false) {
            $scheduler->update(['sincronizado_en' => now()]);
        }

        return $result;
    }

    /**
     * Ping ICMP desde el router (API /ping).
     * RouterOS 7.23 no admite ping por interface: solo src-address.
     *
     * @return array{ok: bool, latency_ms: int|null, received: int, sent: int, error: string|null, replies: list<array<string, string>>}
     */
    public function pingFromRouter(
        Router $router,
        string $host,
        int $count = 2,
        ?string $srcAddress = null
    ): array {
        $host = trim($host);
        $count = max(1, min(10, $count));
        $empty = [
            'ok' => false,
            'latency_ms' => null,
            'received' => 0,
            'sent' => 0,
            'error' => null,
            'replies' => [],
        ];

        if ($host === '' || ! filter_var($host, FILTER_VALIDATE_IP)) {
            $empty['error'] = 'Host de ping inválido';

            return $empty;
        }

        $src = $srcAddress !== null ? trim($srcAddress) : '';
        if ($src === '' || ! filter_var($src, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $empty['error'] = 'Falta src-address IPv4 (RouterOS 7 no permite ping por interface)';

            return $empty;
        }

        try {
            $client = $this->connect($router);
            $q = (new Query('/ping'))
                ->equal('address', $host)
                ->equal('count', (string) $count)
                ->equal('src-address', $src);

            $raw = $client->query($q)->read(false);
            $this->disconnect();

            $items = $this->parseApiReply(is_array($raw) ? $raw : []);
            if ($items === [] && is_array($raw) && isset($raw[0]) && is_array($raw[0])) {
                $items = $raw;
            }

            $received = 0;
            $sent = 0;
            $latency = null;
            foreach ($items as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $status = strtolower(trim((string) ($row['status'] ?? '')));
                if (isset($row['received']) && is_numeric($row['received'])) {
                    $received = max($received, (int) $row['received']);
                }
                if (isset($row['sent']) && is_numeric($row['sent'])) {
                    $sent = max($sent, (int) $row['sent']);
                }
                $timeRaw = (string) ($row['time'] ?? $row['avg-rtt'] ?? '');
                if ($timeRaw !== '' && $status !== 'timeout' && ! str_contains($status, 'unreachable')) {
                    if (preg_match('/(\d+)/', $timeRaw, $m)) {
                        $ms = (int) $m[1];
                        $latency = $latency === null ? $ms : (int) round(($latency + $ms) / 2);
                    }
                    $received = max($received, 1);
                }
            }

            $ok = $received > 0;
            if ($sent === 0) {
                $sent = $count;
            }

            return [
                'ok' => $ok,
                'latency_ms' => $ok ? $latency : null,
                'received' => $received,
                'sent' => $sent,
                'error' => $ok ? null : 'Sin respuesta (timeout)',
                'replies' => $items,
            ];
        } catch (Throwable $e) {
            $this->disconnect();
            Log::warning('[MikroTik] pingFromRouter failed', [
                'router' => $router->router_id,
                'host' => $host,
                'src' => $src,
                'error' => $e->getMessage(),
            ]);

            $empty['error'] = $e->getMessage();

            return $empty;
        }
    }

    /**
     * IPv4 en una interfaz (incluye dinámicas, p.ej. PPPoE). Sin CIDR.
     */
    public function ipv4OnInterface(Router $router, string $interface): ?string
    {
        $want = strtolower(trim($interface));
        if ($want === '') {
            return null;
        }

        foreach ($this->queryApiPrint($router, '/ip/address/print') as $row) {
            if ($this->rosBool($row['disabled'] ?? 'no')) {
                continue;
            }
            $iface = strtolower(trim((string) ($row['interface'] ?? '')));
            if ($iface !== $want) {
                continue;
            }
            $addr = trim((string) ($row['address'] ?? ''));
            if (str_contains($addr, '/')) {
                $addr = explode('/', $addr, 2)[0];
            }
            if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $addr;
            }
        }

        return null;
    }

    /**
     * Direcciones IPv4 del router (estáticas y dinámicas).
     *
     * @return list<array{address: string, ip: string, interface: string, disabled: bool, dynamic: bool, comment: string}>
     */
    public function listIpv4Addresses(Router $router): array
    {
        $out = [];
        foreach ($this->queryApiPrint($router, '/ip/address/print') as $row) {
            $cidr = trim((string) ($row['address'] ?? ''));
            if ($cidr === '') {
                continue;
            }
            $ip = str_contains($cidr, '/') ? explode('/', $cidr, 2)[0] : $cidr;
            $out[] = [
                'address' => $cidr,
                'ip' => $ip,
                'interface' => (string) ($row['interface'] ?? ''),
                'disabled' => $this->rosBool($row['disabled'] ?? 'no'),
                'dynamic' => $this->rosBool($row['dynamic'] ?? 'no'),
                'comment' => (string) ($row['comment'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Todas las rutas IPv4 (incluye default 0.0.0.0/0).
     *
     * @return list<array<string, mixed>>
     */
    public function getIpv4Routes(Router $router): array
    {
        return $this->queryApiPrint($router, '/ip/route/print');
    }

    /**
     * Activa o desactiva una ruta IPv4 por .id de RouterOS.
     *
     * @return array{success: bool, error?: string}
     */
    public function setIpv4RouteDisabled(Router $router, string $rosId, bool $disabled): array
    {
        $rosId = trim($rosId);
        if ($rosId === '') {
            return ['success' => false, 'error' => 'Falta .id de la ruta'];
        }

        try {
            $client = $this->connect($router);
            $q = (new Query('/ip/route/set'))
                ->equal('.id', $rosId)
                ->equal('disabled', $disabled ? 'yes' : 'no');
            $raw = $client->query($q)->read(false);
            $this->disconnect();

            if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                return ['success' => false, 'error' => $trap];
            }

            return ['success' => true];
        } catch (Throwable $e) {
            $this->disconnect();
            Log::warning('[MikroTik] setIpv4RouteDisabled failed', [
                'router' => $router->router_id,
                'id' => $rosId,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param  array<string, string>  $equals
     * @return array{success: bool, id?: string, error?: string}
     */
    public function apiAdd(Router $router, string $path, array $equals): array
    {
        try {
            $client = $this->connect($router);
            $q = new Query($path);
            foreach ($equals as $k => $v) {
                $q->equal($k, (string) $v);
            }
            $raw = $client->query($q)->read(false);
            $this->disconnect();

            if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                return ['success' => false, 'error' => $trap];
            }

            $id = '';
            foreach (is_array($raw) ? $raw : [] as $row) {
                if (is_array($row) && isset($row['after']['ret'])) {
                    $id = (string) $row['after']['ret'];
                    break;
                }
                if (is_array($row) && isset($row['ret'])) {
                    $id = (string) $row['ret'];
                    break;
                }
            }

            return ['success' => true, 'id' => $id];
        } catch (Throwable $e) {
            $this->disconnect();

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{success: bool, error?: string}
     */
    public function apiSetDisabled(Router $router, string $path, string $rosId, bool $disabled): array
    {
        $rosId = trim($rosId);
        if ($rosId === '') {
            return ['success' => false, 'error' => 'Falta .id'];
        }

        try {
            $client = $this->connect($router);
            $q = (new Query($path))
                ->equal('.id', $rosId)
                ->equal('disabled', $disabled ? 'yes' : 'no');
            $raw = $client->query($q)->read(false);
            $this->disconnect();

            if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                return ['success' => false, 'error' => $trap];
            }

            return ['success' => true];
        } catch (Throwable $e) {
            $this->disconnect();

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{success: bool, error?: string}
     */
    public function apiMove(Router $router, string $path, string $rosId, string $destinationId): array
    {
        $rosId = trim($rosId);
        $destinationId = trim($destinationId);
        if ($rosId === '' || $destinationId === '') {
            return ['success' => false, 'error' => 'Falta .id o destino'];
        }

        try {
            $client = $this->connect($router);
            $q = (new Query($path))
                ->equal('.id', $rosId)
                ->equal('destination', $destinationId);
            $raw = $client->query($q)->read(false);
            $this->disconnect();

            if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                return ['success' => false, 'error' => $trap];
            }

            return ['success' => true];
        } catch (Throwable $e) {
            $this->disconnect();

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Direcciones IPv4 estáticas (/ip/address, sin dynamic).
     *
     * @return list<array<string, mixed>>
     */
    public function getStaticIpv4Addresses(Router $router): array
    {
        return $this->filterStaticAddresses(
            $this->queryApiPrint($router, '/ip/address/print'),
            'ipv4'
        );
    }

    /**
     * Direcciones IPv6 estáticas (/ipv6/address, sin dynamic).
     *
     * @return list<array<string, mixed>>
     */
    public function getStaticIpv6Addresses(Router $router): array
    {
        return $this->filterStaticAddresses(
            $this->queryApiPrint($router, '/ipv6/address/print'),
            'ipv6'
        );
    }

    /**
     * Rutas IPv4 estáticas (/ip/route).
     *
     * @return list<array<string, mixed>>
     */
    public function getStaticIpv4Routes(Router $router): array
    {
        return $this->filterStaticRoutes(
            $this->queryApiPrint($router, '/ip/route/print'),
            'ipv4'
        );
    }

    /**
     * Rutas IPv6 estáticas (/ipv6/route).
     *
     * @return list<array<string, mixed>>
     */
    public function getStaticIpv6Routes(Router $router): array
    {
        return $this->filterStaticRoutes(
            $this->queryApiPrint($router, '/ipv6/route/print'),
            'ipv6'
        );
    }

    /**
     * Lee IPs/rutas estáticas del router y guarda un backup en BD.
     *
     * @return array{success: bool, backup?: RouterNetworkBackup, error?: string}
     */
    public function importNetworkBackupFromRouter(Router $router, ?string $nombre = null, ?string $notas = null): array
    {
        try {
            $ipv4 = $this->getStaticIpv4Addresses($router);
            $ipv6 = $this->getStaticIpv6Addresses($router);
            $rutasV4 = $this->getStaticIpv4Routes($router);
            $rutasV6 = $this->getStaticIpv6Routes($router);
        } catch (Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        try {
            $backup = DB::transaction(function () use ($router, $nombre, $notas, $ipv4, $ipv6, $rutasV4, $rutasV6) {
                $backup = RouterNetworkBackup::create([
                    'router_origen_id' => $router->router_id,
                    'nombre' => $nombre ?: ('Backup '.$router->nombre.' '.now()->format('Y-m-d H:i')),
                    'notas' => $notas,
                    'cant_ipv4' => count($ipv4),
                    'cant_ipv6' => count($ipv6),
                    'cant_rutas_v4' => count($rutasV4),
                    'cant_rutas_v6' => count($rutasV6),
                    'leido_en' => now(),
                ]);

                foreach (array_merge(
                    array_map(fn ($a) => ['familia' => 'ipv4', 'row' => $a], $ipv4),
                    array_map(fn ($a) => ['familia' => 'ipv6', 'row' => $a], $ipv6),
                ) as $item) {
                    $row = $item['row'];
                    RouterNetworkBackupAddress::create([
                        'router_network_backup_id' => $backup->router_network_backup_id,
                        'familia' => $item['familia'],
                        'address' => (string) ($row['address'] ?? ''),
                        'network' => isset($row['network']) ? (string) $row['network'] : null,
                        'interface' => isset($row['interface']) ? (string) $row['interface'] : null,
                        'disabled' => $this->rosBool($row['disabled'] ?? 'no'),
                        'comment' => isset($row['comment']) ? (string) $row['comment'] : null,
                        'extra' => $this->networkExtra($row, ['address', 'network', 'interface', 'disabled', 'comment', '.id', '.nextid']),
                    ]);
                }

                foreach (array_merge(
                    array_map(fn ($a) => ['familia' => 'ipv4', 'row' => $a], $rutasV4),
                    array_map(fn ($a) => ['familia' => 'ipv6', 'row' => $a], $rutasV6),
                ) as $item) {
                    $row = $item['row'];
                    RouterNetworkBackupRoute::create([
                        'router_network_backup_id' => $backup->router_network_backup_id,
                        'familia' => $item['familia'],
                        'dst_address' => (string) ($row['dst-address'] ?? ''),
                        'gateway' => isset($row['gateway']) ? (string) $row['gateway'] : null,
                        'distance' => isset($row['distance']) && is_numeric($row['distance']) ? (int) $row['distance'] : null,
                        'routing_table' => isset($row['routing-table']) ? (string) $row['routing-table'] : null,
                        'scope' => isset($row['scope']) ? (string) $row['scope'] : null,
                        'target_scope' => isset($row['target-scope']) ? (string) $row['target-scope'] : null,
                        'pref_src' => isset($row['pref-src']) ? (string) $row['pref-src'] : null,
                        'check_gateway' => isset($row['check-gateway']) ? (string) $row['check-gateway'] : null,
                        'disabled' => $this->rosBool($row['disabled'] ?? 'no'),
                        'comment' => isset($row['comment']) ? (string) $row['comment'] : null,
                        'extra' => $this->networkExtra($row, [
                            'dst-address', 'gateway', 'distance', 'routing-table', 'scope', 'target-scope',
                            'pref-src', 'check-gateway', 'disabled', 'comment', '.id', '.nextid',
                            'dynamic', 'static', 'connect', 'active', 'ecmp',
                        ]),
                    ]);
                }

                return $backup->load(['routerOrigen', 'addresses', 'routes']);
            });
        } catch (Throwable $e) {
            Log::warning('[MikroTik] importNetworkBackupFromRouter failed', [
                'router' => $router->router_id,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }

        return ['success' => true, 'backup' => $backup];
    }

    /**
     * Restaura un backup de red en el router destino (solo estáticas).
     *
     * @return array{success: bool, added_addresses: int, added_routes: int, errors: list<string>}
     */
    public function syncNetworkBackupToRouter(RouterNetworkBackup $backup, Router $routerDestino): array
    {
        $backup->loadMissing(['addresses', 'routes']);
        $addedAddresses = 0;
        $addedRoutes = 0;
        $errors = [];

        try {
            $client = $this->connect($routerDestino);

            foreach ($backup->addresses as $addr) {
                if (trim((string) $addr->address) === '' || trim((string) $addr->interface) === '') {
                    continue;
                }
                $path = $addr->familia === 'ipv6' ? '/ipv6/address/add' : '/ip/address/add';
                try {
                    $q = (new Query($path))
                        ->equal('address', (string) $addr->address)
                        ->equal('interface', (string) $addr->interface)
                        ->equal('disabled', $addr->disabled ? 'yes' : 'no');
                    if ($addr->familia === 'ipv4' && $addr->network) {
                        $q->equal('network', (string) $addr->network);
                    }
                    if ($addr->comment) {
                        $q->equal('comment', (string) $addr->comment);
                    }
                    $raw = $client->query($q)->read(false);
                    if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                        // Si ya existe, no es error fatal
                        if (! str_contains(mb_strtolower($trap), 'already have') && ! str_contains(mb_strtolower($trap), 'exists')) {
                            $errors[] = "IP {$addr->address}: {$trap}";

                            continue;
                        }
                    }
                    $addedAddresses++;
                } catch (Throwable $e) {
                    $errors[] = "IP {$addr->address}: ".$e->getMessage();
                }
            }

            foreach ($backup->routes as $route) {
                if (trim((string) $route->dst_address) === '') {
                    continue;
                }
                $path = $route->familia === 'ipv6' ? '/ipv6/route/add' : '/ip/route/add';
                try {
                    $q = (new Query($path))
                        ->equal('dst-address', (string) $route->dst_address)
                        ->equal('disabled', $route->disabled ? 'yes' : 'no');
                    if ($route->gateway) {
                        $q->equal('gateway', (string) $route->gateway);
                    }
                    if ($route->distance !== null) {
                        $q->equal('distance', (string) $route->distance);
                    }
                    if ($route->routing_table && $route->routing_table !== 'main') {
                        $q->equal('routing-table', (string) $route->routing_table);
                    }
                    if ($route->scope) {
                        $q->equal('scope', (string) $route->scope);
                    }
                    if ($route->target_scope) {
                        $q->equal('target-scope', (string) $route->target_scope);
                    }
                    if ($route->pref_src) {
                        $q->equal('pref-src', (string) $route->pref_src);
                    }
                    if ($route->check_gateway) {
                        $q->equal('check-gateway', (string) $route->check_gateway);
                    }
                    if ($route->comment) {
                        $q->equal('comment', (string) $route->comment);
                    }
                    $raw = $client->query($q)->read(false);
                    if ($trap = $this->apiTrapMessage(is_array($raw) ? $raw : [])) {
                        if (! str_contains(mb_strtolower($trap), 'already have') && ! str_contains(mb_strtolower($trap), 'exists')) {
                            $errors[] = "Ruta {$route->dst_address}: {$trap}";

                            continue;
                        }
                    }
                    $addedRoutes++;
                } catch (Throwable $e) {
                    $errors[] = "Ruta {$route->dst_address}: ".$e->getMessage();
                }
            }

            $this->disconnect();
        } catch (Throwable $e) {
            $this->disconnect();

            return [
                'success' => false,
                'added_addresses' => $addedAddresses,
                'added_routes' => $addedRoutes,
                'errors' => array_merge($errors, [$e->getMessage()]),
            ];
        }

        if ($errors === [] || ($addedAddresses + $addedRoutes) > 0) {
            $backup->update(['sincronizado_en' => now()]);
        }

        return [
            'success' => $errors === [],
            'added_addresses' => $addedAddresses,
            'added_routes' => $addedRoutes,
            'errors' => $errors,
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function queryApiPrint(Router $router, string $path): array
    {
        $client = $this->connect($router);
        $raw = $client->query(new Query($path))->read(false);
        $this->disconnect();

        return $this->parseApiReply(is_array($raw) ? $raw : []);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function filterStaticAddresses(array $rows, string $familia): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($this->rosBool($row['dynamic'] ?? 'no')) {
                continue;
            }
            $address = trim((string) ($row['address'] ?? ''));
            if ($address === '') {
                continue;
            }
            $row['_familia'] = $familia;
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function filterStaticRoutes(array $rows, string $familia): array
    {
        $out = [];
        foreach ($rows as $row) {
            $isStatic = $this->rosBool($row['static'] ?? 'no');
            $isDynamic = $this->rosBool($row['dynamic'] ?? 'no');
            $isConnect = $this->rosBool($row['connect'] ?? 'no');

            // Preferir flag static; si no viene, excluir dynamic/connect
            if ($isStatic) {
                // ok
            } elseif ($isDynamic || $isConnect) {
                continue;
            } else {
                // sin flags claros: solo si tiene gateway (ruta manual típica)
                if (trim((string) ($row['gateway'] ?? '')) === '') {
                    continue;
                }
            }

            $dst = trim((string) ($row['dst-address'] ?? ''));
            if ($dst === '') {
                continue;
            }
            $row['_familia'] = $familia;
            $out[] = $row;
        }

        return $out;
    }

    private function rosBool(mixed $value): bool
    {
        return in_array(strtolower((string) $value), ['yes', 'true', '1'], true);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $exclude
     * @return array<string, mixed>|null
     */
    private function networkExtra(array $row, array $exclude): ?array
    {
        $extra = [];
        foreach ($row as $key => $value) {
            if (str_starts_with((string) $key, '_')) {
                continue;
            }
            if (in_array($key, $exclude, true)) {
                continue;
            }
            $extra[$key] = $value;
        }

        return $extra === [] ? null : $extra;
    }

    /**
     * Extrae mensaje de !trap de una respuesta cruda del API.
     *
     * @param  list<string>  $raw
     */
    private function apiTrapMessage(array $raw): ?string
    {
        $inTrap = false;
        $message = null;
        $category = null;

        foreach ($raw as $word) {
            if ($word === '!trap') {
                $inTrap = true;

                continue;
            }
            if ($word === '!done' || $word === '!re' || $word === '!fatal' || $word === '') {
                if ($inTrap && ($message !== null || $category !== null)) {
                    break;
                }
                $inTrap = false;

                continue;
            }
            if (! $inTrap) {
                continue;
            }
            if (str_starts_with($word, '=message=')) {
                $message = substr($word, strlen('=message='));
            } elseif (str_starts_with($word, '=category=')) {
                $category = substr($word, strlen('=category='));
            }
        }

        if ($message === null && $category === null) {
            return null;
        }

        return $message ?: ('API trap'.($category !== null ? " (category {$category})" : ''));
    }

    /**
     * Parsea respuesta cruda del API RouterOS preservando valores multilínea
     * (p.ej. =source=... con saltos de línea). El parser de routeros-api-php
     * usa (.*) sin flag s y trunca en el primer \\n.
     *
     * @param  list<string>  $raw
     * @return list<array<string, string>>
     */
    private function parseApiReply(array $raw): array
    {
        $items = [];
        $current = null;

        foreach ($raw as $word) {
            if ($word === '!re') {
                if (is_array($current)) {
                    $items[] = $current;
                }
                $current = [];

                continue;
            }

            if ($word === '!done' || $word === '!fatal' || $word === '!trap') {
                if (is_array($current)) {
                    $items[] = $current;
                    $current = null;
                }

                continue;
            }

            if ($word === '' || ! is_array($current)) {
                continue;
            }

            // /s: el punto también coincide con saltos de línea dentro del valor
            if (preg_match('/^([=.])([.\w-]+)=(.*)$/s', $word, $m)) {
                $current[$m[2]] = $m[3];
            }
        }

        if (is_array($current)) {
            $items[] = $current;
        }

        return $items;
    }

    /**
     * Deja fijo el lease DHCP de esa IP si existe y es dinámico.
     *
     * @return array{success: bool, message: string}
     */
    public function fijarLeaseDhcp(Router $router, string $address): array
    {
        $address = trim($address);
        if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ['success' => false, 'message' => 'IP inválida'];
        }

        try {
            $client = $this->connect($router);
            $leases = $client->query((new Query('/ip/dhcp-server/lease/print'))->where('address', $address))->read();
            $lease = is_array($leases) && isset($leases[0]) && is_array($leases[0]) ? $leases[0] : null;
            if ($lease === null) {
                $this->disconnect();

                return ['success' => false, 'message' => 'No hay un lease para esa IP en el router.'];
            }

            $id = (string) ($lease['.id'] ?? '');
            $dinamico = strtolower((string) ($lease['dynamic'] ?? 'false')) === 'true';
            if ($id !== '' && $dinamico) {
                $client->query((new Query('/ip/dhcp-server/lease/make-static'))->equal('.id', $id))->read();
            }
            $this->disconnect();

            return ['success' => true, 'message' => $dinamico ? 'Lease dejado fijo.' : 'El lease ya era fijo.'];
        } catch (Throwable $e) {
            $this->disconnect();

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function escapeRouterOsValue(string $value): string
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

        return '"'.$escaped.'"';
    }
}
