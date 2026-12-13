@extends('layout')
@section('title', 'Трансляция')
@section('content')
<a href="/">← Расписание</a>
<h1>{{ $slot->title }}</h1>
<div class="columns">
    <section class="panel">
        <h2>{{ $slot->recurring ? 'Редактирование серии' : 'Редактирование записи' }}</h2>
        @if($slot->recurring)<p class="muted">Изменения затронут всю серию. Чтобы перенести серию, создайте новую и удалите прежнюю.</p>@endif
        <form method="post" action="{{ $slot->external_id ? '/twitch/schedule/update/'.$slot->id : '/schedule/'.$slot->id }}" class="stack">
            @csrf
            @unless($slot->external_id)@method('PATCH')@endunless
            @include('slot-fields')
            <button>Сохранить</button>
        </form>
    </section>
    <section class="panel stack">
        <h2>Действия</h2>
        @if($slot->external_id)
            @if(!$slot->recurring || strtotime($slot->starts_at) <= now()->addWeek()->timestamp)
            <form method="post" action="/twitch/schedule/cancel/{{ $slot->id }}">
                @csrf<button class="secondary">Отменить выпуск</button>
            </form>
            @endif
            <form method="post" action="/twitch/schedule/delete/{{ $slot->id }}" class="stack">
                @csrf
                <label class="check"><input type="checkbox" name="confirm" required>Подтверждаю удаление {{ $slot->recurring ? 'всей серии' : 'записи' }} из Twitch</label>
                <button class="danger">Удалить {{ $slot->recurring ? 'серию' : 'запись' }}</button>
            </form>
        @else
            <form method="post" action="/twitch/schedule/export/{{ $slot->id }}" class="stack">
                @csrf<button class="secondary">Экспортировать в Twitch</button>
                <small>Для аккаунтов Affiliate и Partner</small>
            </form>
            <form method="post" action="/schedule/{{ $slot->id }}">
                @csrf @method('DELETE')<button class="danger">Убрать из расписания</button>
            </form>
        @endif
    </section>
</div>
@endsection
