@extends('layout')
@section('title', 'Пользователи')
@section('content')
<h1>Пользователи</h1>
<section class="panel table-wrap">
    <table>
        <thead><tr><th>Имя</th><th>Почта</th><th>Роль</th><th>Доступ</th></tr></thead>
        <tbody>
        @foreach($users as $account)
            <tr><td>{{ $account->name }}</td><td>{{ $account->email }}</td>
                <td>{{ $account->role === 'admin' ? 'Администратор' : 'Стример' }}</td>
                <td>@if($account->role === 'streamer')
                    <form method="post" action="/admin/users/{{ $account->id }}/toggle">
                        @csrf<button class="secondary">{{ $account->disabled ? 'Разблокировать' : 'Заблокировать' }}</button>
                    </form>
                @else<span class="muted">Активен</span>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    @include('pager', ['pages' => $users])
</section>
@endsection
