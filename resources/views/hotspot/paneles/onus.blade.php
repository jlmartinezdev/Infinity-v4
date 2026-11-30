@php
    $onuMasivo = $onuMasivo ?? ['estado' => 'ocioso', 'total' => 0, 'hechos' => 0, 'ok' => 0, 'fallos' => 0, 'nodo' => '', 'ultimo' => '', 'actualizado' => ''];
    $corriendo = ($onuMasivo['estado'] ?? '') === 'corriendo';
    $nodoOnuId = (int) ($nodoOnuId ?? 0);
@endphp

<div class="{{ $card }} p-4 sm:p-5 space-y-4">
    <div>
        <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100">Segundo SSID en las ONU</h2>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">En cada ONU Huawei activa con IP enciende el SSID 2 como <b>InterPlus Wi-Fi Zone</b>, abierto, y lo ata a la WAN bridge de la VLAN 198. El SSID del cliente y el de 5 GHz quedan como están.</p>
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
        <button type="submit" class="hsd-auto-btn">Ver cuántas</button>
    </form>

    <p class="text-sm text-gray-800 dark:text-gray-100">ONU a configurar: <b>{{ (int) $onuCantidad }}</b></p>

    @if($puedeCrear)
        <form method="POST" action="{{ route('hotspot.onu-ssid2') }}" onsubmit="return confirm('Se entra a cada ONU de este alcance y se habilita el segundo SSID. El Wi‑Fi del cliente no se cambia. ¿Seguimos?');">
            @csrf
            <input type="hidden" name="nodo_id" value="{{ $nodoOnuId > 0 ? $nodoOnuId : '' }}">
            @if($selectedRouter)
                <input type="hidden" name="router_id" value="{{ $selectedRouter->router_id }}">
            @endif
            <button type="submit" class="{{ $btnPrimary }}" @disabled($corriendo)>
                {{ $corriendo ? 'Carga en curso' : 'Habilitar segundo SSID' }}
            </button>
        </form>
    @endif

    @if(($onuMasivo['estado'] ?? 'ocioso') !== 'ocioso')
        <div class="text-sm text-gray-700 dark:text-gray-200 space-y-1">
            <p>{{ $onuMasivo['nodo'] }} · {{ $onuMasivo['hechos'] }} de {{ $onuMasivo['total'] }} · {{ $onuMasivo['ok'] }} listas · {{ $onuMasivo['fallos'] }} con falla</p>
            @if($onuMasivo['ultimo'] !== '')
                <p>Última: {{ $onuMasivo['ultimo'] }}</p>
            @endif
            @if($onuMasivo['actualizado'] !== '')
                <p class="text-gray-500 dark:text-gray-400">Actualizado {{ $onuMasivo['actualizado'] }}</p>
            @endif
        </div>
    @endif
</div>

@if($corriendo)
    <script>
        setTimeout(function () { window.location.reload(); }, 20000);
    </script>
@endif
