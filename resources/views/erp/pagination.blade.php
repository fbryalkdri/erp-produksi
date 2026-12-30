@if ($paginator->hasPages())
    <nav class="pagination" aria-label="Halaman hasil">
        @if ($paginator->onFirstPage()) <span></span> @else <a href="{{ $paginator->previousPageUrl() }}" rel="prev">Sebelumnya</a> @endif
        <span>{{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>
        @if ($paginator->hasMorePages()) <a href="{{ $paginator->nextPageUrl() }}" rel="next">Berikutnya</a> @else <span></span> @endif
    </nav>
@endif
