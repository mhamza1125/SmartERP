@extends('index')
@section('content')
{{-- One Activity Log entry with every value (ActivityLogController::show). --}}
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Activity #{{ $entry->id }}</h4>
            <div class="card-header-action">
              <div class="btn-group">
                @if($entry->record)
                  <a href="{{ route('activityLog.index', ['record' => $entry->parent->record ?? $entry->record]) }}" class="btn btn-outline-primary">Full History of this Record</a>
                @endif
                <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('activityLog.index') }}" class="btn btn-primary">Back</a>
              </div>
            </div>
          </div>
          <div class="card-body">
            <div class="row">
              <div class="col-md-6">
                <table class="table table-sm">
                  <tbody>
                    <tr><td><b>Date / Time:</b> {{ $entry->at }} <span class="text-muted small">(Pakistan time)</span></td></tr>
                    <tr><td><b>User:</b> {{ $entry->user }}</td></tr>
                    <tr><td><b>Action:</b> <span class="badge {{ $entry->badge }}">{{ $entry->action }}</span></td></tr>
                    <tr><td><b>Module:</b> {{ $entry->module }}</td></tr>
                  </tbody>
                </table>
              </div>
              <div class="col-md-6">
                <table class="table table-sm">
                  <tbody>
                    <tr><td><b>Record:</b>
                      @if($entry->subject_label)
                        @if($entry->url)<a href="{{ $entry->url }}">@endif{{ $entry->subject_label }}{{ $entry->reference ? ' '.$entry->reference : '' }}@if($entry->url)</a>@endif
                        <span class="text-muted small">#{{ $entry->subject_id }}</span>
                      @else
                        {{ $entry->description }}
                      @endif
                    </td></tr>
                    @if($entry->parent)
                      <tr><td><b>Belongs To:</b>
                        @if($entry->parent->url)<a href="{{ $entry->parent->url }}">@endif{{ $entry->parent->label }} {{ $entry->parent->reference ?? '#'.$entry->parent->id }}@if($entry->parent->url)</a>@endif
                      </td></tr>
                    @endif
                    @if(!empty($entry->extra['ip']))<tr><td><b>IP Address:</b> {{ $entry->extra['ip'] }}</td></tr>@endif
                    @if(!empty($entry->extra['url']))<tr><td><b>Page:</b> /{{ $entry->extra['url'] }}</td></tr>@endif
                  </tbody>
                </table>
              </div>
            </div>

            @if(count($entry->changes))
              <div class="table-responsive">
                <table class="table table-sm table-striped table-bordered">
                  <thead>
                    <tr>
                      <th>Field</th>
                      @if($entry->event === 'updated')<th>Before</th><th>After</th>
                      @elseif($entry->event === 'deleted')<th>Value when deleted</th>
                      @else<th>Value</th>@endif
                    </tr>
                  </thead>
                  <tbody>
                    @foreach($entry->changes as $change)
                      <tr>
                        <td class="text-nowrap">{{ $change->label }} <span class="text-muted small">({{ $change->field }})</span></td>
                        @if($entry->event === 'updated')
                          <td class="text-danger">{{ $change->has_old ? $change->old : '' }}</td>
                          <td class="text-success">{{ $change->has_new ? $change->new : '' }}</td>
                        @else
                          <td>{{ $change->has_new ? $change->new : $change->old }}</td>
                        @endif
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
            @endif

            @if(!empty($entry->extra['cascades']))
              <h6 class="mt-3">Deleted with it</h6>
              <ul class="mb-0">
                @foreach($entry->extra['cascades'] as $cascade)
                  <li>{{ is_array($cascade) ? implode(' - ', array_filter(array_map(fn ($v) => is_scalar($v) ? $v : null, $cascade))) : $cascade }}</li>
                @endforeach
              </ul>
            @endif
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection
