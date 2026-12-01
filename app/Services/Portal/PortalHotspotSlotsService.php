<?php

namespace App\Services\Portal;

use App\Models\Cliente;
use App\Models\HotspotPlan;
use App\Models\Servicio;
use App\Models\ServicioHotspot;
use App\Services\Hotspot\HotspotVentaService;
use App\Services\RadiusHotspotSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Slots hotspot (máx. 3) gestionables desde la app del cliente.
 * La sync RADIUS corre vía ServicioHotspotObserver.
 */
class PortalHotspotSlotsService
{
    public function __construct(
        private readonly PortalFeatureFlagsService $flags,
    ) {}

    public function flagHabilitado(): bool
    {
        foreach ($this->flags->flags() as $flag) {
            if (($flag['key'] ?? '') === 'hotspot_slots') {
                return ($flag['state'] ?? '') === 'enabled';
            }
        }

        return false;
    }

    /**
     * @return array{
     *   max: int,
     *   ocupados: int,
     *   slots_libres: list<int>,
     *   slots: list<array<string, mixed>>,
     *   servicios: list<array{servicio_id: int, label: string}>
     * }
     */
    public function listar(Cliente $cliente): array
    {
        $this->assertFlag();

        $slots = $cliente->servicioHotspots()
            ->with(['servicio.plan', 'hotspotPerfil'])
            ->orderBy('slot_numero')
            ->get();

        $ocupados = $slots->pluck('slot_numero')->map(fn ($n) => (int) $n)->all();
        $plan = $cliente->planHotspot();
        $libres = ServicioHotspot::slotsLibresDe($ocupados, $plan['slots']);
        $consumos = app(RadiusHotspotSyncService::class)->bytesUsadosPorUsuarios(
            $slots->pluck('username')->all()
        );

        return [
            'max' => $plan['slots'],
            'max_absoluto' => ServicioHotspot::MAX_POR_CLIENTE,
            'plan_nivel' => $plan['nivel'] !== '' ? $plan['nivel'] : null,
            'ocupados' => count($ocupados),
            'slots_libres' => $libres,
            'slots' => $slots->map(fn (ServicioHotspot $s) => $this->slotPayload(
                $s,
                false,
                $plan['slots'],
                $consumos[(string) $s->username] ?? 0
            ))->values()->all(),
            'servicios' => $this->serviciosDisponibles($cliente),
            'compra' => $this->compraDisponible($cliente, $plan['slots']),
        ];
    }

    /**
     * @param  array{servicio_id?: int|null, slot_numero?: int|null, password?: string|null}  $input
     * @return array<string, mixed>
     */
    public function crear(Cliente $cliente, array $input): array
    {
        $this->assertFlag();

        $permitidos = $cliente->slotsHotspotPermitidos();
        $ocupados = $cliente->servicioHotspots()->pluck('slot_numero')->map(fn ($n) => (int) $n)->all();
        $libres = ServicioHotspot::slotsLibresDe($ocupados, $permitidos);
        if ($libres === []) {
            throw ValidationException::withMessages([
                'slot_numero' => ['Tu plan permite '.$permitidos.' '.($permitidos === 1 ? 'usuario' : 'usuarios').' hotspot y ya están en uso.'],
            ]);
        }

        $slotNumero = isset($input['slot_numero']) ? (int) $input['slot_numero'] : (int) $libres[0];
        if (! in_array($slotNumero, $libres, true)) {
            throw ValidationException::withMessages([
                'slot_numero' => ['Ese slot ya está ocupado o tu plan no lo incluye (1–'.$permitidos.').'],
            ]);
        }

        $servicioId = isset($input['servicio_id']) ? (int) $input['servicio_id'] : 0;
        $servicio = $this->resolverServicio($cliente, $servicioId > 0 ? $servicioId : null);

        $password = isset($input['password']) && $input['password'] !== null && $input['password'] !== ''
            ? (string) $input['password']
            : ServicioHotspot::generarPassword();

        if (! preg_match('/^\d{'.ServicioHotspot::PIN_DIGITOS.'}$/', $password)) {
            throw ValidationException::withMessages([
                'password' => [ServicioHotspot::mensajePin()],
            ]);
        }

        $username = ServicioHotspot::usernameDesdeDocumento($cliente, $slotNumero);
        if ($username === null) {
            throw ValidationException::withMessages([
                'username' => ['El cliente no tiene documento para generar el usuario hotspot.'],
            ]);
        }

        if (ServicioHotspot::where('username', $username)->exists()) {
            throw ValidationException::withMessages([
                'username' => ['Ya existe un usuario hotspot con ese documento.'],
            ]);
        }

        $row = DB::transaction(function () use ($cliente, $servicio, $slotNumero, $username, $password) {
            return ServicioHotspot::create([
                'cliente_id' => $cliente->cliente_id,
                'servicio_id' => $servicio->servicio_id,
                'slot_numero' => $slotNumero,
                'username' => $username,
                'password' => $password,
                'hotspot_perfil_id' => null,
                'router_id' => null,
                'comment' => trim($cliente->nombre.' '.$cliente->apellido),
            ]);
        });

        $row->load(['servicio.plan', 'hotspotPerfil']);

        return $this->slotPayload($row, true);
    }

    /**
     * Abre el pago de un slot extra. El slot aparece cuando TPago confirma.
     *
     * @return array<string, mixed>
     */
    public function comprar(Cliente $cliente, int $planId): array
    {
        $this->assertFlag();

        $plan = HotspotPlan::query()->where('activo', true)->find($planId);
        if (! $plan) {
            throw ValidationException::withMessages([
                'plan_id' => ['Ese plan no está a la venta.'],
            ]);
        }

        return app(HotspotVentaService::class)->iniciarParaCliente($cliente, $plan);
    }

    /**
     * Renueva un slot que ya gastó los gigas, con cualquier plan que esté a la venta.
     *
     * @return array<string, mixed>
     */
    public function renovar(Cliente $cliente, ServicioHotspot $slot, int $planId): array
    {
        $this->assertFlag();
        $this->assertOwnership($cliente, $slot);

        $plan = HotspotPlan::query()->where('activo', true)->find($planId);
        if (! $plan) {
            throw ValidationException::withMessages([
                'plan_id' => ['Ese plan no está a la venta.'],
            ]);
        }

        $user = (string) $slot->username;
        $bytes = app(RadiusHotspotSyncService::class)->bytesUsadosPorUsuarios([$user])[$user] ?? 0;

        return app(HotspotVentaService::class)->iniciarRenovacion($cliente, $slot, $plan, $bytes);
    }

    /**
     * @param  array{password?: string|null}  $input
     * @return array<string, mixed>
     */
    public function actualizarPassword(Cliente $cliente, ServicioHotspot $slot, array $input): array
    {
        $this->assertFlag();
        $this->assertOwnership($cliente, $slot);

        $password = isset($input['password']) ? (string) $input['password'] : '';
        if (! preg_match('/^\d{'.ServicioHotspot::PIN_DIGITOS.'}$/', $password)) {
            throw ValidationException::withMessages([
                'password' => [ServicioHotspot::mensajePin()],
            ]);
        }

        $slot->password = $password;
        $slot->save();
        $slot->load(['servicio.plan', 'hotspotPerfil']);

        return $this->slotPayload($slot, true);
    }

    public function eliminar(Cliente $cliente, ServicioHotspot $slot): void
    {
        $this->assertFlag();
        $this->assertOwnership($cliente, $slot);
        $slot->delete();
    }

    /**
     * @return array{puede: bool, slots_libres: list<int>, planes: list<array<string, mixed>>}
     */
    private function compraDisponible(Cliente $cliente, int $delPlan): array
    {
        $libres = app(HotspotVentaService::class)->slotsCompraLibres($cliente);
        if ($delPlan >= ServicioHotspot::MAX_POR_CLIENTE) {
            $libres = [];
        }

        return [
            'puede' => $libres !== [],
            'slots_libres' => $libres,
            'planes' => app(HotspotVentaService::class)->catalogoPublico(),
        ];
    }

    private function assertFlag(): void
    {
        if (! $this->flagHabilitado()) {
            throw ValidationException::withMessages([
                'hotspot' => ['La gestión de hotspot desde la app no está disponible.'],
            ]);
        }
    }

    private function assertOwnership(Cliente $cliente, ServicioHotspot $slot): void
    {
        if ((int) $slot->cliente_id !== (int) $cliente->cliente_id) {
            throw ValidationException::withMessages([
                'slot' => ['Slot no encontrado.'],
            ]);
        }
    }

    private function resolverServicio(Cliente $cliente, ?int $servicioId): Servicio
    {
        $q = Servicio::query()->where('cliente_id', $cliente->cliente_id);
        if ($servicioId) {
            $servicio = (clone $q)->where('servicio_id', $servicioId)->first();
            if (! $servicio) {
                throw ValidationException::withMessages([
                    'servicio_id' => ['El servicio no pertenece a tu cuenta.'],
                ]);
            }

            return $servicio;
        }

        $servicio = (clone $q)->orderBy('servicio_id')->first();
        if (! $servicio) {
            throw ValidationException::withMessages([
                'servicio_id' => ['No tenés un servicio activo para vincular el hotspot.'],
            ]);
        }

        return $servicio;
    }

    /**
     * @return list<array{servicio_id: int, label: string}>
     */
    private function serviciosDisponibles(Cliente $cliente): array
    {
        return $cliente->servicios()
            ->with('plan')
            ->orderBy('servicio_id')
            ->get()
            ->map(function (Servicio $s) {
                $plan = $s->plan?->nombre ?? $s->plan?->descripcion ?? 'Servicio';

                return [
                    'servicio_id' => (int) $s->servicio_id,
                    'label' => trim('#'.$s->servicio_id.' · '.$plan),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function slotPayload(ServicioHotspot $s, bool $incluirPassword = false, ?int $permitidos = null, ?int $bytesUsados = null): array
    {
        if ($bytesUsados === null) {
            $user = (string) $s->username;
            $bytesUsados = app(RadiusHotspotSyncService::class)->bytesUsadosPorUsuarios([$user])[$user] ?? 0;
        }

        $payload = [
            'id' => (int) $s->getKey(),
            'slot_numero' => (int) $s->slot_numero,
            // Ocupa un slot que el plan actual no incluye: no puede entrar al hotspot.
            'fuera_del_plan' => $s->fueraDelPlan($permitidos),
            'username' => (string) $s->username,
            'password_masked' => ServicioHotspot::pinOculto($s->password),
            'servicio_id' => $s->servicio_id ? (int) $s->servicio_id : null,
            'servicio_label' => $s->servicio
                ? trim('#'.$s->servicio_id.' · '.($s->servicio->plan?->nombre ?? $s->servicio->plan?->descripcion ?? 'Servicio'))
                : null,
            'perfil' => $s->hotspotPerfil?->nombre,
            'last_synced' => optional($s->last_synced)?->toIso8601String(),
            'comment' => $s->comment,
            'comprado' => $s->esCompra(),
            'gigas' => $s->esCompra() ? ($s->gigas === null || (int) $s->gigas <= 0 ? null : (int) $s->gigas) : null,
            'ilimitado' => $s->esCompra() && (int) $s->gigas <= 0,
            'vence_at' => $s->esCompra() ? $s->vence_at?->toIso8601String() : null,
            'vencido' => $s->compraVencida(),
            'puede_renovar' => $s->puedeRenovar($bytesUsados),
            'consumo' => RadiusHotspotSyncService::consumoPublico(
                $bytesUsados,
                $s->esCompra() ? $s->gigas : $s->hotspotPerfil?->cuota_gb
            ),
        ];

        if ($incluirPassword) {
            $payload['password'] = (string) $s->password;
        }

        return $payload;
    }
}
