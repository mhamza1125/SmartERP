@extends('index')
@section('content')
@php
  $monthLabel = \Carbon\Carbon::createFromFormat('Y-m', $selectedMonth)->format('F Y');
  $num = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
  // Pay Remaining: the employees already paid are locked; the month's period is the saved payroll's
  $paying = ($mode ?? '') === 'pay';
  $paidCount = $paying ? $rows->where('paid', true)->count() : 0;
@endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>{{ $paying ? 'Pay Remaining Employees - ' . $monthLabel : ($editing ? 'Edit Payroll - ' . $monthLabel : 'Create Payroll') }}</h4>
            <div class="card-header-action">
              <a href="{{ route('payroll.index') }}" class="btn btn-secondary">Back to Payroll</a>
            </div>
          </div>
          <div class="card-body payroll-sheet">
            @if(session('warning'))
              <div class="alert alert-warning">{{ session('warning') }}</div>
            @endif
            @if ($errors->any())
              <div class="alert alert-danger">
                <strong>Please check:</strong>
                <ul class="mb-0">
                  @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                  @endforeach
                </ul>
              </div>
            @endif

            @if($paying)
              <div class="alert alert-info py-2">
                <strong>{{ $paidCount }} of {{ $rows->count() }} employees already paid.</strong>
                Paid employees are locked (<span class="badge badge-success">Paid</span>) and cannot be changed here.
                Tick the employees you are paying now and press <strong>Pay Selected Employees</strong>; only they are saved.
                @can('payroll_edit', App\Models\User::class)
                  To change a paid line, use <a href="{{ route('payroll.edit', $selectedMonth) }}">Edit</a>.
                @endcan
              </div>
            @endif

            <form action="{{ $paying ? route('payroll.payStore', $selectedMonth) : ($editing ? route('payroll.update', $selectedMonth) : route('payroll.store')) }}" method="POST" id="payrollForm">
              @csrf
              @if($editing) @method('PUT') @endif
              @unless($editing)<input type="hidden" name="month" value="{{ $selectedMonth }}">@endunless

              {{-- Payroll period: the values every employee's salary is calculated with --}}
              <div class="payroll-header">
                <div class="form-group">
                  <label>Month</label>
                  @if($editing)
                    {{-- The month the salary is for; changing it moves this payroll to that month --}}
                    @php $postedMonth = old('month', $selectedMonth); @endphp
                    <select class="form-control" name="month" id="monthEdit" title="Month the salary is for">
                      @if(! array_key_exists($selectedMonth, $monthOptions))
                        <option value="{{ $selectedMonth }}">{{ $monthLabel }}</option>
                      @endif
                      @foreach($monthOptions as $monthValue => $optionLabel)
                        <option value="{{ $monthValue }}" {{ $monthValue == $postedMonth ? 'selected' : '' }}>{{ $optionLabel }}</option>
                      @endforeach
                    </select>
                    <small class="form-text text-muted">Change it to move this payroll to another month.</small>
                  @elseif($paying)
                    <input type="text" class="form-control" value="{{ $monthLabel }}" readonly tabindex="-1">
                  @else
                    <select class="form-control" id="monthSelector">
                      @if(! array_key_exists($selectedMonth, $monthOptions))
                        <option value="{{ $selectedMonth }}" selected>{{ $monthLabel }}</option>
                      @endif
                      @foreach($monthOptions as $monthValue => $optionLabel)
                        <option value="{{ $monthValue }}" {{ $monthValue == $selectedMonth ? 'selected' : '' }}>{{ $optionLabel }}</option>
                      @endforeach
                    </select>
                  @endif
                </div>
                <div class="form-group">
                  <label>Total Working Days <span class="text-danger">*</span></label>
                  <input type="number" step="0.01" min="1" max="31" class="form-control js-period" name="total_working_days" id="total_working_days"
                         value="{{ old('total_working_days', $num($period['total_working_days'])) }}" required @if($paying) readonly tabindex="-1" title="The month's payroll uses these days for every employee" @endif>
                  <small class="form-text text-muted">Sundays left out; holidays stay in.</small>
                </div>
                <div class="form-group">
                  <label>Payment Date <span class="text-danger">*</span></label>
                  {{-- Pay Remaining: this payment's own date (the salary transactions of the employees paid now) --}}
                  <input type="date" class="form-control" name="payment_date"
                         value="{{ old('payment_date', $paying ? \App\Support\FinancialDate::today() : ($payroll?->payment_date ?? \App\Support\FinancialDate::today())) }}" required
                         {{ financialDateAttributes($paying ? null : $payroll?->payment_date) }}>
                  {{ financialDateHint() }}
                </div>
                <div class="form-group">
                  <label>Overtime Rate <small class="text-muted">x hourly wage</small></label>
                  <input type="number" step="0.01" min="0" max="10" class="form-control js-period" name="overtime_multiplier" id="overtime_multiplier"
                         value="{{ old('overtime_multiplier', $num($period['overtime_multiplier'])) }}" required @if($paying) readonly tabindex="-1" @endif>
                </div>
                <div class="form-group">
                  <label>Short Time Deduction <small class="text-muted">x hourly wage</small></label>
                  {{-- Fixed: short time is deducted at the normal hourly wage (user decision 2026-12-10) --}}
                  <input type="number" step="0.01" min="0" class="form-control js-period" name="late_multiplier" id="late_multiplier" value="1" readonly tabindex="-1"
                         title="Short time is deducted at the normal hourly wage">
                </div>
                <div class="form-group payroll-header__wide">
                  <label>Pay From (Bank / Cash) <span class="text-danger">*</span></label>
                  @php $selectedBank = (string) old('bank_id', $payroll?->bank_id ?? ''); @endphp
                  <select class="form-control select2" name="bank_id" required>
                    <option value="" disabled {{ $selectedBank === '' ? 'selected' : '' }}>Select Bank / Cash</option>
                    <option value="0" {{ $selectedBank === '0' ? 'selected' : '' }}>Cash</option>
                    @foreach($bank as $item)
                      <option value="{{ $item->bank_id }}" {{ $selectedBank === (string) $item->bank_id ? 'selected' : '' }}>{{ $item->hname }} - {{ $item->account_title }} ({{ $item->account }})</option>
                    @endforeach
                  </select>
                </div>
              </div>
              @php
                $monthEnd = \Carbon\Carbon::createFromFormat('Y-m', $selectedMonth)->endOfMonth()->toDateString();
                // Holidays grouped by name, dates only in the tooltip: "Eid ul Fitr (3), Labour Day"
                $holidayGroups = collect($holidays)->map(fn ($name, $date) => ['name' => $name, 'date' => $date])->groupBy('name');
              @endphp

              {{-- One compact line per notice; the full explanation is behind "How is the salary calculated?" --}}
              <div class="payroll-notes mb-3">
                @if($attendance['error'])
                  <div class="alert alert-warning py-2 mb-2">
                    <strong>Attendance machine could not be read:</strong> {{ $attendance['error'] }} Enter worked days, overtime and late hours by hand.
                  </div>
                @elseif(! $attendance['synced'])
                  <div class="alert alert-warning py-2 mb-2">
                    <strong>No machine punches for {{ $monthLabel }} yet</strong> (not downloaded?): worked days are set to full attendance, overtime / late to 0.
                    Download the machine data and reload, or enter them by hand.
                  </div>
                @else
                  <div class="alert alert-light border py-2 mb-2 d-flex flex-wrap align-items-center justify-content-between">
                    <span>
                      <strong>Attendance:</strong> worked days, overtime and late hours are filled in from the machine{{ $attendance['until'] < $monthEnd ? ' (data up to ' . formatDate($attendance['until']) . ')' : '' }}.
                      @if($payroll && ! $paying) Saved values are kept; the machine figure is under each box. @endif
                    </span>
                    @if($payroll && ! $paying)
                      <button type="button" class="btn btn-sm btn-outline-primary" id="useAttendance">Use attendance figures</button>
                    @endif
                  </div>
                  @if($attendance['warnings'])
                    <div class="alert alert-light border small py-2 mb-2">
                      @foreach($attendance['warnings'] as $warning)<div>{{ $warning }}</div>@endforeach
                    </div>
                  @endif
                @endif

                {{-- Company holidays of this month (HR / Payroll > Work Holidays): paid automatically --}}
                @if($holidays)
                  <div class="alert alert-info py-2 mb-2">
                    <strong>{{ count($holidays) }} paid holiday{{ count($holidays) == 1 ? '' : 's' }} this month:</strong>
                    @foreach($holidayGroups as $name => $days)
                      <span class="text-nowrap" title="{{ $days->map(fn ($d) => \Carbon\Carbon::parse($d['date'])->format('d M'))->implode(', ') }}">{{ $name }}{{ $days->count() > 1 ? ' (' . $days->count() . ')' : '' }}</span>{{ $loop->last ? '' : ',' }}
                    @endforeach
                    <div class="small mt-1">
                      They are <strong>paid automatically</strong> in the Holidays column. <strong>Do not add them to Worked</strong>:
                      check <strong>Paid days</strong> instead, e.g. 21 worked + {{ count($holidays) }} holidays = full salary.
                      @can('access', App\Models\Attendance::class)<a href="{{ route('holiday.index') }}">Work Holidays</a>@endcan
                    </div>
                  </div>
                @endif

                <button type="button" class="btn btn-sm btn-link px-0" data-toggle="collapse" data-target="#payrollHelp" aria-expanded="false" aria-controls="payrollHelp">
                  <i class="fas fa-question-circle"></i> How is the salary calculated?
                </button>
                <div class="collapse" id="payrollHelp">
                  <ul class="text-muted small mb-0 pl-3">
                    <li><strong>Total</strong> = the month's working days (Sundays left out). Holidays stay inside it, so do not lower it for holidays.</li>
                    <li><strong>Worked</strong> = days actually present. <strong>Paid days</strong> = Worked + Leaves + Holidays; at Paid = Total the employee gets the full gross salary.</li>
                    <li><strong>Absent</strong> = Total - Paid days; only absent days are deducted. Leaves and holidays never are.</li>
                    <li><strong>Hourly wage</strong> = gross / Total days / 8 (duty is 8 hours a day for everyone; the rest of the department's Work In to Work Out is the break).</li>
                    <li><strong>Overtime</strong> = hours worked beyond the 8-hour duty in a day, at hourly wage x the overtime rate. A late arrival made up the same day is not overtime. Work on a Sunday or holiday is all overtime.</li>
                    <li><strong>Short</strong> = hours under the 8-hour duty in a day (late arrival or early leave not made up), deducted at the normal hourly wage.</li>
                    <li>Machine figures: absent = a working day without any punch. <strong>Hold</strong> = one punch only: paid as a worked day, no overtime / short time until corrected.</li>
                    <li>Temp. Advance and Loan come from the employee's Give Loan entries (Loan is read-only). The overtime rate defaults from @if(auth()->user()->can('access', App\Models\Settings::class))<a href="{{ route('company') }}">Settings &gt; Company</a>@else Settings &gt; Company @endif.</li>
                  </ul>
                </div>
              </div>

              <div class="table-responsive">
                <table class="table table-sm table-hover payroll-table" id="employeeTable">
                  <thead>
                    <tr>
                      <th rowspan="2"><input type="checkbox" id="selectAll" title="{{ $paying ? 'Select all unpaid' : 'Select all' }}"></th>
                      <th rowspan="2">Employee</th>
                      <th rowspan="2" class="num">Gross Salary</th>
                      <th colspan="6" class="group">Attendance (days)</th>
                      <th rowspan="2" class="num">Salary for Days</th>
                      <th colspan="3" class="group">Overtime</th>
                      <th colspan="2" class="group" title="Hours under the 8-hour duty (late arrival / early leave not made up the same day)">Short Time</th>
                      <th rowspan="2" class="num">Temp. Advance</th>
                      <th colspan="3" class="group">Fixed Advance (Loan)</th>
                      <th rowspan="2" class="num" title="Rounded to the nearest 10">Total Salary</th>
                    </tr>
                    <tr>
                      <th class="num">Total</th>
                      <th class="num" title="Days actually present. Do not include holidays or leaves: they are added in Paid days">Worked</th>
                      <th class="num" title="Paid leaves: recorded, not deducted from salary">Leaves</th>
                      <th class="num" title="Company holidays this month (Work Holidays): paid, not deducted">Holidays</th>
                      <th class="num">Absent</th>
                      <th class="num" title="Worked + Leaves + Holidays, out of the employee's Total days. Full salary when they are equal">Paid days</th>
                      <th class="num">Hours</th>
                      <th class="num">Rate/Hr</th>
                      <th class="num">Amount</th>
                      <th class="num">Hours</th>
                      <th class="num">Deduction</th>
                      <th class="num">Loan</th>
                      <th class="num">Deduction</th>
                      <th class="num">Remaining</th>
                    </tr>
                  </thead>
                  <tbody>
                    @php $oldIds = old('employee_ids'); @endphp
                    @forelse($rows as $row)
                      @php
                        $id = $row->employee->employee_id;
                        $field = fn ($name, $default) => old("employees.{$id}.{$name}", $default);
                        // Pay Remaining: paid rows locked, unpaid ones start unticked (paid one by one)
                        $locked = $paying && $row->paid;
                        $checked = $oldIds !== null ? in_array((string) $id, array_map('strval', $oldIds), true) : ($paying ? false : $row->included);
                        $lock = $locked ? 'disabled' : '';
                      @endphp
                      <tr class="payroll-row{{ $locked ? ' payroll-row--paid table-light text-muted' : '' }}" data-gross="{{ (float) $row->employee->salary }}" data-hours="{{ $row->hours_per_day['hours'] ?? 0 }}" data-holidays="{{ $row->paid_holidays }}">
                        <td>
                          @if($locked)
                            <span class="badge badge-success" title="Already paid this month: locked">Paid</span>
                          @else
                            <input type="checkbox" name="employee_ids[]" value="{{ $id }}" class="employee-checkbox" {{ $checked ? 'checked' : '' }}>
                          @endif
                        </td>
                        <td class="text-nowrap">
                          <strong>{{ $row->employee->name }}</strong>
                          <div class="small text-muted">{{ $row->employee->employee_no }}{{ $row->employee->designation ? ' · ' . $row->employee->designation : '' }}</div>
                          @php $hrs = $row->hours_per_day; @endphp
                          @if($hrs['source'] !== 'missing')
                            <div class="small text-muted"
                                 title="8-hour duty; department Work In {{ $hrs['from'] }} to Work Out {{ $hrs['to'] }} with {{ App\Repositories\HeadRepository::breakLabel($hrs['break']) }} break">
                              {{ $num($hrs['hours']) }} hrs/day ({{ $hrs['from'] }}–{{ $hrs['to'] }}{{ $hrs['break'] ? ', break ' . App\Repositories\HeadRepository::breakLabel($hrs['break']) : '' }})
                              @if($row->saved_hours_per_day !== null && abs($row->saved_hours_per_day - $hrs['hours']) > 0.001)
                                <span class="text-danger" title="This line was saved with {{ $num($row->saved_hours_per_day) }} hrs/day; saving again uses {{ $num($hrs['hours']) }}">· saved {{ $num($row->saved_hours_per_day) }}</span>
                              @endif
                            </div>
                          @else
                            <div class="small text-danger" title="Set Work In / Work Out for the department under Settings > Heads > Departments">
                              8 hrs/day · department has no Work In / Out: no overtime / short time from the machine
                            </div>
                          @endif
                        </td>
                        <td class="num">{{ number_format((float) $row->employee->salary, 2) }}</td>
                        <td><input type="number" step="0.01" min="0" max="31" class="form-control form-control-sm js-input" data-field="total" {{ $lock }} name="employees[{{ $id }}][total_working_days]" value="{{ $field('total_working_days', $row->total_working_days !== null ? $num($row->total_working_days) : '') }}" title="This employee's total days (default: the header's). The salary is divided by these days."></td>
                        <td><input type="number" step="0.01" min="0" max="31" class="form-control form-control-sm js-input" data-field="actual" {{ $lock }} name="employees[{{ $id }}][actual_working_days]" value="{{ $field('actual_working_days', $row->actual_working_days !== null ? $num($row->actual_working_days) : '') }}" @if($row->attendance) data-absent="{{ $row->attendance['absent_days'] }}" @endif>
                          @if($row->attendance)
                            @if($row->attendance['punched_days'] === 0)
                              <small class="d-block text-danger text-nowrap" title="The machine has no punch of this employee this month">No punches</small>
                            @else
                              <small class="d-block text-muted text-nowrap" title="Absent days (no punch) on the attendance machine{{ $row->attendance['hold_days'] ? '; one-punch days (hold) are paid as worked' : '' }}">Att. {{ $row->attendance['absent_days'] }} absent{!! $row->attendance['hold_days'] ? ' &middot; <span class="text-warning">' . $row->attendance['hold_days'] . ' hold</span>' : '' !!}</small>
                            @endif
                          @endif
                          <small class="d-block text-danger js-worked-hint" hidden></small></td>
                        <td><input type="number" step="0.01" min="0" max="31" class="form-control form-control-sm js-input" data-field="leaves" {{ $lock }} name="employees[{{ $id }}][paid_leaves]" value="{{ $field('paid_leaves', $num($row->paid_leaves)) }}" title="Paid leave days (not deducted)"></td>
                        <td class="num"><span class="js-holidays"></span>
                          @if($row->saved_paid_holidays !== null && abs($row->saved_paid_holidays - $row->paid_holidays) > 0.001)
                            <small class="d-block text-danger text-nowrap" title="This line was saved with {{ $num($row->saved_paid_holidays) }} paid holidays; the holidays of the month have changed since. Saving again pays {{ $num($row->paid_holidays) }}.">saved {{ $num($row->saved_paid_holidays) }}</small>
                          @endif</td>
                        <td class="num js-absent"></td>
                        <td class="num text-nowrap js-paid-days"></td>
                        <td class="num js-salary-days"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="ot" {{ $lock }} name="employees[{{ $id }}][overtime_hours]" value="{{ $field('overtime_hours', $num($row->overtime_hours)) }}" @if($row->attendance) data-machine="{{ $row->attendance['overtime_hours'] }}" @endif>
                          @if($row->attendance)<small class="d-block text-muted text-nowrap" title="Overtime from the attendance machine">Att. {{ number_format($row->attendance['overtime_hours'], 2) }}</small>@endif</td>
                        <td class="num js-ot-rate"></td>
                        <td class="num js-ot-amount"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="late" {{ $lock }} name="employees[{{ $id }}][late_hours]" value="{{ $field('late_hours', $num($row->late_hours)) }}" title="Short time this month, in hours (e.g. 1.25 = 1 h 15 min): hours under the 8-hour duty" @if($row->attendance) data-machine="{{ $row->attendance['short_hours'] }}" @endif>
                          @if($row->attendance)<small class="d-block text-muted text-nowrap" title="Short time from the attendance machine">Att. {{ number_format($row->attendance['short_hours'], 2) }}</small>@endif</td>
                        <td class="num js-late-amount"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="temp" {{ $lock }} name="employees[{{ $id }}][temp_advance]" value="{{ $field('temp_advance', $num($row->temp_advance)) }}"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="loan" name="employees[{{ $id }}][fixed_advance]" value="{{ $num($row->fixed_advance) }}" readonly tabindex="-1" title="Open loan from the employee's Give Loan / repayment records"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="instalment" {{ $lock }} name="employees[{{ $id }}][fixed_advance_deduction]" value="{{ $field('fixed_advance_deduction', $num($row->fixed_advance_deduction)) }}">
                          <small class="d-block text-muted text-nowrap js-instalment-ratio" title="Deduction as a share of the outstanding loan and of gross salary"></small></td>
                        <td class="num js-remaining"></td>
                        <td class="num js-net font-weight-bold"></td>
                      </tr>
                    @empty
                      <tr><td colspan="20" class="text-center text-muted">No active salary employees found.</td></tr>
                    @endforelse
                  </tbody>
                  <tfoot>
                    <tr>
                      <th colspan="9" class="text-right">{{ $paying ? 'Paying now (selected) total' : 'Selected employees total' }}</th>
                      <th class="num" id="sumSalaryDays"></th>
                      <th></th><th></th>
                      <th class="num" id="sumOvertime"></th>
                      <th></th>
                      <th class="num" id="sumLate"></th>
                      <th class="num" id="sumTemp"></th>
                      <th></th>
                      <th class="num" id="sumInstalment"></th>
                      <th></th>
                      <th class="num" id="sumNet"></th>
                    </tr>
                  </tfoot>
                </table>
              </div>

              @unless($paying)
              <div class="form-group mt-3">
                <label>Notes</label>
                <textarea class="form-control" name="description" rows="2">{{ old('description', $payroll?->description) }}</textarea>
              </div>
              @endunless

              <div class="text-right">
                <button class="btn btn-success mt-3" type="submit">{{ $paying ? 'Pay Selected Employees' : ($editing ? 'Update Payroll' : 'Process Payroll') }}</button>
                <a href="{{ route('payroll.index') }}" class="btn btn-secondary">Cancel</a>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

@push('scripts')
<script>
  (function () {
    // Same formulas as PayrollRepository::calculate() (the server recalculates on save)
    var money = function (value) { return value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    var round2 = function (value) { return Math.round(value * 100) / 100; };
    // Total salary to the nearest 10 (server: PayrollRepository::roundSalary); the parts keep 2 decimals
    var round10 = function (value) { var r = (value < 0 ? -1 : 1) * Math.round(Math.abs(value) / 10) * 10; return r === 0 ? 0 : r; };
    var period = function (id) { return parseFloat(document.getElementById(id).value) || 0; };
    // Paid rows on Pay Remaining have no checkbox: never selected
    var isSelected = function (row) { var cb = row.querySelector('.employee-checkbox'); return !!(cb && cb.checked); };
    // Paid holidays of a row: the month's company holidays, at most the employee's own total days
    var holidaysOf = function (row) {
      var own = parseFloat(row.querySelector('[data-field="total"]').value) || 0;
      return Math.min(parseFloat(row.dataset.holidays) || 0, Math.max(0, own));
    };

    function recalc() {
      var totalDays = period('total_working_days');
      var otMultiplier = period('overtime_multiplier'), lateMultiplier = period('late_multiplier');
      var sums = { days: 0, ot: 0, late: 0, temp: 0, instalment: 0, net: 0 };

      document.querySelectorAll('.payroll-row').forEach(function (row) {
        var input = function (field) { var el = row.querySelector('[data-field="' + field + '"]'); return parseFloat(el.value) || 0; };
        // The employee's own total days default to the header's; worked days default to them minus paid holidays
        var ownInput = row.querySelector('[data-field="total"]');
        if (ownInput.value === '') ownInput.value = totalDays;
        var actualInput = row.querySelector('[data-field="actual"]');
        if (actualInput.value === '') actualInput.value = round2(Math.max(0, (parseFloat(ownInput.value) || 0) - holidaysOf(row)));
        var gross = parseFloat(row.dataset.gross) || 0;
        var hoursPerDay = parseFloat(row.dataset.hours) || 0; // always 8: the duty (server: PayrollRepository::hoursPerDay)
        var ownDays = input('total');
        var actual = input('actual');
        var leaves = input('leaves');
        var holidays = holidaysOf(row); // company holidays of the month, paid (server: Work Holidays)
        // Rate from this employee's own total days (header's when blank/0); worked days + paid leaves + paid holidays are paid at that rate
        var rateDays = ownDays > 0 ? ownDays : totalDays;
        var hourly = rateDays > 0 && hoursPerDay > 0 ? gross / rateDays / hoursPerDay : 0;
        // Never more than the full salary on screen (the server refuses more paid days than total days)
        var salaryDays = round2(rateDays > 0 ? gross * Math.min(actual + leaves + holidays, rateDays) / rateDays : 0);
        var otRate = hourly * otMultiplier;
        var otAmount = round2(round2(input('ot')) * otRate);
        var lateAmount = round2(round2(input('late')) * hourly * lateMultiplier);
        var loan = input('loan');
        var instalment = Math.min(input('instalment'), loan);
        var exact = round2(salaryDays + otAmount - lateAmount - input('temp') - instalment);
        var net = round10(exact);

        row.querySelector('.js-holidays').textContent = round2(holidays);
        var absent = row.querySelector('.js-absent');
        var paidDays = actual + leaves + holidays;
        var tooMany = paidDays > ownDays + 0.001;
        absent.textContent = round2(Math.max(0, ownDays - paidDays));
        // Paid days out of total: what the operator checks for "full salary"
        var paidCell = row.querySelector('.js-paid-days');
        paidCell.textContent = round2(paidDays) + ' / ' + round2(ownDays);
        paidCell.classList.toggle('text-success', !tooMany && Math.abs(paidDays - ownDays) < 0.001);
        paidCell.classList.toggle('text-danger', tooMany);
        paidCell.title = 'Worked ' + round2(actual) + ' + Leaves ' + round2(leaves) + ' + Holidays ' + round2(holidays);
        // Worked set too high (usually: holidays counted as worked days too)
        var maxWorked = round2(Math.max(0, ownDays - leaves - holidays));
        var hint = row.querySelector('.js-worked-hint');
        hint.hidden = !tooMany;
        row.classList.toggle('table-danger', tooMany);
        if (tooMany) {
          hint.innerHTML = 'Max ' + maxWorked + (holidays > 0 ? ': ' + round2(holidays) + ' holiday' + (holidays === 1 ? ' is' : 's are') + ' paid already' : '')
            + ' <a href="#" class="js-set-max" data-max="' + maxWorked + '">Set ' + maxWorked + '</a>';
        }
        row.querySelector('.js-salary-days').textContent = money(salaryDays);
        row.querySelector('.js-ot-rate').textContent = money(round2(otRate));
        row.querySelector('.js-ot-amount').textContent = money(otAmount);
        row.querySelector('.js-late-amount').textContent = money(lateAmount);
        row.querySelector('.js-remaining').textContent = money(round2(loan - instalment));
        // Deduction ratio: share of the outstanding loan and of gross salary (capped at the loan)
        var ratio = row.querySelector('.js-instalment-ratio');
        if (ratio) {
          var entered = input('instalment');
          ratio.textContent = loan > 0
            ? (instalment / loan * 100).toFixed(1) + '% of loan' + (gross > 0 ? ' · ' + (instalment / gross * 100).toFixed(1) + '% of salary' : '')
            : (entered > 0 ? 'No open loan' : '');
          ratio.classList.toggle('text-danger', entered > loan + 0.001);
          ratio.classList.toggle('text-muted', entered <= loan + 0.001);
        }
        var netCell = row.querySelector('.js-net');
        netCell.textContent = money(net);
        netCell.title = exact !== net ? 'Rounded to the nearest 10 from ' + money(exact) + ' (round off ' + (net - exact > 0 ? '+' : '') + money(round2(net - exact)) + ')' : '';
        netCell.classList.toggle('text-danger', exact < 0);

        if (isSelected(row)) {
          sums.days += salaryDays; sums.ot += otAmount; sums.late += lateAmount;
          sums.temp += input('temp'); sums.instalment += instalment; sums.net += net;
        }
      });

      document.getElementById('sumSalaryDays').textContent = money(sums.days);
      document.getElementById('sumOvertime').textContent = money(sums.ot);
      document.getElementById('sumLate').textContent = money(sums.late);
      document.getElementById('sumTemp').textContent = money(sums.temp);
      document.getElementById('sumInstalment').textContent = money(sums.instalment);
      document.getElementById('sumNet').textContent = money(sums.net);
      return sums;
    }

    document.querySelectorAll('.js-input, .js-period').forEach(function (el) { el.addEventListener('input', recalc); });
    document.querySelectorAll('.employee-checkbox').forEach(function (el) { el.addEventListener('change', recalc); });
    // "Set 21": put the highest allowed worked days in the row
    document.getElementById('employeeTable').addEventListener('click', function (e) {
      var link = e.target.closest('.js-set-max');
      if (!link) return;
      e.preventDefault();
      link.closest('.payroll-row').querySelector('[data-field="actual"]').value = link.dataset.max;
      recalc();
    });
    // Changing the header's total days moves the rows that followed it (own total = header);
    // their worked days follow too where they were total - machine absents (or full attendance).
    // Rows changed by hand keep their days.
    var lastTotal = period('total_working_days');
    document.getElementById('total_working_days').addEventListener('change', function () {
      var total = period('total_working_days');
      document.querySelectorAll('.payroll-row').forEach(function (row) {
        var own = row.querySelector('[data-field="total"]');
        var actual = row.querySelector('[data-field="actual"]');
        var absent = parseFloat(actual.dataset.absent) || 0;
        var holidays = parseFloat(row.dataset.holidays) || 0;
        if ((parseFloat(own.value) || 0) !== lastTotal) return;
        if ((parseFloat(actual.value) || 0) === round2(Math.max(0, lastTotal - absent - Math.min(holidays, lastTotal)))) {
          actual.value = round2(Math.max(0, total - absent - Math.min(holidays, total)));
        }
        own.value = total;
      });
      lastTotal = total;
      recalc();
    });
    document.getElementById('selectAll').addEventListener('change', function () {
      var on = this.checked;
      document.querySelectorAll('.employee-checkbox').forEach(function (cb) { cb.checked = on; });
      recalc();
    });
    // Saved sheet: replace worked days (own total - absents - paid holidays), overtime and late hours with the machine figures
    var useAttendance = document.getElementById('useAttendance');
    if (useAttendance) {
      useAttendance.addEventListener('click', function () {
        document.querySelectorAll('[data-field="ot"][data-machine], [data-field="late"][data-machine]').forEach(function (el) {
          el.value = el.dataset.machine;
        });
        document.querySelectorAll('[data-field="actual"][data-absent]').forEach(function (el) {
          var row = el.closest('.payroll-row');
          var own = parseFloat(row.querySelector('[data-field="total"]').value) || 0;
          el.value = round2(Math.max(0, own - (parseFloat(el.dataset.absent) || 0) - holidaysOf(row)));
        });
        recalc();
      });
    }
    var monthSelector = document.getElementById('monthSelector');
    if (monthSelector) {
      monthSelector.addEventListener('change', function () {
        window.location.href = "{{ route('payroll.create') }}?month=" + this.value;
      });
    }
    recalc();

    // Warn before paying more than the selected account holds
    var form = document.getElementById('payrollForm');
    form.addEventListener('submit', function (e) {
      if (form.dataset.confirmed) return;
      e.preventDefault();
      if (!document.querySelectorAll('.employee-checkbox:checked').length) {
        alert('Please select at least one employee');
        return;
      }
      // Selected rows with more paid days than total days: say which, before the server refuses them
      var over = [];
      document.querySelectorAll('.payroll-row').forEach(function (row) {
        if (isSelected(row) && row.classList.contains('table-danger')) {
          over.push(row.querySelector('td.text-nowrap strong').textContent.trim());
        }
      });
      if (over.length) {
        alert('Worked days are too high for: ' + over.join(', ') + '.\n\nHolidays and leaves are already paid in Paid days, so do not add them to Worked. Use "Set" under the Worked box.');
        return;
      }
      var bankSelect = form.querySelector('select[name="bank_id"]');
      if (bankSelect.value === '') {
        alert('Please select a bank / cash account');
        return;
      }
      var total = recalc().net;
      var submit = function () { form.dataset.confirmed = '1'; form.submit(); };
      fetch("{{ url('/payroll/bank-balance') }}/" + bankSelect.value)
        .then(function (response) { return response.json(); })
        .then(function (data) {
          if (data.balance >= total) return submit();
          swal({
            title: 'Insufficient Balance',
            text: 'Balance in ' + bankSelect.options[bankSelect.selectedIndex].text + ' is Rs. ' + money(data.balance)
              + ', payroll needs Rs. ' + money(total) + '. Proceed anyway?',
            icon: 'warning', buttons: { cancel: 'No', confirm: 'Yes, Proceed' }, dangerMode: true
          }).then(function (ok) { if (ok) submit(); });
        })
        .catch(function () { submit(); });
    });
  })();
</script>
@endpush
@endsection
