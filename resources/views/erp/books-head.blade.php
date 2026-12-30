{{-- Heading and tabs shared by every Pembukuan page. $active is the tab key; a page may add buttons in @section('book-actions'). --}}
@php($bookTabs = \App\Domain\Erp\Books::tabs())
<header class="page-head books-head">
    <div>
        <h1>Pembukuan</h1>
        <p class="muted">{{ $bookTabs[$active]['note'] ?? '' }}</p>
    </div>
    @hasSection('book-actions')<div class="page-actions no-print">@yield('book-actions')</div>@endif
</header>
<nav class="tabs books-tabs" aria-label="Pilih buku">
    @foreach($bookTabs as $key => $tab)
        <a class="tab" href="{{ $tab['url'] }}" @if($key === $active) aria-current="page" @endif>{{ $tab['label'] }}</a>
    @endforeach
</nav>
