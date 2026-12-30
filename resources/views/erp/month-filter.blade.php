{{-- One month picker instead of two dates. $from: the range start in use; $all: offer "Semua bulan". --}}
@php($selected = request()->query->has('bulan') ? (string) request('bulan') : substr((string) ($from ?? ''), 0, 7))
@php($cursor = \Carbon\CarbonImmutable::parse(\App\Domain\Erp\Documents::today())->startOfMonth())
@php($months = collect(range(0, 35))->map(fn (int $back) => $cursor->subMonths($back)))
@php($months = $selected !== '' && preg_match('/^\d{4}-\d{2}$/', $selected) && ! $months->contains(fn ($month) => $month->format('Y-m') === $selected) ? $months->push(\Carbon\CarbonImmutable::createFromFormat('!Y-m', $selected)) : $months)
<label>{{ $monthLabel ?? 'Bulan' }}
    <select name="bulan">
        @if($all ?? true)<option value="">Semua bulan</option>@endif
        @foreach($months as $month)<option value="{{ $month->format('Y-m') }}" @selected($selected === $month->format('Y-m'))>{{ $month->locale('id')->translatedFormat('F Y') }}</option>@endforeach
    </select>
</label>
