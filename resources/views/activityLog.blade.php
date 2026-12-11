@extends('index')
@section('content')
{{--
  Activity Log (ActivityLogController::index): every create / change / delete, login and logout,
  newest first, 50 a page. Filters: user, module, action, date range (Pakistan time), text, and
  one record (?record=Order:12, from the history under a record page).
--}}
@php
  $filtered = collect($filters)->filter()->isNotEmpty();
@endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Activity Log{{ $recordLabel ? ' - '.$recordLabel : '' }}</h4>
          </div>
          <div class="card-body">
            <form action="{{ route('activityLog.index') }}" method="GET">
              @if(!empty($filters['record']))<input type="hidden" name="record" value="{{ $filters['record'] }}">@endif
              <div class="row">
                <div class="col-md-2 form-group">
                  <label>User</label>
                  <select class="form-control select2" name="user_id" style="width: 100%">
                    <option value="">All</option>
                    @foreach($options['users'] as $user)
                      <option value="{{ $user->id }}" {{ (string) ($filters['user_id'] ?? '') === (string) $user->id ? 'selected' : '' }}>{{ $user->name }}</option>
                    @endforeach
                  </select>
                </div>
                <div class="col-md-2 form-group">
                  <label>Module</label>
                  <select class="form-control" name="module">
                    <option value="">All</option>
                    @foreach($options['modules'] as $value => $label)
                      <option value="{{ $value }}" {{ ($filters['module'] ?? '') === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                  </select>
                </div>
                <div class="col-md-2 form-group">
                  <label>Action</label>
                  <select class="form-control" name="event">
                    <option value="">All</option>
                    @foreach($options['events'] as $value => $label)
                      <option value="{{ $value }}" {{ ($filters['event'] ?? '') === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                  </select>
                </div>
                <div class="col-md-3 form-group">
                  <label>Date From / To</label>
                  <div class="d-flex">
                    <input type="text" class="form-control datepicker mr-1" name="dfrom" value="{{ $filters['dfrom'] ?? '' }}" autocomplete="off">
                    <input type="text" class="form-control datepicker" name="dto" value="{{ $filters['dto'] ?? '' }}" autocomplete="off">
                  </div>
                </div>
                <div class="col-md-3 form-group">
                  <label>Search <small class="text-muted">(number, name, value)</small></label>
                  <input type="text" class="form-control" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" placeholder="e.g. SLE-O001-26">
                </div>
              </div>
              <div class="text-right mb-3">
                <button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i> Filter</button>
                @if($filtered)<a href="{{ route('activityLog.index') }}" class="btn btn-secondary">Clear</a>@endif
              </div>
            </form>

            <p class="text-muted small mb-2">
              {{ number_format($entries->total()) }} entr{{ $entries->total() === 1 ? 'y' : 'ies' }}{{ $filtered ? ' match the filters' : '' }}, newest first. Times are Pakistan time.
              Records saved before the Activity Log was switched on (11-12-2026) have no history here.
            </p>
            @include('activityLogTable', ['entries' => $entries, 'empty' => $filtered ? 'No activity matches the filters.' : 'No activity recorded yet.'])
            <div class="mt-3">{{ $entries->links('pagination::bootstrap-4') }}</div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection
