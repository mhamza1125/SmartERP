@extends('print.layout')

@section('title', 'Receiving_Report_' . formatDate($dfrom ?? now()) . '_to_' . formatDate($dto ?? now()))
@section('doc_title', 'Receiving Report')

@section('content')

{{-- Report Header Information --}}
<div class="meta-band meta-band--grid">
    <div class="meta-group">
        <div class="meta-field">
            <span class="meta-label">Report Date</span>
            <span class="meta-value">{{ date('d-m-Y') }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Period From</span>
            <span class="meta-value">{{ isset($dfrom) ? date('d-m-Y', strtotime($dfrom)) : 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Period To</span>
            <span class="meta-value">{{ isset($dto) ? date('d-m-Y', strtotime($dto)) : 'N/A' }}</span>
        </div>
    </div>
</div>

{{-- Daily Receiving Items --}}
@if(isset($issueItem) && $issueItem->count() > 0)
<div class="items-section avoid-break">
    <h3>Received Items</h3>
    <table class="print-table">
        <thead>
            <tr>
                <th>Sr.</th>
                <th>Article No</th>
                <th>Item</th>
                <th>Size</th>
                <th>Stage</th>
                <th>QTY</th>
            </tr>
        </thead>
        <tbody>
            @php 
                $index = 1; 
                $product_id = ''; 
                $size = '';
            @endphp
            @foreach($issueItem as $item)
            <tr>
                <td>{{ $index++ }}</td>
                @if($item->product_id == $product_id)
                    <td colspan="2"></td>
                @else
                    <td>{{ $item->article_no ?? 'N/A' }}</td>
                    <td>{{ $item->name ?? 'N/A' }}</td>
                @endif
                @if($item->sname == $size)
                    <td></td>
                @else
                    <td>{{ $item->sname ?? 'N/A' }}</td>
                @endif
                <td>{{ $item->stname ?? 'N/A' }}</td>
                <td class="text-right">{{ number_format((float) ($item->stockIn ?? 0), 2) }} {{ $item->puname ?? '' }}</td>
            </tr>
            @php 
                $product_id = $item->product_id; 
                $size = $item->sname;
            @endphp
            @endforeach
        </tbody>
    </table>
</div>
@else
<div class="items-section avoid-break">
    <p style="text-align: center; color: #999;">No receiving records found for the selected period.</p>
</div>
@endif

@endsection

