@extends('index')
@section('content')
@php
  $monthLabel = \Carbon\Carbon::createFromFormat('Y-m', $payroll->month)->format('F Y');
  $num = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
  // Absent = the employee's own total days - worked days - paid leaves - paid holidays
@endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Payroll - {{ $monthLabel }}</h4>
            <div class="card-header-action">
              <a href="{{ route('payroll.print', $payroll->month) }}" class="btn btn-info" target="_blank"><i class="fas fa-print"></i> Print Payroll</a>
              <a href="{{ route('payroll.vouchers', $payroll->month) }}" class="btn btn-primary" target="_blank" title="Payment voucher of every salary paid this month"><i class="fas fa-file-invoice-dollar"></i> Print All Payment Vouchers</a>
              <a href="{{ route('payroll.slips', $payroll->month) }}" class="btn btn-primary" target="_blank" title="Salary slip of every employee this month"><i class="fas fa-file-alt"></i> Print All Salary Slips</a>
              @can('payroll_create', App\Models\User::class)<a href="{{ route('payroll.pay', $payroll->month) }}" class="btn btn-success" title="Pay the employees not paid yet; paid ones stay locked"><i class="fas fa-user-check"></i> Pay Remaining</a>@endcan
              @can('payroll_edit', App\Models\User::class)<a href="{{ route('payroll.edit', $payroll->month) }}" class="btn btn-warning"><i class="fas fa-edit"></i> Edit</a>@endcan
              <a href="{{ route('payroll.index') }}" class="btn btn-secondary">Back</a>
              @can('payroll_delete', App\Models\User::class)@include('deleteButton', ['url' => route('payroll.destroy', $payroll->month), 'check' => route('payroll.deleteCheck', $payroll->month), 'label' => 'Payroll ' . $payroll->month, 'class' => 'btn btn-danger', 'text' => '<i class="fas fa-trash"></i> Delete'])@endcan
            </div>
          </div>
          <div class="card-body payroll-sheet">
            <div class="ptc-page">
              {{-- Two rows, same order as the payroll sheet header: period, then rates and totals --}}
              <div class="ptc-facts ptc-facts--4">
                <div><span class="ptc-fact-label">Total Working Days</span><span class="ptc-fact-value">{{ $num($payroll->total_working_days) }}</span></div>
                <div><span class="ptc-fact-label">Hours / Day</span><span class="ptc-fact-value">Department Work In / Out</span></div>
                <div><span class="ptc-fact-label">Payment Date</span><span class="ptc-fact-value">{{ formatDate($payroll->payment_date) }}</span></div>
                <div><span class="ptc-fact-label">Paid From</span><span class="ptc-fact-value">{{ $accountName }}</span></div>
                <div><span class="ptc-fact-label">Overtime Rate</span><span class="ptc-fact-value">{{ $num($payroll->overtime_multiplier) }}x hourly wage</span></div>
                <div><span class="ptc-fact-label">Short Time Deduction</span><span class="ptc-fact-value">{{ $num($payroll->late_multiplier) }}x hourly wage</span></div>
                <div><span class="ptc-fact-label">Employees</span><span class="ptc-fact-value">{{ $items->count() }}</span></div>
                <div><span class="ptc-fact-label">Total Payable</span><span class="ptc-fact-value">{{ number_format($items->sum('net_salary'), 2) }}</span></div>
              </div>
            </div>
            @if($payroll->description)
              <p class="small text-muted">{{ $payroll->description }}</p>
            @endif

            <div class="table-responsive">
              <table class="table table-sm table-hover payroll-table">
                <thead>
                  <tr>
                    <th rowspan="2">Employee</th>
                    <th rowspan="2" class="num">Gross Salary</th>
                    <th colspan="5" class="group">Attendance (days)</th>
                    <th rowspan="2" class="num">Salary for Days</th>
                    <th colspan="3" class="group">Overtime</th>
                    <th colspan="2" class="group">Short Time</th>
                    <th rowspan="2" class="num">Temp. Advance</th>
                    <th colspan="3" class="group">Fixed Advance (Loan)</th>
                    <th rowspan="2" class="num">Total Salary</th>
                    <th rowspan="2">Print</th>
                  </tr>
                  <tr>
                    <th class="num">Total</th>
                    <th class="num">Worked</th>
                    <th class="num" title="Paid leaves (not deducted)">Leaves</th>
                    <th class="num" title="Company holidays (Work Holidays), paid">Holidays</th>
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
                  @forelse($items as $item)
                    <tr>
                      <td class="text-nowrap">
                        <strong>{{ $item->name }}</strong>
                        <div class="small text-muted">{{ $item->employee_no }}{{ $item->designation ? ' · ' . $item->designation : '' }}</div>
                        {{-- Paid on another day / from another account (Pay Remaining) --}}
                        @if($item->paid_date && (substr($item->paid_date, 0, 10) !== substr($payroll->payment_date, 0, 10) || (int) $item->paid_bank_id !== (int) $payroll->bank_id))
                          <div class="small text-info">Paid {{ formatDate($item->paid_date) }}{{ (int) $item->paid_bank_id !== (int) $payroll->bank_id ? ' · ' . ($accountNames[(int) $item->paid_bank_id] ?? '') : '' }}</div>
                        @endif
                        @if($item->hours_per_day !== null)<div class="small text-muted">{{ $num($item->hours_per_day) }} hrs/day</div>@endif
                      </td>
                      <td class="num">{{ number_format($item->gross_salary, 2) }}</td>
                      <td class="num">{{ $num($item->total_working_days) }}</td>
                      <td class="num">{{ $num($item->actual_working_days) }}</td>
                      <td class="num">{{ $num($item->paid_leaves) }}</td>
                      <td class="num">{{ $num($item->paid_holidays) }}</td>
                      <td class="num">{{ $num(max(0, $item->total_working_days - $item->actual_working_days - $item->paid_leaves - (float) $item->paid_holidays)) }}</td>
                      <td class="num">{{ number_format($item->salary_for_days, 2) }}</td>
                      <td class="num">{{ number_format((float) $item->overtime_hours, 2) }}</td>
                      <td class="num">{{ number_format($item->overtime_rate, 2) }}</td>
                      <td class="num">{{ number_format($item->overtime_amount, 2) }}</td>
                      <td class="num">{{ number_format((float) $item->late_hours, 2) }}</td>
                      <td class="num">{{ number_format($item->late_deduction, 2) }}</td>
                      <td class="num">{{ number_format($item->temp_advance, 2) }}</td>
                      <td class="num">{{ number_format($item->fixed_advance, 2) }}</td>
                      <td class="num">{{ number_format($item->fixed_advance_deduction, 2) }}</td>
                      <td class="num">{{ number_format($item->remaining_fixed_advance, 2) }}</td>
                      <td class="num font-weight-bold">{{ number_format($item->net_salary, 2) }}</td>
                      <td>
                        <a href="{{ route('payroll.slip', $item->payroll_item_id) }}" target="_blank" class="btn btn-sm btn-outline-info" title="Print salary slip">
                          <i class="fas fa-print"></i> Slip
                        </a>
                        @if($item->salary_transaction_id)
                          @if(auth()->user()->can('show', App\Models\Transaction::class))<a href="{{ route('payment.print', $item->salary_transaction_id) }}" target="_blank" class="btn btn-sm btn-outline-primary" title="Print payment voucher">
                            <i class="fas fa-print"></i> Voucher
                          </a>@endif
                        @endif
                      </td>
                    </tr>
                  @empty
                    <tr><td colspan="19" class="text-center text-muted">No employees in this payroll.</td></tr>
                  @endforelse
                </tbody>
                @if($items->isNotEmpty())
                  <tfoot>
                    <tr>
                      <th class="text-right" colspan="7">Total</th>
                      <th class="num">{{ number_format($items->sum('salary_for_days'), 2) }}</th>
                      <th colspan="2"></th>
                      <th class="num">{{ number_format($items->sum('overtime_amount'), 2) }}</th>
                      <th></th>
                      <th class="num">{{ number_format($items->sum('late_deduction'), 2) }}</th>
                      <th class="num">{{ number_format($items->sum('temp_advance'), 2) }}</th>
                      <th></th>
                      <th class="num">{{ number_format($items->sum('fixed_advance_deduction'), 2) }}</th>
                      <th></th>
                      <th class="num">{{ number_format($items->sum('net_salary'), 2) }}</th>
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
