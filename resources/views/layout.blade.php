<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') — Эфир</title>
    <link rel="stylesheet" href="/app.css">
</head>
<body>
<header class="header">
    <div class="shell topbar">
        <a class="brand" href="/">Эфир<span>●</span></a>
        @auth
            <nav aria-label="Основная навигация">
                <a href="/" @if(request()->routeIs('schedule')) aria-current="page" @endif>Расписание</a>
                <a href="/integrations" @if(request()->routeIs('integrations')) aria-current="page" @endif>Интеграции</a>
                <a href="/templates" @if(request()->routeIs('templates')) aria-current="page" @endif>Шаблоны</a>
                <a href="/journal" @if(request()->routeIs('journal')) aria-current="page" @endif>Журнал</a>
                @if(auth()->user()->role === 'admin')<a href="/admin/users">Пользователи</a>@endif
            </nav>
            <form method="post" action="/logout">@csrf<button class="subtle">Выйти</button></form>
        @endauth
    </div>
</header>
<main class="shell">
    @if(session('notice'))<p role="status" class="notice">{{ session('notice') }}</p>@endif
    @if($errors->any())
        <div role="alert" class="alert">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif
    @yield('content')
</main>
</body>
</html>
