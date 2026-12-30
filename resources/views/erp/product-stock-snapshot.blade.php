    <section class="panel">
        <h2>{{ $snapshotTitle ?? 'Persediaan saat migrasi' }}</h2>
        <dl class="facts">
            @foreach($snapshot as $label => $value)
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
        </dl>
    </section>
