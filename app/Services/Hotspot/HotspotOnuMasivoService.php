<?php

namespace App\Services\Hotspot;

use App\Helpers\MapsUrlHelper;
use App\Models\Nodo;
use App\Models\Servicio;
use App\Services\Huawei\HuaweiOnuService;
use App\Services\MikroTikService;
use App\Support\CpeInventario;
use App\Support\HerramientasRedPayload;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class HotspotOnuMasivoService
{
    public const CACHE = 'hotspot-onu-ssid2';

    public const CACHE_LOTE = 'hotspot-onu-ssid2-lote';

    public const MAX_SELECCION = 10;

    public const ESPERA_PPPOE = 20;

    public function __construct(
        private readonly HuaweiOnuService $huawei,
        private readonly MikroTikService $mikrotik,
    ) {}

    /**
     * @return array{estado: string, total: int, hechos: int, ok: int, fallos: int, nodo: string, ultimo: string, actualizado: string}
     */
    public function estado(): array
    {
        $guardado = Cache::get(self::CACHE);

        return is_array($guardado) ? array_merge($this->estadoVacio(), $guardado) : $this->estadoVacio();
    }

    public function enCurso(): bool
    {
        $estado = $this->estado();
        if (($estado['estado'] ?? '') !== 'corriendo') {
            return false;
        }
        $marca = strtotime((string) ($estado['actualizado'] ?? ''));

        return $marca !== false && $marca >= time() - 180;
    }

    public function contar(?int $nodoId): int
    {
        return $this->ids($nodoId)->count();
    }

    /**
     * @return \Illuminate\Support\Collection<int, int>
     */
    public function ids(?int $nodoId): \Illuminate\Support\Collection
    {
        $query = Servicio::query()
            ->with(['cliente', 'pool.router.nodo', 'plan.tipoTecnologia', 'cajaNapPuertoActivo'])
            ->where('estado', Servicio::ESTADO_ACTIVO)
            ->whereNotNull('ip')
            ->where('ip', '!=', '')
            ->whereNotNull('cpe_onu')
            ->where('cpe_onu', '!=', '');
        if ($nodoId) {
            $query->whereHas('pool.router', fn ($router) => $router->where('nodo_id', $nodoId));
        }

        return $query->orderBy('servicio_id')->get()
            ->filter(fn (Servicio $servicio) => CpeInventario::esHuaweiOnu($servicio) && HerramientasRedPayload::esFibra($servicio))
            ->map(fn (Servicio $servicio) => (int) $servicio->servicio_id)
            ->values();
    }

    /**
     * @return array{aptos: list<array<string, mixed>>, no_aptos: list<array<string, mixed>>}
     */
    public function listado(?int $nodoId): array
    {
        $aptos = [];
        $noAptos = [];
        foreach ($this->serviciosFibra($nodoId) as $servicio) {
            $motivo = $this->motivoNoApto($servicio);
            if ($motivo === null) {
                $aptos[] = $this->fila($servicio);
            } else {
                $noAptos[] = $this->fila($servicio, $motivo);
            }
        }
        $orden = static fn (array $a, array $b): int => strcasecmp((string) $a['cliente'], (string) $b['cliente']);
        usort($aptos, $orden);
        usort($noAptos, $orden);

        return ['aptos' => $aptos, 'no_aptos' => $noAptos];
    }

    public function motivoNoApto(Servicio $servicio): ?string
    {
        if (! HerramientasRedPayload::esFibra($servicio)) {
            return null;
        }
        $motivos = [];
        if (trim((string) $servicio->ip) === '') {
            $motivos[] = 'Sin IP de gestión';
        }
        if (! CpeInventario::esHuaweiOnu($servicio)) {
            $onu = trim((string) $servicio->cpe_onu);
            $motivos[] = $onu === '' ? 'Sin ONU cargada' : 'ONU no es Huawei ('.$onu.')';
        }

        return $motivos === [] ? null : implode('. ', $motivos);
    }

    /**
     * @param  list<int>  $ids
     * @return array{ok: bool, message: string}
     */
    public function iniciarSeleccion(array $ids): array
    {
        if ($this->enCurso()) {
            return ['ok' => false, 'message' => 'Ya hay una carga de ONU en curso. Esperá a que termine.'];
        }

        $elegidos = collect($ids)->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
        if ($elegidos->isEmpty()) {
            return ['ok' => false, 'message' => 'Marcá al menos una ONU.'];
        }
        if ($elegidos->count() > self::MAX_SELECCION) {
            return ['ok' => false, 'message' => 'Marcá hasta '.self::MAX_SELECCION.' ONU por vez.'];
        }

        $aptos = $this->ids(null)->flip();
        $validos = $elegidos->filter(fn (int $id) => $aptos->has($id))->values();
        if ($validos->isEmpty()) {
            return ['ok' => false, 'message' => 'Las ONU marcadas no están aptas.'];
        }
        $yaMarcadas = Servicio::query()
            ->whereIn('servicio_id', $validos->all())
            ->where('punto_hotspot', true)
            ->pluck('servicio_id');
        $validos = $validos->reject(fn (int $id) => $yaMarcadas->contains($id))->values();
        if ($validos->isEmpty()) {
            return ['ok' => false, 'message' => 'Esas ONU ya están marcadas. No se vuelven a tocar.'];
        }

        Cache::put(self::CACHE_LOTE, $validos->all(), now()->addDay());
        $this->guardar([
            'estado' => 'corriendo',
            'total' => $validos->count(),
            'hechos' => 0,
            'ok' => 0,
            'fallos' => 0,
            'nodo' => 'Selección del panel',
            'ultimo' => 'Por empezar',
            'actualizado' => now()->toDateTimeString(),
            'resultados' => [],
        ]);
        $this->lanzar([PHP_BINARY, base_path('artisan'), 'hotspot:onu-ssid2', '--lote']);

        $aviso = $yaMarcadas->isNotEmpty() ? ' Se omiten las que ya estaban marcadas.' : '';

        return ['ok' => true, 'message' => 'Empezó la carga de '.$validos->count().' ONU, de a una. Si una no certifica o se corta el PPPoE, se frena.'.$aviso];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function iniciar(?int $nodoId): array
    {
        if ($this->enCurso()) {
            return ['ok' => false, 'message' => 'Ya hay una carga de ONU en curso. Esperá a que termine.'];
        }

        return ['ok' => false, 'message' => 'La carga es de a una, desde las ONU marcadas en el panel, hasta '.self::MAX_SELECCION.'.'];
    }

    public function ejecutarLote(): void
    {
        $ids = collect(Cache::get(self::CACHE_LOTE, []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->values();
        $this->ejecutar(null, null, $ids, 'Selección del panel');
    }

    public function ejecutar(?int $nodoId, ?int $limite = null, ?\Illuminate\Support\Collection $idsFijos = null, ?string $etiquetaAlcance = null): void
    {
        $ids = $idsFijos ?? $this->ids($nodoId);
        if ($idsFijos === null && $limite !== null && $limite > 0) {
            $ids = $ids->take($limite);
        }
        $nodo = $nodoId ? Nodo::query()->find($nodoId) : null;
        $estado = [
            'estado' => 'corriendo',
            'total' => $ids->count(),
            'hechos' => 0,
            'ok' => 0,
            'fallos' => 0,
            'nodo' => $etiquetaAlcance ?? ($nodo?->descripcion ?? 'Todos los nodos'),
            'ultimo' => '',
            'actualizado' => now()->toDateTimeString(),
            'resultados' => [],
        ];
        $this->guardar($estado);
        set_time_limit(0);
        $frenar = false;

        foreach ($ids as $servicioId) {
            $servicio = Servicio::query()->with(['cliente', 'pool.router'])->find($servicioId);
            $etiqueta = '#'.$servicioId;
            $mensaje = '';
            $bien = false;
            if (! $servicio) {
                $estado['fallos']++;
                $mensaje = 'ya no está';
                $estado['ultimo'] = $etiqueta.' '.$mensaje;
                $frenar = true;
            } elseif ($servicio->punto_hotspot) {
                $cliente = trim((string) ($servicio->cliente?->nombre ?? ''));
                $etiqueta = trim($cliente.' '.$etiqueta);
                $mensaje = 'Ya estaba marcada. No se volvió a tocar.';
                $bien = true;
                $estado['ultimo'] = $etiqueta.' '.$mensaje;
            } else {
                $cliente = trim((string) ($servicio->cliente?->nombre ?? ''));
                $etiqueta = trim($cliente.' '.$etiqueta);
                $antes = null;
                try {
                    $antes = $this->pppoeEnLinea($servicio);
                    $resultado = $this->huawei->configurarSegundoSsid($servicio, false);
                    set_time_limit(0);
                    $mensaje = (string) ($resultado['message'] ?? '');
                    if (empty($resultado['success'])) {
                        $bien = false;
                    } else {
                        $corte = null;
                        if ($antes === true) {
                            sleep(self::ESPERA_PPPOE);
                            $corte = self::cortePppoe($antes, $this->pppoeEnLinea($servicio));
                        }
                        if ($corte !== null) {
                            $bien = false;
                            $mensaje = $corte;
                        } else {
                            $this->huawei->marcarPuntoHotspot($servicio);
                            $bien = true;
                            $mensaje = trim($mensaje.' '.$this->notaPppoe($antes));
                        }
                    }
                } catch (Throwable $e) {
                    set_time_limit(0);
                    $bien = false;
                    $mensaje = $e->getMessage() !== '' ? $e->getMessage() : 'No se pudo consultar el PPPoE.';
                }
                if (! $bien && $antes === true && self::sePuedeSeguirSinFreno($mensaje)) {
                    try {
                        $corte = self::cortePppoe(true, $this->pppoeEnLinea($servicio));
                    } catch (Throwable) {
                        $corte = 'No se pudo volver a consultar el PPPoE. Se frenó el lote.';
                    }
                    if ($corte !== null) {
                        $mensaje = $corte;
                    }
                }
                if ($bien) {
                    $estado['ok']++;
                    $estado['ultimo'] = $etiqueta.' listo';
                } else {
                    $estado['fallos']++;
                    $estado['ultimo'] = $etiqueta.': '.($mensaje !== '' ? $mensaje : 'falló');
                    $frenar = ! self::sePuedeSeguirSinFreno($mensaje);
                }
            }
            $estado['resultados'][] = [
                'servicio_id' => $servicio ? (int) $servicio->servicio_id : (int) $servicioId,
                'cliente' => $etiqueta,
                'ok' => $bien,
                'mensaje' => $mensaje,
            ];
            $estado['hechos']++;
            $estado['actualizado'] = now()->toDateTimeString();
            $this->guardar($estado);
            if ($frenar) {
                break;
            }
        }

        $estado['estado'] = $frenar ? 'detenido' : 'listo';
        $estado['actualizado'] = now()->toDateTimeString();
        $this->guardar($estado);
    }

    /**
     * null si no hay usuario PPPoE para vigilar. true si la sesión está en /ppp/active.
     */
    protected function pppoeEnLinea(Servicio $servicio): ?bool
    {
        $usuario = trim((string) $servicio->usuario_pppoe);
        $router = $servicio->pool?->router;
        if ($usuario === '' || $router === null) {
            return null;
        }
        $consulta = $this->mikrotik->consultarClienteRed($router, '', $usuario);
        if (empty($consulta['success'])) {
            throw new RuntimeException((string) ($consulta['message'] ?? 'No se pudo consultar el PPPoE.'));
        }

        return (bool) ($consulta['online'] ?? false);
    }

    public static function cortePppoe(?bool $antes, ?bool $despues): ?string
    {
        if ($antes !== true) {
            return null;
        }
        if ($despues === true) {
            return null;
        }

        return 'El PPPoE estaba en línea y se cortó. Se frenó el lote.';
    }

    public static function esFalloDeLlegada(string $mensaje): bool
    {
        return (bool) preg_match('/cURL error (6|7|28|35)|timed out|Connection refused|No route to host|Could not resolve/i', $mensaje);
    }

    public static function sePuedeSeguirSinFreno(string $mensaje): bool
    {
        return self::esFalloDeLlegada($mensaje) || str_contains($mensaje, 'no creó la WAN bridge');
    }

    protected function notaPppoe(?bool $antes): string
    {
        if ($antes === null) {
            return 'Sin usuario PPPoE para vigilar.';
        }
        if ($antes === false) {
            return 'El PPPoE ya estaba desconectado.';
        }

        return 'El PPPoE sigue en línea.';
    }

    protected function tieneGps(Servicio $servicio): bool
    {
        $nap = $servicio->cajaNapPuertoActivo?->cajaNap;
        if ($nap && $nap->lat !== null && $nap->lon !== null) {
            return true;
        }
        $url = trim((string) ($servicio->cliente?->url_ubicacion ?? ''));
        if ($url === '') {
            return false;
        }
        $coords = MapsUrlHelper::extractLatLon($url);

        return $coords['lat'] !== null && $coords['lon'] !== null;
    }

    /**
     * @param  list<string>  $comando
     */
    protected function lanzar(array $comando): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $linea = 'start /B "" '.implode(' ', array_map('escapeshellarg', $comando));
            $proceso = proc_open($linea, [], $pipes, base_path());
            if (is_resource($proceso)) {
                proc_close($proceso);
            }

            return;
        }

        $log = storage_path('logs/hotspot-onu-ssid2.log');
        $linea = implode(' ', array_map('escapeshellarg', $comando));
        $cnf = config_path('huawei-openssl-legacy.cnf');
        $tls = is_file($cnf) ? 'OPENSSL_CONF='.escapeshellarg($cnf).' ' : '';
        $proceso = Process::fromShellCommandline(
            'nohup '.$tls.$linea.' >> '.escapeshellarg($log).' 2>&1 &',
            base_path()
        );
        $proceso->setOptions(['create_new_console' => true]);
        $proceso->disableOutput();
        $proceso->run();
    }

    /**
     * @param  array<string, mixed>  $estado
     */
    protected function guardar(array $estado): void
    {
        Cache::put(self::CACHE, $estado, now()->addDay());
    }

    /**
     * @return array{estado: string, total: int, hechos: int, ok: int, fallos: int, nodo: string, ultimo: string, actualizado: string}
     */
    protected function estadoVacio(): array
    {
        return [
            'estado' => 'ocioso',
            'total' => 0,
            'hechos' => 0,
            'ok' => 0,
            'fallos' => 0,
            'nodo' => '',
            'ultimo' => '',
            'actualizado' => '',
            'resultados' => [],
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, Servicio>
     */
    protected function serviciosFibra(?int $nodoId): \Illuminate\Support\Collection
    {
        $query = Servicio::query()
            ->with(['cliente', 'pool.router.nodo', 'plan.tipoTecnologia', 'cajaNapPuertoActivo.cajaNap'])
            ->where('estado', Servicio::ESTADO_ACTIVO);
        if ($nodoId) {
            $query->whereHas('pool.router', fn ($router) => $router->where('nodo_id', $nodoId));
        }

        return $query->orderBy('servicio_id')->get()
            ->filter(fn (Servicio $servicio) => HerramientasRedPayload::esFibra($servicio))
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    protected function fila(Servicio $servicio, ?string $motivo = null): array
    {
        $cliente = $servicio->cliente;
        $nombre = trim(((string) ($cliente->nombre ?? '')).' '.((string) ($cliente->apellido ?? '')));

        return [
            'servicio_id' => (int) $servicio->servicio_id,
            'cliente_id' => $servicio->cliente_id ? (int) $servicio->cliente_id : null,
            'cliente' => $nombre !== '' ? $nombre : 'Servicio #'.$servicio->servicio_id,
            'ip' => trim((string) $servicio->ip),
            'onu' => trim((string) $servicio->cpe_onu),
            'nodo' => (string) ($servicio->pool?->router?->nodo?->descripcion ?? ''),
            'marcada' => (bool) $servicio->punto_hotspot,
            'gps' => $this->tieneGps($servicio),
            'motivo' => $motivo,
        ];
    }
}
