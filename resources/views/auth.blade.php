@extends('layout')
@section('title', $register ? 'Регистрация' : 'Вход')
@section('content')
<section class="panel auth-panel">
    <h1>{{ $register ? 'Создать кабинет' : 'Войти в кабинет' }}</h1>
    <form method="post" action="{{ $register ? '/register' : '/login' }}" class="stack">
        @csrf
        @if($register)<label>Имя<input name="name" required maxlength="80" autocomplete="name" value="{{ old('name') }}"></label>@endif
        <label>Электронная почта<input type="email" name="email" required autocomplete="email" value="{{ old('email') }}"></label>
        <label>Пароль<input type="password" name="password" required autocomplete="{{ $register ? 'new-password' : 'current-password' }}" @if($register) minlength="10" @endif></label>
        @if($register)<label>Повторите пароль<input type="password" name="password_confirmation" required autocomplete="new-password"></label>@endif
        <button>{{ $register ? 'Зарегистрироваться' : 'Войти' }}</button>
    </form>
    <p><a href="{{ $register ? '/login' : '/register' }}">{{ $register ? 'Уже есть кабинет' : 'Создать учётную запись' }}</a></p>
</section>
@endsection
