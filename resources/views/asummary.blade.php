@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Attendance Summary</h4>
          </div>
          <div class="card-body">
            @include('attendanceNotices')
            <div class="row">
              <div class="col-md-12">
                <form action="{{ route('attendance.summary') }}" method="POST" class="needs-validation col-md-12" novalidate="">@csrf
                  <div class="row">
                    <div class="form-group col-md-5">                    
                      <label>Date From</label>
                      <input type="hidden" name="employee_id" value="0" required>
                      <input type="text" class="form-control datepicker" name="dfrom" value="{{$dfrom}}" required>
                      <div class="valid-feedback">Good job!</div>
                    </div>
                    <div class="form-group col-md-5">                    
                      <label>Date To</label>
                      <input type="text" class="form-control datepicker" name="dto" value="{{$dto}}" required>
                      <div class="valid-feedback">Good job!</div>
                    </div>
                    <div class="form-group col-md-2 mt-4">     
                      <button class="btn btn-primary mt-2" type="submit">Filter</button>
                    </div>
                  </div>
                </form>
              </div>
            </div>
            @php
              $num = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
              $money = fn ($value) => number_format((float) $value, 2);
              $filtered = ! empty($dfrom) && ! empty($dto);
              $showSalary = $filtered && $sameMonth;
              $monthLabel = $showSalary ? \Carbon\Carbon::parse($dfrom)->format('F Y') : null;
              $countedLabel = $filtered && $until < $dto ? formatDate($until) : null;
              $sums = ['salary_for_days' => 0, 'overtime_amount' => 0, 'late_deduction' => 0, 'temp_advance' => 0, 'fixed_advance_deduction' => 0, 'net_salary' => 0];
              foreach ($salaries as $salary) {
                  foreach ($sums as $key => $value) { $sums[$key] += (float) ($salary['line'][$key] ?? 0); }
              }
              $savedCount = collect($salaries)->where('source', 'payroll')->count();
              // Report context for the print / export buttons (custom.js exportContext)
              $exportMeta = $filtered ? [
                  ['Period', formatDate($dfrom) . ' to ' . formatDate($dto)],
                  ['Employees', count($summary)],
                  ['Attendance Counted Up To', $countedLabel ? $countedLabel . ' (last machine data); later days counted as worked' : formatDate($dto)],
                  ['Salary Month', $monthLabel ?? 'Not shown: the period crosses months'],
                  ['Total Days (rate basis)', $showSalary ? ($payroll ? $num($payroll->total_working_days) . ' (saved payroll)' : app(App\Repositories\PayrollRepository::class)->defaultWorkingDays(substr($dfrom, 0, 7)) . ' (month without Sundays)') : null],
                  ['Payroll', $showSalary ? ($payroll ? $savedCount . ' of ' . count($summary) . ' employees saved in the payroll' : 'Not processed yet: all figures are estimates') : null],
                  ['Total Salary', $showSalary ? $money($sums['net_salary']) : null],
              ] : [];
              $exportNotes = [
                  'Worked = working days in the period (not Sundays / holidays) minus absent days (no punch). Hold = one punch: paid as worked, no short time / overtime. Paid holidays are paid in full.',
                  'Salary as on the payroll sheet: salary for days = gross x (worked + holidays) / total days; hourly wage = gross / total days / 8; overtime at the overtime rate; short time at the hourly wage; less temporary advances given in the period and the loan instalment (last payroll\'s). Total salary is rounded to the nearest 10.',
                  'Estimate = not yet in the payroll (leaves are entered on the payroll sheet and are not included); Payroll = the saved payroll line.',
              ];
            @endphp

            @if($filtered && ! $synced && ! $machineError)
              <div class="alert alert-warning py-2">No machine punches in this period yet (not downloaded?): every employee is counted as fully present.</div>
            @elseif($countedLabel)
              <div class="alert alert-light border py-2">Attendance is counted up to <strong>{{ $countedLabel }}</strong> (the machine's last data); later days count as worked, as on the payroll sheet.</div>
            @endif
            @if($filtered && ! $sameMonth)
              <div class="alert alert-info py-2">Salaries are worked out per month: choose dates within one month to see them.</div>
            @elseif($showSalary)
              <p class="small text-muted mb-2">
                Salaries use the payroll calculation for {{ $monthLabel }}{{ $payroll ? ' (saved payroll: ' . $savedCount . ' of ' . count($summary) . ' employees)' : '' }}.
                <span class="badge badge-success">Payroll</span> = saved payroll line, <span class="badge badge-light border">Estimate</span> = what the payroll sheet would calculate now (leaves not included).
                Total salary is rounded to the nearest 10.
              </p>
            @endif

            <div class="table-responsive">
              <table class="table table-striped table-hover" id="tableExport" style="width:100%;"
                     data-export-title="Attendance &amp; Salary Summary{{ $filtered ? ' - ' . formatDate($dfrom) . ' to ' . formatDate($dto) : '' }}"
                     data-export-meta="{{ json_encode($exportMeta) }}"
                     data-export-notes="{{ json_encode($filtered ? $exportNotes : []) }}"
                     data-export-filename="Attendance_Summary{{ $filtered ? '_' . $dfrom . '_' . $dto : '' }}"
                     @if($showSalary && count($summary)) data-export-footer="1" @endif>
                <thead>
                  <tr>
                    <th>Sr.</th>
                    <th>Employee</th>
                    <th class="text-right">Gross Salary</th>
                    <th class="text-right" title="Days in the period that are not Sundays / company holidays">Working Days</th>
                    <th class="text-right" title="Working days minus absent days (hold days count as worked)">Worked</th>
                    <th class="text-right" title="Working days without any punch">Absent</th>
                    <th class="text-right" title="One punch only: paid as worked, no short time / overtime">Hold</th>
                    <th class="text-right" title="Company holidays (HR / Payroll > Work Holidays): paid, not absent">Paid Holidays</th>
                    <th class="text-right">Short Hrs</th>
                    <th class="text-right">Overtime Hrs</th>
                    @if($showSalary)
                      <th class="text-right">Salary for Days</th>
                      <th class="text-right">Overtime Amount</th>
                      <th class="text-right">Short Deduction</th>
                      <th class="text-right" title="Temporary advances (Give Loan, temporary) in the period">Temp. Advance</th>
                      <th class="text-right" title="Fixed loan instalment (the last payroll's, at most the open loan)">Loan Instalment</th>
                      <th class="text-right" title="Rounded to the nearest 10">Total Salary</th>
                      <th>Source</th>
                    @endif
                  </tr>
                </thead>
                <tbody>
                  @foreach($summary as $id => $data)
                    @php
                      $salary = $salaries[$id] ?? null;
                      $line = $salary['line'] ?? null;
                    @endphp
                    <tr>
                      <td>{{ $loop->iteration }}</td>
                      <td>{{ $data['ENO'] }} - {{ $data['NAME'] }}</td>
                      <td class="text-right">{{ $money($data['SALARY']) }}</td>
                      <td class="text-right">{{ $data['working_days'] }}</td>
                      <td class="text-right">{{ $data['worked_days'] }}</td>
                      <td class="text-right">{{ $data['absent_days'] }}</td>
                      <td class="text-right">{{ $data['hold_days'] }}</td>
                      <td class="text-right">{{ $data['holidays'] }}</td>
                      <td class="text-right">{{ number_format($data['short_hours'], 2) }}</td>
                      <td class="text-right">{{ number_format($data['overtime_hours'], 2) }}</td>
                      @if($showSalary)
                        @if($line)
                          <td class="text-right">{{ $money($line['salary_for_days']) }}</td>
                          <td class="text-right">{{ $money($line['overtime_amount']) }}</td>
                          <td class="text-right">{{ $money($line['late_deduction']) }}</td>
                          <td class="text-right">{{ $money($line['temp_advance']) }}</td>
                          <td class="text-right">{{ $money($line['fixed_advance_deduction']) }}</td>
                          <td class="text-right font-weight-bold {{ $line['net_salary'] < 0 ? 'text-danger' : '' }}">{{ $money($line['net_salary']) }}</td>
                          <td>
                            @if($salary['source'] === 'payroll')
                              <span class="badge badge-success" title="Saved in the {{ $monthLabel }} payroll: worked {{ $num($line['actual_working_days']) }}, leaves {{ $num($line['paid_leaves']) }}">Payroll</span>
                            @else
                              <span class="badge badge-light border">Estimate</span>
                            @endif
                          </td>
                        @else
                          @for($i = 0; $i < 7; $i++)<td class="text-muted">-</td>@endfor
                        @endif
                      @endif
                    </tr>
                  @endforeach
                </tbody>
                @if($showSalary && count($summary))
                  <tfoot>
                    <tr>
                      <th></th>
                      <th>Total</th>
                      <th class="text-right">{{ $money(collect($summary)->sum('SALARY')) }}</th>
                      <th></th><th></th>
                      <th class="text-right">{{ collect($summary)->sum('absent_days') }}</th>
                      <th class="text-right">{{ collect($summary)->sum('hold_days') }}</th>
                      <th></th>
                      <th class="text-right">{{ number_format(collect($summary)->sum('short_hours'), 2) }}</th>
                      <th class="text-right">{{ number_format(collect($summary)->sum('overtime_hours'), 2) }}</th>
                      <th class="text-right">{{ $money($sums['salary_for_days']) }}</th>
                      <th class="text-right">{{ $money($sums['overtime_amount']) }}</th>
                      <th class="text-right">{{ $money($sums['late_deduction']) }}</th>
                      <th class="text-right">{{ $money($sums['temp_advance']) }}</th>
                      <th class="text-right">{{ $money($sums['fixed_advance_deduction']) }}</th>
                      <th class="text-right">{{ $money($sums['net_salary']) }}</th>
                      <th></th>
                    </tr>
                  </tfoot>
                @endif
              </table>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection