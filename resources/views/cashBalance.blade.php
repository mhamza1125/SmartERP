@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Cash Balance Table</h4>
            <div class="card-header-action">
              <div class="btn-group">
                @can('create', App\Models\Transaction::class)<a href="{{ route('transaction.addBRS') }}" class="btn btn-primary">Balance Adjustment</a>@endcan
                @can('create', App\Models\Transaction::class)<a href="{{ route('transaction.addTransfer') }}" class="btn btn-success">Bank/Cash Transfer</a>@endcan
              </div>
            </div>
          </div>
          <div class="card-body">
            <form action="{{ route('cashBalance.filter') }}" method="POST" class="needs-validation col-md-12" novalidate="">@csrf
              <div class="row">
                <div class="form-group col-md-5">                    
                  <label>Date From</label>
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
            <div class="row">
              <div class="col-md-12">
                <div class="table-responsive">
                  <table class="table table-striped table-hover" id="tableExport" style="width:100%;"
                    data-export-title="Cash Balance"
                    data-export-meta="{{ json_encode([["Date From", $dfrom ? date("d-m-Y", strtotime($dfrom)) : null], ["Date To", $dto ? date("d-m-Y", strtotime($dto)) : null], ["Available Cash", "Rs. ".number_format($cashBalance, 2)]]) }}">
                    <thead>
                      @if(!empty($dfrom) && !empty($dto))
                      <tr>
                        <th colspan="3"></th>
                        <th colspan="3"><b>Date From:</b> {{date("d-m-Y", strtotime($dfrom))}}</th>
                        <th colspan="3"><b>Date To:</b> {{date("d-m-Y", strtotime($dto))}}</th>
                      </tr>
                      @endif
                      <tr>
                        <th colspan="9"><h6 class="text-center">Available Cash: Rs. {{number_format($cashBalance, 2)}}</h6></th>
                      </tr>
                      <tr>
                        <th>Sr.</th>
                        <th>Voucher No</th>
                        <th>Date</th>
                        <th>Transaction</th>
                        <th>Transaction Type</th>
                        <th>Debit</th>
                        <th>Credit</th>
                        <th>Balance</th>
                        <th>Action</th>
                      </tr>
                    </thead>
                    <tbody>
                      @php $index = 1; $balance = $oBalance; @endphp
                      @if($oBalance != 0)
                        <tr>
                          <td>{{$index++}}</td>
                          <td>-</td>
                          <td>{{\Carbon\Carbon::parse($dfrom)->format('d-m-Y')}}</td>
                          <td>Opening Balance</td>
                          <td>Opening Balance</td>
                          <td>{{ $oBalance > 0 ? number_format(abs($oBalance), 2) : '' }}</td>
                          <td>{{ $oBalance < 0 ? number_format(abs($oBalance), 2) : '' }}</td>
                          <td>{{ number_format($oBalance, 2) }}</td>
                          <td></td>
                        </tr>
                      @endif
                      @if($transaction->count())
                        @foreach($transaction as $item)
                        @php
                          $balance += $item->debit;
                          $balance -= $item->credit;
                          // For cash ledger, display as-is (debit=inflow, credit=outflow)
                          $displayDebit = $item->debit;
                          $displayCredit = $item->credit;
                        @endphp
                        <tr>
                          <td>{{$index++}}</td>
                          <td class="text-nowrap">{{ voucherNo($item->transaction_id, $item->transaction_date) }}</td>
                          <td>{{\Carbon\Carbon::parse($item->transaction_date)->format('d-m-Y')}}</td>
                          @include('transactionDetailCell')
                          <td>{{isset($displayDebit) ? number_format($displayDebit, 2) : ''}}</td>
                          <td>{{isset($displayCredit) ? number_format($displayCredit, 2) : ''}}</td>
                          <td>{{number_format($balance, 2)}}</td>
                          <td>
                            @include('transactionViewButton')
                          </td>
                        </tr>
                        @endforeach
                      @endif
                      @if(!empty($dfrom) && !empty($dto))
                        <tr>
                          <td>{{$index++}}</td>
                          <td>-</td>
                          <td>{{\Carbon\Carbon::parse($dto)->format('d-m-Y')}}</td>
                          <td>Closing Balance</td>
                          <td>Closing Balance</td>
                          <td></td>
                          <td></td>
                          <td>{{ number_format($cBalance, 2) }}</td>
                          <td></td>
                        </tr>
                      @endif
                    </tbody>
                    <tfoot>
                      <tr>
                        <th>Sr.</th>
                        <th>Voucher No</th>
                        <th>Date</th>
                        <th>Transaction</th>
                        <th>Transaction Type</th>
                        <th>Debit</th>
                        <th>Credit</th>
                        <th>Balance</th>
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
    </div>
  </div>
</section>
@endsection