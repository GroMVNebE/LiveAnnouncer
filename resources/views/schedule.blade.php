@extends('layout')
@section('title', 'Расписание')
@section('content')
<div class="heading">
    <div><h1>Расписание</h1><p class="muted">Часовой пояс {{ auth()->user()->timezone }}</p></div>
    @if($channel->broadcaster_id)
    <form method="post" action="/integrations/twitch/sync">@csrf<button class="secondary">Импортировать из Twitch</button></form>
    @else
    <a class="button secondary" href="/integrations">Подключить Twitch</a>
    @endif
</div>
<div class="panel table-wrap">
    <table>
        <thead><tr><th>Трансляция</th><th>Начало</th><th>Длительность</th><th>Расписание</th><th>Действие</th></tr></thead>
        <tbody>
        @forelse($slots as $slot)
            <tr>
                <td><strong>{{ $slot->title }}</strong>@if($slot->category_name)<small>{{ $slot->category_name }}</small>@endif</td>
                <td>{{ \Illuminate\Support\Carbon::parse($slot->starts_at)->timezone(auth()->user()->timezone)->format('d.m.Y H:i') }}</td>
                <td>{{ (strtotime($slot->ends_at) - strtotime($slot->starts_at)) / 60 }} мин</td>
                <td><span class="tag">{{ $slot->cancelled ? 'Отменена' : ($slot->recurring ? 'Еженедельная · Twitch' : ($slot->external_id ? 'Разовая · Twitch' : 'Локальная')) }}</span></td>
                <td>@if(!$slot->cancelled && strtotime($slot->starts_at) > now()->timestamp)<a href="/schedule/{{ $slot->id }}/edit">Открыть</a>@else<span class="muted">—</span>@endif</td>
            </tr>
        @empty
            <tr><td colspan="5">Нет запланированных трансляций. Добавьте запись или импортируйте расписание Twitch.</td></tr>
        @endforelse
        </tbody>
    </table>
    @include('pager', ['pages' => $slots])
</div>
<div class="columns">
    <section class="panel">
        <h2>Разовая трансляция</h2>
        <form method="post" action="/schedule" class="stack">@csrf
            @include('slot-fields')
            <button>Добавить в расписание</button>
        </form>
    </section>
    @if($channel->access_token)
    <section class="panel">
        <h2>Еженедельная серия</h2>
        <p class="muted">Twitch берёт день недели и время из формы. Первый выпуск может появиться раньше указанной даты.</p>
        <form method="post" action="/twitch/schedule/series" class="stack">@csrf
            @include('slot-fields', ['series' => true])
            <button>Создать в Twitch</button>
        </form>
    </section>
    @endif
</div>
@endsection
