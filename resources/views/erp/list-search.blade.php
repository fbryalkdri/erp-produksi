{{-- Form pencarian daftar; kotak cari di topbar mengisi form ini lewat erp.js. --}}
<form data-live-search method="get" class="{{ ($flat ?? false) ? 'filters' : 'panel filters' }}" role="search">
    @foreach(($keep ?? []) as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
    <label>{{ $label }} <input type="search" name="q" maxlength="120" value="{{ request('q') }}" autocomplete="off"></label>
</form>
