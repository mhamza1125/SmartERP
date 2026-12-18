{{--
  Journal voucher form, shared by Add and Edit. Rows are built by journal-voucher.js from the
  <template> below; $rows = what was typed before a refused save, else the saved lines, else two empty ones.
  $accounts: [group => ["vendor:12" => [label, currency]]] (JournalVoucherRepository::accounts).
--}}
@php
  $voucher = $voucher ?? null;
  $saved = collect($lines ?? [])->map(fn ($line) => [
      'transaction_id' => $line->transaction_id,
      'account' => $line->transaction_to . ':' . $line->payee_id,
      'description' => $line->note,
      'debit' => $line->jv_debit,
      'credit' => $line->jv_credit,
      'cc_amount' => $line->cc_amount,
  ])->all();
  $rows = array_values((array) (old('lines') ?? ($saved ?: [[], []])));
@endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>{{ $title }}</h4>
            <div class="card-header-action">
              <a href="{{ $voucher ? route('journalVoucher.show', $voucher->journal_voucher_id) : route('generalVoucher') }}" class="btn btn-primary">Back</a>
            </div>
          </div>
          <div class="card-body">
            <form id="journalVoucherForm" action="{{ $action }}" method="POST" class="needs-validation" novalidate="" data-rows="{{ json_encode($rows) }}">
              @csrf
              <p class="text-muted">A journal voucher moves an amount between accounts. It does not change cash or any bank balance. Total debit must equal total credit.</p>
              <div class="row">
                <div class="col-md-4">
                  <div class="form-group">
                    <label>Voucher Date</label>
                    <input type="text" class="form-control datepicker" name="voucher_date" required value="{{ old('voucher_date', $voucher->voucher_date ?? '') }}" {{ financialDateAttributes($voucher->voucher_date ?? null) }}>
                    {{ financialDateHint() }}
                  </div>
                </div>
                <div class="col-md-8">
                  <div class="form-group">
                    <label>Description / Reason</label>
                    <textarea class="form-control" name="description" rows="2" maxlength="2000" required>{{ old('description', $voucher->description ?? '') }}</textarea>
                    <div class="invalid-feedback">Enter Description</div>
                  </div>
                </div>
              </div>

              <div class="table-responsive">
                <table class="table table-sm table-striped" id="jvLines">
                  <thead>
                    <tr>
                      <th style="width: 34%">Account</th>
                      <th>Description <small class="text-muted">(optional)</small></th>
                      <th style="width: 15%">Debit (PKR)</th>
                      <th style="width: 15%">Credit (PKR)</th>
                      <th style="width: 1%"></th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                  <tfoot>
                    <tr>
                      <th colspan="2" class="text-right">Total</th>
                      <th id="jvDebitTotal">0.00</th>
                      <th id="jvCreditTotal">0.00</th>
                      <th></th>
                    </tr>
                    <tr>
                      <th colspan="2" class="text-right">Difference</th>
                      <th colspan="3" id="jvDifference">0.00</th>
                    </tr>
                  </tfoot>
                </table>
              </div>
              <div class="d-flex justify-content-between mb-4">
                <button type="button" class="btn btn-info" id="jvAddLine">Add Line</button>
                <button type="submit" class="btn btn-primary">Submit</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<template id="jvLineTemplate">
  <tr>
    <td>
      <input type="hidden" data-field="transaction_id">
      <select class="form-control" data-field="account" required>
        <option value="">Select Account</option>
        @foreach($accounts as $group => $options)
          <optgroup label="{{ $group }}">
            @foreach($options as $value => $option)
              <option value="{{ $value }}" @if($option['currency']) data-currency="{{ $option['currency'] }}" @endif>{{ $option['label'] }}</option>
            @endforeach
          </optgroup>
        @endforeach
      </select>
      {{-- Customer lines only: their ledger is kept in their own currency --}}
      <div class="input-group input-group-sm mt-1 jv-currency" style="display: none;">
        <div class="input-group-prepend"><span class="input-group-text"></span></div>
        <input type="number" class="form-control" data-field="cc_amount" min="0" step="0.01" placeholder="Amount in customer currency">
      </div>
    </td>
    <td><input type="text" class="form-control" data-field="description" maxlength="1000"></td>
    <td><input type="number" class="form-control" data-field="debit" min="0" step="0.01"></td>
    <td><input type="number" class="form-control" data-field="credit" min="0" step="0.01"></td>
    <td><button type="button" class="btn btn-danger btn-sm jv-remove" title="Remove line">X</button></td>
  </tr>
</template>

@push('scripts')
<script src="{{ URL::asset('assets/js/journal-voucher.js') }}?v={{ @filemtime(public_path('assets/js/journal-voucher.js')) }}"></script>
@endpush
