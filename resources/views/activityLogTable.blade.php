{{--
  Activity Log entries (ActivityLogRepository::present()), newest first.
  $entries; optional $showRecord (Record column, default true), $empty (text when none).
  "View" opens one entry (activity_log_show).
--}}
@php
  $showRecord = $showRecord ?? true;
  $canOpen = auth()->user()->can('show', App\Models\ActivityLog::class);
@endphp
<div class="table-responsive">
  <table class="table table-sm table-striped table-hover mb-0">
    <thead>
      <tr>
        <th class="text-nowrap">Date / Time</th>
        <th>User</th>
        <th>Action</th>
        @if($showRecord)<th>Module</th><th>Record</th>@else<th>Item</th>@endif
        <th>Changes</th>
        @if($canOpen)<th class="no-export"></th>@endif
      </tr>
    </thead>
    <tbody>
      @forelse($entries as $entry)
        <tr>
          <td class="text-nowrap" title="Pakistan time">{{ $entry->at }}</td>
          <td class="text-nowrap">{{ $entry->user }}</td>
          <td><span class="badge {{ $entry->badge }}">{{ $entry->action }}</span></td>
          @if($showRecord)
            <td class="text-nowrap">{{ $entry->module }}</td>
            <td>
              @if($entry->subject_label)
                @if($entry->url)
                  <a href="{{ $entry->url }}">{{ $entry->subject_label }}{{ $entry->reference ? ' '.$entry->reference : '' }}</a>
                @else
                  {{ $entry->subject_label }}{{ $entry->reference ? ' '.$entry->reference : '' }}
                @endif
                <span class="text-muted small">#{{ $entry->subject_id }}</span>
              @else
                {{ $entry->description }}
              @endif
              @if($entry->parent)
                <div class="small text-muted">
                  of
                  @if($entry->parent->url)
                    <a href="{{ $entry->parent->url }}">{{ $entry->parent->label }} {{ $entry->parent->reference ?? '#'.$entry->parent->id }}</a>
                  @else
                    {{ $entry->parent->label }} {{ $entry->parent->reference ?? '#'.$entry->parent->id }}
                  @endif
                </div>
              @endif
            </td>
          @else
            <td class="text-nowrap">{{ $entry->subject_label ?: $entry->description }}{{ $entry->reference ? ' '.$entry->reference : '' }}</td>
          @endif
          <td>@include('activityChanges', ['entry' => $entry, 'limit' => 6])</td>
          @if($canOpen)
            <td class="text-right"><a href="{{ route('activityLog.show', $entry->id) }}" class="btn btn-info btn-sm">View</a></td>
          @endif
        </tr>
      @empty
        <tr><td colspan="7" class="text-center text-muted">{{ $empty ?? 'No activity recorded.' }}</td></tr>
      @endforelse
    </tbody>
  </table>
</div>
