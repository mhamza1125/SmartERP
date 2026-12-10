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
            @if($summary)
              {{-- Totals of the selected period (Worked = check-in to check-out, break not taken off) --}}
              <div class="row mb-3">
                @foreach([
                  ['Working Days', $summary['working_days'], $summary['off_days'].' Sundays / holidays off'],
                  ['Present', $summary['present'], $summary['single'] ? $summary['single'].' single punch' : 'both punches'],
                  ['Absent', $summary['absent'], 'no punch'],
                  ['Worked (Hours)', $summary['worked_hours'], 'check-in to check-out'],
                  ['Late (Hours)', $summary['late_hours'], 'In '.$summary['late_in_hours'].' + Early out '.$summary['early_out_hours'].' · '.$summary['late_days'].' days'],
                  ['Overtime (Hours)', $summary['overtime_hours'], $summary['overtime_days'].' days'],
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
            @endif
            <div class="row">
              <div class="col-md-12">
                <div class="table-responsive">
                  <table class="table table-striped table-hover" id="tableExport" style="width:100%;">
                    <thead>
                      @if(!empty($dfrom) && !empty($dto) && $selectedEmployee !== '')
                        <tr>
                          <th colspan="2"><b>{{ $selectedEmployee }}</b></th>
                          <th colspan="3"><b>Date From:</b> {{ formatDate($dfrom) }}</th>
                          <th colspan="3"><b>Date To:</b> {{ formatDate($dto) }}</th>
                        </tr>
                      @endif
                      <tr>
                        <th>Sr.</th>
                        <th>Date</th>
                        <th>Check In</th>
                        <th>Check Out</th>
                        <th class="text-right">Worked (Hours)</th>
                        <th class="text-right">Late (Hours)</th>
                        <th class="text-right">Overtime (Hours)</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      @if(isset($rows) && count($rows) > 0)
                        @foreach($rows as $row)
                            <tr>
                              <td>{{ $loop->iteration }}</td>
                              <td data-order="{{ $row['DATE'] }}">{{ formatDate($row['DATE']) }}</td>
                              <td>{{ $row['CHECKIN'] !== 'N/A' ? date('h:i A', strtotime($row['CHECKIN'])) : $row['CHECKIN'] }}</td>
                              <td>{{ $row['CHECKOUT'] !== 'N/A' ? date('h:i A', strtotime($row['CHECKOUT'])) : $row['CHECKOUT'] }}</td>
                              <td class="text-right">{{ $row['WORKED'] ?? 'N/A' }}</td>
                              <td class="text-right" data-export="{{ $row['LATE_MINUTES'] }}">
                                {{ $row['LATE_MINUTES'] }}
                                @if(($row['EARLY_OUT_VALUE'] ?? 0) > 0)
                                  {{-- late time = late check-in + early check-out --}}
                                  <small class="d-block text-muted no-export">In {{ number_format(($row['LATE_IN_VALUE'] ?? 0) / 60, 2) }} + Early out {{ number_format($row['EARLY_OUT_VALUE'] / 60, 2) }}</small>
                                @endif
                              </td>
                              <td class="text-right">{{ $row['OVERTIME'] }}</td>
                              <td>
                                <span style="color: {{ $row['DETAIL'] == 'Absent' || $row['DETAIL'] == 'Single Attendance' ? '#FC544B' : ($row['DETAIL'] == 'Holiday' ? '#3ABAF4' : '#54CA68') }}">
                                  {{ $row['DETAIL'] }}{{ ! empty($row['HOLIDAY_NAME']) ? ' - ' . $row['HOLIDAY_NAME'] : '' }}
                                </span>
                              </td>
                            </tr>
                        @endforeach
                      @else
                        <tr>
                          <td colspan="8">{{ empty($dfrom) || ! $eid ? 'Choose an employee and a date range, then press Filter.' : 'No attendance records found for this selection.' }}</td>
                        </tr>
                      @endif
                    </tbody>
                    <tfoot>
                      @if($summary)
                        <tr>
                          <th></th>
                          <th>Total</th>
                          <th>{{ $summary['present'] }} present · {{ $summary['single'] }} single</th>
                          <th>{{ $summary['absent'] }} absent</th>
                          <th class="text-right">{{ $summary['worked_hours'] }}</th>
                          <th class="text-right">{{ $summary['late_hours'] }}</th>
                          <th class="text-right">{{ $summary['overtime_hours'] }}</th>
                          <th>{{ $summary['off_days'] }} off days</th>
                        </tr>
                      @else
                        <tr>
                          <th>Sr.</th>
                          <th>Date</th>
                          <th>Check In</th>
                          <th>Check Out</th>
                          <th class="text-right">Worked (Hours)</th>
                          <th class="text-right">Late (Hours)</th>
                          <th class="text-right">Overtime (Hours)</th>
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
