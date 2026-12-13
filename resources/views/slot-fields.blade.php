@php($series = $series ?? false)
@php($slot = $slot ?? null)
@php($zone = auth()->user()->timezone)
<label>Название<input name="title" maxlength="140" required value="{{ old('title', $slot->title ?? '') }}"></label>
@if(!$slot?->recurring)
    <label>{{ $series ? 'День недели и время' : 'Начало' }} · {{ $zone }}
        <input type="datetime-local" name="start" required value="{{ old('start', $slot ? \Illuminate\Support\Carbon::parse($slot->starts_at)->timezone($zone)->format('Y-m-d\TH:i') : '') }}">
    </label>
@endif
<label>Длительность, мин<input type="number" name="duration" min="30" max="1380" required
    value="{{ old('duration', $slot ? (strtotime($slot->ends_at) - strtotime($slot->starts_at)) / 60 : 120) }}"></label>
<label>Идентификатор категории Twitch<input name="category_id" inputmode="numeric" pattern="[0-9]{1,20}" value="{{ old('category_id', $slot->category_id ?? '') }}"></label>
@if(!$series && !$slot?->external_id)
    <label>Название категории<input name="category_name" maxlength="120" value="{{ old('category_name', $slot->category_name ?? '') }}"></label>
@endif
