{{-- Wages of one work receipt (the ledger's wages "Info" popup): half a portrait A4 sheet, a full page when its lines need it --}}
@extends(count($wages->wage_details) > 6 ? 'print.layout' : 'print.layout-voucher')

@section('title', 'Wages_' . $wages->stock_no . '_' . formatDate($wages->transaction_date))
@section('doc_title', 'Wages Slip')
@section('doc_no', $wages->stock_no)

@push('styles')
<style>
    /* Columns follow their content (print layout); article, size and stage stay on one line */
    .print-table td { white-space: nowrap; }
</style>
@endpush

@section('content')
<div class="meta-band meta-band--grid">
    <div class="meta-field">
        <span class="meta-label">Receive No</span>
        <span class="meta-value">{{ $wages->stock_no }}</span>
    </div>
    <div class="meta-field">
        <span class="meta-label">Date</span>
        <span class="meta-value">{{ formatDate($wages->transaction_date, 'N/A') }}</span>
    </div>
    <div class="meta-field">
        <span class="meta-label">{{ $partyLabel }}</span>
        <span class="meta-value">{{ $party }}</span>
    </div>
</div>

<table class="print-table">
    <thead>
        <tr>
            <th>Sr.</th>
            <th>Article No</th>
            <th>Size</th>
            <th>Stage</th>
            <th class="num">Quantity</th>
            <th class="num">Wages (PKR)</th>
        </tr>
    </thead>
    <tbody>
        @foreach($wages->wage_details as $line)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ $line['article_no'] }}</td>
                <td>{{ $line['size_name'] }}</td>
                <td>{{ $line['stage_name'] }}</td>
                <td class="num">{{ number_format((float) $line['quantity'], 2) }}</td>
                <td class="num">{{ number_format($line['wages'], 2) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="5" class="text-right">Total Wages</td>
            <td class="num">{{ number_format($wages->debit, 2) }}</td>
        </tr>
    </tfoot>
</table>

<div class="amount-words avoid-break">
    <span class="amount-words-label">Amount in Words:</span>
    <span>{{ numberToWordsWithCurrency($wages->debit) }}</span>
</div>

<div class="signatures avoid-break">
    @foreach(['Prepared By', 'Verified By', 'Approved By', 'Received By'] as $signature)
        <div class="signature-box">
            <div class="signature-line-sm"></div>
            <div class="signature-label">{{ $signature }}</div>
        </div>
    @endforeach
</div>
@endsection
