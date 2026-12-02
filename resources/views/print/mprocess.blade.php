@extends('print.layout')

@section('title', 'Material_Process_' . ($purchase['purchase_no'] ?? 'N/A') . '_' . formatDate($purchase['purchase_date'] ?? now()))
@section('doc_title', 'Material Processing')
@section('doc_no', $purchase['purchase_no'] ?? '')

@section('content')
{{-- Material Process Header Information --}}
<div class="meta-band meta-band--grid">
    <div class="meta-group">
        <div class="meta-field">
            <span class="meta-label">Processing No</span>
            <span class="meta-value">{{ $purchase['purchase_no'] ?? 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Processing Date</span>
            <span class="meta-value">{{ formatDate($purchase['purchase_date'] ?? null, 'N/A') }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Required Date</span>
            <span class="meta-value">{{ formatDate($purchase['require_date'] ?? null, 'N/A') }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Job No</span>
            <span class="meta-value">{{ $purchase['job_no'] ?? 'Default Processing' }}</span>
        </div>
    </div>
    
    <div class="meta-group">
        <div class="meta-field">
            <span class="meta-label">Vendor</span>
            <span class="meta-value">{{ $purchase['vendor_no'] ?? '' }} - {{ $purchase['fname'] ?? 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Phone</span>
            <span class="meta-value">{{ $purchase['phone1'] ?? 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Address</span>
            <span class="meta-value">{{ $purchase['address'] ?? 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Status</span>
            <span class="meta-value">
                @if(isset($purchase['status']))
                    @if($purchase['status'] == 'completed')
                        <span class="status-badge status-badge-success">Completed</span>
                    @elseif($purchase['status'] == 'pending')
                        <span class="status-badge status-badge-warning">Pending</span>
                    @else
                        <span class="status-badge status-badge-info">{{ ucfirst($purchase['status']) }}</span>
                    @endif
                @else
                    <span class="status-badge status-badge-secondary">N/A</span>
                @endif
            </span>
        </div>
    </div>
</div>

{{-- Description --}}
@if(isset($purchase['desc']) && !empty($purchase['desc']))
<div class="info-section avoid-break">
    <h3>Description</h3>
    <div style="border: 1px solid #333; padding: 10px; background-color: #f9f9f9;">
        {!! nl2br(e(strip_tags($purchase['desc']))) !!}
    </div>
</div>
@endif

{{-- Material Process Items --}}
@if(isset($purchaseItem) && $purchaseItem->count() > 0)
<div class="items-section avoid-break">
    <h3>Processing Items</h3>
    <table class="print-table">
        <thead>
            <tr>
                <th>Sr.</th>
                <th>Material A</th>
                <th>Material B</th>
                <th>QTY A</th>
                <th>QTY B</th>
                <th>Price</th>
                <th>Amount</th>
            </tr>
        </thead>
        <tbody>
            @php $totalAmount = 0; @endphp
            @foreach($purchaseItem as $item)
            @php 
                $amount = ($item->quantity ?? 0) * ($item->price ?? 0);
                $totalAmount += $amount;
            @endphp
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ $item->pmaterial_no ?? 'N/A' }} - {{ $item->pname ?? 'N/A' }}</td>
                <td>{{ $item->material_no ?? 'N/A' }} - {{ $item->name ?? 'N/A' }}</td>
                <td class="text-right">{{ number_format($item->before_qty ?? 0, 2) }} {{ $item->phname ?? '' }}</td>
                <td class="text-right">{{ number_format($item->quantity ?? 0, 2) }} {{ $item->hname ?? '' }}</td>
                <td class="text-right">{{ number_format($item->price ?? 0, 2) }}</td>
                <td class="text-right">{{ number_format($amount, 2) }}</td>
            </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="total-row">
                <td colspan="6" class="text-right"><strong>Total Amount:</strong></td>
                <td class="text-right"><strong>{{ number_format($totalAmount, 2) }}</strong></td>
            </tr>
        </tfoot>
    </table>
</div>
@endif

{{-- Processing Summary --}}
<div class="totals-section avoid-break">
    <div class="total-row">
        <span>Total Items:</span>
        <span>{{ $purchaseItem->count() ?? 0 }}</span>
    </div>
    <div class="total-row grand-total">
        <span>Grand Total:</span>
        <span class="amount">{{ number_format($totalAmount ?? 0, 2) }}</span>
    </div>
</div>

{{-- Receive Summary --}}
@if(isset($receiveSum) && $receiveSum->count() > 0)
<div class="items-section avoid-break">
    <h3>Receive Summary</h3>
    <table class="print-table">
        <thead>
            <tr>
                <th>Sr.</th>
                <th>Material</th>
                <th>Units</th>
                <th>Ordered</th>
                <th>Received</th>
                <th>Returned</th>
                <th>Remaining</th>
            </tr>
        </thead>
        <tbody>
            @foreach($receiveSum as $item)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ $item->material_no ?? '' }} - {{ $item->name ?? '' }}</td>
                <td>{{ $item->hname }}</td>
                <td class="text-right">{{ number_format((float) ($item->quantity ?? 0), 2) }}</td>
                <td class="text-right">{{ number_format((float) ($item->rqty ?? 0), 2) }}</td>
                <td class="text-right">{{ number_format((float) ($item->rqty2 ?? 0), 2) }}</td>
                <td class="text-right">{{ number_format($item->quantity - $item->rqty + $item->rqty2, 2) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif

{{-- Receive Records --}}
@if(isset($receiveTimes) && count($receiveTimes) > 0)
<div class="items-section avoid-break">
    <h3>Receive Records</h3>
    @foreach($receiveTimes as $index => $receiveTime)
    <div class="receive-record" style="margin-bottom: 15px; border: 1px solid #ddd; padding: 10px;">
        <h4>{{ $receiveTime->receive_no ?? 'N/A' }} - {{ $receiveTime->receive_date ? \Carbon\Carbon::parse($receiveTime->receive_date)->format('d-m-Y') : 'N/A' }}</h4>
    </div>
    @endforeach
</div>
@endif

@endsection

