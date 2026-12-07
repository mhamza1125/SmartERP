@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Edit Pay Employee</h4>
            <div class="card-header-action">
              <a href="{{ url()->previous() }}" class="btn btn-primary">
                Back
              </a>
            </div>
          </div>
          <div class="card-body">
            <form action="{{ route('transaction.update', $transaction['transaction_id']) }}" method="POST" class="needs-validation" novalidate="" enctype="multipart/form-data">
              @csrf
              <input type="hidden" name="transaction_to" required value="employee" id="transaction_to">
              <input type="hidden" name="debit" required value="0">
              <input type="hidden" name="payee_bank_id" required value="0">
              {{-- Row 1: who and what. Payment Type takes the half on its own, or shares it with Loan Type --}}
              <div class="row">
                <div class="col-md-6">
                  <div class="form-group">
                    <label>Employee</label>
                    <select class="form-control select2" name="payee_id" required id="payee_id">
                      <option value="" selected disabled>Select Employee</option>
                      @if($employee->count())
                        @foreach($employee as $item)
                          <option value="{{$item->employee_id}}" {{ $transaction['payee_id'] == $item->employee_id ? 'selected' : '' }}>{{$item->employee_no}} - {{$item->name}}</option>
                        @endforeach
                      @endif
                    </select>
                    <div class="valid-feedback">Good job!</div>
                    <div class="invalid-feedback">Select Employee</div>
                  </div>
                </div>
                <div class="col-md-6 js-payment-type">
                  <div class="form-group">
                    <label>Payment Type</label>
                    <select class="form-control" name="transaction_type" required>
                      <option value="wages" {{ $transaction['transaction_type'] == 'wages' ? 'selected' : '' }}>Wages</option>
                      <option value="payment" {{ $transaction['transaction_type'] == 'payment' ? 'selected' : '' }}>General Payment</option>
                      <option value="advance" {{ $transaction['transaction_type'] == 'advance' ? 'selected' : '' }}>Give Loan</option>
                      <option value="receiveAdvance" {{ $transaction['transaction_type'] == 'receiveAdvance' ? 'selected' : '' }}>Receive Loan</option>
                    </select>
                    <div class="valid-feedback">Good job!</div>
                  </div>
                </div>
                <div class="col-md-3 js-advance-type">
                  <div class="form-group">
                    <label>Loan Type</label>
                    @php $advanceType = old('advance_type', $transaction['advance_type'] ?? 'fixed'); @endphp
                    <select class="form-control" name="advance_type">
                      <option value="temporary" {{ $advanceType === 'temporary' ? 'selected' : '' }}>Temporary advance (this month's payroll)</option>
                      <option value="fixed" {{ $advanceType === 'fixed' ? 'selected' : '' }}>Fixed loan (monthly instalments)</option>
                    </select>
                  </div>
                </div>
              </div>
              {{-- Row 2: how much, from where, when --}}
              <div class="row">
                <div class="col-md-6">
                  <div class="form-group">
                    <label>Payee Cash / Bank (if any)</label>
                    <select class="form-control select2" name="bank_id" required>
                      <option value="0" selected>Cash Payment</option>
                      @if($bank->count())
                        @foreach($bank as $item)
                          <option value="{{$item->bank_id}}" {{ $transaction['bank_id'] == $item->bank_id ? 'selected' : '' }}>{{$item->hname}} - {{$item->account_title}} - {{$item->account}}</option>
                        @endforeach
                      @endif
                    </select>
                    <div class="valid-feedback">Good job!</div>
                    <div class="invalid-feedback">Select Cash / Bank</div>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Pay Date</label>
                    <input type="text" class="form-control datepicker" name="transaction_date" required value="{{$transaction['transaction_date']}}" {{ financialDateAttributes($transaction['transaction_date']) }}>
                    {{ financialDateHint() }}
                    <div class="valid-feedback">Good job!</div>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Payment Amount</label>
                    <input type="number" step="0.01" min="0" class="form-control" name="credit" required value="{{ $transaction['credit'] ?? $transaction['debit'] }}">
                    <div class="valid-feedback">Good job!</div>
                    <div class="invalid-feedback">Enter Amount</div>
                  </div>
                </div>
              </div>
              {{-- Row 3: balance and attachments --}}
              <div class="row">
                <div class="col-md-6">
                  <div class="form-group">
                    <label>Outstanding Balance</label>
                    <input type="text" class="form-control" id="outstanding_balance" readonly placeholder="Loading balance...">
                    <small class="form-text text-muted">Positive amount = We owe employee</small>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="form-group">
                    <label>File / Images</label>
                    <div class="custom-file">
                      <input type="file" class="custom-file-input" id="customFile" name="image[]" multiple>
                      <label class="custom-file-label" for="customFile">Choose file</label>
                    </div>
                    <div class="valid-feedback" id="fileSuccess">Good job!</div>
                    <div class="invalid-feedback" id="fileError"></div>
                  </div>
                </div>
              </div>
              <div class="row">
                <div class="col-md-12">
                  <div class="form-group">
                    <label>Description</label>
                    <textarea class="form-control" name="description">{{$transaction['description']}}</textarea>
                  </div>
                </div>
              </div>
              {{-- Outstanding loans of the selected payee; repayment share on Receive Loan --}}
              @include('loanSummary', ['party' => 'employee', 'amountField' => 'credit', 'excludeId' => $transaction['transaction_id']])
              <div class="form-group row mb-4">
                <div class="col-md-12 text-right">
                  <button class="btn btn-primary" type="submit">Submit</button>
                </div>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
<script>
  var isPayPage = true;
  var ajaxBankUrl = "{{ route('ajaxBank') }}";
  var ajaxBalanceUrl = "{{ route('ajaxBalance') }}";

  $(document).ready(function() {
    // Load balance on page load for edit mode
    var employeeId = $('#payee_id').val();
    if (employeeId) {
      loadEmployeeBalance(employeeId);
    }

    // Fetch balance when employee is selected
    $('#payee_id').on('change', function() {
      var employeeId = $(this).val();
      if (employeeId) {
        loadEmployeeBalance(employeeId);
      } else {
        $('#outstanding_balance').val('');
      }
    });

    function loadEmployeeBalance(employeeId) {
      $.ajax({
        url: ajaxBalanceUrl,
        type: "GET",
        data: { tableId: employeeId, table: 'employee' },
        dataType: "json",
        success: function(response) {
          if (response.balance !== undefined) {
            var balance = parseFloat(response.balance);
            var balanceText = 'PKR ' + balance.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            if (balance > 0) {
              balanceText += ' (We owe employee)';
              $('#outstanding_balance').removeClass('text-danger').addClass('text-success');
            } else if (balance < 0) {
              balanceText += ' (Employee owes us)';
              $('#outstanding_balance').removeClass('text-success').addClass('text-danger');
            } else {
              balanceText += ' (Balanced)';
              $('#outstanding_balance').removeClass('text-success text-danger');
            }
            $('#outstanding_balance').val(balanceText);
          } else {
            $('#outstanding_balance').val('Error loading balance');
          }
        },
        error: function() {
          $('#outstanding_balance').val('Error loading balance');
        }
      });
    }
  });
</script>
<script>
  // Loan Type applies to Give Loan / Receive Loan only
  document.addEventListener('DOMContentLoaded', function () {
    var type = document.querySelector('select[name="transaction_type"]');
    var box = document.querySelector('.js-advance-type');
    var typeCol = document.querySelector('.js-payment-type');
    function toggle() {
      var loan = type.value === 'advance' || type.value === 'receiveAdvance';
      box.style.display = loan ? '' : 'none';
      box.querySelector('select').disabled = !loan;
      // Payment Type fills the half next to Employee, or shares it with Loan Type
      typeCol.classList.toggle('col-md-6', !loan);
      typeCol.classList.toggle('col-md-3', loan);
    }
    type.addEventListener('change', toggle);
    toggle();
  });
</script>
@endsection
