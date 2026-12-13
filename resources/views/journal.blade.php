@extends('layout')
@section('title', 'Журнал')
@section('content')
<h1>Журнал</h1>
<section class="panel table-wrap">
    <h2>Публикации</h2>
    @php($labels = ['sent' => 'Отправлено', 'pending' => 'В очереди', 'sending' => 'Отправляется', 'failed' => 'Ошибка', 'skipped' => 'Пропущено', 'uncertain' => 'Результат не подтверждён'])
    <table>
        <thead><tr><th>Трансляция</th><th>Сообщение</th><th>Результат</th><th>Действие</th></tr></thead>
        <tbody>
        @forelse($deliveries as $delivery)
            <tr>
                <td>{{ $delivery->title ?? 'Внеплановая трансляция' }}</td>
                <td>{{ $delivery->kind === 'post' ? 'Основной пост' : 'Уведомление о старте' }}</td>
                <td>{{ $labels[$delivery->status] ?? $delivery->status }}
                    @if($delivery->error)<small>{{ $delivery->error }}</small>@endif
                </td>
                <td>
                    @if(in_array($delivery->status, ['failed', 'uncertain']))
                    <form method="post" action="/journal/{{ $delivery->id }}/retry" class="stack">
                        @csrf<label class="check"><input type="checkbox" name="confirm" required>Проверил публикацию в канале</label>
                        <button class="secondary">Повторить отправку</button>
                    </form>
                    @endif
                </td>
            </tr>
        @empty<tr><td colspan="4">Публикаций пока нет.</td></tr>
        @endforelse
        </tbody>
    </table>
    @include('pager', ['pages' => $deliveries])
</section>
<section class="panel table-wrap">
    <h2>События интеграций</h2>
    <table>
        <thead><tr><th>Время</th><th>Операция</th><th>Результат</th></tr></thead>
        <tbody>
        @forelse($activity as $item)
            <tr><td>{{ \Illuminate\Support\Carbon::parse($item->created_at)->timezone(auth()->user()->timezone)->format('d.m H:i:s') }}</td><td>{{ $item->action }}</td><td>{{ $item->detail }}</td></tr>
        @empty<tr><td colspan="3">Событий пока нет.</td></tr>
        @endforelse
        </tbody>
    </table>
    @include('pager', ['pages' => $activity])
</section>
@endsection
