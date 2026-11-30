<?php

namespace App\Services\Hotspot;

use App\Models\Nodo;
use App\Models\Servicio;
use App\Services\Huawei\HuaweiOnuService;
use App\Support\CpeInventario;
use App\Support\HerramientasRedPayload;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

class HotspotOnuMasivoService
{
    public const CACHE = 'hotspot-onu-ssid2';

    public function __construct(private readonly HuaweiOnuService $huawei) {}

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
     * @return array{ok: bool, message: string}
     */
    public function iniciar(?int $nodoId): array
    {
        if ($this->enCurso()) {
            return ['ok' => false, 'message' => 'Ya hay una carga de ONU en curso. Esperá a que termine.'];
        }

        $nodo = $nodoId ? Nodo::query()->find($nodoId) : null;
        if ($nodoId && ! $nodo) {
            return ['ok' => false, 'message' => 'Ese nodo no existe.'];
        }

        $total = $this->contar($nodoId);
        if ($total === 0) {
            return ['ok' => false, 'message' => 'No hay ONU Huawei activas con IP en ese alcance.'];
        }

        $this->guardar([
            'estado' => 'corriendo',
            'total' => $total,
            'hechos' => 0,
            'ok' => 0,
            'fallos' => 0,
            'nodo' => $nodo?->descripcion ?? 'Todos los nodos',
            'ultimo' => 'Por empezar',
            'actualizado' => now()->toDateTimeString(),
        ]);

        $comando = [PHP_BINARY, base_path('artisan'), 'hotspot:onu-ssid2'];
        if ($nodoId) {
            $comando[] = '--nodo='.$nodoId;
        }
        $this->lanzar($comando);

        return ['ok' => true, 'message' => 'Empezó la carga de '.$total.' ONU. El segundo SSID queda en InterPlus Wi-Fi Zone, VLAN 198.'];
    }

    public function ejecutar(?int $nodoId, ?int $limite = null): void
    {
        $ids = $this->ids($nodoId);
        if ($limite !== null && $limite > 0) {
            $ids = $ids->take($limite);
        }
        $nodo = $nodoId ? Nodo::query()->find($nodoId) : null;
        $estado = [
            'estado' => 'corriendo',
            'total' => $ids->count(),
            'hechos' => 0,
            'ok' => 0,
            'fallos' => 0,
            'nodo' => $nodo?->descripcion ?? 'Todos los nodos',
            'ultimo' => '',
            'actualizado' => now()->toDateTimeString(),
        ];
        $this->guardar($estado);

        foreach ($ids as $servicioId) {
            $servicio = Servicio::query()->find($servicioId);
            $etiqueta = '#'.$servicioId;
            if (! $servicio) {
                $estado['fallos']++;
                $estado['ultimo'] = $etiqueta.' ya no está';
            } else {
                $resultado = $this->huawei->configurarSegundoSsid($servicio);
                $cliente = trim((string) ($servicio->cliente?->nombre ?? ''));
                $etiqueta = trim($cliente.' '.$etiqueta);
                if (! empty($resultado['success'])) {
                    $estado['ok']++;
                    $estado['ultimo'] = $etiqueta.' listo';
                } else {
                    $estado['fallos']++;
                    $estado['ultimo'] = $etiqueta.': '.($resultado['message'] ?? 'falló');
                }
            }
            $estado['hechos']++;
            $estado['actualizado'] = now()->toDateTimeString();
            $this->guardar($estado);
        }

        $estado['estado'] = 'listo';
        $estado['actualizado'] = now()->toDateTimeString();
        $this->guardar($estado);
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

        $proceso = new Process($comando, base_path());
        $proceso->setTimeout(null);
        $proceso->disableOutput();
        $proceso->start();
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
        ];
    }
}
