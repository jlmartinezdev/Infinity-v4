<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HotspotPlan;
use App\Models\Router;
use App\Services\Hotspot\CompraTrialAgotadoException;
use App\Services\Hotspot\HotspotCompraTrialService;
use App\Services\Hotspot\HotspotVentaService;
use InvalidArgumentException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class HotspotVentaController extends Controller
{
    public function planes(HotspotVentaService $ventas): JsonResponse
    {
        return $this->json(['planes' => $ventas->catalogoPublico()]);
    }

    public function comprar(Request $request, HotspotVentaService $ventas): JsonResponse
    {
        try {
            $datos = $request->validate([
                'plan_id' => ['required', 'integer'],
                'mac' => ['nullable', 'string', 'max:32'],
                'whatsapp' => ['required', 'string', 'max:24'],
            ], [
                'whatsapp.required' => 'Escribí el WhatsApp donde querés recibir el link y el acceso.',
            ]);

            $plan = HotspotPlan::query()->where('activo', true)->find($datos['plan_id']);
            if (! $plan) {
                throw ValidationException::withMessages([
                    'plan_id' => ['Ese plan no está a la venta.'],
                ]);
            }

            $compra = $ventas->iniciar($plan, $datos['mac'] ?? null, (string) $datos['whatsapp']);
        } catch (ValidationException $e) {
            $mensaje = collect($e->errors())->flatten()->first() ?: 'Revisá el plan elegido.';

            return $this->json(['mensaje' => $mensaje], 422);
        } catch (Throwable $e) {
            Log::warning('[Hotspot venta] no se pudo abrir el pago', ['error' => $e->getMessage()]);

            return $this->json([
                'mensaje' => 'No se pudo abrir el pago. Intentá de nuevo en un momento.',
            ], 502);
        }

        return $this->json($compra);
    }

    public function accesoCompra(Request $request, HotspotCompraTrialService $trial): JsonResponse
    {
        try {
            $datos = $request->validate([
                'mac' => ['required', 'string', 'max:32'],
                'router' => ['required', 'string', 'max:64'],
            ], [
                'mac.required' => 'No se pudo leer el celular.',
                'router.required' => 'No se identificó el hotspot.',
            ]);

            $router = Router::query()
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($datos['router'])])
                ->first();
            if (! $router) {
                return $this->json(['mensaje' => 'Ese hotspot no está en el sistema.'], 422);
            }

            return $this->json($trial->abrir($router, $datos['mac']));
        } catch (ValidationException $e) {
            $mensaje = collect($e->errors())->flatten()->first() ?: 'Faltan los datos del celular.';

            return $this->json(['mensaje' => $mensaje], 422);
        } catch (InvalidArgumentException $e) {
            return $this->json(['mensaje' => 'La MAC no es válida.'], 422);
        } catch (CompraTrialAgotadoException $e) {
            return $this->json(['mensaje' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::warning('[Hotspot venta] no se pudo abrir el trial de compra', ['error' => $e->getMessage()]);

            return $this->json([
                'mensaje' => 'No se pudo activar el internet para la compra. Intentá de nuevo.',
            ], 502);
        }
    }

    public function estado(string $token, HotspotVentaService $ventas): JsonResponse
    {
        $estado = $ventas->estadoPublico($token);
        if ($estado === null) {
            return $this->json(['mensaje' => 'No está esa compra.'], 404);
        }

        return $this->json($estado);
    }

    public function opciones(): JsonResponse
    {
        return $this->json(null, 204);
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        $respuesta = response()->json($data, $status);

        return $respuesta
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Content-Type, Accept')
            ->header('Cache-Control', 'no-store');
    }
}
