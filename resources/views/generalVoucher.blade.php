@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Journal Voucher Table</h4>
            <div class="card-header-action">
              @can('create', App\Models\Transaction::class)<a href="{{ route('transaction.addGeneralVoucher') }}" class="btn btn-primary">Add Journal Voucher</a>@endcan
            </div>
          </div>
          <div class="card-body">
            <div class="table-responsive">
              <table class="table table-striped table-hover" id="tableExport" style="width:100%;">
                <thead>
                  <tr>
                    <th>Sr.</th>
                    <th>Voucher No</th>
                    <th>Date</th>
                    <th>Payee Type</th>
                    <th>Payee Name</th>
                    <th>Expense Head</th>
                    <th>Amount</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  @if($transaction->count())
                  @php $index = 1 @endphp
                    @foreach($transaction as $item)
                      <tr>
                        <td>{{$index++}}</td>
                        <td>{{ voucherNo($item->transaction_id, $item->transaction_date) }}</td>
                        <td>{{\Carbon\Carbon::parse($item->transaction_date)->format('d-m-Y')}}</td>
                        <td>
                          @if($item->transaction_to == 'vendor')
                            Vendor
                          @elseif($item->transaction_to == 'contractor')
                            Contractor
                          @elseif($item->transaction_to == 'employee')
                            Employee
                          @elseif($item->transaction_to == 'customer')
                            Customer
                          @else
                            {{ transactionLabel($item->transaction_to) }}
                          @endif
                        </td>
                        <td>
                          @if($item->transaction_to == 'vendor' && $item->vendor_no)
                            {{$item->vendor_no}} - {{$item->vendor_name ?? $item->fname}}
                          @elseif($item->transaction_to == 'contractor' && $item->vendor_no)
                            {{$item->vendor_no}} - {{$item->vendor_name ?? $item->fname}}
                          @elseif($item->transaction_to == 'employee' && $item->employee_no)
                            {{$item->employee_no}} - {{$item->employee_name ?? $item->name}}
                          @elseif($item->transaction_to == 'customer' && $item->customer_no)
                            {{ customerLabel($item->customer_no, $item->customer_name ?? $item->fname) }}
                          @else
                            N/A
                          @endif
                        </td>
                        <td>{{ $item->expense_head_name ?? '-' }}</td>
                        <td>{{ number_format((float) ($item->transaction_to == 'customer' ? $item->cc_amount : ($item->debit ?: $item->credit)), 2) }}</td>
                        <td>
                          @if(auth()->user()->can('show', App\Models\Transaction::class))<a href="{{ route('transaction.showGeneralVoucher', $item->transaction_id) }}" class="btn btn-info btn-sm">View</a>@endif
                          @if(auth()->user()->can('edit', App\Models\Transaction::class))<a href="{{ route('transaction.editGeneralVoucher', $item->transaction_id) }}" class="btn btn-primary btn-sm">Edit</a>@endif
                          @if(auth()->user()->can('show', App\Models\Transaction::class))<a href="{{ route('payment.print', $item->transaction_id) }}" class="btn btn-warning btn-sm" target="_blank">Print</a>@endif
                        </td>
                      </tr>
                    @endforeach
                  @endif
                </tbody>
                <tfoot>
                  <tr>
                    <th>Sr.</th>
                    <th>Voucher No</th>
                    <th>Date</th>
                    <th>Payee Type</th>
                    <th>Payee Name</th>
                    <th>Expense Head</th>
                    <th>Amount</th>
                    <th>Action</th>
                  </tr>
                </tfoot>
              </table>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection

