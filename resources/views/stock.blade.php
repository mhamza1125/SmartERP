@extends('index')
@section('content')
@php
  $stockPages = [
    'product' => ['route' => 'stock', 'title' => 'Product Stock'],
    'material' => ['route' => 'stock.material', 'title' => 'Material Stock'],
    'machine' => ['route' => 'stock.machine', 'title' => 'Machine Material Stock'],
    'batches' => ['route' => 'batch.index', 'title' => 'Batches'],
  ];
@endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>{{ $stockPages[$type]['title'] }}</h4>
            <div class="card-header-action">
              <a href="{{ route('stock.print', ['type' => $type]) }}" class="btn btn-info" target="_blank">
                <i class="fas fa-print"></i> Print
              </a>
            </div>
          </div>
          <div class="card-body">
            <ul class="nav nav-tabs mb-3">
              @foreach($stockPages as $pageType => $page)
                <li class="nav-item">
                  <a class="nav-link {{ $type === $pageType ? 'active' : '' }}" href="{{ route($page['route']) }}">{{ $page['title'] }}</a>
                </li>
              @endforeach
            </ul>

            @if($type === 'product')
              {{-- Product Stock (Grouped by Product/Size with Stage Modal) --}}
              <div class="table-responsive">
                <table class="table table-sm table-striped" id="tableExport" style="width:100%;">
                  <thead>
                    <tr>
                      <th>Sr.</th>
                      <th>Article No</th>
                      <th>Item / Product</th>
                      <th>Size</th>
                      <th>Total Stock</th>
                      <th>Free</th>
                      <th>Reserved</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    @if($pstock->count())
                      @php
                        // Group stock by product_type_id to show one row per product/size
                        $groupedPstock = $pstock->groupBy('product_type_id');
                        $rowIndex = 1;
                      @endphp
                      @foreach($groupedPstock as $productTypeId => $stageItems)
                        @php
                          $firstItem = $stageItems->first();
                          // Calculate total stock across all stages, excluding rejection stock (head_id = 105)
                          $totalStock = $stageItems->sum(function($item) {
                            // Exclude rejection stock from total count
                            if(($item->sthead_id ?? $item->stage_id) == 105) return 0;
                            return $item->stockIn - $item->stockOut;
                          });
                          // Show all products including zero stock
                          // Batch split of the same usable stock: free vs reserved for orders
                          $usableBatches = ($batches[$productTypeId] ?? collect())->reject(fn ($batch) => $batch->stage_id == 105);
                          $freeStock = $usableBatches->whereNull('order_id')->sum('balance');
                          $reservedStock = $usableBatches->whereNotNull('order_id')->sum('balance');
                        @endphp
                        <tr>
                          <td>{{ $rowIndex++ }}</td>
                          {{-- Article/Name repeated on every row so sorting, searching and export stay correct --}}
                          <td>{{ $firstItem->article_no }}</td>
                          <td>{{ $firstItem->name }}</td>
                          <td>{{ $firstItem->sname }}</td>
                          <td>
                            @if($totalStock > 0)
                              <span class="badge badge-success">{{ number_format($totalStock, 2) }} {{ $firstItem->uname }}</span>
                            @else
                              <span class="badge badge-secondary">0 {{ $firstItem->uname }}</span>
                            @endif
                          </td>
                          <td>{{ number_format($freeStock, 2) }}</td>
                          <td>
                            @if($reservedStock != 0)
                              <span class="badge badge-warning" title="{{ $usableBatches->whereNotNull('order_id')->groupBy('job_no')->map(fn ($rows, $jobNo) => $jobNo . ': ' . number_format($rows->sum('balance'), 2))->implode(', ') }}">{{ number_format($reservedStock, 2) }}</span>
                            @else
                              0
                            @endif
                          </td>
                          <td>
                            <button type="button" class="btn btn-sm btn-info" data-toggle="modal" data-target="#stageModal{{ $productTypeId }}">
                              <i class="fas fa-layer-group"></i> View Stages ({{ $stageItems->count() }})
                            </button>
                          </td>
                        </tr>
                      @endforeach
                    @endif
                  </tbody>
                  <tfoot>
                    <tr>
                      <th>Sr.</th>
                      <th>Article No</th>
                      <th>Item / Product</th>
                      <th>Size</th>
                      <th>Total Stock</th>
                      <th>Free</th>
                      <th>Reserved</th>
                      <th>Actions</th>
                    </tr>
                  </tfoot>
                </table>
              </div>
            @else
              {{-- Material / Machine Material Stock ($stock is already filtered by category) --}}
              <div class="table-responsive">
                <table class="table table-sm table-striped" id="tableExport" style="width:100%;">
                  <thead>
                    <tr>
                      <th>Sr.</th>
                      <th>Code</th>
                      <th>Material Name</th>
                      <th>Quantity</th>
                    </tr>
                  </thead>
                  <tbody>
                    @foreach($stock as $item)
                      <tr>
                        <td>{{$loop->iteration}}</td>
                        <td>{{$item->material_no}}</td>
                        <td>
                          {{$item->name}}
                          @if($item->location)
                            <sub style="color: #6c757d;">{{$item->location}}</sub>
                          @endif
                        </td>
                        <td>{{number_format($item->total_received + $item->stockIn - $item->stockOut - $item->total_returned, 2)}} {{$item->uname}}</td>
                      </tr>
                    @endforeach
                  </tbody>
                  <tfoot>
                    <tr>
                      <th>Sr.</th>
                      <th>Code</th>
                      <th>Material Name</th>
                      <th>Quantity</th>
                    </tr>
                  </tfoot>
                </table>
              </div>
            @endif
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Stage Detail Modals for Product Stock -->
@if($pstock->count())
  @php $groupedPstockForModals = $pstock->groupBy('product_type_id'); @endphp
  @foreach($groupedPstockForModals as $productTypeId => $stageItems)
    @php
      $firstItem = $stageItems->first();
      // Calculate total stock excluding rejection stock (head_id = 105)
      $totalStock = $stageItems->sum(function($item) {
        if(($item->sthead_id ?? $item->stage_id) == 105) return 0;
        return $item->stockIn - $item->stockOut;
      });
      // Calculate rejection stock separately for display
      $rejectionStock = $stageItems->sum(function($item) {
        if(($item->sthead_id ?? $item->stage_id) == 105) return $item->stockIn - $item->stockOut;
        return 0;
      });
      // Show all products including zero stock
    @endphp
    <div class="modal fade" id="stageModal{{ $productTypeId }}" tabindex="-1" role="dialog">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header bg-info text-white">
            <h5 class="modal-title">
              <i class="fas fa-layer-group"></i> Stage Breakdown: {{ $firstItem->article_no }} - {{ $firstItem->name }} ({{ $firstItem->sname }})
            </h5>
            <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
          </div>
          <div class="modal-body">
            <div class="alert alert-info mb-3">
              <strong>Product:</strong> {{ $firstItem->name }} |
              <strong>Article:</strong> {{ $firstItem->article_no }} |
              <strong>Size:</strong> {{ $firstItem->sname }} |
              <strong>Usable Stock:</strong> {{ number_format($totalStock, 2) }} {{ $firstItem->uname }}
              @if($rejectionStock != 0)
                | <strong class="text-warning">Rejection:</strong> {{ number_format($rejectionStock, 2) }} {{ $firstItem->uname }}
              @endif
            </div>
            @php $rejectedAt = $rejectionByStage[$productTypeId] ?? collect(); @endphp
            @if($rejectedAt->isNotEmpty())
              <h6 class="mb-2">Rejection by Stage</h6>
              <table class="table table-sm table-bordered mb-3">
                <thead class="thead-light">
                  <tr><th>Rejected At</th><th class="text-right">In Rejection Stock</th></tr>
                </thead>
                <tbody>
                  @foreach($rejectedAt as $bucket)
                    <tr>
                      <td>{{ $bucket->stage_name }}</td>
                      <td class="text-right">{{ number_format($bucket->quantity, 2) }} {{ $firstItem->uname }}</td>
                    </tr>
                  @endforeach
                </tbody>
              </table>
            @endif
            @php
              $productBatches = $batches[$productTypeId] ?? collect();
              $stageNames = $stageItems->pluck('stname', 'stage_id');
              $sourceLabels = ['ptc' => 'PTC', 'purchase' => 'Purchase', 'issuance' => 'Issuance', 'opening' => 'Opening', 'split' => 'Split', 'legacy' => 'Legacy'];
            @endphp
            <div class="table-responsive">
              <table class="table table-striped table-bordered">
                <thead class="thead-light">
                  <tr>
                    <th>Sr.</th>
                    <th>Stage</th>
                    <th>Stock In</th>
                    <th>Stock Out</th>
                    <th>Available</th>
                    <th>Free</th>
                    <th>Reserved</th>
                  </tr>
                </thead>
                <tbody>
                  @foreach($stageItems as $stageIdx => $stageItem)
                    @php
                      $stageStock = $stageItem->stockIn - $stageItem->stockOut;
                      $stageBatches = $productBatches->where('stage_id', $stageItem->stage_id);
                    @endphp
                    <tr>
                      <td>{{ $loop->iteration }}</td>
                      <td><span class="badge badge-primary">{{ $stageItem->stname ?? 'N/A' }}</span></td>
                      <td>{{ number_format($stageItem->stockIn, 2) }}</td>
                      <td>{{ number_format($stageItem->stockOut, 2) }}</td>
                      <td>
                        @if($stageStock > 0)
                          <span class="badge badge-success">{{ number_format($stageStock, 2) }} {{ $stageItem->uname }}</span>
                        @elseif($stageStock < 0)
                          <span class="badge badge-danger">{{ number_format($stageStock, 2) }} {{ $stageItem->uname }}</span>
                        @else
                          <span class="badge badge-secondary">0 {{ $stageItem->uname }}</span>
                        @endif
                      </td>
                      <td>{{ number_format($stageBatches->whereNull('order_id')->sum('balance'), 2) }}</td>
                      <td>{{ number_format($stageBatches->whereNotNull('order_id')->sum('balance'), 2) }}</td>
                    </tr>
                  @endforeach
                </tbody>
                <tfoot>
                  <tr class="table-info">
                    <th colspan="4" class="text-right">Usable Stock:</th>
                    <th colspan="3"><span class="badge badge-success">{{ number_format($totalStock, 2) }} {{ $firstItem->uname }}</span></th>
                  </tr>
                  @if($rejectionStock != 0)
                  <tr class="table-warning">
                    <th colspan="4" class="text-right">Rejection Stock (Excluded):</th>
                    <th colspan="3"><span class="badge badge-warning">{{ number_format($rejectionStock, 2) }} {{ $firstItem->uname }}</span></th>
                  </tr>
                  @endif
                </tfoot>
              </table>
            </div>

            {{-- Which batch the stock belongs to and whether it is reserved for an order --}}
            <h6 class="mt-3"><i class="fas fa-boxes"></i> Batches</h6>
            @if($productBatches->isEmpty())
              <p class="text-muted mb-0">No stock in any batch.</p>
            @else
              <div class="table-responsive">
                <table class="table table-sm table-striped table-bordered mb-0">
                  <thead class="thead-light">
                    <tr>
                      <th>Batch</th>
                      <th>Source</th>
                      <th>Reserved For</th>
                      <th>Stage</th>
                      <th>Available</th>
                    </tr>
                  </thead>
                  <tbody>
                    @foreach($productBatches as $batch)
                      <tr>
                        <td>@if(auth()->user()->can('show', App\Models\StockBatch::class))<a href="{{ route('batch.show', $batch->batch_id) }}">{{ $batch->batch_no }}</a>@endif</td>
                        <td>{{ $sourceLabels[$batch->source_type] ?? $batch->source_type }}</td>
                        <td>
                          @if($batch->order_id)
                            <span class="badge badge-warning">{{ $batch->job_no ?? 'Order ' . $batch->order_id }}</span>
                          @else
                            <span class="badge badge-success">Free</span>
                          @endif
                        </td>
                        <td>{{ $stageNames[$batch->stage_id] ?? ($batch->stage_id ? 'Stage ' . $batch->stage_id : 'N/A') }}</td>
                        <td class="{{ $batch->balance < 0 ? 'text-danger' : '' }}">{{ number_format($batch->balance, 2) }} {{ $firstItem->uname }}</td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
            @endif
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
          </div>
        </div>
      </div>
    </div>
  @endforeach
@endif
@endsection