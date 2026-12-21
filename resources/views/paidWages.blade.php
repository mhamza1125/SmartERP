@extends('index')
@section('content')
{{--
  Paid Wages (PaidWagesController::index): wages paid to employees and contractors, newest first,
  25 a page from the database (never the whole table). Work Wages (/wages) = wages earned.
--}}
@php $person = $filters['person'] ?? ''; @endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Paid Wages</h4>
            <div class="card-header-action">
              @can('create', App\Models\Transaction::class)
                <a href="{{ route('transaction.addEPayment') }}" class="btn btn-primary">Pay Employee</a>
                <a href="{{ route('transaction.addCPayment') }}" class="btn btn-primary">Pay Contractor</a>
              @endcan
            </div>
          </div>
          <div class="card-body">
            @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
            <form action="{{ route('paidWages') }}" method="GET">
              <div class="row">
                {{-- Native date boxes: .datepicker fills an empty box with today, which would filter by it --}}
                <div class="col-md-2 form-group">
                  <label>Date From</label>
                  <input type="date" class="form-control" name="dfrom" value="{{ $filters['dfrom'] ?? '' }}">
                </div>
                <div class="col-md-2 form-group">
                  <label>Date To</label>
                  <input type="date" class="form-control" name="dto" value="{{ $filters['dto'] ?? '' }}">
                </div>
                <div class="col-md-3 form-group">
                  <label>Paid To</label>
                  <select class="form-control select2" name="person" style="width: 100%">
                    <option value="">Everyone</option>
                    <option value="employee" {{ $person === 'employee' ? 'selected' : '' }}>All Employees</option>
                    <option value="contractor" {{ $person === 'contractor' ? 'selected' : '' }}>All Contractors</option>
                    <optgroup label="Employees">
                      @foreach($employees as $row)
                        <option value="employee-{{ $row->employee_id }}" {{ $person === 'employee-'.$row->employee_id ? 'selected' : '' }}>{{ $row->employee_no }} - {{ $row->name }}</option>
                      @endforeach
                    </optgroup>
                    <optgroup label="Contractors">
                      @foreach($contractors as $row)
                        <option value="contractor-{{ $row->vendor_id }}" {{ $person === 'contractor-'.$row->vendor_id ? 'selected' : '' }}>{{ $row->vendor_no }} - {{ $row->fname }}</option>
                      @endforeach
                    </optgroup>
                  </select>
                </div>
                <div class="col-md-2 form-group">
                  <label>Wage Slip No</label>
                  <input type="text" class="form-control" name="slip_no" value="{{ $filters['slip_no'] ?? '' }}" maxlength="30" placeholder="e.g. WS-2612-001">
                </div>
                <div class="col-md-3 form-group mt-4">
                  <button class="btn btn-primary mt-2" type="submit">Filter</button>
                  @if($filters)<a href="{{ route('paidWages') }}" class="btn btn-secondary mt-2">Clear</a>@endif
                </div>
              </div>
            </form>

            <p class="mb-2">
              {{ number_format($payments->total()) }} payment{{ $payments->total() === 1 ? '' : 's' }}{{ $filters ? ' match the filters' : '' }},
              total <b>{{ number_format($total, 2) }}</b>
            </p>
            <div class="table-responsive">
              <table class="table table-striped table-hover">
                <thead>
                  <tr>
                    <th>Sr.</th>
                    <th>Wage Slip No</th>
                    <th>Voucher No</th>
                    <th>Date</th>
                    <th>Paid To</th>
                    <th>Paid From / Details</th>
                    <th class="text-right">Amount</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  @forelse($payments as $item)
                    @php $info = $details[$item->transaction_id] ?? null; @endphp
                    <tr>
                      <td>{{ $payments->firstItem() + $loop->index }}</td>
                      <td class="text-nowrap"><b>{{ wageSlipNo($item) ?? '-' }}</b></td>
                      <td class="text-nowrap">{{ voucherNo($item->transaction_id, $item->transaction_date) }}</td>
                      <td class="text-nowrap">{{ formatDate($item->transaction_date) }}</td>
                      <td>{{ $info->party ?? '-' }}<br><small class="text-muted">{{ transactionLabel($item->transaction_to) }}</small></td>
                      <td>{{ collect([$info->details['Paid From'] ?? null, $info->cheque_no ?? null ? 'Cheque '.$info->cheque_no : null, $info->note ?? null])->filter()->implode(' · ') }}</td>
                      <td class="text-right text-nowrap">{{ number_format((float) $item->amount, 2) }}</td>
                      <td class="text-nowrap">
                        @can('show', App\Models\Transaction::class)
                          <a href="{{ route($item->transaction_to === 'employee' ? 'transaction.showEPayment' : 'transaction.showCPayment', $item->transaction_id) }}" class="btn btn-info btn-sm">View</a>
                          <a href="{{ route('payment.print', $item->transaction_id) }}" class="btn btn-outline-info btn-sm" target="_blank">Print</a>
                        @endcan
                      </td>
                    </tr>
                  @empty
                    <tr><td colspan="8" class="text-center text-muted">{{ $filters ? 'No wage payments match the filters.' : 'No wages paid yet.' }}</td></tr>
                  @endforelse
                </tbody>
              </table>
            </div>
            <div class="mt-3">{{ $payments->links('pagination::bootstrap-4') }}</div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection
