{{-- New / edit general issuance (GeneralIssuanceController::create / edit) --}}
@extends('index')
@section('content')
@php
  $editing = $issuance !== null;
  $issuedTo = old('issued_to', $editing && $issuance->table_name ? $issuance->table_name.':'.$issuance->employee_id : '');
  $orderId = (int) old('order_id', $editing ? $issuance->order_id : 0);
  // lines to show: the old input after a refused save, else the saved lines
  $startLines = collect(old('lines', $lines->map(fn ($l) => ['material_id' => $l->material_id, 'quantity' => $l->issued])->all()))->values();
  // material already returned: the issued quantity cannot go below it (D4)
  $returnedBy = $lines->mapWithKeys(fn ($l) => [$l->material_id => $l->returned])->filter(fn ($v) => $v > 0);
@endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>{{ $editing ? 'Edit General Issuance '.$stockNo : 'Add General Issuance' }}</h4>
            <div class="card-header-action">
              <a href="{{ $editing ? route('generalIssuance.show', $issuance->stock_id) : route('generalIssuance') }}" class="btn btn-primary">Back</a>
            </div>
          </div>
          <div class="card-body">
            <form action="{{ $editing ? route('generalIssuance.update', $issuance->stock_id) : route('generalIssuance.store') }}" method="POST" id="issuanceForm">
              @csrf
              <div class="row">
                <div class="col-md-2">
                  <div class="form-group">
                    <label>Issuance No</label>
                    <input type="text" class="form-control" value="{{ $stockNo }}" readonly>
                  </div>
                </div>
                <div class="col-md-2">
                  <div class="form-group">
                    <label>Date</label>
                    <input type="date" class="form-control" name="stock_date" required value="{{ old('stock_date', $editing ? \Carbon\Carbon::parse($issuance->stock_date)->format('Y-m-d') : date('Y-m-d')) }}">
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Issued To <small class="text-muted">(optional)</small></label>
                    <select class="form-control select2" name="issued_to" style="width: 100%">
                      <option value="">Nobody in particular</option>
                      <optgroup label="Employees">
                        @foreach($employees as $employee)
                          <option value="employee:{{ $employee->employee_id }}" @selected($issuedTo === 'employee:'.$employee->employee_id)>{{ $employee->employee_no }} - {{ $employee->name }}</option>
                        @endforeach
                      </optgroup>
                      <optgroup label="Contractors">
                        @foreach($contractors as $contractor)
                          <option value="vendor:{{ $contractor->vendor_id }}" @selected($issuedTo === 'vendor:'.$contractor->vendor_id)>{{ $contractor->vendor_no }} - {{ $contractor->fname }}</option>
                        @endforeach
                      </optgroup>
                    </select>
                  </div>
                </div>
                <div class="col-md-2">
                  <div class="form-group">
                    <label>Order <small class="text-muted">(optional)</small></label>
                    <select class="form-control select2" name="order_id" style="width: 100%">
                      <option value="0">No order</option>
                      @foreach($orders as $order)
                        <option value="{{ $order->order_id }}" @selected($orderId === (int) $order->order_id)>{{ $order->job_no }}</option>
                      @endforeach
                    </select>
                  </div>
                </div>
                <div class="col-md">
                  <div class="form-group">
                    <label>Details <small class="text-muted">(optional)</small></label>
                    <input type="text" class="form-control" name="description" maxlength="2000" value="{{ old('description', $editing ? $issuance->description : '') }}" placeholder="e.g. Machine repair, samples, maintenance">
                  </div>
                </div>
              </div>

              <div class="row align-items-end">
                <div class="col-md-7">
                  <div class="form-group">
                    <label>Material</label>
                    <select class="form-control select2" id="pick_material" style="width: 100%">
                      <option value="">Select material</option>
                      @foreach($materials as $material)
                        <option value="{{ $material->material_id }}">{{ $material->label }} - in stock: {{ rtrim(rtrim(number_format($material->in_stock, 2), '0'), '.') }}</option>
                      @endforeach
                    </select>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Quantity</label>
                    <input type="number" class="form-control" id="pick_quantity" min="0.01" step="0.01">
                  </div>
                </div>
                <div class="col-md-2">
                  <div class="form-group">
                    <button type="button" class="btn btn-primary btn-block" id="addLine">Add</button>
                  </div>
                </div>
              </div>

              <div class="table-responsive">
                <table class="table" id="linesTable">
                  <thead>
                    <tr>
                      <th>Sr.</th>
                      <th>Material</th>
                      <th class="text-right">In Stock</th>
                      <th class="text-right" style="width: 180px">Quantity</th>
                      <th>Action</th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
              <p class="text-muted small">
                Any material can be issued. The save is refused when a material does not have enough stock.
                @if($editing && $returnedBy->isNotEmpty()) A material that already came back cannot be removed or lowered below what was returned. @endif
              </p>

              <div class="text-right">
                <button class="btn btn-primary" type="submit">{{ $editing ? 'Update Issuance' : 'Save Issuance' }}</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection

@push('scripts')
<script>
  $(function () {
    var materials = @json($materials->keyBy('material_id'));
    var returned = @json($returnedBy);
    var startLines = @json($startLines);
    var index = 0;

    function fmt(v) { return (Math.round(v * 100) / 100).toString(); }

    function addRow(materialId, quantity) {
      var m = materials[materialId];
      if (!m) { return; }
      var existing = $('#linesTable tbody tr[data-material="' + materialId + '"]');
      if (existing.length) {
        var input = existing.find('.js-qty');
        input.val(fmt((parseFloat(input.val()) || 0) + parseFloat(quantity)));
        return;
      }
      var min = returned[materialId] || 0;
      var i = index++;
      var row = $('<tr>').attr('data-material', materialId);
      row.append($('<td class="js-sr">'));
      row.append($('<td>').text(m.label).append($('<input type="hidden">').attr('name', 'lines[' + i + '][material_id]').val(materialId)));
      row.append($('<td class="text-right">').text(fmt(m.in_stock)));
      var qty = $('<input type="number" class="form-control form-control-sm text-right js-qty" step="0.01" required>')
        .attr('name', 'lines[' + i + '][quantity]').attr('min', min > 0 ? min : 0.01).val(fmt(quantity));
      var cell = $('<td>').append(qty);
      if (min > 0) { cell.append($('<small class="text-muted">').text(fmt(min) + ' returned')); }
      row.append(cell);
      row.append($('<td>').append(min > 0 ? $('<span class="text-muted small">').text('Returned') : $('<button type="button" class="btn btn-danger btn-sm js-remove">').text('Remove')));
      $('#linesTable tbody').append(row);
      renumber();
    }

    function renumber() {
      $('#linesTable .js-sr').each(function (i) { $(this).text(i + 1); });
    }

    startLines.forEach(function (line) { addRow(line.material_id, line.quantity); });

    $(document).on('click', '.js-remove', function () { $(this).closest('tr').remove(); renumber(); });

    $('#addLine').on('click', function () {
      var materialId = $('#pick_material').val();
      var quantity = parseFloat($('#pick_quantity').val());
      if (!materialId) { alert('Select a material.'); return; }
      if (!(quantity > 0)) { alert('Enter a quantity greater than 0.'); return; }
      addRow(materialId, quantity);
      $('#pick_quantity').val('');
      $('#pick_material').val('').trigger('change');
    });

    $('#issuanceForm').on('submit', function (e) {
      if (!$('#linesTable tbody tr').length) {
        e.preventDefault();
        alert('Add at least one material.');
      }
    });
  });
</script>
@endpush
