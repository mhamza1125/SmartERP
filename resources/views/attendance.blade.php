@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Attendance Table</h4>
          </div>
          <div class="card-body">
            @include('attendanceNotices')
            <div class="row">
              <div class="col-md-12">
                <form action="{{ route('attendance.filter') }}" method="POST" class="needs-validation col-md-12" novalidate="">@csrf
                  <div class="row">
                    <div class="form-group col-md-5">                    
                      <label>Employee</label>
                      @php $selectedEmployee = ''; @endphp
                      <select class="form-control select2" name="employee_id" required>
                        <option value="" disabled {{ $eid ? '' : 'selected' }}>Select Employee</option>
                        @if($employee->count())
                          @foreach($employee as $item)
                            @php if($item->employee_id == $eid){
                              $selectedEmployee = $item->employee_no . ' - ' . $item->name;
                            } @endphp
                            <option value="{{$item->employee_id}}" {{ $eid == $item->employee_id ? 'selected' : '' }}>{{$item->employee_no}} - {{$item->name}}{{ trim((string) $item->attendance_id) === '' ? ' (no machine ID)' : ' (ID '.$item->attendance_id.')' }}</option>
                          @endforeach
                        @endif
                      </select>
                      <div class="invalid-feedback">Select an employee</div>
                    </div>
                    <div class="form-group col-md-3">
                      <label>Date From</label>
                      <input type="text" class="form-control datepicker" name="dfrom" value="{{$dfrom}}" required>
                      <div class="valid-feedback">Good job!</div>
                    </div>
                    <div class="form-group col-md-3">                    
                      <label>Date To</label>
                      <input type="text" class="form-control datepicker" name="dto" value="{{$dto}}" required>
                      <div class="valid-feedback">Good job!</div>
                    </div>
                    <div class="form-group col-md-1 mt-4">     
                      <button class="btn btn-primary mt-2" type="submit">Filter</button>
                    </div>
                  </div>
                </form>
              </div>
            </div>
            @php
              // Report context for the print / export buttons (custom.js exportContext): who, which period, totals
              $dutyText = null;
              if ($duty) {
                  $dutyText = $duty['source'] === 'missing'
                      ? 'No Work In / Out set for the department'
                      : $duty['from'] . ' - ' . $duty['to'] . ' (8 h duty' . ($duty['break'] ? ', break ' . App\Repositories\HeadRepository::breakLabel($duty['break']) : '') . ')';
              }
              $exportMeta = [];
              $exportNotes = [];
              if ($selected) {
                  $exportMeta = [
                      ['Employee', $selected->employee_no . ' - ' . $selected->name],
                      ['Designation', $selected->designation ?: '-'],
                      ['Department', $selected->dname ?: '-'],
                      ['Machine ID', trim((string) $selected->attendance_id) !== '' ? $selected->attendance_id : 'Not set'],
                      ['Duty Time', $dutyText],
                      ['Period', $dfrom && $dto ? formatDate($dfrom) . ' to ' . formatDate($dto) : null],
                  ];
                  if ($summary) {
                      $exportMeta = array_merge($exportMeta, [
                          ['Days in Period', $summary['days']],
                          ['Working Days', $summary['working_days'] . ' (' . $summary['off_days'] . ' Sundays / holidays off' . ($summary['off_days_worked'] ? ', ' . $summary['off_days_worked'] . ' worked' : '') . ')'],
                          ['Present', $summary['present'] . ($summary['hold'] ? ' + ' . $summary['hold'] . ' on hold (one punch)' : '')],
                          ['Absent', $summary['absent']],
                          ['Counted Hours', $summary['counted_hours'] . ' of ' . $summary['duty_hours'] . ' duty'],
                          ['Short Hours', $summary['short_hours'] . ' (' . $summary['short_days'] . ' days)'],
                          ['Overtime Hours', $summary['overtime_hours'] . ' (' . $summary['overtime_days'] . ' days)'],
                          ['Late-in', $summary['late_in'] . ' min (' . $summary['late_days'] . ' days)'],
                      ]);
                      $exportNotes = [
                          'Duty is 8 hours a day; the rest of the department\'s Work In to Work Out is the break. Counted = check-out minus the later of check-in or duty start, minus the break. Short = hours under 8; overtime = hours over 8, netted within the same day. Sundays and holidays worked are all overtime.',
                          'Status: Present = both punches; Hold = one punch only (paid as worked, no short time / overtime until corrected); Absent = no punch on a working day; Sunday / Holiday = paid day off.',
                      ];
                  }
              }
              $exportFile = $selected ? 'Attendance_' . $selected->employee_no . '_' . $dfrom . '_' . $dto : 'Attendance';
            @endphp
            @if($selected && $dfrom && $dto)
              <div class="alert alert-light border py-2 mb-3">
                <strong>{{ $selected->employee_no }} - {{ $selected->name }}</strong>
                <span class="text-muted">
                  {{ $selected->designation ? ' · ' . $selected->designation : '' }}{{ $selected->dname ? ' · ' . $selected->dname : '' }}
                  · Machine ID {{ trim((string) $selected->attendance_id) !== '' ? $selected->attendance_id : 'not set' }}
                  @if($dutyText) · Duty {{ $dutyText }} @endif
                  · {{ formatDate($dfrom) }} to {{ formatDate($dto) }}
                </span>
              </div>
            @endif
            @if($summary)
              {{-- Totals of the selected period: the same figures the payroll sheet takes (AttendanceRepository::periodSummary) --}}
              <div class="row mb-3">
                @foreach([
                  ['Working Days', $summary['working_days'], $summary['off_days'].' Sundays / holidays off'.($summary['off_days_worked'] ? ' ('.$summary['off_days_worked'].' worked)' : '')],
                  ['Present', $summary['present'], $summary['hold'] ? $summary['hold'].' on hold (one punch)' : 'both punches'],
                  ['Absent', $summary['absent'], 'no punch'],
                  ['Counted Hrs', $summary['counted_hours'], 'duty '.$summary['duty_hours'].' h'],
                  ['Short Hrs', $summary['short_hours'], $summary['short_days'].' days · late-in '.$summary['late_in'].' min'],
                  ['Overtime Hrs', $summary['overtime_hours'], $summary['overtime_days'].' days'],
                ] as [$label, $value, $note])
                  <div class="col-6 col-md-2">
                    <div class="border rounded p-2 h-100">
                      <div class="text-muted small">{{ $label }}</div>
                      <div class="h5 mb-0">{{ $value }}</div>
                      <div class="text-muted small">{{ $note }}</div>
                    </div>
                  </div>
                @endforeach
              </div>
              <p class="small text-muted">
                Duty is 8 hours a day; the rest of the department's Work In to Work Out is the break. Counted = check-out minus the later of
                check-in or duty start, minus the break (coming early never counts). Short = hours under 8; overtime = hours over 8, netted
                within the same day. Sundays and holidays worked are all overtime. Hold = one punch only: paid, not counted until corrected.
                Seconds of each punch are dropped; totals are added in minutes.
              </p>
            @endif
            <div class="row">
              <div class="col-md-12">
                <div class="table-responsive">
                  <table class="table table-striped table-hover" id="tableExport" style="width:100%;"
                         data-export-title="{{ $selected ? 'Attendance Report - ' . $selected->name : 'Attendance Report' }}"
                         data-export-meta="{{ json_encode($exportMeta) }}"
                         data-export-notes="{{ json_encode($exportNotes) }}"
                         data-export-filename="{{ $exportFile }}"
                         @if($summary) data-export-footer="1" @endif>
                    <thead>
                      <tr>
                        <th>Sr.</th>
                        <th>Date</th>
                        <th>Check In</th>
                        <th>Check Out</th>
                        <th class="text-right">Duty Hrs</th>
                        <th class="text-right">Counted Hrs</th>
                        <th class="text-right">Late-in (min)</th>
                        <th class="text-right">Short Hrs</th>
                        <th class="text-right">Overtime Hrs</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      @if(isset($rows) && count($rows) > 0)
                        @php $hrs = fn ($minutes) => $minutes ? number_format($minutes / 60, 2) : '-'; @endphp
                        @foreach($rows as $row)
                            @php
                              $color = in_array($row['DETAIL'], ['Absent', 'Hold'], true) ? '#FC544B' : ($row['HOLIDAY'] === '1' ? '#3ABAF4' : '#54CA68');
                            @endphp
                            <tr>
                              <td>{{ $loop->iteration }}</td>
                              <td data-order="{{ $row['DATE'] }}">{{ formatDate($row['DATE']) }}</td>
                              <td>{{ $row['CHECKIN'] !== 'N/A' ? date('h:i A', strtotime($row['CHECKIN'])) : $row['CHECKIN'] }}</td>
                              <td>{{ $row['CHECKOUT'] !== 'N/A' ? date('h:i A', strtotime($row['CHECKOUT'])) : $row['CHECKOUT'] }}</td>
                              <td class="text-right">{{ $hrs($row['DUTY_VALUE']) }}</td>
                              <td class="text-right">{{ $hrs($row['COUNTED_VALUE']) }}</td>
                              <td class="text-right">{{ $row['LATE_IN_VALUE'] ?: '-' }}</td>
                              <td class="text-right">{{ $hrs($row['SHORT_VALUE']) }}</td>
                              <td class="text-right">{{ $hrs($row['OVERTIME_VALUE']) }}</td>
                              <td>
                                <span style="color: {{ $color }}">
                                  {{ $row['DETAIL'] }}{{ ! empty($row['HOLIDAY_NAME']) && $row['DETAIL'] !== 'Sunday' ? ' - ' . $row['HOLIDAY_NAME'] : '' }}
                                </span>
                                @if($row['NOTE'])<small class="d-block text-muted">{{ $row['NOTE'] }}</small>@endif
                              </td>
                            </tr>
                        @endforeach
                      @else
                        <tr>
                          <td colspan="10">{{ empty($dfrom) || ! $eid ? 'Choose an employee and a date range, then press Filter.' : 'No attendance records found for this selection.' }}</td>
                        </tr>
                      @endif
                    </tbody>
                    <tfoot>
                      @if($summary)
                        <tr>
                          <th></th>
                          <th>Total</th>
                          <th>{{ $summary['present'] }} present · {{ $summary['hold'] }} hold</th>
                          <th>{{ $summary['absent'] }} absent</th>
                          <th class="text-right">{{ $summary['duty_hours'] }}</th>
                          <th class="text-right">{{ $summary['counted_hours'] }}</th>
                          <th class="text-right">{{ $summary['late_in'] }}</th>
                          <th class="text-right">{{ $summary['short_hours'] }}</th>
                          <th class="text-right">{{ $summary['overtime_hours'] }}</th>
                          <th>{{ $summary['off_days'] }} off days</th>
                        </tr>
                      @else
                        <tr>
                          <th>Sr.</th>
                          <th>Date</th>
                          <th>Check In</th>
                          <th>Check Out</th>
                          <th class="text-right">Duty Hrs</th>
                          <th class="text-right">Counted Hrs</th>
                          <th class="text-right">Late-in (min)</th>
                          <th class="text-right">Short Hrs</th>
                          <th class="text-right">Overtime Hrs</th>
                          <th>Status</th>
                        </tr>
                      @endif
                    </tfoot>
                  </table>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection
