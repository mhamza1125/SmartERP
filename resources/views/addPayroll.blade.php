@extends('index')
@section('content')
@php
  $monthLabel = \Carbon\Carbon::createFromFormat('Y-m', $selectedMonth)->format('F Y');
  $num = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
@endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>{{ $editing ? 'Edit Payroll - ' . $monthLabel : 'Create Payroll' }}</h4>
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

            <form action="{{ $editing ? route('payroll.update', $selectedMonth) : route('payroll.store') }}" method="POST" id="payrollForm">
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
                         value="{{ old('total_working_days', $num($period['total_working_days'])) }}" required>
                </div>
                <div class="form-group">
                  <label>Payment Date <span class="text-danger">*</span></label>
                  <input type="date" class="form-control" name="payment_date"
                         value="{{ old('payment_date', $payroll?->payment_date ?? date('Y-m-d')) }}" required>
                </div>
                <div class="form-group">
                  <label>Overtime Rate <small class="text-muted">x hourly wage</small></label>
                  <input type="number" step="0.01" min="0" max="10" class="form-control js-period" name="overtime_multiplier" id="overtime_multiplier"
                         value="{{ old('overtime_multiplier', $num($period['overtime_multiplier'])) }}" required>
                </div>
                <div class="form-group">
                  <label>Late Deduction <small class="text-muted">x hourly wage</small></label>
                  <input type="number" step="0.01" min="0" max="10" class="form-control js-period" name="late_multiplier" id="late_multiplier"
                         value="{{ old('late_multiplier', $num($period['late_multiplier'])) }}" required>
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
              <p class="text-muted small mb-3">
                Hourly wage = gross salary / employee's Total days / hours per day. Hours per day are worked out from the
                employee's department: Work In to Work Out minus the break (Settings &gt; Heads &gt; Departments); they are
                never entered by hand. A department without times has no hourly wage, so its employees get no overtime /
                late deduction (shown in red). Each employee's Total days
                can be changed and the salary is divided by that row's days;
                paid Leaves and company Holidays (Work Holidays, filled in automatically) are not deducted. Overtime and late time are in hours. Defaults come from
                @if(auth()->user()->can('access', App\Models\Settings::class))<a href="{{ route('company') }}">Settings &gt; Company</a>@endif. Temporary advances and the open fixed loan are filled in
                from the employee's Give Loan entries. The Loan amount is read-only (it always comes from those records);
                every other value can be changed.
              </p>

              {{-- Worked days (absents), overtime and late hours from the attendance machine (department working hours) --}}
              @if($attendance['error'])
                <div class="alert alert-warning">
                  Attendance could not be read from the machine: {{ $attendance['error'] }}
                  Enter worked days, overtime and late hours by hand.
                </div>
              @elseif(! $attendance['synced'])
                <div class="alert alert-warning">
                  The attendance machine has no punches for {{ $monthLabel }}{{ $attendance['until'] < \Carbon\Carbon::createFromFormat('Y-m', $selectedMonth)->endOfMonth()->toDateString() ? ' up to ' . formatDate($attendance['until']) : '' }}
                  (not downloaded yet?), so worked days are set to full attendance and overtime / late hours to 0. Enter them by hand, or
                  download the machine data and reload this page.
                </div>
              @else
                <div class="alert alert-light border d-flex flex-wrap align-items-center justify-content-between">
                  <span>
                    <strong>Attendance:</strong> worked days (total days minus absents and paid holidays), overtime and late hours for {{ $monthLabel }}
                    come from the attendance machine{{ $attendance['until'] < \Carbon\Carbon::createFromFormat('Y-m', $selectedMonth)->endOfMonth()->toDateString() ? ' (machine data up to ' . formatDate($attendance['until']) . '; later days count as worked)' : '' }},
                    using each employee's department working hours. Absent = a working day without any punch; a day with a single punch counts as worked.
                    @if($payroll) Saved values are kept; the machine figure is shown under each box. @endif
                  </span>
                  @if($payroll)
                    <button type="button" class="btn btn-sm btn-outline-primary mt-1" id="useAttendance">Use attendance figures</button>
                  @endif
                </div>
                @if($attendance['warnings'])
                  <div class="alert alert-light border small">
                    @foreach($attendance['warnings'] as $warning)<div>{{ $warning }}</div>@endforeach
                  </div>
                @endif
              @endif

              {{-- Company holidays of this month (HR / Payroll > Work Holidays): paid, never absent --}}
              @if($holidays)
                <div class="alert alert-light border">
                  <strong>Paid holidays in {{ $monthLabel }}: {{ count($holidays) }} day{{ count($holidays) == 1 ? '' : 's' }}</strong>
                  ({{ collect($holidays)->map(fn ($name, $date) => \Carbon\Carbon::parse($date)->format('d M') . ' ' . $name)->implode(', ') }}).
                  They are part of the total days and paid like worked days, so they are not counted as worked or absent.
                  @can('access', App\Models\Attendance::class)<a href="{{ route('holiday.index') }}">Work Holidays</a>@endcan
                </div>
              @endif

              <div class="table-responsive">
                <table class="table table-sm table-hover payroll-table" id="employeeTable">
                  <thead>
                    <tr>
                      <th rowspan="2"><input type="checkbox" id="selectAll" title="Select all"></th>
                      <th rowspan="2">Employee</th>
                      <th rowspan="2" class="num">Gross Salary</th>
                      <th colspan="5" class="group">Attendance (days)</th>
                      <th rowspan="2" class="num">Salary for Days</th>
                      <th colspan="3" class="group">Overtime</th>
                      <th colspan="2" class="group">Late</th>
                      <th rowspan="2" class="num">Temp. Advance</th>
                      <th colspan="3" class="group">Fixed Advance (Loan)</th>
                      <th rowspan="2" class="num">Total Salary</th>
                    </tr>
                    <tr>
                      <th class="num">Total</th>
                      <th class="num">Worked</th>
                      <th class="num" title="Paid leaves: recorded, not deducted from salary">Leaves</th>
                      <th class="num" title="Company holidays this month (Work Holidays): paid, not deducted">Holidays</th>
                      <th class="num">Absent</th>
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
                        $checked = $oldIds !== null ? in_array((string) $id, array_map('strval', $oldIds), true) : $row->included;
                      @endphp
                      <tr class="payroll-row" data-gross="{{ (float) $row->employee->salary }}" data-hours="{{ $row->hours_per_day['hours'] ?? 0 }}" data-holidays="{{ $row->paid_holidays }}">
                        <td><input type="checkbox" name="employee_ids[]" value="{{ $id }}" class="employee-checkbox" {{ $checked ? 'checked' : '' }}></td>
                        <td class="text-nowrap">
                          <strong>{{ $row->employee->name }}</strong>
                          <div class="small text-muted">{{ $row->employee->employee_no }}{{ $row->employee->designation ? ' · ' . $row->employee->designation : '' }}</div>
                          @php $hrs = $row->hours_per_day; @endphp
                          @if($hrs['hours'])
                            <div class="small text-muted"
                                 title="Department Work In {{ $hrs['from'] }} to Work Out {{ $hrs['to'] }} minus {{ App\Repositories\HeadRepository::breakLabel($hrs['break']) }}">
                              {{ $num($hrs['hours']) }} hrs/day ({{ $hrs['from'] }}–{{ $hrs['to'] }}{{ $hrs['break'] ? ', break ' . App\Repositories\HeadRepository::breakLabel($hrs['break']) : '' }})
                              @if($row->saved_hours_per_day !== null && abs($row->saved_hours_per_day - $hrs['hours']) > 0.001)
                                <span class="text-danger" title="This line was saved with {{ $num($row->saved_hours_per_day) }} hrs/day; saving again uses {{ $num($hrs['hours']) }}">· saved {{ $num($row->saved_hours_per_day) }}</span>
                              @endif
                            </div>
                          @else
                            <div class="small text-danger" title="Set Work In / Work Out (and break) for the department under Settings > Heads > Departments">
                              No working hours: department has no Work In / Out
                            </div>
                          @endif
                        </td>
                        <td class="num">{{ number_format((float) $row->employee->salary, 2) }}</td>
                        <td><input type="number" step="0.01" min="0" max="31" class="form-control form-control-sm js-input" data-field="total" name="employees[{{ $id }}][total_working_days]" value="{{ $field('total_working_days', $row->total_working_days !== null ? $num($row->total_working_days) : '') }}" title="This employee's total days (default: the header's). The salary is divided by these days."></td>
                        <td><input type="number" step="0.01" min="0" max="31" class="form-control form-control-sm js-input" data-field="actual" name="employees[{{ $id }}][actual_working_days]" value="{{ $field('actual_working_days', $row->actual_working_days !== null ? $num($row->actual_working_days) : '') }}" @if($row->attendance) data-absent="{{ $row->attendance['absent_days'] }}" @endif>
                          @if($row->attendance)
                            @if($row->attendance['punched_days'] === 0)
                              <small class="d-block text-danger text-nowrap" title="The machine has no punch of this employee this month">No punches</small>
                            @else
                              <small class="d-block text-muted text-nowrap" title="Absent days (no punch) on the attendance machine{{ $row->attendance['single_days'] ? '; single-punch days are counted as worked' : '' }}">Att. {{ $row->attendance['absent_days'] }} absent{!! $row->attendance['single_days'] ? ' &middot; <span class="text-warning">' . $row->attendance['single_days'] . ' single</span>' : '' !!}</small>
                            @endif
                          @endif</td>
                        <td><input type="number" step="0.01" min="0" max="31" class="form-control form-control-sm js-input" data-field="leaves" name="employees[{{ $id }}][paid_leaves]" value="{{ $field('paid_leaves', $num($row->paid_leaves)) }}" title="Paid leave days (not deducted)"></td>
                        <td class="num"><span class="js-holidays"></span>
                          @if($row->saved_paid_holidays !== null && abs($row->saved_paid_holidays - $row->paid_holidays) > 0.001)
                            <small class="d-block text-danger text-nowrap" title="This line was saved with {{ $num($row->saved_paid_holidays) }} paid holidays; the holidays of the month have changed since. Saving again pays {{ $num($row->paid_holidays) }}.">saved {{ $num($row->saved_paid_holidays) }}</small>
                          @endif</td>
                        <td class="num js-absent"></td>
                        <td class="num js-salary-days"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="ot" name="employees[{{ $id }}][overtime_hours]" value="{{ $field('overtime_hours', $num($row->overtime_hours)) }}" @if($row->attendance) data-machine="{{ $row->attendance['overtime_hours'] }}" @endif>
                          @if($row->attendance)<small class="d-block text-muted text-nowrap" title="Overtime from the attendance machine">Att. {{ number_format($row->attendance['overtime_hours'], 2) }}</small>@endif</td>
                        <td class="num js-ot-rate"></td>
                        <td class="num js-ot-amount"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="late" name="employees[{{ $id }}][late_hours]" value="{{ $field('late_hours', $num($row->late_hours)) }}" title="Total late time this month, in hours (e.g. 1.25 = 1 h 15 min)" @if($row->attendance) data-machine="{{ $row->attendance['late_hours'] }}" @endif>
                          @if($row->attendance)<small class="d-block text-muted text-nowrap" title="Late time from the attendance machine">Att. {{ number_format($row->attendance['late_hours'], 2) }}</small>@endif</td>
                        <td class="num js-late-amount"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="temp" name="employees[{{ $id }}][temp_advance]" value="{{ $field('temp_advance', $num($row->temp_advance)) }}"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="loan" name="employees[{{ $id }}][fixed_advance]" value="{{ $num($row->fixed_advance) }}" readonly tabindex="-1" title="Open loan from the employee's Give Loan / repayment records"></td>
                        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm js-input" data-field="instalment" name="employees[{{ $id }}][fixed_advance_deduction]" value="{{ $field('fixed_advance_deduction', $num($row->fixed_advance_deduction)) }}">
                          <small class="d-block text-muted text-nowrap js-instalment-ratio" title="Deduction as a share of the outstanding loan and of gross salary"></small></td>
                        <td class="num js-remaining"></td>
                        <td class="num js-net font-weight-bold"></td>
                      </tr>
                    @empty
                      <tr><td colspan="19" class="text-center text-muted">No active salary employees found.</td></tr>
                    @endforelse
                  </tbody>
                  <tfoot>
                    <tr>
                      <th colspan="8" class="text-right">Selected employees total</th>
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

              <div class="form-group mt-3">
                <label>Notes</label>
                <textarea class="form-control" name="description" rows="2">{{ old('description', $payroll?->description) }}</textarea>
              </div>

              <div class="text-right">
                <button class="btn btn-success" type="submit">{{ $editing ? 'Update Payroll' : 'Process Payroll' }}</button>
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
    var period = function (id) { return parseFloat(document.getElementById(id).value) || 0; };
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
        var hoursPerDay = parseFloat(row.dataset.hours) || 0; // the department's Work In to Work Out minus break (0 = none set)
        var ownDays = input('total');
        var actual = input('actual');
        var leaves = input('leaves');
        var holidays = holidaysOf(row); // company holidays of the month, paid (server: Work Holidays)
        // Rate from this employee's own total days (header's when blank/0); worked days + paid leaves + paid holidays are paid at that rate
        var rateDays = ownDays > 0 ? ownDays : totalDays;
        var hourly = rateDays > 0 && hoursPerDay > 0 ? gross / rateDays / hoursPerDay : 0;
        var salaryDays = round2(rateDays > 0 ? gross * (actual + leaves + holidays) / rateDays : 0);
        var otRate = hourly * otMultiplier;
        var otAmount = round2(round2(input('ot')) * otRate);
        var lateAmount = round2(round2(input('late')) * hourly * lateMultiplier);
        var loan = input('loan');
        var instalment = Math.min(input('instalment'), loan);
        var net = round2(salaryDays + otAmount - lateAmount - input('temp') - instalment);

        row.querySelector('.js-holidays').textContent = round2(holidays);
        var absent = row.querySelector('.js-absent');
        var tooMany = actual + leaves + holidays > ownDays + 0.001;
        absent.textContent = round2(Math.max(0, ownDays - actual - leaves - holidays));
        absent.classList.toggle('text-danger', tooMany);
        absent.title = tooMany ? 'Worked days plus leaves plus holidays are more than the total days' : '';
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
        netCell.classList.toggle('text-danger', net < 0);

        if (row.querySelector('.employee-checkbox').checked) {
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
