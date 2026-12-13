@if($pages->hasPages())
    <nav class="pagination" aria-label="Страницы">
        @if($pages->previousPageUrl())<a href="{{ $pages->withQueryString()->previousPageUrl() }}">← Назад</a>@endif
        <span>{{ $pages->currentPage() }} / {{ $pages->lastPage() }}</span>
        @if($pages->nextPageUrl())<a href="{{ $pages->withQueryString()->nextPageUrl() }}">Далее →</a>@endif
    </nav>
@endif
