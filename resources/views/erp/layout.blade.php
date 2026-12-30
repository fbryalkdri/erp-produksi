<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'CONTOH PRODUKSI ERP')</title>
    <link rel="stylesheet" href="{{ asset('erp.css') }}?v={{ filemtime(public_path('erp.css')) }}">
    <link rel="icon" type="image/png" href="{{ asset('brand/favicon.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('brand/apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <meta name="theme-color" content="#ffffff">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <script src="{{ asset('erp.js') }}?v={{ filemtime(public_path('erp.js')) }}" defer></script>
    <script src="{{ asset('session-idle.js') }}?v={{ filemtime(public_path('session-idle.js')) }}" defer></script>
    @stack('scripts')
</head>
<body data-login-url="{{ route('login') }}" data-activity-url="{{ route('session.activity') }}" data-account-id="{{ auth()->id() }}" data-account-name="{{ auth()->user()->name }}"@if(in_array(auth()->user()->role, \App\Domain\Erp\PushNotifications::ORDER_ROLES, true) && \App\Domain\Erp\PushNotifications::ready()) data-push-key="{{ app(\App\Domain\Erp\PushNotifications::class)->keys()['public'] }}" data-push-worker="{{ asset('sw.js') }}" data-push-subscribe="{{ route('push.subscribe') }}" data-push-test="{{ route('push.test') }}"@endif>
<a class="skip" href="#content">Lewati ke konten</a>
<div class="shell">
    <aside class="sidebar">
        <a class="wordmark" href="{{ route('dashboard') }}"><img class="logo" src="{{ asset('brand/logo.png') }}" alt="CONTOH PRODUKSI" width="665" height="240"></a>
        @php
            $user = auth()->user();
            $module = request()->route('module');
            $navGroups = [
                ['label' => null, 'items' => [
                    ['label' => 'Dashboard', 'icon' => 'dashboard', 'route' => route('dashboard'), 'active' => request()->routeIs('dashboard'), 'show' => true],
                    ['label' => 'Laporan', 'icon' => 'chart', 'route' => route('reports.show', 'orders'), 'active' => request()->routeIs('reports.*') && ! \App\Domain\Erp\Books::isOpen(), 'show' => $user->can('sales.manage')],
                ]],
                ['label' => 'Penjualan', 'items' => [
                    ['label' => 'Order', 'icon' => 'clipboard', 'route' => route('sales-orders.index'), 'active' => request()->routeIs('sales-orders.*', 'quotations.*', 'deliveries.*') || (request()->routeIs('work-orders.*') && ! $user->can('production.assigned')), 'show' => $user->canAny(['sales.manage', 'sales.view_assigned'])],
                    ['label' => $user->can('inventory.view') ? 'Produk & stok' : 'Produk', 'icon' => 'package', 'route' => route('master.index', 'products'), 'active' => $module === 'products' || request()->routeIs('products.*', 'inventory.*', 'stock-counts.*'), 'show' => $user->can('catalog.view')],
                    ['label' => 'Prospek', 'icon' => 'users', 'route' => route('crm.pipeline'), 'active' => request()->routeIs('crm.*') || $module === 'leads', 'show' => $user->can('crm.manage')],
                    ['label' => 'Customer', 'icon' => 'building', 'route' => route('master.index', 'customers'), 'active' => $module === 'customers', 'show' => $user->can('customers.manage')],
                    ['label' => 'Vendor', 'icon' => 'store', 'route' => route('master.index', 'vendors'), 'active' => $module === 'vendors', 'show' => $user->can('purchasing.manage')],
                ]],
                ['label' => 'Produksi & gudang', 'items' => [
                    ['label' => 'Produksi', 'icon' => 'factory', 'route' => route('work-orders.index'), 'active' => request()->routeIs('work-orders.*'), 'show' => $user->can('production.assigned')],
                    ['label' => 'Pengiriman', 'icon' => 'truck', 'route' => route('deliveries.index'), 'active' => request()->routeIs('deliveries.*'), 'show' => false],
                    ['label' => 'Persediaan', 'icon' => 'warehouse', 'route' => route('inventory.index'), 'active' => request()->routeIs('inventory.*', 'stock-counts.*'), 'show' => $user->canAny(['inventory.view', 'inventory.view_assigned']) && ! ($user->can('catalog.view') && $user->can('inventory.view'))],
                ]],
                ['label' => 'Akuntansi', 'items' => [
                    ['label' => 'Keuangan', 'icon' => 'wallet', 'route' => route('finance.dashboard'), 'active' => request()->routeIs('finance.dashboard'), 'show' => $user->can('finance.dashboard')],
                    ['label' => 'Invoice', 'icon' => 'receipt', 'route' => route('invoices.index'), 'active' => request()->routeIs('invoices.*'), 'show' => $user->can('invoice.draft')],
                    ['label' => 'Biaya Operasional', 'icon' => 'cart', 'route' => route('purchase-orders.index'), 'active' => request()->routeIs('purchase-orders.*', 'odoo-import.purchase.*'), 'show' => $user->can('purchasing.manage')],
                    ['label' => 'Tagihan', 'icon' => 'banknote', 'route' => route('general-bills.index'), 'active' => request()->routeIs('general-bills.*'), 'show' => $user->can('purchasing.manage')],
                    ['label' => 'Pembukuan', 'icon' => 'book-open', 'route' => \App\Domain\Erp\Books::home() ?? '#', 'active' => \App\Domain\Erp\Books::isOpen(), 'show' => \App\Domain\Erp\Books::home() !== null],
                ]],
                ['label' => 'Pengaturan', 'items' => [
                    ['label' => 'Impor data', 'icon' => 'upload', 'route' => route('odoo-import.index'), 'active' => request()->routeIs('odoo-import.*'), 'show' => $user->can('odoo.upload')],
                    ['label' => 'Pengguna', 'icon' => 'user-cog', 'route' => route('settings.users'), 'active' => request()->routeIs('settings.users*'), 'show' => $user->can('users.manage_basic')],
                    ['label' => 'Backup', 'icon' => 'database', 'route' => route('settings.backup'), 'active' => request()->routeIs('settings.backup*'), 'show' => $user->can('backup.manage')],
                    ['label' => 'Audit', 'icon' => 'history', 'route' => route('settings.audit'), 'active' => request()->routeIs('settings.audit'), 'show' => $user->can('audit.view')],
                ]],
            ];
            $masterModule = request()->routeIs('products.*') ? 'products' : $module;
            $masterSearch = ['customers' => 'Cari nama, email, atau telepon customer…', 'vendors' => 'Cari nama atau kontak vendor…',
                'products' => 'Cari nama produk…', 'leads' => 'Cari nama prospek atau kontak…'];
            $searchTargets = [
                [request()->routeIs('quotations.*'), 'sales.manage', fn () => route('quotations.index'), 'Cari nomor penawaran atau customer…'],
                [request()->routeIs('sales-orders.*'), ['sales.manage', 'sales.view_assigned'], fn () => route('sales-orders.index'), 'Cari nomor order atau customer…'],
                [request()->routeIs('work-orders.*'), ['production.manage', 'production.assigned', 'production.view'], fn () => route('work-orders.index'), 'Cari work order, produk, atau nomor order…'],
                [request()->routeIs('deliveries.*'), ['delivery.manage', 'delivery.view'], fn () => route('deliveries.index'), 'Cari surat jalan, customer, atau barang…'],
                [request()->routeIs('purchase-orders.*', 'expenses.create', 'odoo-import.purchase.*'), 'purchasing.manage', fn () => route('purchase-orders.index'), 'Cari biaya, vendor, atau barang…'],
                [request()->routeIs('general-bills.*'), 'purchasing.manage', fn () => route('general-bills.index'), 'Cari tagihan atau pemasok…'],
                [request()->routeIs('inventory.movements'), 'inventory.manage', fn () => route('inventory.movements'), 'Cari nama barang atau SKU di mutasi…'],
                [request()->routeIs('inventory.*', 'stock-counts.*'), ['inventory.view', 'inventory.view_assigned'], fn () => route('inventory.index'), 'Cari nama barang atau SKU…'],
                [request()->routeIs('invoices.*'), 'invoice.draft', fn () => route('invoices.index'), 'Cari invoice, customer, atau order…'],
                [request()->routeIs('payments.*'), 'finance.post', fn () => route('payments.index'), 'Cari pembayaran, customer, atau vendor…'],
                [request()->routeIs('accounting.operations'), 'finance.post', fn () => route('accounting.operations'), 'Cari nama, jenis, atau nomor biaya…'],
                [request()->routeIs('accounting.journals*'), ['finance.view_ledger', 'finance.manage_accounts', 'import.manage'], fn () => route('accounting.journals'), 'Cari jurnal…'],
                [isset($masterSearch[$masterModule]) && (request()->routeIs('master.*') || request()->routeIs('products.*')), null, fn () => route('master.index', $masterModule), $masterSearch[$masterModule] ?? ''],
                [request()->routeIs('settings.users*'), 'users.manage_basic', fn () => route('settings.users'), 'Cari nama atau email pengguna…'],
                [request()->routeIs('settings.audit'), 'audit.view', fn () => route('settings.audit'), 'Cari pengguna atau aktivitas…'],
            ];
            $searchTarget = null;
            foreach ($searchTargets as [$matches, $ability, $url, $placeholder]) {
                if ($matches && ($ability === null || $user->canAny((array) $ability))) {
                    $searchTarget = ['url' => $url(), 'placeholder' => $placeholder];
                    break;
                }
            }
            if ($searchTarget === null && $user->can('sales.manage')) {
                $searchTarget = ['url' => route('sales-orders.index'), 'placeholder' => 'Cari order atau customer…'];
            }
            $searchHere = $searchTarget !== null && rtrim(url()->current(), '/') === rtrim($searchTarget['url'], '/');
        @endphp
        <nav aria-label="Menu utama">
            @foreach($navGroups as $group)
                @php($links = array_filter($group['items'], fn (array $item): bool => $item['show']))
                @continue($links === [])
                @if($group['label'] === null)
                    <div class="nav-group nav-top">
                        @foreach($links as $item)<a href="{{ $item['route'] }}" @if($item['active']) aria-current="page" @endif>@include('erp.icon', ['name' => $item['icon']]){{ $item['label'] }}</a>@endforeach
                    </div>
                @else
                    @php($hasCurrent = collect($links)->contains('active', true))
                    <details class="nav-group" data-nav-group="{{ \Illuminate\Support\Str::slug($group['label']) }}" @if($hasCurrent) open data-nav-current @endif>
                        <summary class="nav-label">{{ $group['label'] }}</summary>
                        @foreach($links as $item)<a href="{{ $item['route'] }}" @if($item['active']) aria-current="page" @endif>@include('erp.icon', ['name' => $item['icon']]){{ $item['label'] }}</a>@endforeach
                    </details>
                @endif
            @endforeach
            <form class="nav-logout" method="post" action="{{ route('logout') }}">@csrf <button type="submit">@include('erp.icon', ['name' => 'log-out'])Keluar</button></form>
        </nav>
        <div class="identity">
            <a class="user-chip" href="{{ route('settings.profile') }}" @if(request()->routeIs('settings.profile')) aria-current="page" @endif>
                @include('erp.avatar', ['name' => auth()->user()->name])
                <span><strong>{{ auth()->user()->name }}</strong><small>Profil</small></span>
            </a>
            <button type="button" class="push-toggle" data-push-toggle hidden aria-label="Aktifkan notifikasi order" data-tooltip="Notifikasi order">@include('erp.icon', ['name' => 'bell'])</button>
            <form method="post" action="{{ route('logout') }}">@csrf <button type="submit" aria-label="Keluar" data-tooltip="Keluar">@include('erp.icon', ['name' => 'log-out'])<span>Keluar</span></button></form>
        </div>
    </aside>
    @php($allLinks = collect($navGroups)->flatMap(fn (array $group) => $group['items'])->filter(fn (array $item) => $item['show'])->values())
    @php($tabLinks = $allLinks->whereIn('label', ['Dashboard', 'Order', 'Produk & stok', 'Produk', 'Produksi', 'Invoice', 'Tagihan'])->take(4))
    @php($moreActive = $allLinks->contains(fn (array $item) => $item['active'] && ! $tabLinks->contains('label', $item['label'])))
    <nav class="tabbar" aria-label="Menu cepat">
        @foreach($tabLinks as $item)<a href="{{ $item['route'] }}" @if($item['active']) aria-current="page" @endif>@include('erp.icon', ['name' => $item['icon']])<span>{{ $item['label'] === 'Produk & stok' ? 'Produk' : $item['label'] }}</span></a>@endforeach
        <button type="button" class="tabbar-more" data-menu-toggle aria-expanded="false" aria-label="Menu" @if($moreActive) aria-current="page" @endif><span class="tabbar-icon is-open">@include('erp.icon', ['name' => 'menu'])</span><span class="tabbar-icon is-close">@include('erp.icon', ['name' => 'x'])</span><span data-menu-label>Menu</span></button>
    </nav>
    <div class="menu-backdrop" data-menu-close hidden></div>
    <main id="content" tabindex="-1">
        @if($searchTarget && ($searchHere || request()->routeIs('dashboard')))
        <header class="topbar">
                <form class="search" role="search" method="get" action="{{ $searchTarget['url'] }}">
                    @include('erp.icon', ['name' => 'search'])
                    <label class="sr-only" for="global-search">{{ rtrim($searchTarget['placeholder'], '…') }}</label>
                    <input id="global-search" type="search" name="q" maxlength="120" placeholder="{{ $searchTarget['placeholder'] }}" value="{{ $searchHere ? request('q') : '' }}" autocomplete="off" data-global-search>
                    <kbd aria-hidden="true">Ctrl K</kbd>
                </form>
        </header>
        @endif
        @include('erp.notices')
        @yield('content')
    </main>
</div>
<dialog class="confirm-dialog" data-confirm-dialog aria-labelledby="confirm-title" aria-describedby="confirm-detail">
    <form method="dialog">
        <span class="confirm-icon" aria-hidden="true">
            <span data-confirm-icon="default">@include('erp.icon', ['name' => 'info'])</span>
            <span data-confirm-icon="danger" hidden>@include('erp.icon', ['name' => 'alert'])</span>
        </span>
        <div class="confirm-copy">
            <h2 id="confirm-title" data-confirm-title></h2>
            <p id="confirm-detail" class="muted" data-confirm-detail hidden></p>
        </div>
        <div class="confirm-actions">
            <button type="submit" value="cancel" class="secondary" data-confirm-cancel>Batal</button>
            <button type="submit" value="confirm" data-confirm-accept>Lanjutkan</button>
        </div>
    </form>
</dialog>
</body>
</html>
