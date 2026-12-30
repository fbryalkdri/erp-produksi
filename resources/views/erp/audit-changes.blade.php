{{-- What one audit entry changed: "Label: before → after", or a single value. --}}
@if($record->changes !== [] || $record->reason)
    <ul class="audit-changes">
        @foreach($record->changes as $change)
            <li><span class="muted">{{ $change['label'] }}:</span>
                @if($change['before'] !== null && $change['after'] !== null){{ $change['before'] }} <span class="audit-arrow" aria-label="menjadi">→</span> {{ $change['after'] }}
                @else{{ $change['after'] ?? $change['before'] }}@endif
            </li>
        @endforeach
        @if($record->reason)<li><span class="muted">Alasan:</span> {{ $record->reason }}</li>@endif
    </ul>
@endif
