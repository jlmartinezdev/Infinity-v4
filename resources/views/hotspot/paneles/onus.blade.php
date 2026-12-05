@php
    $onuMasivo = $onuMasivo ?? ['estado' => 'ocioso', 'total' => 0, 'hechos' => 0, 'ok' => 0, 'fallos' => 0, 'nodo' => '', 'ultimo' => '', 'actualizado' => '', 'resultados' => []];
    $onuAptos = $onuAptos ?? [];
    $onuNoAptos = $onuNoAptos ?? [];
    $corriendo = ($onuMasivo['estado'] ?? '') === 'corriendo';
    $nodoOnuId = (int) ($nodoOnuId ?? 0);
    $resultados = is_array($onuMasivo['resultados'] ?? null) ? $onuMasivo['resultados'] : [];
@endphp

<div class="space-y-4">
    <div class="{{ $card }} p-4 sm:p-5 space-y-4">
        <div>
            <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100">Segundo SSID en las ONU</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Marcá hasta 10 ONU aptas. Se habilitan de a una: el segundo SSID <b>InterPlus Wi-Fi Zone</b> queda abierto y atado a la VLAN 198. El Wi‑Fi del cliente no se cambia. Si una no certifica o el PPPoE se corta, se frena el lote. La columna GPS sirve para seguirlas en el mapa; sin GPS igual se pueden habilitar.</p>
        </div>

        @if(session('success'))
            <p class="hsd-aviso is-ok">{{ session('success') }}</p>
        @endif
        @if(session('warning'))
            <p class="hsd-aviso" style="border-color:#fcd34d;background:#fffbeb;color:#92400e">{{ session('warning') }}</p>
        @endif

        <form method="GET" action="{{ route('hotspot.dashboard') }}" class="flex flex-wrap items-end gap-3">
            <input type="hidden" name="vista" value="onus">
            @if($selectedRouter)
                <input type="hidden" name="router_id" value="{{ $selectedRouter->router_id }}">
            @endif
            <label class="text-sm text-gray-700 dark:text-gray-200">
                Nodo
                <select name="nodo_id" class="mt-1 block rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 px-3 py-2 text-sm">
                    <option value="">Todos los nodos</option>
                    @foreach($nodosOnu as $nodo)
                        <option value="{{ $nodo->nodo_id }}" @selected($nodoOnuId === (int) $nodo->nodo_id)>{{ $nodo->descripcion }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="hsd-auto-btn">Filtrar</button>
        </form>

        @if(($onuMasivo['estado'] ?? 'ocioso') !== 'ocioso')
            <div class="text-sm text-gray-700 dark:text-gray-200 space-y-1">
                @if(($onuMasivo['estado'] ?? '') === 'detenido')
                    <p>La carga se frenó. Las ONU que seguían en la lista no se tocaron.</p>
                @endif
                <p>{{ $onuMasivo['nodo'] }} · {{ $onuMasivo['hechos'] }} de {{ $onuMasivo['total'] }} · {{ $onuMasivo['ok'] }} listas · {{ $onuMasivo['fallos'] }} con falla</p>
                @if(($onuMasivo['ultimo'] ?? '') !== '')
                    <p>Última: {{ $onuMasivo['ultimo'] }}</p>
                @endif
            </div>
            @if($resultados !== [])
                <ul class="text-sm space-y-1">
                    @foreach(array_reverse($resultados) as $fila)
                        <li class="{{ ! empty($fila['ok']) ? 'text-green-700 dark:text-green-300' : 'text-red-700 dark:text-red-300' }}">
                            {{ $fila['cliente'] ?? '' }} — {{ ($fila['mensaje'] ?? '') !== '' ? $fila['mensaje'] : (! empty($fila['ok']) ? 'listo' : 'falló') }}
                        </li>
                    @endforeach
                </ul>
            @endif
        @endif
    </div>

    <form method="POST" action="{{ route('hotspot.onu-ssid2') }}" id="form-onu-ssid2" class="{{ $card }} overflow-hidden">
        @csrf
        <input type="hidden" name="nodo_id" value="{{ $nodoOnuId > 0 ? $nodoOnuId : '' }}">
        @if($selectedRouter)
            <input type="hidden" name="router_id" value="{{ $selectedRouter->router_id }}">
        @endif
        <div class="flex flex-wrap items-center justify-between gap-3 p-4 border-b border-gray-200 dark:border-gray-700">
            <div>
                <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Aptas · {{ count($onuAptos) }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-300">Huawei, con IP, servicio de fibra activo.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <label class="hsd-search">
                    {!! $lupa !!}
                    <input type="search" id="onu-buscar" autocomplete="off" aria-label="Buscar ONU apta" placeholder="Buscar cliente, IP o nodo">
                </label>
                @if($puedeCrear)
                    <button type="submit" class="{{ $btnPrimary }}" id="onu-aplicar" @disabled($corriendo || $onuAptos === [])>
                        {{ $corriendo ? 'Carga en curso' : 'Habilitar las marcadas' }}
                    </button>
                @endif
            </div>
        </div>
        <div class="overflow-x-auto max-h-[32rem]">
            <table class="min-w-full text-sm">
                <thead class="text-left text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-3 py-2 w-10">
                            <input type="checkbox" id="onu-todas" aria-label="Marcar las visibles" @disabled(! $puedeCrear || $corriendo)>
                        </th>
                        <th class="px-3 py-2">Cliente</th>
                        <th class="px-3 py-2">Nodo</th>
                        <th class="px-3 py-2">IP</th>
                        <th class="px-3 py-2">ONU</th>
                        <th class="px-3 py-2">GPS</th>
                        <th class="px-3 py-2">Ficha</th>
                    </tr>
                </thead>
                <tbody id="onu-aptas">
                    @forelse($onuAptos as $fila)
                        <tr class="border-t border-gray-100 dark:border-gray-700" data-buscar="{{ mb_strtolower($fila['cliente'].' '.$fila['ip'].' '.$fila['nodo'].' '.$fila['onu']) }}">
                            <td class="px-3 py-2">
                                <input type="checkbox" class="onu-check" name="servicios[]" value="{{ $fila['servicio_id'] }}" aria-label="Marcar {{ $fila['cliente'] }}" @disabled(! $puedeCrear || $corriendo)>
                            </td>
                            <td class="px-3 py-2 text-gray-900 dark:text-gray-100">
                                @if($fila['cliente_id'])
                                    <a class="underline underline-offset-2" href="{{ route('clientes.detalle', $fila['cliente_id']) }}">{{ $fila['cliente'] }}</a>
                                @else
                                    {{ $fila['cliente'] }}
                                @endif
                                <span class="block text-xs text-gray-500">#{{ $fila['servicio_id'] }}</span>
                            </td>
                            <td class="px-3 py-2">{{ $fila['nodo'] !== '' ? $fila['nodo'] : '—' }}</td>
                            <td class="px-3 py-2 font-mono">{{ $fila['ip'] }}</td>
                            <td class="px-3 py-2">{{ $fila['onu'] !== '' ? $fila['onu'] : '—' }}</td>
                            <td class="px-3 py-2">{{ ! empty($fila['gps']) ? 'En el mapa' : 'Sin GPS' }}</td>
                            <td class="px-3 py-2">{{ $fila['marcada'] ? 'Marcada' : 'Sin marcar' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-3 py-6 text-gray-600 dark:text-gray-300">No hay ONU aptas en este nodo.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </form>

    <details class="{{ $card }}" {{ $onuNoAptos === [] ? '' : 'open' }}>
        <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-gray-900 dark:text-gray-100">No aptas · {{ count($onuNoAptos) }}</summary>
        <div class="overflow-x-auto border-t border-gray-200 dark:border-gray-700">
            <table class="min-w-full text-sm">
                <thead class="text-left text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-3 py-2">Cliente</th>
                        <th class="px-3 py-2">Nodo</th>
                        <th class="px-3 py-2">IP</th>
                        <th class="px-3 py-2">ONU</th>
                        <th class="px-3 py-2">Por qué no</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($onuNoAptos as $fila)
                        <tr class="border-t border-gray-100 dark:border-gray-700">
                            <td class="px-3 py-2 text-gray-900 dark:text-gray-100">
                                @if($fila['cliente_id'])
                                    <a class="underline underline-offset-2" href="{{ route('clientes.detalle', $fila['cliente_id']) }}">{{ $fila['cliente'] }}</a>
                                @else
                                    {{ $fila['cliente'] }}
                                @endif
                            </td>
                            <td class="px-3 py-2">{{ $fila['nodo'] !== '' ? $fila['nodo'] : '—' }}</td>
                            <td class="px-3 py-2 font-mono">{{ $fila['ip'] !== '' ? $fila['ip'] : '—' }}</td>
                            <td class="px-3 py-2">{{ $fila['onu'] !== '' ? $fila['onu'] : '—' }}</td>
                            <td class="px-3 py-2">{{ $fila['motivo'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-3 py-6 text-gray-600 dark:text-gray-300">Todas las de fibra de este nodo están aptas.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </details>
</div>

<script>
(function () {
    var buscar = document.getElementById('onu-buscar');
    var todas = document.getElementById('onu-todas');
    var form = document.getElementById('form-onu-ssid2');
    function filasVisibles() {
        return Array.prototype.filter.call(document.querySelectorAll('#onu-aptas tr[data-buscar]'), function (tr) {
            return tr.style.display !== 'none';
        });
    }
    if (buscar) {
        buscar.addEventListener('input', function () {
            var q = buscar.value.trim().toLowerCase();
            document.querySelectorAll('#onu-aptas tr[data-buscar]').forEach(function (tr) {
                tr.style.display = q === '' || tr.getAttribute('data-buscar').indexOf(q) !== -1 ? '' : 'none';
            });
        });
    }
    if (todas) {
        todas.addEventListener('change', function () {
            filasVisibles().forEach(function (tr) {
                var box = tr.querySelector('.onu-check');
                if (box && !box.disabled) box.checked = todas.checked;
            });
        });
    }
    if (form) {
        form.addEventListener('submit', function (event) {
            var marcadas = form.querySelectorAll('.onu-check:checked').length;
            if (marcadas < 1) {
                event.preventDefault();
                window.alert('Marcá al menos una ONU.');
                return;
            }
            if (marcadas > 10) {
                event.preventDefault();
                window.alert('Marcá hasta 10 ONU por vez. Ahora hay ' + marcadas + '.');
                return;
            }
            if (!window.confirm('Se habilita el segundo SSID de a una en ' + marcadas + ' ONU. Si una no certifica o se corta el internet, se frena. ¿Seguimos?')) {
                event.preventDefault();
            }
        });
    }
})();
</script>

@if($corriendo)
    <script>
        setTimeout(function () { window.location.reload(); }, 20000);
    </script>
@endif
