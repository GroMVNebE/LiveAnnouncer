@extends('layout')
@section('title', 'Шаблоны')
@section('content')
<h1>Шаблоны анонсов</h1>
<form method="post" action="/templates" class="panel stack">
    @csrf
    <div class="columns">
        <label>Часовой пояс<select name="timezone">
            @foreach(timezone_identifiers_list() as $zone)
                <option @selected(old('timezone', auth()->user()->timezone) === $zone)>{{ $zone }}</option>
            @endforeach
        </select></label>
        <label>Публиковать за, мин<input type="number" min="1" max="1440" name="lead_minutes" required value="{{ old('lead_minutes', auth()->user()->lead_minutes) }}"></label>
    </div>
    <p class="muted">Подстановки <code>{title}</code>, <code>{category}</code>, <code>{start}</code>, <code>{twitch}</code>, <code>{vod}</code></p>
    @foreach(['planned' => 'Предстоящая трансляция', 'live' => 'Начало эфира', 'finished' => 'Завершение', 'cancelled' => 'Отмена'] as $state => $label)
        <label>{{ $label }}<textarea name="templates[{{ $state }}]" rows="3" maxlength="3000">{{ old('templates.'.$state, auth()->user()->templates[$state] ?? $defaults[$state]) }}</textarea></label>
    @endforeach
    <button>Сохранить шаблоны</button>
</form>
@endsection
