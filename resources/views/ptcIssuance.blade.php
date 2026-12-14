@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4><i class="fas fa-arrow-circle-right text-primary"></i> PTC Issuance</h4>
            <div class="card-header-action">
              <a href="{{ route('ptc.show', $ptc->stock_id) }}" class="btn btn-primary">Back</a>
            </div>
          </div>
          <div class="card-body">
            <form action="{{ route('ptc.issue.store', $ptc->stock_id) }}" method="POST" class="needs-validation" novalidate="">
              @csrf

              <!-- PTC Info -->
              <div class="row mb-3">
                <div class="col-md-3">
                  <strong>PTC No:</strong> PTC-{{ $ptc->stock_no }}
                </div>
                <div class="col-md-3">
                  <strong>Product:</strong> {{ $product ? $product->name . ' - ' . $product->size_name : 'N/A' }}
                </div>
                <div class="col-md-3">
                  <strong>Order:</strong> {{ $ptc->job_no ?? 'Default PTC' }}
                </div>
                <div class="col-md-3">
                  <strong>Current Stage:</strong>
                  <span class="badge badge-primary">{{ $ptc->current_stage_name ?? 'N/A' }}</span>
                </div>
              </div>

              {{-- Stage movement of this issuance; "From" follows the product lines added below --}}
              @php
                $fromInSequence = $stages->contains('head_id', $fromStageId);
                $fromStageName = optional($stages->firstWhere('head_id', $fromStageId))->name
                  ?? ($fromStageId == \App\Models\Stock::STAGE_REJECTED ? 'Rejected' : ($ptc->current_stage_name ?? 'N/A'));
                $fromStageNote = request('source') === 'ptc' ? "This PTC's stock" : 'Current stage';
              @endphp
              <div class="alert alert-light border d-flex align-items-center flex-wrap mb-0">
                <strong class="mr-3"><i class="fas fa-route text-primary"></i> Stage Movement:</strong>
                <div class="text-center">
                  <span class="badge badge-primary" id="move_from_label">{{ $fromStageName }}</span>
                  <div class="small text-muted" id="move_from_note">{{ $fromStageNote }}</div>
                </div>
                <i class="fas fa-long-arrow-alt-right text-muted mx-3"></i>
                <div class="text-center">
                  <span class="badge badge-success" id="move_to_label">{{ optional($stages->firstWhere('head_id', old('issue_for', $defaultIssueFor)))->name ?? 'N/A' }}</span>
                  <div class="small text-muted">Issued for</div>
                </div>              </div>

              <hr>

              <div class="row">
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Issuance Date <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="stock_date" required value="{{ date('Y-m-d') }}">
                    <div class="invalid-feedback">Select the issuance date</div>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Issue For Stage <span class="text-danger">*</span></label>
                    <select class="form-control select2" name="issue_for" id="issue_for" required>
                      {{-- Only this PTC's own stages (start..end) --}}
                      @foreach($issueStages as $stage)
                        <option value="{{ $stage->head_id }}" data-name="{{ $stage->name }}" {{ old('issue_for', $defaultIssueFor) == $stage->head_id ? 'selected' : '' }}>
                          {{ $stages->values()->search(fn ($s) => $s->head_id == $stage->head_id) + 1 }}. {{ $stage->name }}{{ $ptc->current_stage_id == $stage->head_id ? ' (current)' : '' }}{{ $endStageId == $stage->head_id ? ' (end)' : '' }}
                        </option>
                      @endforeach
                    </select>
                    <small class="form-text text-muted">
                      @if($fromStageId == \App\Models\Stock::STAGE_REJECTED)
                        Re-work: defaults to the stage the pieces were rejected at; pick an earlier stage to send them further back.
                      @elseif(!$fromInSequence)
                        Defaults to the PTC's current stage.
                      @elseif($defaultIssueFor == $fromStageId)
                        {{ $fromStageName }} is the PTC's end stage, so it stays selected.
                      @else
                        Defaults to the stage after {{ $fromStageName }}.
                      @endif
                      Issuing for a later stage moves the PTC's Current Stage there.
                    </small>
                    <div class="invalid-feedback">Select the stage to issue for</div>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="form-group">
                    <label>Issue To (Employee / Contractor) <span class="text-danger">*</span></label>
                    <select class="form-control select2" name="employee_id" id="employee_id" required>
                      <option value="" selected disabled>Select Employee / Contractor</option>
                      @if($employees->count())
                        <optgroup label="Employees">
                        @foreach($employees as $item)
                          <option data-type="employee" value="{{ $item->employee_id }}">{{ $item->employee_no }} - {{ $item->name }}</option>
                        @endforeach
                        </optgroup>
                      @endif
                      @if($vendors->count())
                        <optgroup label="Contractors">
                        @foreach($vendors as $item)
                          <option data-type="vendor" value="{{ $item->vendor_id }}">{{ $item->vendor_no }} - {{ $item->fname }}</option>
                        @endforeach
                        </optgroup>
                      @endif
                    </select>
                    <input type="hidden" id="table_name" name="table_name">
                    <div class="invalid-feedback">Select the employee / contractor to issue to</div>
                  </div>
                </div>
              </div>

              <hr>

              <h5 class="text-primary"><i class="fas fa-upload"></i> Issue Items</h5>

              {{-- Material Issue Section --}}
              <div class="row">
                <div class="col-md-5">
                  <div class="form-group">
                    <label>Materials</label>
                    <select class="form-control select2" name="i_material_id" id="material_id">
                      <option value="" disabled selected>Select Material</option>
                      @foreach($materials as $material)
                        <option value="{{ $material->material_id }}">{{ $material->name }} | {{ $material->unit }}</option>
                      @endforeach
                    </select>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Available Stock</label>
                    <input type="text" class="form-control" id="available_stock" readonly>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Quantity</label>
                    <input type="number" min="0" step="0.01" class="form-control" name="quantityMaterial" id="quantityMaterial" placeholder="0">
                  </div>
                </div>
                <div class="col-md-1">
                  <div class="form-group">
                    <label>Add</label><br>
                    <button type="button" id="addBtnMaterial" class="btn btn-primary">Add</button>
                  </div>
                </div>
              </div>

              {{-- Material Quantity Tracking --}}
              <div class="row">
                <div class="col-md-4">
                  <div class="form-group">
                    <label>Required &nbsp|&nbsp Issued &nbsp|&nbsp To Issue (Complete Order)</label>
                    <input type="text" class="form-control" id="materialQty" readonly placeholder="0  |  0  |  0">
                  </div>
                </div>
                <div class="col-md-4">
                  <div class="form-group">
                    <label>Required &nbsp|&nbsp Issued &nbsp|&nbsp To Issue (Selected Article)</label>
                    <input type="text" class="form-control" id="articleQty" readonly placeholder="0  |  0  |  0">
                  </div>
                </div>
                <div class="col-md-4">
                  <div class="form-group">
                    <label>Required &nbsp|&nbsp Issued &nbsp|&nbsp To Issue (Selected Article Size)</label>
                    <input type="text" class="form-control" id="articleTQty" readonly placeholder="0  |  0  |  0">
                  </div>
                </div>
              </div>

              {{-- Product Components Section (always visible) --}}
              <div class="row" id="product-components-row">
                <div class="col-md-5">
                  <div class="form-group">
                    <label>Product Components <small class="text-muted">(Other products used in manufacturing)</small></label>
                    <select class="form-control select2" name="component_id" id="component_id">
                      <option value="" disabled selected>Select Product Component</option>
                      @if(isset($productComponents) && count($productComponents) > 0)
                        @foreach($productComponents as $component)
                          <option value="{{ $component['component_product_type_id'] }}"
                                  data-stock="{{ $component['available_stock'] }}"
                                  data-article="{{ $component['article_no'] }}"
                                  data-name="{{ $component['product_name'] }}"
                                  data-size="{{ $component['size_name'] }}"
                                  data-required="{{ $component['quantity'] }}">
                            {{ $component['article_no'] }} - {{ $component['product_name'] }} ({{ $component['size_name'] }}) - Req: {{ $component['quantity'] }}
                          </option>
                        @endforeach
                      @endif
                    </select>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Available Stock</label>
                    <input type="text" class="form-control" id="available_component_stock" readonly>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Quantity</label>
                    <input type="number" min="0" step="0.01" class="form-control" name="quantityComponent" id="quantityComponent" placeholder="0">
                  </div>
                </div>
                <div class="col-md-1">
                  <div class="form-group">
                    <label>Add</label><br>
                    <button type="button" id="addBtnComponent" class="btn btn-primary">Add</button>
                  </div>
                </div>
              </div>

              {{-- Product Issue Section --}}
              <div class="row">
                <div class="col-md-2">
                  <div class="form-group">
                    <label>Issue From</label>
                    <select class="form-control" name="pstock_source" id="pstock_source">
                      <option value="general">General Stock</option>
                      <option value="ptc" {{ $virtualStock->isEmpty() ? 'disabled' : '' }}>This PTC's Stock</option>
                    </select>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Product Stage <small class="text-muted">(issued from)</small></label>
                    <select class="form-control select2" name="stage_id" id="stage_id" multiple>
                      <option value="" disabled>Select Stage</option>
                      @foreach($stages as $stage)
                        <option value="{{ $stage->head_id }}">{{ $stage->name }}</option>
                      @endforeach
                      {{-- Rejected pieces can be issued again, for re-work --}}
                      @unless($stages->contains('head_id', \App\Models\Stock::STAGE_REJECTED))
                        <option value="{{ \App\Models\Stock::STAGE_REJECTED }}">Rejected</option>
                      @endunless
                    </select>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Available Stock</label>
                    <input type="text" class="form-control" id="available_pstock" readonly>
                  </div>
                </div>
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Quantity</label>
                    <input type="number" step="0.01" min="0" class="form-control" name="quantityStage" id="quantityStage" placeholder="0">
                  </div>
                </div>
                <div class="col-md-1">
                  <div class="form-group">
                    <label>Add</label><br>
                    <button type="button" id="addBtnStage" class="btn btn-primary">Add</button>
                  </div>
                </div>
              </div>

              {{-- Issue Items Table --}}
              <div class="row">
                <div class="col-md-12">
                  <table class="table" id="items-table">
                    <thead>
                      <tr>
                        <th>Sr.</th>
                        <th>Item / Product</th>
                        <th>Material / Stage</th>
                        <th>Quantity</th>
                        <th>Action</th>
                      </tr>
                    </thead>
                    <tbody></tbody>
                  </table>
                </div>
              </div>

              <hr>

              <!-- Previous Issuances -->
              @if($issuances->count() > 0)
              <h5 class="text-info"><i class="fas fa-history"></i> Previous Issuances</h5>
              <div class="table-responsive">
                <table class="table table-sm table-striped">
                  <thead>
                    <tr>
                      <th>Issuance No.</th>
                      <th>Stage Movement <small class="text-muted">(Issued From &rarr; Issued For)</small></th>
                      <th>Date</th>
                      <th>Issued To</th>
                    </tr>
                  </thead>
                  <tbody>
                    @foreach($issuances as $idx => $issuance)
                      <tr>
                        <td>PTC-{{ $ptc->stock_no }} / I{{ $issuanceSeq[$issuance->stock_id] ?? str_pad($idx + 1, 3, '0', STR_PAD_LEFT) }}</td>
                        <td>@include('ptcStageMove', ['move' => $stageMoves[$issuance->stock_id] ?? null])</td>
                        <td>{{ \carbon\Carbon::parse($issuance->stock_date)->format('d-m-Y') }}</td>
                        <td>{{ $issuance->employee_name ?? $issuance->vendor_name ?? '-' }}</td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
              <hr>
              @endif

              @include('batchChoices')

              <div class="row">
                <div class="col-md-12">
                  <div class="form-group">
                    <label>Notes</label>
                    <textarea class="form-control" name="description" rows="3">{{ old('description') }}</textarea>
                  </div>
                </div>
              </div>

              <div class="form-group row mb-4">
                <div class="col-md-12 text-right">
                  <button class="btn btn-primary" type="submit" onclick="return submits()">
                    <i class="fas fa-arrow-circle-right"></i> Create Issuance
                  </button>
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
// PTC Issuance Page Variables
var isPtcIssuancePage = true;
var isPtcPage = true;

// Issue section data (for custom.js PTC Script)
var stockData = @json($stock);
var pstockData = @json($pstock);
var ptcProductTypeId = '{{ $product ? $product->product_type_id : 0 }}';
var ptcProductName = '{{ $product ? $product->name . " - " . $product->size_name : "N/A" }}';
var orderId = '{{ $ptc->order_id ?? 0 }}';

// This PTC's own (virtual) stock, used when Source = This PTC's Stock
var ptcVirtualStock = @json($virtualStock);
var ptcPreselectSource = @json(request('source') === 'ptc' ? 'ptc' : 'general');
var ptcPreselectStage = @json((string) (int) request('stage'));

// AJAX URLs for material quantity tracking
var ajaxMQtyUrl = "{{ route('ajaxMQty') }}";
var ajaxAMQtyUrl = "{{ route('ajaxAMQty') }}";
var ajaxATMQtyUrl = "{{ route('ajaxATMQty') }}";

// Product Components handling
var componentStockInfo = {};
@if(isset($productComponents) && count($productComponents) > 0)
@foreach($productComponents as $component)
componentStockInfo['{{ $component['component_product_type_id'] }}'] = {
    stock: {{ $component['available_stock'] }},
    name: '{{ $component['product_name'] }}',
    article_no: '{{ $component['article_no'] }}',
    size_name: '{{ $component['size_name'] }}',
    required_qty: {{ $component['quantity'] }}
};
@endforeach
@endif

$(document).ready(function() {
    // Stage movement panel: "To" follows Issue For; "From" follows the product lines
    // added to the items table (falls back to the stage shown on page load)
    var defaultMoveFrom = { label: $('#move_from_label').text(), note: $('#move_from_note').text() };
    function refreshStageMovement() {
        $('#move_to_label').text($('#issue_for option:selected').data('name') || 'N/A');

        var fromStages = [], fromNotes = [];
        $('#items-table tbody tr').each(function () {
            var stageId = $(this).find('input[name="stage_id[]"]').val();
            if (!stageId || stageId === '0' || $(this).find('input[name="component_id[]"]').val()) return;
            var name = $('#stage_id option[value="' + stageId + '"]').text();
            var note = $(this).find('input[name="source[]"]').val() === 'ptc' ? "This PTC's stock" : 'General stock';
            if (fromStages.indexOf(name) === -1) fromStages.push(name);
            if (fromNotes.indexOf(note) === -1) fromNotes.push(note);
        });
        $('#move_from_label').text(fromStages.length ? fromStages.join(', ') : defaultMoveFrom.label);
        $('#move_from_note').text(fromStages.length ? fromNotes.join(' / ') : defaultMoveFrom.note);
    }
    refreshStageMovement();
    $('#issue_for').on('change', refreshStageMovement);
    new MutationObserver(refreshStageMovement).observe($('#items-table tbody')[0], { childList: true });

    // Function to update serial numbers (local version)
    function updateComponentSerialNumbers() {
        $('#items-table tbody tr').each(function(index) {
            $(this).find('td:first').text(index + 1);
        });
    }

    // Component selection handler
    $('#component_id').on('change', function() {
        var componentId = $(this).val();
        if (componentId && componentStockInfo[componentId]) {
            $('#available_component_stock').val(componentStockInfo[componentId].stock);
        } else {
            $('#available_component_stock').val('');
        }
    });

    // Add component button handler
    $('#addBtnComponent').click(function() {
        var componentId = $('#component_id').val();
        var componentText = $('#component_id option:selected').text();
        var quantity = parseFloat($('#quantityComponent').val());
        var availableStock = parseFloat($('#available_component_stock').val());

        if (!componentId || !quantity) return;

        if (quantity > availableStock) {
            alert("Quantity cannot be greater than available stock.");
            return;
        }

        // Check for duplicates
        var isDuplicate = false;
        $('#items-table tbody tr').each(function() {
            var existingComponentId = $(this).find('input[name="component_id[]"]').val();
            if (existingComponentId === componentId) {
                isDuplicate = true;
                return false;
            }
        });

        if (isDuplicate) {
            alert("This product component is already added to the table.");
            return;
        }

        var updatedStock = availableStock - quantity;
        $('#available_component_stock').val(erpRound2(updatedStock));
        componentStockInfo[componentId].stock = updatedStock;

        var componentInfo = componentStockInfo[componentId];
        var srNo = $('#items-table tbody tr').length + 1;

        var markup = `<tr>
            <td>${srNo}</td>
            <td>${ptcProductName}<input type="hidden" name="product_type_id[]" value="${ptcProductTypeId}"><input type="hidden" name="stage_id[]" value="0"><input type="hidden" name="component_id[]" value="${componentId}"><input type="hidden" name="source[]" value="general"></td>
            <td><span class="badge badge-warning">Component:</span> ${componentInfo.article_no} - ${componentInfo.name} (${componentInfo.size_name})<input type="hidden" name="material_id[]" value="0"></td>
            <td>${erpMoney(quantity)}<input type="hidden" name="quantity[]" value="${quantity}"></td>
            <td><button type="button" class="btn btn-danger deleteComponentRow">X</button></td>
        </tr>`;

        $('#items-table tbody').append(markup);

        $('#component_id').val(null).trigger('change');
        $('#quantityComponent').val('');
        $('#available_component_stock').val('');
        updateComponentSerialNumbers();
    });

    // Delete component row
    $(document).on('click', '.deleteComponentRow', function() {
        var row = $(this).closest('tr');
        var componentId = row.find('input[name="component_id[]"]').val();
        var quantity = parseFloat(row.find('input[name="quantity[]"]').val());

        // Restore stock
        if (componentId && componentStockInfo[componentId]) {
            componentStockInfo[componentId].stock += quantity;
        }

        row.remove();
        updateComponentSerialNumbers();
    });
});
</script>
@endsection

