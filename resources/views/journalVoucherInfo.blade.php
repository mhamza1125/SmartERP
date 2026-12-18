@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Journal Voucher {{ $voucher->jv_no }}</h4>
            <div class="card-header-action">
              <div class="btn-group">
                <a class="btn btn-info" href="{{ route('journalVoucher.print', $voucher->journal_voucher_id) }}" target="_blank"><i class="fas fa-file-alt"></i> Print</a>
                <a href="{{ route('generalVoucher') }}" class="btn btn-primary">Back</a>
                @can('edit', App\Models\Transaction::class)<a href="{{ route('journalVoucher.edit', $voucher->journal_voucher_id) }}" class="btn btn-primary">Edit</a>@endcan
                @can('delete', App\Models\Transaction::class)
                  @include('deleteButton', [
                    'url' => route('journalVoucher.destroy', $voucher->journal_voucher_id),
                    'check' => route('journalVoucher.deleteCheck', $voucher->journal_voucher_id),
                    'label' => 'Journal Voucher ' . $voucher->jv_no,
                    'class' => 'btn btn-danger',
                    'text' => '<i class="fas fa-trash"></i> Delete',
                  ])
                @endcan
              </div>
            </div>
          </div>
          <div class="card-body">
            <table class="table table-sm">
              <tbody>
                <tr><td><b>Voucher No:</b> {{ $voucher->jv_no }}</td><td><b>Voucher Date:</b> {{ formatDate($voucher->voucher_date) }}</td></tr>
                <tr><td><b>Amount:</b> {{ number_format($voucher->total, 2) }}</td><td><b>Amount in Words:</b> {{ numberToWordsWithCurrency($voucher->total) }}</td></tr>
                <tr><td colspan="2"><b>Description:</b> {{ $voucher->description }}</td></tr>
              </tbody>
            </table>
            <div class="table-responsive">
              <table class="table table-sm table-striped">
                <thead>
                  <tr>
                    <th>Sr.</th>
                    <th>Account Type</th>
                    <th>Account</th>
                    <th>Description</th>
                    <th class="text-right">Debit (PKR)</th>
                    <th class="text-right">Credit (PKR)</th>
                  </tr>
                </thead>
                <tbody>
                  @foreach($lines as $line)
                    <tr>
                      <td>{{ $loop->iteration }}</td>
                      <td>{{ $line->transaction_to === 'expense' ? 'Expense Head' : transactionLabel($line->transaction_to) }}</td>
                      <td>{{ $line->account }}
                        @if($line->transaction_to === 'customer')<br><small class="text-muted">{{ number_format($line->cc_amount, 2) }} {{ $line->currency }}</small>@endif
                        @if((float) $line->paid > 0)<br><small class="text-muted">Paid so far: {{ number_format($line->paid, 2) }}</small>@endif
                      </td>
                      <td>{{ $line->note }}</td>
                      <td class="text-right">{{ $line->jv_debit ? number_format($line->jv_debit, 2) : '-' }}</td>
                      <td class="text-right">{{ $line->jv_credit ? number_format($line->jv_credit, 2) : '-' }}</td>
                    </tr>
                  @endforeach
                </tbody>
                <tfoot>
                  <tr>
                    <th colspan="4" class="text-right">Total</th>
                    <th class="text-right">{{ number_format($lines->sum('jv_debit'), 2) }}</th>
                    <th class="text-right">{{ number_format($lines->sum('jv_credit'), 2) }}</th>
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
