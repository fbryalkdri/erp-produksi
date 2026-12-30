@if (session('status'))
    <div class="toast-region">
        <div class="toast" role="status" data-toast>
            <span class="toast-icon">@include('erp.icon', ['name' => 'circle-check'])</span>
            <p>{{ session('status') }}</p>
            <button type="button" class="toast-close" data-dismiss aria-label="Tutup notifikasi">@include('erp.icon', ['name' => 'x'])</button>
        </div>
    </div>
@endif
@if ($errors->any())
    <div class="alert error" role="alert">
        @include('erp.icon', ['name' => 'circle-alert'])
        <div>
            @if ($errors->count() === 1)
                <p>{{ $errors->first() }}</p>
            @else
                <strong>Periksa {{ $errors->count() }} isian berikut.</strong>
                <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            @endif
        </div>
    </div>
@endif
