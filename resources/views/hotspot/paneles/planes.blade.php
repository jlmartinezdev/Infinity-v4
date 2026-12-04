@php
    $puedeEditar = (bool) auth()->user()?->tienePermiso('servicios.editar');
    $planEditar = $planEditar ?? null;
    $planesVenta = $planesVenta ?? collect();
    $ventasGigas = $ventasGigas ?? collect();
    $resumenVentas = $resumenVentas ?? ['hoy' => ['cantidad' => 0, 'monto' => 0], 'mes' => ['cantidad' => 0, 'monto' => 0], 'pendientes' => 0];
    $mostrarFormPlan = $puedeEditar && (($mostrarFormPlan ?? false) || $errors->any());
    $th = 'px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300 whitespace-nowrap';
    $campo = 'w-full px-3 py-2.5 rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-2 focus:ring-purple-500/20 focus:outline-none';
    $etiqueta = 'block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1';
    $ayuda = 'mt-1 text-xs text-gray-500 dark:text-gray-400';
    $error = 'mt-1 text-sm text-red-600 dark:text-red-400';
    $card = 'rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800';
    $valor = fn (string $campo, mixed $defecto = '') => old($campo, $planEditar?->{$campo} ?? $defecto);
    $ilimitado = (string) old('ilimitado', ($planEditar?->esIlimitado() ?? false) ? '1' : '0') === '1';
    $estadosVenta = \App\Models\HotspotVenta::estados();
    $tonoVenta = [
        \App\Models\HotspotVenta::PAGADO => 'is-ok',
        \App\Models\HotspotVenta::PENDIENTE => 'is-warn',
        \App\Models\HotspotVenta::RECHAZADO => 'is-off',
        \App\Models\HotspotVenta::ERROR => 'is-error',
    ];
    $gs = fn (int $monto): string => number_format($monto, 0, ',', '.').' Gs.';
    $visibles = $planesVenta->where('activo', true)->count();
    $cuando = function ($fecha): string {
        if (! $fecha) {
            return '—';
        }
        $f = $fecha->copy()->timezone(config('app.timezone'));
        if ($f->isToday()) {
            return 'Hoy '.$f->format('H:i');
        }
        if ($f->isYesterday()) {
            return 'Ayer '.$f->format('H:i');
        }

        return $f->format('d/m H:i');
    };
    $velocidad = function (?string $rate): ?string {
        $v = (new \App\Models\HotspotPerfil(['rate_limit' => $rate]))->velocidad();

        return $v ? '↓ '.$v['bajada'].' · ↑ '.$v['subida'] : null;
    };
@endphp

<div id="hotspot-planes" class="space-y-4">
    {{-- Resumen de lo vendido --}}
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="{{ $card }} px-4 py-3">
            <p class="text-sm text-gray-600 dark:text-gray-300">Cobrado hoy</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ $gs($resumenVentas['hoy']['monto']) }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $resumenVentas['hoy']['cantidad'] === 1 ? '1 compra' : $resumenVentas['hoy']['cantidad'].' compras' }}</p>
        </div>
        <div class="{{ $card }} px-4 py-3">
            <p class="text-sm text-gray-600 dark:text-gray-300">Cobrado este mes</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ $gs($resumenVentas['mes']['monto']) }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $resumenVentas['mes']['cantidad'] === 1 ? '1 compra' : $resumenVentas['mes']['cantidad'].' compras' }}</p>
        </div>
        <div class="{{ $card }} px-4 py-3">
            <p class="text-sm text-gray-600 dark:text-gray-300">Planes a la venta</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ $visibles }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                @if($planesVenta->count() > $visibles)
                    {{ $planesVenta->count() - $visibles }} {{ $planesVenta->count() - $visibles === 1 ? 'oculto' : 'ocultos' }} en el portal
                @else
                    Todos visibles en el portal
                @endif
            </p>
        </div>
        <div class="{{ $card }} px-4 py-3">
            <p class="text-sm text-gray-600 dark:text-gray-300">Pagos sin completar</p>
            <p class="mt-1 text-2xl font-bold tabular-nums {{ $resumenVentas['pendientes'] > 0 ? 'hsd-kpi-alerta' : 'text-gray-900 dark:text-gray-100' }}">{{ $resumenVentas['pendientes'] }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Iniciados en las últimas 24 h</p>
        </div>
    </div>

    {{-- Formulario: solo al cargar o editar un plan --}}
    @if($mostrarFormPlan)
        <section class="{{ $card }} p-4 hsd-plan-form" aria-labelledby="hotspot-planes-form-title" id="plan-form">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="hotspot-planes-form-title" class="text-base font-semibold text-gray-900 dark:text-gray-100">
                    {{ $planEditar ? 'Editar plan “'.$planEditar->nombre.'”' : 'Nuevo plan' }}
                </h2>
                <a href="{{ $menuHotspot('planes') }}" class="text-sm text-gray-600 dark:text-gray-300 underline underline-offset-2">Cerrar</a>
            </div>
            <form method="POST" action="{{ $planEditar ? route('hotspot.planes.update', $planEditar) : route('hotspot.planes.store') }}" class="mt-3 space-y-4" novalidate>
                @csrf
                @if($planEditar)
                    @method('PUT')
                @endif
                @if($selectedRouter)
                    <input type="hidden" name="router_id" value="{{ $selectedRouter->router_id }}">
                @endif

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    <div>
                        <label for="plan-nombre" class="{{ $etiqueta }}">Nombre en el portal</label>
                        <input type="text" name="nombre" id="plan-nombre" value="{{ $valor('nombre') }}" required maxlength="80" class="{{ $campo }}" placeholder="Ej: 2 GB por un día" autocomplete="off">
                        @error('nombre')<p class="{{ $error }}">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="plan-precio" class="{{ $etiqueta }}">Precio (Gs.)</label>
                        <input type="number" name="precio" id="plan-precio" value="{{ $valor('precio') }}" required min="1000" step="1000" inputmode="numeric" class="{{ $campo }}" placeholder="10000">
                        @error('precio')<p class="{{ $error }}">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="plan-orden" class="{{ $etiqueta }}">Orden en el portal</label>
                        <input type="number" name="orden" id="plan-orden" value="{{ $valor('orden', 0) }}" min="0" max="999" step="1" inputmode="numeric" class="{{ $campo }}">
                        <p class="{{ $ayuda }}">Los de número más bajo aparecen primero.</p>
                    </div>
                    <div>
                        <label for="plan-gigas" class="{{ $etiqueta }}">Gigas</label>
                        <input type="number" name="gigas" id="plan-gigas" value="{{ $ilimitado ? '' : $valor('gigas') }}" @unless($ilimitado) required @endunless min="1" max="10240" step="1" inputmode="numeric" class="{{ $campo }}" placeholder="2" @disabled($ilimitado)>
                        <label class="mt-2 inline-flex items-center gap-2 text-sm text-gray-800 dark:text-gray-100">
                            <input type="hidden" name="ilimitado" value="0">
                            <input type="checkbox" name="ilimitado" id="plan-ilimitado" value="1" class="rounded border-gray-300 dark:border-gray-600" @checked($ilimitado)>
                            Ilimitado (se corta por tiempo)
                        </label>
                        @error('gigas')<p class="{{ $error }}">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="plan-vigencia" class="{{ $etiqueta }}">Duración (horas)</label>
                        <input type="number" name="vigencia_horas" id="plan-vigencia" value="{{ $valor('vigencia_horas', 24) }}" required min="{{ $ilimitado ? 1 : 0 }}" max="8760" step="1" inputmode="numeric" class="{{ $campo }}">
                        <p class="{{ $ayuda }}">24 = un día desde el pago. 0 = hasta agotar los gigas (no vale para ilimitados).</p>
                        @error('vigencia_horas')<p class="{{ $error }}">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="plan-rate" class="{{ $etiqueta }}">Velocidad (opcional)</label>
                        <input type="text" name="rate_limit" id="plan-rate" value="{{ $valor('rate_limit') }}" maxlength="50" class="{{ $campo }} font-mono" placeholder="5M/10M" autocomplete="off" spellcheck="false">
                        <p class="{{ $ayuda }}">Formato del MikroTik: subida/bajada. Vacío = sin tope.</p>
                        @error('rate_limit')<p class="{{ $error }}">{{ $message }}</p>@enderror
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3 pt-3 border-t border-gray-200 dark:border-gray-700">
                    <label class="inline-flex items-center gap-2 text-sm text-gray-800 dark:text-gray-100">
                        <input type="checkbox" name="activo" value="1" class="rounded border-gray-300 dark:border-gray-600" @checked(old('activo', $planEditar ? $planEditar->activo : true))>
                        Visible en el portal
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm text-gray-800 dark:text-gray-100">
                        <input type="hidden" name="mejor_gb" value="0">
                        <input type="checkbox" name="mejor_gb" id="plan-mejor" value="1" class="rounded border-gray-300 dark:border-gray-600" @checked(old('mejor_gb', $planEditar?->mejor_gb)) @disabled($ilimitado)>
                        Mejor precio por GB
                    </label>
                    @error('mejor_gb')<p class="{{ $error }}">{{ $message }}</p>@enderror
                    <span class="flex-1"></span>
                    <a href="{{ $menuHotspot('planes') }}" class="hsd-btn">Cancelar</a>
                    <button type="submit" class="hsd-btn hsd-btn-primary">{{ $planEditar ? 'Guardar cambios' : 'Crear plan' }}</button>
                </div>
            </form>
        </section>
    @endif

    {{-- Planes, como los ve la persona en el portal --}}
    <section class="{{ $card }} overflow-hidden" aria-labelledby="hotspot-planes-lista">
        <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 id="hotspot-planes-lista" class="text-base font-semibold text-gray-900 dark:text-gray-100 flex items-center gap-2">
                    Planes
                    <span class="px-2 py-0.5 rounded-full bg-gray-100 dark:bg-gray-700 text-xs font-medium text-gray-600 dark:text-gray-300 tabular-nums">{{ $planesVenta->count() }}</span>
                </h2>
                <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">En el portal salen en este orden. Con las flechas lo cambiás, y un solo plan puede llevar la marca de mejor precio por GB.</p>
            </div>
            @if($puedeEditar && ! $mostrarFormPlan)
                <a href="{{ $menuHotspot('planes', ['plan' => 'nuevo']) }}#plan-form" class="hsd-btn hsd-btn-primary">+ Nuevo plan</a>
            @endif
        </div>

        @if($planesVenta->isEmpty())
            <div class="px-4 py-10 text-center text-sm text-gray-600 dark:text-gray-300">
                <p>Todavía no hay planes a la venta.</p>
                @if($puedeEditar && ! $mostrarFormPlan)
                    <p class="mt-2"><a href="{{ $menuHotspot('planes', ['plan' => 'nuevo']) }}#plan-form" class="underline underline-offset-2">Crear el primero</a></p>
                @endif
            </div>
        @else
            <div class="p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                @foreach($planesVenta as $plan)
                    @php
                        $vel = $velocidad($plan->rate_limit);
                        $vendidos = (int) ($plan->ventas_pagadas_count ?? 0);
                        $editando = $planEditar && (int) $planEditar->getKey() === (int) $plan->getKey();
                    @endphp
                    <article class="hsd-plan {{ $plan->activo ? '' : 'is-oculto' }} {{ $editando ? 'is-editando' : '' }} {{ $plan->mejor_gb ? 'is-mejor' : '' }}" aria-label="Plan {{ $plan->nombre }}">
                        <div class="flex items-start justify-between gap-2">
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100 break-words">{{ $plan->nombre }}</h3>
                            <span class="hsd-sync {{ $plan->activo ? 'is-ok' : 'is-off' }}">{{ $plan->activo ? 'Visible' : 'Oculto' }}</span>
                        </div>
                        @if($puedeEditar)
                            <div class="mt-2 flex flex-wrap items-center gap-1">
                                <span class="text-xs text-gray-500 dark:text-gray-400 tabular-nums">Orden {{ $loop->iteration }}</span>
                                <form method="POST" action="{{ route('hotspot.planes.mover', $plan) }}" class="inline">
                                    @csrf
                                    @if($selectedRouter)
                                        <input type="hidden" name="router_id" value="{{ $selectedRouter->router_id }}">
                                    @endif
                                    <input type="hidden" name="direccion" value="subir">
                                    <button type="submit" class="hsd-btn hsd-btn-orden" @disabled($loop->first) aria-label="Mostrar {{ $plan->nombre }} antes">↑</button>
                                </form>
                                <form method="POST" action="{{ route('hotspot.planes.mover', $plan) }}" class="inline">
                                    @csrf
                                    @if($selectedRouter)
                                        <input type="hidden" name="router_id" value="{{ $selectedRouter->router_id }}">
                                    @endif
                                    <input type="hidden" name="direccion" value="bajar">
                                    <button type="submit" class="hsd-btn hsd-btn-orden" @disabled($loop->last) aria-label="Mostrar {{ $plan->nombre }} después">↓</button>
                                </form>
                                @unless($plan->esIlimitado())
                                    <form method="POST" action="{{ route('hotspot.planes.destacar', $plan) }}" class="inline">
                                        @csrf
                                        @if($selectedRouter)
                                            <input type="hidden" name="router_id" value="{{ $selectedRouter->router_id }}">
                                        @endif
                                        <input type="hidden" name="mejor_gb" value="{{ $plan->mejor_gb ? '0' : '1' }}">
                                        <button type="submit" class="hsd-btn {{ $plan->mejor_gb ? 'hsd-btn-mejor' : '' }}">{{ $plan->mejor_gb ? 'Quitar mejor precio' : 'Mejor precio por GB' }}</button>
                                    </form>
                                @endunless
                            </div>
                        @endif
                        <p class="hsd-plan-gigas">{{ $plan->gigasTexto() }}</p>
                        <p class="hsd-plan-precio">{{ $plan->precioTexto() }}</p>
                        <div class="mt-3 flex flex-wrap gap-1.5">
                            @if($plan->mejor_gb)
                                <span class="hsd-chip is-mejor">Mejor precio por GB</span>
                            @endif
                            <span class="hsd-chip">{{ $plan->vigenciaTexto() }}</span>
                            <span class="hsd-chip" @if($plan->rate_limit) title="{{ $plan->rate_limit }}" @endif>{{ $vel ?? ($plan->rate_limit ?: 'Sin tope de velocidad') }}</span>
                        </div>
                        <div class="mt-4 pt-3 border-t border-gray-200 dark:border-gray-700 flex flex-wrap items-center justify-between gap-2">
                            <span class="text-sm text-gray-600 dark:text-gray-300 tabular-nums">
                                {{ $vendidos === 0 ? 'Sin ventas' : ($vendidos === 1 ? '1 vendido' : $vendidos.' vendidos') }}
                            </span>
                            @if($puedeEditar)
                                <div class="inline-flex items-center gap-1">
                                    <a href="{{ $menuHotspot('planes', ['plan' => $plan->getKey()]) }}#plan-form" class="hsd-btn">Editar</a>
                                    @if($plan->activo || (int) $plan->ventas_count === 0)
                                        <form method="POST" action="{{ route('hotspot.planes.destroy', $plan) }}" class="inline"
                                            onsubmit="return confirm({{ json_encode((int) $plan->ventas_count > 0 ? '¿Ocultar '.$plan->nombre.' del portal? Tiene compras, así que no se borra.' : '¿Eliminar el plan '.$plan->nombre.'? No se puede deshacer.') }});">
                                            @csrf
                                            @method('DELETE')
                                            @if($selectedRouter)
                                                <input type="hidden" name="router_id" value="{{ $selectedRouter->router_id }}">
                                            @endif
                                            <button type="submit" class="hsd-btn hsd-btn-danger">{{ (int) $plan->ventas_count > 0 ? 'Ocultar' : 'Eliminar' }}</button>
                                        </form>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </section>

    {{-- Compras --}}
    <section class="{{ $card }} overflow-hidden" aria-labelledby="hotspot-ventas-lista">
        <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
            <h2 id="hotspot-ventas-lista" class="text-base font-semibold text-gray-900 dark:text-gray-100">Últimas compras</h2>
            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">Cuando el pago se confirma, acá aparecen el usuario y el PIN que recibió la persona.</p>
        </div>
        @if($ventasGigas->isEmpty())
            <p class="px-4 py-10 text-center text-sm text-gray-600 dark:text-gray-300">Todavía no hay compras.</p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm divide-y divide-gray-200 dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-900/40">
                        <tr>
                            <th scope="col" class="{{ $th }}">Cuándo</th>
                            <th scope="col" class="{{ $th }}">Plan</th>
                            <th scope="col" class="{{ $th }}">Quién</th>
                            <th scope="col" class="px-4 py-2 text-right font-medium text-gray-600 dark:text-gray-300 whitespace-nowrap">Monto</th>
                            <th scope="col" class="{{ $th }}">Estado</th>
                            <th scope="col" class="{{ $th }}">Acceso</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach($ventasGigas as $venta)
                            @php
                                $nombreCliente = $venta->cliente ? trim($venta->cliente->nombre.' '.$venta->cliente->apellido) : '';
                                $nombrePlan = $venta->plan?->nombre ?? ((int) $venta->gigas > 0 ? (int) $venta->gigas.' GB' : 'Ilimitado');
                            @endphp
                            <tr>
                                <td class="px-4 py-3 whitespace-nowrap text-gray-700 dark:text-gray-200" title="{{ $venta->created_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}">{{ $cuando($venta->pagado_at ?? $venta->created_at) }}</td>
                                <td class="px-4 py-3 text-gray-900 dark:text-gray-100">{{ $nombrePlan }}</td>
                                <td class="px-4 py-3">
                                    @if($venta->cliente)
                                        <a href="{{ route('hotspot.clientes.edit', $venta->cliente) }}" class="text-gray-900 dark:text-gray-100 underline underline-offset-2 decoration-gray-400 dark:decoration-gray-500">{{ $nombreCliente !== '' ? $nombreCliente : 'Cliente #'.$venta->cliente_id }}</a>
                                        @if($venta->slot_numero)
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">Slot {{ $venta->slot_numero }}</span>
                                        @endif
                                    @else
                                        <span class="text-gray-700 dark:text-gray-200">Invitado</span>
                                        @if($venta->mac)
                                            <span class="block font-mono text-xs text-gray-500 dark:text-gray-400">{{ $venta->mac }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-gray-900 dark:text-gray-100">{{ $gs((int) $venta->monto) }}</td>
                                <td class="px-4 py-3">
                                    <span class="hsd-sync {{ $tonoVenta[$venta->estado] ?? 'is-off' }}">{{ $estadosVenta[$venta->estado] ?? $venta->estado }}</span>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    @if($venta->estaPagada())
                                        <span class="font-mono text-gray-900 dark:text-gray-100">{{ $venta->username }}</span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">PIN <span class="font-mono">{{ $venta->password }}</span>@if($venta->vence_at) · vence {{ $cuando($venta->vence_at) }}@endif</span>
                                    @else
                                        <span class="text-gray-500 dark:text-gray-400">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <details class="{{ $card }} px-4 py-3 text-sm text-gray-600 dark:text-gray-300">
        <summary class="cursor-pointer font-medium text-gray-900 dark:text-gray-100">Cómo funciona la venta</summary>
        <p class="mt-2">En el portal del Wi‑Fi la persona elige un plan, paga con TPago y recibe un usuario con PIN. Si el plan tiene gigas, esa es la cuota. Si es ilimitado, no hay tope de datos y el acceso se corta cuando pasan las horas del plan. El cobro queda en esta lista, no en la cuenta de un cliente.</p>
        <p class="mt-2">Para que el portal muestre los planes, volvé a cargarlo en el router con <span class="font-mono text-xs">php artisan hotspot:portal-mikrotik</span>. Ese paso también abre el acceso a TPago antes del login.</p>
    </details>
</div>
<script>
(function () {
    var ilimitado = document.getElementById('plan-ilimitado');
    var gigas = document.getElementById('plan-gigas');
    var vigencia = document.getElementById('plan-vigencia');
    var mejor = document.getElementById('plan-mejor');
    if (!ilimitado || !gigas) return;
    function sincronizar() {
        gigas.disabled = ilimitado.checked;
        gigas.required = !ilimitado.checked;
        if (ilimitado.checked) gigas.value = '';
        if (vigencia) {
            vigencia.min = ilimitado.checked ? '1' : '0';
            if (ilimitado.checked && Number(vigencia.value) < 1) vigencia.value = '24';
        }
        if (mejor) {
            mejor.disabled = ilimitado.checked;
            if (ilimitado.checked) mejor.checked = false;
        }
    }
    ilimitado.addEventListener('change', sincronizar);
})();
</script>
