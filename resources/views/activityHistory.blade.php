{{--
  History under a record page (included by the main layout; data from ActivityHistoryComposer,
  null on every other page). Everyone who can open the page sees who created the record and who
  changed it last; users with Activity Log access also see the latest changes of the record and
  its lines, with a link to the full history.
--}}
@if(!empty($activityHistory))
@php $h = $activityHistory; @endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card mb-3">
          <div class="card-body py-2">
            <div class="d-flex flex-wrap align-items-center justify-content-between">
              <div class="small text-muted">
                <i class="fas fa-history mr-1"></i>
                @if($h['created_by'] || $h['created_at'])
                  Created{{ $h['created_by'] ? ' by' : '' }} <b class="text-dark">{{ $h['created_by'] }}</b>{{ $h['created_at'] ? ' on '.$h['created_at'] : '' }}
                @else
                  Created before the Activity Log was switched on
                @endif
                @if($h['updated_at'])
                  <span class="mx-2">|</span>
                  Last change: {{ $h['updated_what'] }}{{ $h['updated_by'] ? ' by' : '' }} <b class="text-dark">{{ $h['updated_by'] }}</b> on {{ $h['updated_at'] }}
                @elseif($h['record_updated_at'])
                  <span class="mx-2">|</span>
                  Last updated on {{ $h['record_updated_at'] }}
                @endif
              </div>
              @if($h['can_see'] && $h['total'] > 0)
                <div>
                  <a class="btn btn-sm btn-outline-primary" data-toggle="collapse" href="#activityHistoryList" role="button" aria-expanded="false" aria-controls="activityHistoryList">
                    Change History ({{ $h['total'] }})
                  </a>
                </div>
              @endif
            </div>
            @if($h['can_see'] && $h['total'] > 0)
              <div class="collapse mt-2" id="activityHistoryList">
                @include('activityLogTable', ['entries' => $h['entries'], 'showRecord' => false])
                <div class="text-right mt-2">
                  @if($h['total'] > count($h['entries']))<span class="small text-muted mr-2">Showing the latest {{ count($h['entries']) }} of {{ $h['total'] }}.</span>@endif
                  <a href="{{ route('activityLog.index', ['record' => $h['record']]) }}" class="btn btn-sm btn-primary">Open in Activity Log</a>
                </div>
              </div>
            @endif
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endif
