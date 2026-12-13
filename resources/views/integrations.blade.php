@extends('layout')
@section('title', 'Интеграции')
@section('content')
<h1>Интеграции</h1>
<div class="columns">
    <section class="panel stack">
        <h2>Twitch</h2>
        <p>{{ $channel->twitch_login ? 'Канал '.$channel->twitch_login : 'Канал не подключён' }}</p>
        <a class="button" href="/integrations/twitch/connect">{{ $channel->twitch_login ? 'Переподключить Twitch' : 'Подключить Twitch' }}</a>
        @if($channel->broadcaster_id)
            <p class="muted">Подписки EventSub зарегистрированы: {{ (int) (bool) $channel->online_subscription + (int) (bool) $channel->offline_subscription }} из 2</p>
            <form method="post" action="/integrations/twitch/subscribe">
                @csrf<button class="secondary">Зарегистрировать подписки</button>
            </form>
        @endif
    </section>
    <section class="panel">
        <h2>Telegram</h2>
        @if($channel->chat_id)<p>Подключён канал {{ $channel->chat_id }}</p>@endif
        <p class="muted">Добавьте своего бота администратором канала с правом публикации.</p>
        <form method="post" action="/integrations/telegram" class="stack">
            @csrf
            <label>Токен бота<input name="bot_token" required type="password" autocomplete="off"></label>
            <label>Канал<input name="chat" placeholder="@название или числовой ID" required value="{{ old('chat') }}"></label>
            <button>Проверить и подключить</button>
        </form>
    </section>
</div>
@endsection
