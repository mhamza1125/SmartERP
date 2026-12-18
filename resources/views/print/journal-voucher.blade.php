{{-- Journal voucher: half a portrait A4 sheet like the other vouchers; a full page when its lines need it --}}
@extends($lines->count() > 6 ? 'print.layout' : 'print.layout-voucher')

@section('title', 'Journal_Voucher_' . $voucher->jv_no . '_' . formatDate($voucher->voucher_date))
@section('doc_title', 'Journal Voucher')
@section('doc_no', $voucher->jv_no)

@section('content')
<div class="meta-band meta-band--grid">
    <div class="meta-field">
        <span class="meta-label">Voucher No</span>
        <span class="meta-value voucher-number">{{ $voucher->jv_no }}</span>
    </div>
    <div class="meta-field">
        <span class="meta-label">Date</span>
        <span class="meta-value">{{ formatDate($voucher->voucher_date, 'N/A') }}</span>
    </div>
    <div class="meta-field">
        <span class="meta-label">Description</span>
        <span class="meta-value">{{ $voucher->description }}</span>
    </div>
</div>

<table class="print-table">
    <thead>
        <tr>
            <th class="text-left">Account</th>
            <th class="text-left">Description</th>
            <th class="num">Debit (PKR)</th>
            <th class="num">Credit (PKR)</th>
        </tr>
    </thead>
    <tbody>
        @foreach($lines as $line)
            <tr>
                <td class="text-left">{{ $line->account }}@if($line->transaction_to === 'customer') ({{ number_format($line->cc_amount, 2) }} {{ $line->currency }})@endif</td>
                <td class="text-left">{{ $line->note === trim((string) $voucher->description) ? '' : $line->note }}</td>
                <td class="num">{{ $line->jv_debit ? number_format($line->jv_debit, 2) : '-' }}</td>
                <td class="num">{{ $line->jv_credit ? number_format($line->jv_credit, 2) : '-' }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="2" class="text-right">Total</td>
            <td class="num">{{ number_format($lines->sum('jv_debit'), 2) }}</td>
            <td class="num">{{ number_format($lines->sum('jv_credit'), 2) }}</td>
        </tr>
    </tfoot>
</table>

<div class="amount-words avoid-break">
    <span class="amount-words-label">Amount in Words:</span>
    <span>{{ numberToWordsWithCurrency($voucher->total) }}</span>
</div>

<div class="signatures avoid-break">
    @foreach(['Prepared By', 'Verified By', 'Approved By'] as $signature)
        <div class="signature-box">
            <div class="signature-line-sm"></div>
            <div class="signature-label">{{ $signature }}</div>
        </div>
    @endforeach
</div>
@endsection
