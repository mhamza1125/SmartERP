{{--
  Changed values of one Activity Log entry (ActivityLogRepository::present()).
  $entry, optional $limit (number of fields shown; null = all).
  Updated: field: old -> new. Created: the values saved. Deleted: the values it had.
--}}
@php
  $limit = $limit ?? null;
  $changes = collect($entry->changes);
  $shown = $limit ? $changes->take($limit) : $changes;
  $hidden = $changes->count() - $shown->count();
@endphp
@if($changes->isEmpty())
  <span class="text-muted">{{ $entry->description }}</span>
@else
  <ul class="list-unstyled mb-0 small">
    @foreach($shown as $change)
      <li>
        <span class="text-muted">{{ $change->label }}:</span>
        @if($change->has_old && $change->has_new)
          <del class="text-danger">{{ \Illuminate\Support\Str::limit($change->old, 60) }}</del>
          <i class="fas fa-long-arrow-alt-right text-muted mx-1"></i>
          <span class="text-success">{{ \Illuminate\Support\Str::limit($change->new, 60) }}</span>
        @elseif($change->has_new)
          {{ \Illuminate\Support\Str::limit($change->new, 60) }}
        @else
          {{ \Illuminate\Support\Str::limit($change->old, 60) }}
        @endif
      </li>
    @endforeach
    @if($hidden > 0)
      <li class="text-muted">+ {{ $hidden }} more value{{ $hidden === 1 ? '' : 's' }}</li>
    @endif
  </ul>
@endif
