@php
    /** @var \App\Models\Member $record */
    $disciplines = array_values(array_filter(
        is_array($record->shooting_disciplines) ? $record->shooting_disciplines : [],
        fn ($discipline) => is_string($discipline) && trim($discipline) !== '',
    ));
@endphp

@if ($disciplines !== [])
    <div class="ui-chip-row">
        @foreach ($disciplines as $discipline)
            <span class="ui-chip">{{ $discipline }}</span>
        @endforeach
    </div>
@endif
