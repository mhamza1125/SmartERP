@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Process Travel Card Details</h4>
            <div class="card-header-action">
              @if($ptc->stock_status == 6 && auth()->user()->can('edit', App\Models\Stock::class))
                @php
                  // Complete at the end stage (received there, or moved there by hand), otherwise close early
                  $canComplete = $stageSummary['can_complete'];
                  $unworked = $stageSummary['unworked'];
                  $endStageName = $stageSummary['end_stage']->name ?? 'the end stage';
                  $finishBlocked = $finishBlockers['outstanding']->isNotEmpty() || $finishBlockers['virtual']->isNotEmpty();
                @endphp
                @if($canComplete && !$finishBlocked)
                  <form action="{{ route('ptc.close', $ptc->stock_id) }}" method="POST" class="d-inline mr-2"
                    onsubmit="return confirm(@js('Complete this PTC?' . ($unworked ? ' No work was recorded for: ' . implode(', ', $unworked) . '.' : '') . ' Nothing is moved in stock.'));">
                    @csrf
                    <button type="submit" class="btn btn-success"><i class="fas fa-check-circle"></i> Complete PTC</button>
                  </form>
                @endif
                @if(!$isFinalStage || !$canComplete || $unworked || $finishBlocked)
                <div class="dropdown d-inline mr-2">
                  <button class="btn btn-success dropdown-toggle" type="button" data-toggle="dropdown">
                    <i class="fas fa-tasks"></i> Actions
                  </button>
                  <div class="dropdown-menu dropdown-menu-right">
                    @if(!$isFinalStage)
                      <form action="{{ route('ptc.next.stage', $ptc->stock_id) }}" method="POST" class="d-inline" onsubmit="return confirm('Move PTC to next stage? Only the current stage changes; no work or quantity is recorded.');">
                        @csrf
                        <button type="submit" class="dropdown-item">
                          <i class="fas fa-step-forward text-warning"></i> Move to Next Stage
                        </button>
                      </form>
                      <div class="dropdown-divider"></div>
                    @endif
                    @if(!$canComplete || $unworked)
                      <form action="{{ route('ptc.close', $ptc->stock_id) }}" method="POST" class="d-inline"
                        onsubmit="return confirm(@js('Close this PTC early?' . ($unworked ? ' No work was recorded for: ' . implode(', ', $unworked) . '.' : '') . ' Stages keep their actual status; nothing is moved in stock.'));">
                        @csrf
                        <input type="hidden" name="early" value="1">
                        <button type="submit" class="dropdown-item" {{ $finishBlocked ? 'disabled' : '' }}>
                          <i class="fas fa-stop-circle text-danger"></i> Close PTC (stop early)
                        </button>
                      </form>
                    @endif
                    @if($finishBlocked)
                      <span class="dropdown-item-text small text-muted" style="max-width: 280px; white-space: normal;">
                        To finish this PTC,
                        @if($finishBlockers['outstanding']->isNotEmpty())
                          receive the outstanding product first.
                        @else
                          transfer or release the remaining PTC stock first.
                        @endif
                      </span>
                    @elseif(!$canComplete)
                      <span class="dropdown-item-text small text-muted" style="max-width: 280px; white-space: normal;">
                        Complete PTC becomes available at the end stage, {{ $endStageName }}.
                      </span>
                    @endif
                  </div>
                </div>
                @endif
              @endif
              <div class="dropdown d-inline mr-2">
                <button class="btn btn-info dropdown-toggle" type="button" data-toggle="dropdown">
                  <i class="fas fa-print"></i> Print
                </button>
                <div class="dropdown-menu dropdown-menu-right">
                  <a class="dropdown-item" href="{{ route('ptc.print', $ptc->stock_id) }}" target="_blank">
                    <i class="fas fa-file-pdf text-danger"></i> Print PTC
                  </a>
                </div>
              </div>
              <a href="{{ route('ptc') }}" class="btn btn-primary">Back</a>
              @can('delete', App\Models\Stock::class)@include('deleteButton', ['url' => route('stock.destroy', $ptc->stock_id), 'check' => route('stock.deleteCheck', $ptc->stock_id), 'label' => 'PTC ' . $ptc->stock_no, 'class' => 'btn btn-danger', 'text' => '<i class="fas fa-trash"></i> Delete'])@endcan
            </div>
          </div>
          <div class="card-body ptc-page">
            @php
              // Extract quantity from description [QTY:X] format
              $ptcQty = 1;
              if (preg_match('/\[QTY:(\d+(?:\.\d+)?)\]/', $ptc->description ?? '', $matches)) {
                  $ptcQty = $matches[1];
              }
              $startStageRow = $stages->firstWhere('head_id', $ptc->start_stage_id ?: $ptc->issue_for);
              $isOpen = $ptc->stock_status == \App\Models\Stock::STATUS_PTC_IN_PROGRESS;
            @endphp

            <!-- PTC summary -->
            <div class="ptc-facts">
              <div>
                <span class="ptc-fact-label">PTC No</span>
                <span class="ptc-fact-value">PTC-{{ $ptc->stock_no }}</span>
              </div>
              <div>
                <span class="ptc-fact-label">Date</span>
                <span class="ptc-fact-value">{{ formatDate($ptc->stock_date) }}</span>
              </div>
              <div>
                <span class="ptc-fact-label">Order</span>
                <span class="ptc-fact-value">{{ $ptc->job_no ?? 'Default PTC' }}</span>
              </div>
              <div>
                <span class="ptc-fact-label">Status</span>
                @if($isOpen)
                  <span class="badge badge-warning">In Progress</span>
                  @if($stageSummary['can_complete'] && $finishBlockers['outstanding']->isEmpty() && $finishBlockers['virtual']->isEmpty())
                    <small class="text-success d-block">All received and released: ready to complete</small>
                  @endif
                @elseif($ptc->stock_status == \App\Models\Stock::STATUS_PTC_COMPLETED)
                  <span class="badge badge-success">Completed</span>
                @elseif($ptc->stock_status == \App\Models\Stock::STATUS_PTC_CLOSED)
                  <span class="badge badge-dark">Closed Early</span>
                @endif
              </div>
              <div>
                <span class="ptc-fact-label">Product</span>
                <span class="ptc-fact-value">{{ $product ? $product->name . ' - ' . $product->size_name : 'N/A' }}</span>
              </div>
              <div>
                <span class="ptc-fact-label">Order Qty / PTC Qty</span>
                <span class="ptc-fact-value">{{ $orderQuantity !== null ? number_format((float) $orderQuantity, 2) : '-' }} / {{ number_format((float) $ptcQty, 2) }}</span>
              </div>
              <div>
                <span class="ptc-fact-label">Started From</span>
                @if($ptc->startsFromMaterials())
                  <span class="badge badge-info">Raw materials</span>
                @else
                  <span class="badge badge-light border">Stock at {{ $startStageRow->name ?? 'start stage' }}</span>
                @endif
              </div>
              <div>
                <span class="ptc-fact-label">{{ $isOpen ? 'Current Stage' : ($ptc->stock_status == \App\Models\Stock::STATUS_PTC_COMPLETED ? 'Completed At' : 'Closed At') }}</span>
                <span class="badge {{ $isOpen ? 'badge-primary' : 'badge-dark' }}">{{ $ptc->current_stage_name ?? 'N/A' }}</span>
              </div>
            </div>

            <!-- Stage Progress: actual status of each stage from its issuances and receipts -->
            @php
              $stageStatusLabels = [
                'completed' => ['badge-success', 'fa-check', 'Completed'],
                'partial' => ['badge-warning', 'fa-adjust', 'Partially received'],
                'in_progress' => ['badge-info', 'fa-hourglass-half', 'Issued, not received'],
                'start' => ['badge-light border', 'fa-box', 'Starting stock'],
                'not_started' => ['badge-secondary', 'fa-minus', $isOpen ? 'Not started' : 'Not processed'],
                'outside' => ['badge-light', 'fa-minus', 'Not in this PTC'],
              ];
            @endphp
            <div class="ptc-section mt-0">
              <div class="ptc-section-title">
                <h6><i class="fas fa-stream text-primary"></i> Stage Progress</h6>
                <small class="text-muted">Production ended at: <strong>{{ $stageSummary['ended_at']->name ?? 'No output received yet' }}</strong></small>
              </div>
              <div class="d-flex flex-wrap align-items-start ptc-stage">
                @foreach($stageSummary['stages'] as $index => $stageRow)
                  @php [$badgeClass, $icon, $label] = $stageStatusLabels[$stageRow->status]; @endphp
                  <div class="mr-2 mb-2 text-center">
                    <span class="badge {{ $badgeClass }} {{ $stageRow->is_current ? 'border border-primary' : '' }}" title="{{ $label }}">
                      <i class="fas {{ $icon }}"></i> {{ $index + 1 }}. {{ $stageRow->name }}
                      @if($stageRow->is_current) <span class="badge badge-primary ml-1">Current</span> @endif
                      @if($stageRow->is_end) <span class="badge badge-light ml-1">End</span> @endif
                    </span>
                    <div class="ptc-stage-note">
                      {{ $label }}
                      @if($stageRow->issuance_count)
                        <br>Rcvd {{ number_format((float) $stageRow->received, 2) }}@if($stageRow->issued) / Iss {{ number_format((float) $stageRow->issued, 2) }}@endif
                        @if($stageRow->outstanding > 0)<br><span class="text-danger">Out {{ number_format((float) $stageRow->outstanding, 2) }}</span>@endif
                      @endif
                    </div>
                  </div>
                  @if(!$loop->last)
                    <div class="mr-2 mb-2 pt-1"><i class="fas fa-angle-right text-muted"></i></div>
                  @endif
                @endforeach
              </div>
            </div>

            <!-- Issuance Records (with their receiving) -->
            <div class="ptc-section">
              <div class="ptc-section-title">
                <h6><i class="fas fa-arrow-circle-right text-success"></i> Issuance Records <small class="text-muted">latest first</small></h6>
                @if($isOpen)
                  @if(auth()->user()->can('edit', App\Models\Stock::class))<a href="{{ route('ptc.issue.form', $ptc->stock_id) }}" class="btn btn-sm btn-primary">
                    <i class="fas fa-plus"></i> New Issuance
                  </a>@endif
                @endif
              </div>
              <div class="table-responsive">
                <table class="table table-sm table-hover ptc-table">
                  <thead>
                    <tr>
                      <th>Issuance</th>
                      <th>Stage Movement</th>
                      <th>Date</th>
                      <th>Issued To</th>
                      <th class="num" title="Product quantity issued">Issued</th>
                      <th class="num" title="Product quantity received back">Received</th>
                      <th class="num" title="Product quantity still with the worker">Outstanding</th>
                      <th>Status</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    @forelse($issuances as $index => $issuance)
                      @php
                        $relatedReceivings = $receivingsByIssueId[$issuance->stock_id] ?? collect();
                        $isReceived = $relatedReceivings->count() > 0;
                        // Issuance number by creation order (initial issuance = I001)
                        $issuanceSeqNo = $issuanceSeq[$issuance->stock_id] ?? str_pad($index + 1, 3, '0', STR_PAD_LEFT);
                        $balance = $balances[$issuance->stock_id] ?? null;
                      @endphp
                      <tr>
                        <td class="text-nowrap">
                          <strong>I{{ $issuanceSeqNo }}</strong>
                          @if($issuance->is_ptc_master == 1)
                            <span class="badge badge-info">Initial</span>
                          @endif
                          @if(isset($reworkByIssuance[$issuance->stock_id]))
                            <span class="badge badge-warning" title="Pieces issued again for a stage they were already issued for">Re-Work {{ number_format((float) $reworkByIssuance[$issuance->stock_id], 2) }}</span>
                          @endif
                        </td>
                        <td>@include('ptcStageMove', ['move' => $stageMoves[$issuance->stock_id] ?? null])</td>
                        <td class="text-nowrap">{{ formatDate($issuance->stock_date) }}</td>
                        <td>{{ $issuance->employee_name ?? $issuance->vendor_name ?? '-' }}</td>
                        <td class="num">{{ $balance ? number_format((float) collect($balance['products'])->sum('issued'), 2) : '-' }}</td>
                        <td class="num">{{ $balance ? number_format((float) $balance['produced'], 2) : '-' }}</td>
                        <td class="num {{ $balance && $balance['outstanding'] > 0 ? 'text-danger font-weight-bold' : 'text-muted' }}">{{ $balance ? number_format((float) $balance['outstanding'], 2) : '-' }}</td>
                        <td class="text-nowrap">
                          @if(($balance['status'] ?? null) === 'received')
                            <span class="badge badge-success"><i class="fas fa-check"></i> Received</span>
                          @elseif(($balance['status'] ?? null) === 'partial')
                            <span class="badge badge-warning"><i class="fas fa-adjust"></i> Partial</span>
                          @else
                            <span class="badge badge-secondary"><i class="fas fa-clock"></i> Pending</span>
                          @endif
                        </td>
                        <td>
                          <div class="ptc-actions">
                            <button type="button" class="btn btn-sm btn-outline-info" data-toggle="modal" data-target="#movementModal{{ $issuance->stock_id }}" title="View issued items">
                              <i class="fas fa-eye"></i> View
                            </button>
                            @if($isReceived)
                              <button type="button" class="btn btn-sm btn-outline-success" data-toggle="modal" data-target="#receivingModal{{ $issuance->stock_id }}" title="View receiving records">
                                <i class="fas fa-arrow-circle-down"></i> Receivings ({{ $relatedReceivings->count() }})
                              </button>
                            @endif
                            @if($isOpen && ($balance['can_receive'] ?? false))
                              @if(auth()->user()->can('edit', App\Models\Stock::class))<a href="{{ route('ptc.receive.issuance', [$ptc->stock_id, $issuance->stock_id]) }}" class="btn btn-sm btn-primary" title="Add receiving">
                                <i class="fas fa-plus"></i> Receive
                              </a>@endif
                            @endif
                            @if(!$isReceived && auth()->user()->can('edit', App\Models\Stock::class))
                              {{-- Edit only for issuances that have NOT been received yet --}}
                              <a href="{{ $issuance->is_ptc_master == 1 ? route('ptc.edit', $issuance->stock_id) : route('ptc.issue.edit', [$ptc->stock_id, $issuance->stock_id]) }}" class="btn btn-sm btn-outline-warning" title="Edit">
                                <i class="fas fa-edit"></i> Edit
                              </a>
                            @endif
                          </div>
                        </td>
                      </tr>
                    @empty
                      <tr>
                        <td colspan="9" class="text-center text-muted">No issuance records yet.</td>
                      </tr>
                    @endforelse
                  </tbody>
                </table>
              </div>
            </div>

            <!-- PTC Stock (virtual): product received on this PTC, not part of general stock -->
            <div class="ptc-section">
              <div class="ptc-section-title">
                <h6><i class="fas fa-boxes text-info"></i> PTC Stock <small class="text-muted">held in this PTC only; not in general stock until released</small></h6>
              </div>
              <div class="table-responsive">
                <table class="table table-sm table-hover ptc-table">
                  <thead>
                    <tr>
                      <th>Product</th>
                      <th>Stage</th>
                      <th class="num">Received</th>
                      <th class="num">Transferred</th>
                      <th class="num">Released</th>
                      <th class="num">Available</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    @forelse($virtualStock as $vs)
                      <tr>
                        <td>{{ $vs->article_no }} - {{ $vs->product_name }} ({{ $vs->size_name }})</td>
                        <td><span class="badge {{ (int) $vs->stage_id === \App\Models\Stock::STAGE_REJECTED ? 'badge-danger' : 'badge-primary' }}">{{ $vs->stage_name ?? 'N/A' }}</span></td>
                        <td class="num">{{ number_format((float) $vs->received, 2) }}</td>
                        <td class="num">{{ number_format((float) $vs->transferred, 2) }}</td>
                        <td class="num">{{ number_format((float) $vs->released, 2) }}</td>
                        <td class="num"><strong>{{ number_format((float) $vs->available, 2) }}</strong></td>
                        <td>
                          @php
                            // Stock at the PTC's end stage (or later) has no stage left to be transferred to
                            $stockStageIndex = $stages->values()->search(fn ($stage) => $stage->head_id == $vs->stage_id);
                            $endStageIndex = $stages->values()->search(fn ($stage) => $stage->head_id == optional($stageSummary['end_stage'])->head_id);
                            $canTransfer = $stockStageIndex === false || $endStageIndex === false || $stockStageIndex < $endStageIndex;
                          @endphp
                          @if($vs->available > 0)
                            <div class="ptc-actions">
                              @if($isOpen && $canTransfer)
                                @if(auth()->user()->can('edit', App\Models\Stock::class))<a href="{{ route('ptc.issue.form', ['id' => $ptc->stock_id, 'source' => 'ptc', 'stage' => $vs->stage_id]) }}" class="btn btn-sm btn-primary">
                                  @if((int) $vs->stage_id === \App\Models\Stock::STAGE_REJECTED)<i class="fas fa-undo"></i> Send for Re-Work @else<i class="fas fa-arrow-right"></i> Transfer to Stage @endif
                                </a>@endif
                              @endif
                              @can('edit', App\Models\Stock::class)
                              <button type="button" class="btn btn-sm btn-success" data-toggle="modal" data-target="#releaseModal{{ $vs->product_type_id }}_{{ $vs->stage_id }}">
                                <i class="fas fa-warehouse"></i> Release to Stock
                              </button>
                              @endcan
                            </div>
                          @endif
                        </td>
                      </tr>
                    @empty
                      <tr>
                        <td colspan="7" class="text-center text-muted">No product has been received into this PTC yet.</td>
                      </tr>
                    @endforelse
                  </tbody>
                </table>
              </div>
            </div>

            @if($consumption['materials']->isNotEmpty() || $consumption['components']->isNotEmpty())
              <div class="ptc-section">
                <div class="ptc-section-title">
                  <h6><i class="fas fa-cubes text-secondary"></i> Material &amp; Component Consumption</h6>
                </div>
                <div class="table-responsive">
                  <table class="table table-sm table-hover ptc-table">
                    <thead>
                      <tr>
                        <th>Type</th>
                        <th>Item</th>
                        <th class="num">Issued</th>
                        <th class="num">Returned Unused</th>
                        <th class="num" title="Components returned damaged (booked into the Rejected stage)">Damaged</th>
                        <th class="num" title="Issued minus everything returned (unused and damaged)">Consumed</th>
                      </tr>
                    </thead>
                    <tbody>
                      @foreach($consumption['materials'] as $row)
                        <tr>
                          <td><span class="badge badge-info">Material</span></td>
                          <td>{{ $row->name }}</td>
                          <td class="num">{{ number_format((float) $row->issued, 2) }} {{ $row->unit }}</td>
                          <td class="num">{{ number_format((float) $row->returned, 2) }} {{ $row->unit }}</td>
                          <td class="num text-muted">-</td>
                          <td class="num">{{ number_format((float) $row->consumed, 2) }} {{ $row->unit }}</td>
                        </tr>
                      @endforeach
                      @foreach($consumption['components'] as $row)
                        <tr>
                          <td><span class="badge badge-warning">Component</span></td>
                          <td>{{ $row->article_no }} - {{ $row->name }} ({{ $row->size_name }})</td>
                          <td class="num">{{ number_format((float) $row->issued, 2) }}</td>
                          <td class="num" title="Unused {{ number_format((float) $row->unused, 2) }}, damaged {{ number_format((float) $row->damaged, 2) }}">{{ number_format((float) $row->unused, 2) }}</td>
                          <td class="num {{ $row->damaged > 0 ? 'text-danger' : '' }}">{{ number_format((float) $row->damaged, 2) }}</td>
                          <td class="num">{{ number_format((float) $row->consumed, 2) }}</td>
                        </tr>
                      @endforeach
                    </tbody>
                  </table>
                </div>
              </div>
            @endif

            @php
              // Remove [QTY:X] from description for display
              $cleanDescription = trim(preg_replace('/\s*\[QTY:\d+(?:\.\d+)?\]/', '', $ptc->description ?? ''));
            @endphp
            @if($cleanDescription)
              <div class="ptc-section">
                <div class="ptc-section-title"><h6><i class="fas fa-align-left text-secondary"></i> Description</h6></div>
                <div class="small">{!! $cleanDescription !!}</div>
              </div>
            @endif

            <!-- Complete movement history -->
            @if($movements && $movements->count() > 0)
              <div class="ptc-section">
                <div class="ptc-section-title">
                  <h6><i class="fas fa-history text-warning"></i> Movement History</h6>
                </div>
                <div class="table-responsive">
                  <table class="table table-sm table-hover ptc-table">
                    <thead>
                      <tr>
                        <th>Reference</th>
                        <th>Type</th>
                        <th>Stage Movement</th>
                        <th>Date</th>
                        <th>Issued To / Received From</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      @foreach($movements as $index => $movement)
                        <tr>
                          {{-- I{seq} / R{n}-I{seq} / REL{n}, numbered the same way as the Issuance Records --}}
                          <td class="text-nowrap">PTC-{{ $ptc->stock_no }} / <strong>{{ $ptcRefs[$movement->stock_id] ?? \App\Models\Stock::ptcDisplayNo($movement->stock_no, $ptc->stock_no) }}</strong></td>
                          <td>
                            @if($movement->is_ptc_master == 1)
                              <span class="badge badge-warning">Initial Issue</span>
                            @elseif($movement->stock_status == \App\Models\Stock::STATUS_PTC_RELEASED)
                              <span class="badge badge-dark">Released to Stock</span>
                            @elseif($movement->stock_type == 1)
                              <span class="badge badge-success">Receive</span>
                            @else
                              <span class="badge badge-primary">Issue</span>
                            @endif
                          </td>
                          <td>@include('ptcStageMove', ['move' => $stageMoves[$movement->stock_id] ?? null])</td>
                          <td class="text-nowrap">{{ formatDate($movement->stock_date) }}</td>
                          <td>{{ $movement->employee_name ?? $movement->vendor_name ?? '-' }}</td>
                          <td>
                            <button type="button" class="btn btn-sm btn-outline-info" data-toggle="modal" data-target="#movementModal{{ $movement->stock_id }}">
                              <i class="fas fa-eye"></i> Items
                            </button>
                          </td>
                        </tr>
                      @endforeach
                    </tbody>
                  </table>
                </div>
              </div>
            @endif

          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Movement Detail Modals -->
@if($movements && $movements->count() > 0)
  @foreach($movements as $movement)
    @php
      $modalDisplayRef = 'PTC-' . $ptc->stock_no . ' / ' . ($ptcRefs[$movement->stock_id] ?? \App\Models\Stock::ptcDisplayNo($movement->stock_no, $ptc->stock_no));
    @endphp
    <div class="modal fade" id="movementModal{{ $movement->stock_id }}" tabindex="-1" role="dialog">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title">
              @if($movement->is_ptc_master == 1)
                <span class="badge badge-warning">Initial Issue</span>
              @elseif($movement->stock_status == \App\Models\Stock::STATUS_PTC_RELEASED)
                <span class="badge badge-dark">Released to Stock</span>
              @elseif($movement->stock_type == 1)
                <span class="badge badge-success">Receive</span>
              @else
                <span class="badge badge-primary">Issue</span>
              @endif
              {{ $modalDisplayRef }}
            </h5>
            <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <strong>Stage Movement:</strong>
              <div class="mt-1">@include('ptcStageMove', ['move' => $stageMoves[$movement->stock_id] ?? null])</div>
            </div>
            <div class="row mb-3">
              <div class="col-md-4"><strong>Date:</strong> {{ $movement->stock_date ? \Carbon\Carbon::parse($movement->stock_date)->format('d-m-Y') : 'N/A' }}</div>
              <div class="col-md-4"><strong>{{ $movement->stock_type == 1 ? 'Received From' : 'Issued To' }}:</strong> {{ $movement->employee_name ?? $movement->vendor_name ?? '-' }}</div>
              <div class="col-md-4"><strong>Notes:</strong> {{ $movement->description ?? '-' }}</div>
            </div>
            <div class="table-responsive">
              <table class="table table-striped table-sm">
                <thead>
                  <tr>
                    <th>Sr.</th>
                    <th>Type</th>
                    <th>Item</th>
                    <th>Quantity</th>
                    @if($movement->stock_type == 1)
                      <th>Work Log</th>
                    @endif
                  </tr>
                </thead>
                <tbody>
                  @php $modalRowIndex = 1; @endphp
                  @forelse($movementItems[$movement->stock_id] ?? [] as $item)
                    <tr>
                      <td>{{ $modalRowIndex++ }}</td>
                      @if($item->component_product_type_id)
                        <td><span class="badge badge-warning">Component</span></td>
                        <td>{{ $item->component_article_no ?? '' }} - {{ $item->component_name ?? 'N/A' }} ({{ $item->component_size ?? '' }})</td>
                      @elseif($item->material_id > 0)
                        <td><span class="badge badge-info">Material</span></td>
                        <td>{{ $item->material_name ?? 'N/A' }}</td>
                      @else
                        <td><span class="badge badge-success">Product</span>
                          @if($item->ptc_virtual)<span class="badge badge-light">PTC stock</span>@endif
                        </td>
                        <td>{{ $item->product_name ?? 'N/A' }} - {{ $item->size_name ?? 'N/A' }} ({{ $item->stage_name ?? 'N/A' }})</td>
                      @endif
                      <td>{{ number_format((float) ($item->quantity ?? 0), 2) }}</td>
                      @if($movement->stock_type == 1)
                        <td>{{ $item->work_logs ?? '-' }}</td>
                      @endif
                    </tr>
                  @empty
                    <tr>
                      <td colspan="{{ $movement->stock_type == 1 ? 5 : 4 }}" class="text-center">No items.</td>
                    </tr>
                  @endforelse
                </tbody>
              </table>
            </div>
          </div>
          <div class="modal-footer">
            <a href="{{ route('ptc.movement.print', [$ptc->stock_id, $movement->stock_id]) }}" target="_blank" class="btn btn-info">
              <i class="fas fa-print"></i> Print {{ $movement->stock_status == \App\Models\Stock::STATUS_PTC_RELEASED ? 'Release Note' : 'Gate Pass' }}
            </a>
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
          </div>
        </div>
      </div>
    </div>
  @endforeach
@endif

<!-- Receiving Modals for each Issuance (shows all related receiving records) -->
@foreach($issuances as $issIdx => $issuance)
  @php
    $relatedReceivings = $receivingsByIssueId[$issuance->stock_id] ?? collect();
    $issuanceSeqNoForModal = $issuanceSeq[$issuance->stock_id] ?? str_pad($issIdx + 1, 3, '0', STR_PAD_LEFT);
  @endphp
  @if($relatedReceivings->count() > 0)
    <div class="modal fade" id="receivingModal{{ $issuance->stock_id }}" tabindex="-1" role="dialog">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header bg-success text-white">
            <h5 class="modal-title">
              <i class="fas fa-arrow-circle-down"></i> Receiving Records for: PTC-{{ $ptc->stock_no }} / I{{ $issuanceSeqNoForModal }}
            </h5>
            <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <div class="modal-body">
            <div class="alert alert-info mb-3">
              <strong>Issuance:</strong> PTC-{{ $ptc->stock_no }} / I{{ $issuanceSeqNoForModal }} |
              <strong>Date:</strong> {{ \carbon\Carbon::parse($issuance->stock_date)->format('d-m-Y') }} |
              <strong>Total Receivings:</strong> {{ $relatedReceivings->count() }}
              <div class="mt-2 d-flex align-items-center">
                <strong class="mr-2">Issued:</strong>
                @include('ptcStageMove', ['move' => $stageMoves[$issuance->stock_id] ?? null])
              </div>
            </div>

            @foreach($relatedReceivings as $recIdx => $receiving)
              <div class="card mb-3 {{ $loop->last ? '' : 'border-bottom' }}">
                <div class="card-header bg-light py-2">
                  <strong>PTC-{{ $ptc->stock_no }} / {{ $ptcRefs[$receiving->stock_id] ?? \App\Models\Stock::ptcDisplayNo($receiving->stock_no, $ptc->stock_no) }}</strong>
                  <span class="float-right">
                    {{ \carbon\Carbon::parse($receiving->stock_date)->format('d-m-Y') }}
                    <a href="{{ route('ptc.movement.print', [$ptc->stock_id, $receiving->stock_id]) }}" target="_blank" class="btn btn-sm btn-outline-info ml-2" title="Print gate pass">
                      <i class="fas fa-print"></i> Print
                    </a>
                  </span>
                </div>
                <div class="card-body py-2">
                  <div class="mb-2 d-flex align-items-center">
                    <strong class="mr-2">Received:</strong>
                    @include('ptcStageMove', ['move' => $stageMoves[$receiving->stock_id] ?? null])
                  </div>
                  <div class="row mb-2">
                    <div class="col-md-6"><strong>Received From:</strong> {{ $receiving->employee_name ?? $receiving->vendor_name ?? '-' }}</div>
                    <div class="col-md-6"><strong>Notes:</strong> {{ $receiving->description ?? '-' }}</div>
                  </div>
                  <div class="table-responsive">
                    <table class="table table-striped table-sm mb-0">
                      <thead>
                        <tr>
                          <th>Sr.</th>
                          <th>Type</th>
                          <th>Item</th>
                          <th>Quantity</th>
                          <th>Work Log</th>
                        </tr>
                      </thead>
                      <tbody>
                        @php $recRowIndex = 1; @endphp
                        @forelse($movementItems[$receiving->stock_id] ?? [] as $item)
                          <tr>
                            <td>{{ $recRowIndex++ }}</td>
                            @if($item->component_product_type_id)
                              <td><span class="badge badge-warning">Component</span></td>
                              <td>{{ $item->component_article_no ?? '' }} - {{ $item->component_name ?? 'N/A' }} ({{ $item->component_size ?? '' }})</td>
                            @elseif($item->material_id > 0)
                              <td><span class="badge badge-info">Material</span></td>
                              <td>{{ $item->material_name ?? 'N/A' }}</td>
                            @else
                              <td><span class="badge badge-success">Product</span></td>
                              <td>{{ $item->product_name ?? 'N/A' }} - {{ $item->size_name ?? 'N/A' }} ({{ $item->stage_name ?? 'N/A' }})</td>
                            @endif
                            <td>{{ number_format((float) ($item->quantity ?? 0), 2) }}</td>
                            <td>{{ $item->work_logs ?? '-' }}</td>
                          </tr>
                        @empty
                          <tr>
                            <td colspan="5" class="text-center">No items.</td>
                          </tr>
                        @endforelse
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            @endforeach
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
          </div>
        </div>
      </div>
    </div>
  @endif
@endforeach

<!-- Release PTC stock to general stock -->
@foreach($virtualStock->where('available', '>', 0) as $vs)
  <div class="modal fade" id="releaseModal{{ $vs->product_type_id }}_{{ $vs->stage_id }}" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <form action="{{ route('ptc.release', $ptc->stock_id) }}" method="POST" onsubmit="return confirm('Release this quantity to general stock? It will no longer be held in this PTC.');">
          @csrf
          <input type="hidden" name="product_type_id" value="{{ $vs->product_type_id }}">
          <input type="hidden" name="stage_id" value="{{ $vs->stage_id }}">
          <div class="modal-header">
            <h5 class="modal-title">Release to General Stock</h5>
            <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <div class="modal-body">
            <p class="mb-3">
              <strong>{{ $vs->article_no }} - {{ $vs->product_name }} ({{ $vs->size_name }})</strong>
              at <span class="badge badge-primary">{{ $vs->stage_name ?? 'N/A' }}</span><br>
              Available in this PTC: <strong>{{ number_format((float) $vs->available, 2) }}</strong>
            </p>
            <div class="form-group">
              <label>Quantity to Release <span class="text-danger">*</span></label>
              <input type="number" class="form-control" name="quantity" min="0.01" max="{{ $vs->available }}" step="0.01" required>
              <small class="form-text text-muted">
                @if((int) $vs->stage_id === \App\Models\Stock::STAGE_REJECTED)
                  Goes to the Stock page as Rejection, not usable stock{{ $releaseOrder ? ', reserved for order ' . $releaseOrder : '' }}.
                @elseif($releaseOrder)
                  Goes to the Stock page <strong>reserved for order {{ $releaseOrder }}</strong>. Other orders and PTCs cannot use it unless you free its batch on the Batches page.
                @else
                  Goes to the Stock page as <strong>free stock</strong>: any order or PTC can use it.
                @endif
                It keeps this PTC's batch number, so it can be traced back here. What you do not release stays in this PTC.
              </small>
            </div>
            <div class="form-group">
              <label>Date <span class="text-danger">*</span></label>
              <input type="date" class="form-control" name="stock_date" value="{{ now()->toDateString() }}" required>
            </div>
            <div class="form-group mb-0">
              <label>Notes</label>
              <textarea class="form-control" name="description" rows="2"></textarea>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-success"><i class="fas fa-warehouse"></i> Release</button>
          </div>
        </form>
      </div>
    </div>
  </div>
@endforeach
@endsection

