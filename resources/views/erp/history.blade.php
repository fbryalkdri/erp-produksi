{{-- Folded change history of a document and its related documents. $history: Audit::history(). --}}
@if($history->isNotEmpty())
    <details class="panel history no-print">
        <summary>Riwayat <span class="muted">({{ $history->count() }})</span></summary>
        <ol class="history-list">
            @foreach($history as $record)
                <li>
                    <div class="history-head"><strong>{{ $record->activity }}</strong><span class="muted">{{ $record->actor ?? 'Sistem' }}, {{ $record->at->format('d/m/Y H:i') }}</span></div>
                    @include('erp.audit-changes')
                </li>
            @endforeach
        </ol>
    </details>
@endif
