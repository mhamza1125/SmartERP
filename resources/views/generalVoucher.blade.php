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
                    <th>Debit</th>
                    <th>Credit</th>
                    <th>Description</th>
                    <th>Amount</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  @php $index = 1 @endphp
                  @foreach($vouchers as $voucher)
                    @php $voucherLines = $lines->get($voucher->journal_voucher_id, collect()); @endphp
                    <tr>
                      <td>{{ $index++ }}</td>
                      <td>{{ $voucher->jv_no }}</td>
                      <td>{{ formatDate($voucher->voucher_date) }}</td>
                      <td>{{ $voucherLines->filter(fn ($line) => $line->jv_debit)->pluck('account')->implode(', ') }}</td>
                      <td>{{ $voucherLines->filter(fn ($line) => $line->jv_credit)->pluck('account')->implode(', ') }}</td>
                      <td>{{ $voucher->description }}</td>
                      <td>{{ number_format($voucher->total, 2) }}</td>
                      <td>
                        @can('show', App\Models\Transaction::class)<a href="{{ route('journalVoucher.show', $voucher->journal_voucher_id) }}" class="btn btn-info btn-sm">View</a>@endcan
                        @can('edit', App\Models\Transaction::class)<a href="{{ route('journalVoucher.edit', $voucher->journal_voucher_id) }}" class="btn btn-primary btn-sm">Edit</a>@endcan
                        @can('show', App\Models\Transaction::class)<a href="{{ route('journalVoucher.print', $voucher->journal_voucher_id) }}" class="btn btn-warning btn-sm" target="_blank">Print</a>@endcan
                      </td>
                    </tr>
                  @endforeach
                  {{-- One-line vouchers saved before 2026-12-18 --}}
                  @if($transaction->count())
                    @foreach($transaction as $item)
                      <tr>
                        <td>{{$index++}}</td>
                        <td>{{ voucherNo($item->transaction_id, $item->transaction_date) }}</td>
                        <td>{{\Carbon\Carbon::parse($item->transaction_date)->format('d-m-Y')}}</td>
                        @php
                          $info = $details[$item->transaction_id] ?? null;
                          $isCustomer = $item->transaction_to === 'customer';
                          // Charged to the party = its debit; a customer voucher keeps its amount in cc_amount
                          $isCharge = $isCustomer ? ! is_null($item->credit) : (float) $item->credit > 0;
                          $party = $info->party ?? 'N/A';
                          $other = $item->expense_head_name ?? '-';
                        @endphp
                        <td>{{ $isCharge ? $party : $other }}</td>
                        <td>{{ $isCharge ? $other : $party }}</td>
                        <td>{{ $info->note ?? '' }}</td>
                        <td>{{ number_format((float) ($isCustomer ? $item->cc_amount : ($item->debit ?: $item->credit)), 2) }}</td>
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
                    <th>Debit</th>
                    <th>Credit</th>
                    <th>Description</th>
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

