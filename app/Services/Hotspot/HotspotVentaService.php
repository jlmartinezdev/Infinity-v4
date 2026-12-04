<?php

namespace App\Services\Hotspot;

use App\Models\Cliente;
use App\Models\HotspotPlan;
use App\Models\HotspotVenta;
use App\Models\Servicio;
use App\Models\ServicioHotspot;
use App\Models\TpagoPaymentLink;
use App\Services\HotspotCuotaResetService;
use App\Services\RadiusHotspotSyncService;
use App\Services\Tpago\TpagoPaymentLinkService;
use App\Support\HotspotSesionOrigen;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class HotspotVentaService
{
    public const PREFIJO_REFERENCIA = 'HS-';

    public function __construct(
        private readonly TpagoPaymentLinkService $tpago,
        private readonly RadiusHotspotSyncService $radius,
        private readonly HotspotVentaWhatsapp $avisos,
    ) {}

    public static function esLinkDeVenta(TpagoPaymentLink $link): bool
    {
        return str_starts_with((string) $link->reference_id, self::PREFIJO_REFERENCIA);
    }

    /**
     * @return Collection<int, HotspotPlan>
     */
    public function planesActivos(): Collection
    {
        return HotspotPlan::query()
            ->where('activo', true)
            ->orderBy('orden')
            ->orderBy('precio')
            ->orderBy('gigas')
            ->orderBy('hotspot_plan_id')
            ->get();
    }

    /**
     * @return array{token: string, checkout_url: string, monto: int, gigas: int, nombre: string, precio_texto: string, whatsapp: string, whatsapp_enviado: bool}
     */
    public function iniciar(HotspotPlan $plan, ?string $mac, string $whatsapp): array
    {
        if (! $plan->activo) {
            throw ValidationException::withMessages([
                'plan_id' => ['Ese plan no está a la venta.'],
            ]);
        }

        if (! $this->tpago->disponible()) {
            throw ValidationException::withMessages([
                'tpago' => ['El pago con TPago no está disponible.'],
            ]);
        }

        $telefono = $this->avisos->telefonoValido($whatsapp);
        if ($telefono === null) {
            throw ValidationException::withMessages([
                'whatsapp' => ['Escribí un celular de Paraguay, Argentina, Brasil o España.'],
            ]);
        }

        $mac = $this->macONull($mac);
        $reuso = $this->ventaReutilizable($plan, $mac);
        if ($reuso) {
            $enviado = $this->avisarLink($reuso, $telefono);

            return $this->payloadCompra($reuso, $plan, $enviado);
        }

        $venta = HotspotVenta::query()->create([
            'hotspot_plan_id' => $plan->getKey(),
            'token' => Str::random(40),
            'mac' => $mac,
            'whatsapp' => $telefono,
            'monto' => (int) $plan->precio,
            'gigas' => $plan->esIlimitado() ? null : (int) $plan->gigas,
            'vigencia_horas' => (int) $plan->vigencia_horas,
            'rate_limit' => $plan->rate_limit,
            'estado' => HotspotVenta::PENDIENTE,
        ]);

        try {
            $pago = $this->tpago->paraVentaHotspot($venta);
        } catch (Throwable $e) {
            $venta->estado = HotspotVenta::ERROR;
            $venta->save();
            throw $e;
        }

        $venta->tpago_payment_link_id = $pago['link']->id;
        $venta->checkout_url = $pago['checkout_url'];
        $venta->save();

        return $this->payloadCompra($venta, $plan, $this->avisarLink($venta, $telefono));
    }

    /**
     * El abonado compra un slot extra (gigas o ilimitado) por encima de los que da su plan.
     *
     * @return array{token: string, checkout_url: string, monto: int, gigas: int, nombre: string, precio_texto: string, slot_numero: int, ilimitado: bool}
     */
    public function iniciarParaCliente(Cliente $cliente, HotspotPlan $plan): array
    {
        if (! $plan->activo) {
            throw ValidationException::withMessages([
                'plan_id' => ['Ese plan no está a la venta.'],
            ]);
        }

        if (! $this->tpago->disponible()) {
            throw ValidationException::withMessages([
                'tpago' => ['El pago con TPago no está disponible.'],
            ]);
        }

        $reuso = $this->ventaReutilizableDeCliente($cliente, $plan, null);
        if ($reuso) {
            return $this->payloadCompra($reuso, $plan) + [
                'slot_numero' => (int) $reuso->slot_numero,
                'ilimitado' => $plan->esIlimitado(),
            ];
        }

        $slot = $this->primerSlotCompra($cliente);
        if ($slot === null) {
            throw ValidationException::withMessages([
                'slot_numero' => ['Ya tenés los 3 slots. No se puede agregar otro.'],
            ]);
        }

        if (ServicioHotspot::usernameDesdeDocumento($cliente, $slot) === null) {
            throw ValidationException::withMessages([
                'username' => ['El cliente no tiene documento para generar el usuario hotspot.'],
            ]);
        }

        $servicio = $cliente->servicios()
            ->where('estado', '!=', Servicio::ESTADO_CANCELADO)
            ->orderBy('servicio_id')
            ->first();
        if (! $servicio) {
            throw ValidationException::withMessages([
                'servicio_id' => ['No tenés un servicio activo para vincular el hotspot.'],
            ]);
        }

        $venta = HotspotVenta::query()->create([
            'hotspot_plan_id' => $plan->getKey(),
            'cliente_id' => $cliente->getKey(),
            'slot_numero' => $slot,
            'token' => Str::random(40),
            'monto' => (int) $plan->precio,
            'gigas' => $plan->esIlimitado() ? null : (int) $plan->gigas,
            'vigencia_horas' => (int) $plan->vigencia_horas,
            'rate_limit' => $plan->rate_limit,
            'estado' => HotspotVenta::PENDIENTE,
        ]);

        try {
            $pago = $this->tpago->paraVentaHotspot($venta);
        } catch (Throwable $e) {
            $venta->estado = HotspotVenta::ERROR;
            $venta->save();
            throw $e;
        }

        $venta->tpago_payment_link_id = $pago['link']->id;
        $venta->checkout_url = $pago['checkout_url'];
        $venta->save();

        return $this->payloadCompra($venta, $plan) + [
            'slot_numero' => $slot,
            'ilimitado' => $plan->esIlimitado(),
        ];
    }

    /**
     * Recarga un slot que ya gastó sus gigas. El usuario no cambia. El plan es uno de los que están a la venta.
     *
     * @return array{token: string, checkout_url: string, monto: int, gigas: int, nombre: string, precio_texto: string, slot_numero: int, ilimitado: bool}
     */
    public function iniciarRenovacion(Cliente $cliente, ServicioHotspot $slot, HotspotPlan $plan, int $bytesUsados): array
    {
        if ((int) $slot->cliente_id !== (int) $cliente->getKey()) {
            throw ValidationException::withMessages([
                'slot' => ['Slot no encontrado.'],
            ]);
        }

        if (! $slot->puedeRenovar($bytesUsados)) {
            throw ValidationException::withMessages([
                'slot' => ['Este slot todavía tiene gigas. Se renueva cuando se acaba la cuota.'],
            ]);
        }

        if (! $plan->activo) {
            throw ValidationException::withMessages([
                'plan_id' => ['Ese plan no está a la venta.'],
            ]);
        }

        if (! $this->tpago->disponible()) {
            throw ValidationException::withMessages([
                'tpago' => ['El pago con TPago no está disponible.'],
            ]);
        }

        $reuso = $this->ventaReutilizableDeCliente($cliente, $plan, (int) $slot->slot_numero);
        if ($reuso) {
            return $this->payloadCompra($reuso, $plan) + [
                'slot_numero' => (int) $reuso->slot_numero,
                'ilimitado' => $plan->esIlimitado(),
            ];
        }

        $venta = HotspotVenta::query()->create([
            'hotspot_plan_id' => $plan->getKey(),
            'cliente_id' => $cliente->getKey(),
            'slot_numero' => (int) $slot->slot_numero,
            'token' => Str::random(40),
            'monto' => (int) $plan->precio,
            'gigas' => $plan->esIlimitado() ? null : (int) $plan->gigas,
            'vigencia_horas' => (int) $plan->vigencia_horas,
            'rate_limit' => $plan->rate_limit,
            'estado' => HotspotVenta::PENDIENTE,
        ]);

        try {
            $pago = $this->tpago->paraVentaHotspot($venta);
        } catch (Throwable $e) {
            $venta->estado = HotspotVenta::ERROR;
            $venta->save();
            throw $e;
        }

        $venta->tpago_payment_link_id = $pago['link']->id;
        $venta->checkout_url = $pago['checkout_url'];
        $venta->save();

        return $this->payloadCompra($venta, $plan) + [
            'slot_numero' => (int) $slot->slot_numero,
            'ilimitado' => $plan->esIlimitado(),
        ];
    }

    public function confirmarPago(TpagoPaymentLink $link): void
    {
        $venta = HotspotVenta::query()
            ->where('tpago_payment_link_id', $link->id)
            ->first();

        if (! $venta && preg_match('/^HS-(\d+)-/', (string) $link->reference_id, $m)) {
            $venta = HotspotVenta::query()->find((int) $m[1]);
            if ($venta && ! $venta->tpago_payment_link_id) {
                $venta->tpago_payment_link_id = $link->id;
            }
        }

        if (! $venta) {
            Log::error('[Hotspot venta] pago TPago sin venta local', [
                'link_id' => $link->id,
                'reference_id' => $link->reference_id,
            ]);

            return;
        }

        if ($venta->cliente_id) {
            $this->abrirSlotComprado($venta);

            return;
        }

        if (! $venta->estaPagada()) {
            $venta->username = $venta->username ?: $this->nuevoUsuario();
            $venta->password = $venta->password ?: ServicioHotspot::generarPassword();
            $venta->estado = HotspotVenta::PAGADO;
            $venta->pagado_at = $venta->pagado_at ?? now();
            if (! $venta->vence_at && (int) $venta->vigencia_horas > 0) {
                $venta->vence_at = now()->addHours((int) $venta->vigencia_horas);
            }
            $venta->save();
        }

        $this->publicar($venta);
        $this->avisarAcceso($venta);
    }

    public function marcarRechazada(TpagoPaymentLink $link): void
    {
        if (! self::esLinkDeVenta($link)) {
            return;
        }

        HotspotVenta::query()
            ->where('tpago_payment_link_id', $link->id)
            ->where('estado', HotspotVenta::PENDIENTE)
            ->update(['estado' => HotspotVenta::RECHAZADO]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function estadoPublico(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $venta = HotspotVenta::query()->where('token', $token)->first();
        if (! $venta) {
            return null;
        }

        if ($venta->estaPagada() && ! $venta->radius_ok) {
            if ($venta->cliente_id) {
                $this->abrirSlotComprado($venta);
            } else {
                $this->publicar($venta);
            }
            $venta->refresh();
        }

        $this->avisarAcceso($venta);

        return $this->aPublico($venta);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function catalogoPublico(): array
    {
        return $this->planesActivos()->map(fn (HotspotPlan $plan) => [
            'id' => (int) $plan->getKey(),
            'nombre' => (string) $plan->nombre,
            'gigas' => $plan->esIlimitado() ? null : (int) $plan->gigas,
            'ilimitado' => $plan->esIlimitado(),
            'precio' => (int) $plan->precio,
            'precio_texto' => $plan->precioTexto(),
            'vigencia' => $plan->vigenciaTexto(),
            'mejor_precio' => (bool) $plan->mejor_gb,
        ])->all();
    }

    private function publicar(HotspotVenta $venta): void
    {
        if (! $venta->estaPagada()) {
            return;
        }

        $result = $this->radius->publicarVoucher(
            (string) $venta->username,
            (string) $venta->password,
            (int) $venta->gigas,
            $venta->rate_limit ? (string) $venta->rate_limit : null,
            $venta->vence_at
        );

        $ok = ($result['success'] ?? false) && empty($result['skipped']);
        if ($ok !== (bool) $venta->radius_ok) {
            $venta->radius_ok = $ok;
            $venta->save();
        }

        if (! ($result['success'] ?? false)) {
            Log::warning('[Hotspot venta] no se publicó el usuario en RADIUS', [
                'venta_id' => $venta->id,
                'username' => $venta->username,
                'error' => $result['error'] ?? null,
            ]);
        }
    }

    private function nuevoUsuario(): string
    {
        for ($i = 0; $i < 8; $i++) {
            $username = '9'.str_pad((string) random_int(0, 999_999_999), 9, '0', STR_PAD_LEFT);
            $ocupado = HotspotVenta::query()->where('username', $username)->exists()
                || ServicioHotspot::query()->where('username', $username)->exists();
            if (! $ocupado) {
                return $username;
            }
        }

        throw new \RuntimeException('No se pudo generar un usuario de hotspot.');
    }

    private function macONull(?string $mac): ?string
    {
        $mac = trim((string) $mac);
        if ($mac === '' || ! HotspotSesionOrigen::esMac($mac)) {
            return null;
        }

        return HotspotSesionOrigen::macNormalizada($mac);
    }

    private function abrirSlotComprado(HotspotVenta $venta): void
    {
        $venta->loadMissing('cliente');
        $cliente = $venta->cliente;
        $slotNumero = (int) $venta->slot_numero;
        $username = $cliente ? ServicioHotspot::usernameDesdeDocumento($cliente, $slotNumero) : null;
        if (! $cliente || $username === null || $slotNumero < 1) {
            Log::error('[Hotspot venta] el pago no pudo abrir el slot', [
                'venta_id' => $venta->id,
                'cliente_id' => $venta->cliente_id,
                'slot_numero' => $venta->slot_numero,
            ]);

            return;
        }

        $slot = ServicioHotspot::query()->where('hotspot_venta_id', $venta->id)->first()
            ?? ServicioHotspot::query()
                ->where('cliente_id', $cliente->getKey())
                ->where('slot_numero', $slotNumero)
                ->first();

        if (! $venta->estaPagada()) {
            $venta->username = $slot?->username ?: $username;
            $venta->password = $slot?->password ?: ($venta->password ?: ServicioHotspot::generarPassword());
            $venta->estado = HotspotVenta::PAGADO;
            $venta->pagado_at = $venta->pagado_at ?? now();
            if (! $venta->vence_at && (int) $venta->vigencia_horas > 0) {
                $venta->vence_at = now()->addHours((int) $venta->vigencia_horas);
            }
            $venta->save();
        }

        if (! $slot) {
            $servicio = $cliente->servicios()
                ->where('estado', '!=', Servicio::ESTADO_CANCELADO)
                ->orderBy('servicio_id')
                ->first();
            $slot = ServicioHotspot::query()->create([
                'cliente_id' => $cliente->getKey(),
                'servicio_id' => $servicio?->servicio_id,
                'slot_numero' => $slotNumero,
                'username' => (string) $venta->username,
                'password' => (string) $venta->password,
                'comment' => trim($cliente->nombre.' '.$cliente->apellido),
                'hotspot_venta_id' => $venta->id,
                'gigas' => $venta->gigas,
                'vence_at' => $venta->vence_at,
            ]);
        } else {
            $slot->hotspot_venta_id = $venta->id;
            $slot->gigas = $venta->gigas;
            $slot->vence_at = $venta->vence_at;
            $slot->save();
        }

        app(HotspotCuotaResetService::class)->cortarUsuario((string) $slot->username);

        $result = $this->radius->sync($slot, false);
        $ok = (bool) ($result['success'] ?? false);
        if ($ok !== (bool) $venta->radius_ok) {
            $venta->radius_ok = $ok;
            $venta->save();
        }
    }

    /**
     * @return list<int>
     */
    public function slotsCompraLibres(Cliente $cliente): array
    {
        $ocupados = $cliente->servicioHotspots()->pluck('slot_numero')->map(fn ($n) => (int) $n)->all();
        $reservados = HotspotVenta::query()
            ->where('cliente_id', $cliente->getKey())
            ->where('estado', HotspotVenta::PENDIENTE)
            ->whereNotNull('slot_numero')
            ->where('created_at', '>=', now()->subMinutes(20))
            ->pluck('slot_numero')
            ->map(fn ($n) => (int) $n)
            ->all();

        return ServicioHotspot::slotsCompraDe(array_merge($ocupados, $reservados), $cliente->slotsHotspotPermitidos());
    }

    private function primerSlotCompra(Cliente $cliente): ?int
    {
        return $this->slotsCompraLibres($cliente)[0] ?? null;
    }

    private function ventaReutilizableDeCliente(Cliente $cliente, HotspotPlan $plan, ?int $slotNumero): ?HotspotVenta
    {
        return HotspotVenta::query()
            ->where('cliente_id', $cliente->getKey())
            ->where('hotspot_plan_id', $plan->getKey())
            ->where('estado', HotspotVenta::PENDIENTE)
            ->where('monto', (int) $plan->precio)
            ->when($slotNumero !== null, fn ($q) => $q->where('slot_numero', $slotNumero))
            ->when($slotNumero === null, function ($q) use ($cliente) {
                $existentes = $cliente->servicioHotspots()->pluck('slot_numero');
                if ($existentes->isNotEmpty()) {
                    $q->whereNotIn('slot_numero', $existentes->all());
                }
            })
            ->whereNotNull('checkout_url')
            ->whereNotNull('slot_numero')
            ->where('created_at', '>=', now()->subMinutes(20))
            ->orderByDesc('id')
            ->first();
    }

    private function ventaReutilizable(HotspotPlan $plan, ?string $mac): ?HotspotVenta
    {
        if ($mac === null) {
            return null;
        }

        return HotspotVenta::query()
            ->where('hotspot_plan_id', $plan->getKey())
            ->where('mac', $mac)
            ->where('estado', HotspotVenta::PENDIENTE)
            ->where('monto', (int) $plan->precio)
            ->where('gigas', $plan->esIlimitado() ? null : (int) $plan->gigas)
            ->whereNotNull('checkout_url')
            ->where('created_at', '>=', now()->subMinutes(20))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array{token: string, checkout_url: string, monto: int, gigas: int, nombre: string, precio_texto: string, whatsapp?: string, whatsapp_enviado?: bool}
     */
    private function payloadCompra(HotspotVenta $venta, HotspotPlan $plan, bool $whatsappEnviado = false): array
    {
        $payload = [
            'token' => (string) $venta->token,
            'checkout_url' => (string) $venta->checkout_url,
            'monto' => (int) $venta->monto,
            'gigas' => (int) $venta->gigas,
            'nombre' => (string) $plan->nombre,
            'precio_texto' => $plan->precioTexto(),
        ];

        $telefono = trim((string) $venta->whatsapp);
        if ($telefono !== '') {
            $payload['whatsapp'] = $this->avisos->formatoLocal($telefono);
            $payload['whatsapp_enviado'] = $whatsappEnviado;
        }

        return $payload;
    }

    private function avisarLink(HotspotVenta $venta, string $telefono): bool
    {
        $cambio = (string) $venta->whatsapp !== $telefono;
        $reciente = ! $cambio
            && $venta->whatsapp_link_at
            && $venta->whatsapp_link_at->gt(now()->subSeconds(45));
        $venta->whatsapp = $telefono;
        if ($reciente) {
            $venta->save();

            return true;
        }

        $venta->save();
        if (! $this->avisos->enviarLink($venta)) {
            return false;
        }

        $venta->whatsapp_link_at = now();
        $venta->save();

        return true;
    }

    private function avisarAcceso(HotspotVenta $venta): void
    {
        if (trim((string) $venta->whatsapp) === '' || ! $venta->estaPagada() || $venta->whatsapp_acceso_at) {
            return;
        }
        if ($venta->whatsapp_acceso_intento_at && $venta->whatsapp_acceso_intento_at->gt(now()->subMinutes(2))) {
            return;
        }

        $venta->whatsapp_acceso_intento_at = now();
        $venta->save();
        if (! $this->avisos->enviarAcceso($venta)) {
            return;
        }

        $venta->whatsapp_acceso_at = now();
        $venta->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function aPublico(HotspotVenta $venta): array
    {
        $base = [
            'estado' => (string) $venta->estado,
            'gigas' => (int) $venta->gigas,
            'monto' => (int) $venta->monto,
            'checkout_url' => $venta->estado === HotspotVenta::PENDIENTE ? $venta->checkout_url : null,
        ];

        if (! $venta->estaPagada()) {
            return $base;
        }

        $username = (string) $venta->username;
        $bytes = $this->radius->bytesUsadosPorUsuarios([$username])[$username] ?? 0;
        $base['username'] = $username;
        $base['password'] = (string) $venta->password;
        $base['vence_at'] = $venta->vence_at?->toIso8601String();
        $base['consumo'] = RadiusHotspotSyncService::consumoPublico($bytes, $venta->gigas);

        return $base;
    }
}
