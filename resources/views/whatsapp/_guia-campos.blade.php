@php $id = $guia?->id ?? 'nueva'; @endphp
<div>
    <label class="{{ $etiqueta }}" for="titulo-{{ $id }}">Título</label>
    <input id="titulo-{{ $id }}" name="titulo" required maxlength="120" value="{{ $guia?->titulo }}" class="{{ $campo }}">
</div>
<div>
    <label class="{{ $etiqueta }}" for="tema-{{ $id }}">Tema</label>
    <select id="tema-{{ $id }}" name="tema" class="{{ $campo }}">
        @foreach($temas as $tema)
            <option value="{{ $tema }}" @selected(($guia?->tema ?? 'otro') === $tema)>{{ ucfirst($tema) }}</option>
        @endforeach
    </select>
</div>
<div>
    <label class="{{ $etiqueta }}" for="situacion-{{ $id }}">Cuándo aplica</label>
    <input id="situacion-{{ $id }}" name="situacion" required maxlength="300" value="{{ $guia?->situacion }}" class="{{ $campo }}">
</div>
<div>
    <label class="{{ $etiqueta }}" for="guia-{{ $id }}">Qué hacer (sin montos: los precios salen del sistema)</label>
    <textarea id="guia-{{ $id }}" name="guia" required maxlength="2000" rows="4" class="{{ $campo }}">{{ $guia?->guia }}</textarea>
</div>
