<?php

namespace App\Services\Hotspot;

use App\Models\HotspotVenta;
use App\Services\WhatsApp\PlantillaHotspotAcceso;
use App\Services\WhatsApp\PlantillaHotspotPago;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Support\Facades\Log;
use Throwable;

class HotspotVentaWhatsapp
{
    public function __construct(
        private readonly WhatsAppService $whatsapp,
    ) {}

    public function telefonoValido(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        $country = $this->codigoPais($digits);
        if ($country === null) {
            return null;
        }

        $telefono = $this->completarPais($this->whatsapp->normalizePhone($raw, $country), $country);
        if ($telefono === null || preg_match($this->patron($country), $telefono) !== 1) {
            return null;
        }

        return $telefono;
    }

    public function formatoLocal(string $telefono): string
    {
        if (preg_match('/^595(9\d{8})$/', $telefono, $m) === 1) {
            return '0'.$m[1];
        }
        if (preg_match('/^549(\d{10})$/', $telefono, $m) === 1) {
            return '+54 9 '.$m[1];
        }
        if (preg_match('/^55(\d{2})(9\d{8})$/', $telefono, $m) === 1) {
            return '+55 '.$m[1].' '.$m[2];
        }
        if (preg_match('/^34([67]\d{8})$/', $telefono, $m) === 1) {
            return '+34 '.$m[1];
        }

        return '+'.$telefono;
    }

    private function codigoPais(string $digits): ?string
    {
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '595') || preg_match('/^0?9\d{8}$/', $digits) === 1) {
            return '595';
        }
        if (str_starts_with($digits, '54')) {
            return '54';
        }
        if (str_starts_with($digits, '55') || preg_match('/^0?\d{2}9\d{8}$/', $digits) === 1) {
            return '55';
        }
        if (str_starts_with($digits, '34') || preg_match('/^0?[67]\d{8}$/', $digits) === 1) {
            return '34';
        }

        return null;
    }

    private function completarPais(?string $telefono, string $country): ?string
    {
        if ($telefono === null) {
            return null;
        }
        if ($country === '55' && ! str_starts_with($telefono, '55') && preg_match('/^0?(\d{2}9\d{8})$/', $telefono, $m) === 1) {
            return '55'.$m[1];
        }
        if ($country === '34' && ! str_starts_with($telefono, '34') && preg_match('/^0?([67]\d{8})$/', $telefono, $m) === 1) {
            return '34'.$m[1];
        }

        return $telefono;
    }

    private function patron(string $country): string
    {
        return match ($country) {
            '595' => '/^5959\d{8}$/',
            '54' => '/^549\d{10}$/',
            '55' => '/^55\d{2}9\d{8}$/',
            '34' => '/^34[67]\d{8}$/',
            default => '/$^/',
        };
    }

    public function enviarLink(HotspotVenta $venta): bool
    {
        $telefono = $this->telefonoValido($venta->whatsapp);
        $alias = PlantillaHotspotPago::aliasDe((string) $venta->checkout_url);
        if ($telefono === null || $alias === null) {
            return false;
        }

        $venta->loadMissing('plan');
        $plan = trim((string) ($venta->plan?->nombre ?? ''));
        $monto = $venta->plan?->precioTexto()
            ?: number_format((int) $venta->monto, 0, ',', '.').' Gs.';

        try {
            $mensaje = $this->whatsapp->sendTemplate(
                $telefono,
                PlantillaHotspotPago::nombre(),
                PlantillaHotspotPago::idioma(),
                PlantillaHotspotPago::parametrosCuerpo($plan, $monto),
                [
                    'contexto_tipo' => 'hotspot_venta',
                    'contexto_id' => (int) $venta->id,
                ],
                PlantillaHotspotPago::parametroBoton($alias),
                0,
                "Link de pago Wi-Fi {$plan} ({$monto}). Alias {$alias}.",
            );
        } catch (Throwable $e) {
            Log::warning('[Hotspot venta] no se envió el link por WhatsApp', [
                'venta_id' => $venta->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return ! $mensaje->esFallido();
    }

    public function enviarAcceso(HotspotVenta $venta): bool
    {
        $telefono = $this->telefonoValido($venta->whatsapp);
        $usuario = trim((string) $venta->username);
        $pin = trim((string) $venta->password);
        if ($telefono === null || $usuario === '' || $pin === '') {
            return false;
        }

        $venta->loadMissing('plan');
        $plan = trim((string) ($venta->plan?->nombre ?? ''));
        if ($plan === '') {
            $gigas = (int) $venta->gigas;
            $plan = $gigas > 0 ? $gigas.' GB' : 'Ilimitado';
        }

        try {
            $mensaje = $this->whatsapp->sendTemplate(
                $telefono,
                PlantillaHotspotAcceso::nombre(),
                PlantillaHotspotAcceso::idioma(),
                PlantillaHotspotAcceso::parametros($usuario, $pin, $plan),
                [
                    'contexto_tipo' => 'hotspot_venta',
                    'contexto_id' => (int) $venta->id,
                ],
                [],
                0,
                "Acceso Wi-Fi {$plan}. Usuario {$usuario}.",
            );
        } catch (Throwable $e) {
            Log::warning('[Hotspot venta] no se envió el acceso por WhatsApp', [
                'venta_id' => $venta->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return ! $mensaje->esFallido();
    }
}
