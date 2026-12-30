<form method="post" action="{{ route('products.variant.archive', $variantId) }}"
    @unless($archived) data-confirm="Arsipkan {{ $variantName }}? Varian bisa dipulihkan dari filter Diarsipkan." @endunless>
    @csrf @method('PATCH')
    <input type="hidden" name="archived" value="{{ $archived ? 0 : 1 }}">
    @if($archived)
        <button class="secondary">Pulihkan</button>
    @elseif($compact)
        <button class="icon-button" aria-label="Arsipkan {{ $variantName }}" title="Arsipkan">@include('erp.icon', ['name' => 'archive'])</button>
    @else
        <button class="secondary">@include('erp.icon', ['name' => 'archive'])Arsipkan</button>
    @endif
</form>
