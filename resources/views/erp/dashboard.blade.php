@extends('erp.layout')
@section('title', 'Dashboard | CONTOH PRODUKSI')
@section('content')
    @php
        $hour = now('Asia/Pontianak')->hour;
        $greeting = match (true) { $hour < 11 => 'Selamat pagi', $hour < 15 => 'Selamat siang', $hour < 18 => 'Selamat sore', default => 'Selamat malam' };
        $firstName = \Illuminate\Support\Str::of(auth()->user()->name)->squish()->before(' ')->value() ?: auth()->user()->name;
        $activeFilters = collect($chosenFilters)->except(request()->query->has('bulan') ? [] : ['from', 'to'])->filter(fn ($value) => filled($value))->count();
        $chartMonth = \Carbon\CarbonImmutable::parse($filters['to'] ?? $today)->locale('id')->translatedFormat('F Y');
        $shortMoney = fn (int|float $value): string => match (true) {
            $value >= 1_000_000_000 => 'Rp'.number_format($value / 1_000_000_000, 1, ',', '.').' M',
            $value >= 1_000_000 => 'Rp'.number_format($value / 1_000_000, 1, ',', '.').' jt',
            $value >= 1_000 => 'Rp'.number_format($value / 1_000, 0, ',', '.').' rb',
            default => 'Rp'.number_format($value, 0, ',', '.'),
        };

        /* Sales trend chart geometry (SVG user units). */
        $chart = null;
        if (count($salesTrend) > 0) {
            $width = 640; $height = 200; $top = 12;
            $peak = max(1, max(array_column($salesTrend, 'value')));
            $scaleMax = $peak * 1.15;
            $step = $width / max(1, count($salesTrend) - 1);
            $points = collect($salesTrend)->values()->map(fn ($point, $index) => [
                'x' => round($index * $step, 2),
                'y' => round($top + ($height - $top) * (1 - $point['value'] / $scaleMax), 2),
            ] + $point);
            $line = 'M'.$points[0]['x'].','.$points[0]['y'];
            for ($i = 0; $i < $points->count() - 1; $i++) {
                $p0 = $points[max(0, $i - 1)]; $p1 = $points[$i]; $p2 = $points[$i + 1]; $p3 = $points[min($points->count() - 1, $i + 2)];
                $c1x = round($p1['x'] + ($p2['x'] - $p0['x']) / 6, 2); $c1y = round(min($height, max($top, $p1['y'] + ($p2['y'] - $p0['y']) / 6)), 2);
                $c2x = round($p2['x'] - ($p3['x'] - $p1['x']) / 6, 2); $c2y = round(min($height, max($top, $p2['y'] - ($p3['y'] - $p1['y']) / 6)), 2);
                $line .= " C{$c1x},{$c1y} {$c2x},{$c2y} {$p2['x']},{$p2['y']}";
            }
            $best = $points->sortByDesc('value')->first();
            $chart = [
                'width' => $width, 'height' => $height, 'step' => $step, 'points' => $points, 'line' => $line,
                'area' => $line." L{$width},{$height} L0,{$height} Z",
                'best' => $best['value'] > 0 ? $best : null,
                'ticks' => [$scaleMax, $scaleMax / 2, 0],
                'total' => array_sum(array_column($salesTrend, 'value')),
                'orders' => array_sum(array_column($salesTrend, 'orders')),
            ];
        }
    @endphp

    <header class="page-head">
        <div>
            <h1 class="greeting">{{ $greeting }}, <strong>{{ $firstName }}!</strong></h1>
            <p class="muted">Ringkasan operasional · {{ \Carbon\CarbonImmutable::parse($today)->locale('id')->translatedFormat('l, d F Y') }}</p>
        </div>
        <div class="page-actions">
            @include('erp.page-guide', ['page' => 'dashboard'])
        @if($canSales)
                <details class="filter-menu" @if($activeFilters) open @endif>
                    <summary class="button secondary">@include('erp.icon', ['name' => 'filter'])Filter @if($activeFilters)<span class="count-pill">{{ $activeFilters }}</span>@endif</summary>
                    <form data-auto-submit data-auto-submit-delay="5000" class="panel filters" method="get" aria-label="Filter dashboard">
                        <p class="muted filter-help">Filter diterapkan 5 detik setelah Anda berhenti mengisi.</p>
                        @include('erp.month-filter', ['from' => $filters['from'] ?? '', 'monthLabel' => 'Bulan order'])
                        <label>Customer <select name="customer"><option value="">Semua</option>@foreach($customerOptions as $id=>$name)<option value="{{ $id }}" @selected((string)$id === ($filters['customer'] ?? ''))>{{ $name }}</option>@endforeach</select></label>
                        <label>SKU <input type="search" name="sku" value="{{ $filters['sku'] ?? '' }}"></label>
                        <label>PIC <select name="pic"><option value="">Semua</option>@foreach($picOptions as $id=>$name)<option value="{{ $id }}" @selected((string)$id === ($filters['pic'] ?? ''))>{{ $name }}</option>@endforeach</select></label>
                        <label>Status <select name="status"><option value="">Semua</option>@foreach(['draft'=>'Draft','confirmed'=>'Dikonfirmasi','pengerjaan'=>'Pengerjaan','siap_kirim'=>'Siap kirim','pengantaran'=>'Pengantaran','selesai'=>'Selesai','cancelled'=>'Batal'] as $key=>$label)<option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
                        @if($activeFilters)<div class="filter-actions"><a class="button secondary" href="{{ route('dashboard') }}">Reset</a></div>@endif
                    </form>
                </details>
                <a class="button" href="{{ route('sales-orders.create') }}">@include('erp.icon', ['name' => 'plus'])Buat order</a>
        @endif
        </div>
    </header>
    @can('backup.manage')
        @if(\App\Http\Controllers\BackupController::isLate())
            <p class="notice error">Belum ada backup dalam 2 hari terakhir. <a href="{{ route('settings.backup') }}">Buka halaman Backup</a></p>
        @endif
    @endcan


    @foreach($groups as $group => $cards)
        <section class="kpi-group" aria-label="{{ $group }}">
            <h2>{{ $group === 'Kinerja' ? 'Kinerja '.$chartMonth : ($group === 'Uang' ? 'Uang '.$chartMonth : $group) }}</h2>
            <dl class="kpi-grid compact">
                @foreach($cards as $card)
                    <div @class(['kpi', 'hero' => $card['label'] === 'Omzet', 'is-alert' => $card['alert'], 'is-link' => $card['url']])>
                        <dt><span>@if($card['url'])<a class="kpi-link" href="{{ $card['url'] }}">{{ $card['label'] }}</a>@else{{ $card['label'] }}@endif</span><span class="kpi-icon">@include('erp.icon', ['name' => $card['icon']])</span></dt>
                        <dd>
                            <span class="kpi-value tabular" @if($card['format'] === 'money' && $card['value'] !== null) title="Rp{{ number_format($card['value'], 0, ',', '.') }}" @endif>{{ $card['value'] === null ? '—' : match($card['format']) { 'money' => ($card['value'] < 0 ? '−' : '').$shortMoney(abs($card['value'])), 'percent' => number_format($card['value'], 1, ',', '.').'%', default => number_format($card['value'], 0, ',', '.') } }}</span>
                            @if($card['note'])<span class="kpi-sub">{{ $card['note'] }}</span>@endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        </section>
    @endforeach

    @if($canSales)
        <section class="panel chart-panel dashboard-chart" aria-labelledby="sales-trend">
                <div class="panel-title">
                    <h2 id="sales-trend">Nilai order bulan {{ $chartMonth }}</h2>
                    @if($chart)<p class="muted tabular">{{ $shortMoney($chart['total']) }} · {{ number_format($chart['orders'], 0, ',', '.') }} order</p>@endif
                </div>
                @if($chart && $chart['total'] > 0)
                    <figure class="trend-chart">
                        <div class="trend-axis tabular" aria-hidden="true">@foreach($chart['ticks'] as $tick)<span>{{ $shortMoney($tick) }}</span>@endforeach</div>
                        @php
                            $trendPoints = $chart['points']->map(fn ($point) => [
                            'x' => round($point['x'] / $chart['width'] * 100, 3),
                            'y' => round($point['y'] / $chart['height'] * 100, 3),
                            'date' => \Carbon\CarbonImmutable::parse($point['date'])->locale('id')->translatedFormat('l, d M Y'),
                            'value' => 'Rp'.number_format($point['value'], 0, ',', '.'),
                            'orders' => number_format($point['orders'], 0, ',', '.').' order',
                        ])->values();
                        @endphp
                        <div class="trend-plot" data-trend-chart data-points='@json($trendPoints)' tabindex="0" aria-label="Grafik nilai order harian. Arahkan kursor atau gunakan tombol panah kiri dan kanan untuk melihat detail per hari.">
                            <svg viewBox="0 0 {{ $chart['width'] }} {{ $chart['height'] }}" preserveAspectRatio="none" role="img" aria-label="Nilai order harian sejak tanggal 1 {{ $chartMonth }}, total {{ $shortMoney($chart['total']) }}">
                                <defs><linearGradient id="trend-fill" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="currentColor" stop-opacity=".16"/><stop offset="1" stop-color="currentColor" stop-opacity="0"/></linearGradient></defs>
                                @foreach([0, .5, 1] as $grid)<line class="grid" x1="0" x2="{{ $chart['width'] }}" y1="{{ 12 + (200 - 12) * $grid }}" y2="{{ 12 + (200 - 12) * $grid }}"/>@endforeach
                                <path class="area" d="{{ $chart['area'] }}" fill="url(#trend-fill)"/>
                                <path class="line" d="{{ $chart['line'] }}"/>
                                @if($chart['best'])<line class="marker" x1="{{ $chart['best']['x'] }}" x2="{{ $chart['best']['x'] }}" y1="0" y2="{{ $chart['height'] }}"/>@endif
                            </svg>
                            <span class="trend-guide" data-trend-guide hidden></span>
                            <span class="trend-dot" data-trend-dot @if($chart['best']) style="left: {{ $chart['best']['x'] / $chart['width'] * 100 }}%; top: {{ $chart['best']['y'] / $chart['height'] * 100 }}%" @else hidden @endif></span>
                            <div @class(['trend-tooltip', 'flip' => $chart['best'] && $chart['best']['x'] > $chart['width'] * .5, 'below' => $chart['best'] && $chart['best']['y'] < $chart['height'] * .45]) data-trend-tooltip @if($chart['best']) style="left: {{ $chart['best']['x'] / $chart['width'] * 100 }}%; top: {{ $chart['best']['y'] / $chart['height'] * 100 }}%" @else hidden @endif>
                                <strong class="tabular" data-trend-value>@if($chart['best'])Rp{{ number_format($chart['best']['value'], 0, ',', '.') }}@endif</strong>
                                <span class="muted" data-trend-date>@if($chart['best'])Tertinggi · {{ \Carbon\CarbonImmutable::parse($chart['best']['date'])->locale('id')->translatedFormat('d M') }}@endif</span>
                                <span class="muted tabular" data-trend-orders>@if($chart['best']){{ number_format($chart['best']['orders'], 0, ',', '.') }} order @endif</span>
                            </div>
                        </div>
                        <figcaption class="trend-x tabular" aria-hidden="true">@foreach($chart['points'] as $point)@if(($loop->index % 7 === 0 && $loop->remaining > 3) || $loop->last)<span style="left: {{ $point['x'] / $chart['width'] * 100 }}%">{{ \Carbon\CarbonImmutable::parse($point['date'])->locale('id')->translatedFormat('d M') }}</span>@endif @endforeach</figcaption>
                    </figure>
                @else
                    <p class="empty">Belum ada order terkonfirmasi sejak tanggal 1 {{ $chartMonth }}. Grafik muncul setelah order dikonfirmasi.</p>
                @endif
            </section>

        <div class="insight-grid pair">
            <section class="panel" aria-labelledby="top-customers">
                <div class="panel-title">
                    <h2 id="top-customers">Customer teratas</h2>
                    @can('customers.manage')<a class="button secondary small" href="{{ route('master.index', 'customers') }}">Semua customer</a>@endcan
                </div>
                <ul class="product-list">
                    @forelse($topCustomers as $customer)
                        <li>
                            <span class="product-tile">@include('erp.icon', ['name' => 'users'])</span>
                            <div class="body"><strong>{{ $customer->name }}</strong><p class="muted">{{ number_format($customer->orders, 0, ',', '.') }} order</p></div>
                            <div class="meta tabular"><strong>{{ $shortMoney($customer->value) }}</strong></div>
                        </li>
                    @empty
                        <li class="empty-row">Belum ada order dikonfirmasi pada bulan ini.</li>
                    @endforelse
                </ul>
            </section>
            <section class="panel" aria-labelledby="top-products">
                <div class="panel-title">
                    <h2 id="top-products">Produk terlaris</h2>
                    @can('catalog.view')<a class="button secondary small" href="{{ route('master.index', 'products') }}">Semua produk</a>@endcan
                </div>
                <ul class="product-list">
                    @forelse($topProducts as $product)
                        <li>
                            <span class="product-tile">@include('erp.icon', ['name' => 'package'])</span>
                            <div class="body"><strong>{{ $product->name }}</strong><p class="muted">{{ $product->sku }} · {{ number_format($product->orders, 0, ',', '.') }} order</p></div>
                            <div class="meta tabular"><strong>{{ number_format($product->quantity, 0, ',', '.') }} pcs</strong><p class="muted">{{ $shortMoney($product->value) }}</p></div>
                        </li>
                    @empty
                        <li class="empty-row">Produk terlaris tampil setelah ada order terkonfirmasi dengan rincian item.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    @endif

    @if($myWork)
        <section class="kpi-group" aria-label="Pekerjaan produksi">
            <h2>Pekerjaan produksi</h2>
            <dl class="kpi-grid compact">
                @foreach($myWork['cards'] as $card)
                    <div @class(['kpi', 'is-alert' => $card['alert'], 'is-link' => $card['url']])>
                        <dt><span>@if($card['url'])<a class="kpi-link" href="{{ $card['url'] }}">{{ $card['label'] }}</a>@else{{ $card['label'] }}@endif</span><span class="kpi-icon">@include('erp.icon', ['name' => $card['icon']])</span></dt>
                        <dd><span class="kpi-value tabular">{{ number_format($card['value'], 0, ',', '.') }}</span>@if($card['note'])<span class="kpi-sub">{{ $card['note'] }}</span>@endif</dd>
                    </div>
                @endforeach
            </dl>
        </section>
        <section class="panel flush my-work" aria-labelledby="my-work">
            <div class="panel-heading"><h2 id="my-work">Yang perlu dikerjakan</h2><a class="button secondary small" href="{{ route('work-orders.index') }}">Semua pekerjaan @include('erp.icon', ['name' => 'arrow-up-right'])</a></div>
            @if($myWork['open']->isEmpty())
                <p class="empty">Tidak ada pekerjaan terbuka. Order baru yang dikonfirmasi akan langsung muncul di sini.</p>
            @else
                <div class="table-scroll" tabindex="0" role="region" aria-label="Yang perlu dikerjakan" data-stack>
                    <table><thead><tr><th scope="col">Work order</th><th scope="col">Produk</th><th scope="col">Customer</th><th scope="col" class="money">Jumlah</th><th scope="col">Target</th><th scope="col">Status</th></tr></thead>
                    <tbody>@foreach($myWork['open'] as $work)
                        @php($isLate = filled($work->target_on) && $work->target_on < $today)
                        <tr>
                            <td><a href="{{ route('work-orders.show', $work->id) }}">{{ $work->number }}</a><div class="muted small">{{ $work->order_number }}</div></td>
                            <td>{{ $work->product_name }}</td>
                            <td>{{ $work->customer_name }}</td>
                            <td class="money tabular">{{ number_format((float) $work->target_quantity, 0, ',', '.') }} pcs</td>
                            <td class="tabular">@if($work->target_on)<time datetime="{{ $work->target_on }}" @class(['is-late' => $isLate])>{{ \Carbon\CarbonImmutable::parse($work->target_on)->locale('id')->translatedFormat('d M') }}@if($isLate) · terlambat @endif</time>@else<span class="muted">Belum ada</span>@endif</td>
                            <td>@include('erp.status', ['status' => $work->badge])</td>
                        </tr>
                    @endforeach</tbody></table>
                </div>
            @endif
        </section>
    @endif

    @php($showReminders = $canCrm && ($repeatReminders->isNotEmpty() || $followUps->isNotEmpty()))
    <div @class(['dashboard-grid', 'single' => ! $canSales || ! $showReminders])>
        <div>
            @if($canSales)
                <section class="panel flush" aria-labelledby="recent-orders">
                    <div class="panel-heading"><h2 id="recent-orders">Order terbaru</h2><a class="button secondary small" href="{{ route('sales-orders.index') }}">Lihat semua @include('erp.icon', ['name' => 'arrow-up-right'])</a></div>
                    @if($orders->isEmpty())
                        <p class="empty">Belum ada order. Gunakan tombol Buat order; order baru tetap draft (penawaran) sampai dikonfirmasi.</p>
                    @else
                        <div class="table-scroll" tabindex="0" role="region" aria-label="Order terbaru" data-stack>
                            <table><thead><tr><th scope="col">Nomor order</th><th scope="col">Customer</th><th scope="col">Status</th><th scope="col" class="money">Nilai order</th><th scope="col" class="actions-col"><span class="sr-only">Aksi</span></th></tr></thead>
                            <tbody>@foreach($orders as $order)
                                @php($orderUrl = route($order->imported ? 'sales-orders.document' : 'sales-orders.show', $order->id))
                                <tr><td><a href="{{ $orderUrl }}">{{ $order->number }}</a></td><td><span class="customer-cell">@include('erp.avatar', ['name' => $order->customer, 'size' => 'small']){{ $order->customer }}</span></td><td>@include('erp.status', ['status' => $order->status === 'cancelled' ? 'ditolak' : $order->status])</td><td class="money">{{ $order->display_total }}</td><td class="actions-col"><a class="icon-button neutral" href="{{ $orderUrl }}" aria-label="Buka {{ $order->number }}" title="Buka">@include('erp.icon', ['name' => 'more'])</a></td></tr>
                            @endforeach</tbody></table>
                        </div>
                    @endif
                </section>
            @endif
        </div>

        <div>
            @if($showReminders)
                <section class="panel" aria-labelledby="repeat-reminders">
                    <div class="panel-title"><h2 id="repeat-reminders">Perlu dihubungi</h2><a class="button secondary small" href="{{ route('crm.pipeline') }}">Buka prospek</a></div>
                    <ul class="activity">
                        @foreach($followUps as $call)
                            <li>
                                @include('erp.avatar', ['name' => $call->name])
                                <div class="body"><a href="{{ route('master.edit', ['leads', $call->lead_id]) }}">{{ $call->name }}</a><p>Follow-up: {{ $call->description }}</p></div>
                                <time datetime="{{ $call->follow_up_on }}" @class(['is-late' => $call->follow_up_on < $today])>{{ \Carbon\CarbonImmutable::parse($call->follow_up_on)->format('d/m') }}</time>
                            </li>
                        @endforeach
                        @foreach($repeatReminders as $reminder)
                            <li>
                                @include('erp.avatar', ['name' => $reminder->name])
                                <div class="body"><a href="{{ route('master.edit', ['customers', $reminder->customer_id]) }}">{{ $reminder->name }}</a><p>Repeat order: {{ $reminder->interval_days }} hari sejak order terakhir selesai</p></div>
                                <time datetime="{{ $reminder->due_on }}">{{ \Carbon\CarbonImmutable::parse($reminder->due_on)->format('d/m') }}</time>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
@endsection
