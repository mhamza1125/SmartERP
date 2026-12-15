@extends('print.layout')

@php $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); @endphp
@section('title', 'General_Issuance_' . $issuance->stock_no . '_' . date('d-m-Y'))
@section('doc_title', 'General Material Issuance')
@section('doc_no', $issuance->stock_no)

@section('content')
<div class="meta-band meta-band--grid">
    <div class="meta-group">
        <div class="meta-field">
            <span class="meta-label">Issuance No</span>
            <span class="meta-value">{{ $issuance->stock_no }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Date</span>
            <span class="meta-value">{{ \Carbon\Carbon::parse($issuance->stock_date)->format('d-m-Y') }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Issued To</span>
            <span class="meta-value">{{ $issuance->issued_to ?? '-' }}</span>
        </div>
    </div>
    <div class="meta-group">
        <div class="meta-field">
            <span class="meta-label">Order</span>
            <span class="meta-value">{{ $issuance->job_no ?? '-' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Entered By</span>
            <span class="meta-value">{{ $issuance->user_name ?? '-' }}</span>
        </div>
    </div>
</div>

@if($issuance->description)
<div class="info-section avoid-break">
    <h3>Details</h3>
    <div style="border: 1px solid #333; padding: 10px; background-color: #f9f9f9;">
        {!! nl2br(e(strip_tags($issuance->description))) !!}
    </div>
</div>
@endif

<div class="items-section avoid-break">
    <h3>Materials</h3>
    <table class="print-table">
        <thead>
            <tr>
                <th>Sr.</th>
                <th>Material</th>
                <th>Issued</th>
                <th>Returned</th>
                <th>Used</th>
                <th>Unit</th>
            </tr>
        </thead>
        <tbody>
            @foreach($lines as $line)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ $line->material_no }} - {{ $line->name }}</td>
                <td class="text-right">{{ $qty($line->issued) }}</td>
                <td class="text-right">{{ $line->returned > 0 ? $qty($line->returned) : '-' }}</td>
                <td class="text-right">{{ $qty($line->used) }}</td>
                <td>{{ $line->unit }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
</div>

@if($returns->isNotEmpty())
<div class="items-section avoid-break">
    <h3>Returns</h3>
    <table class="print-table">
        <thead>
            <tr>
                <th>Return No</th>
                <th>Date</th>
                <th>Material</th>
                <th>QTY</th>
            </tr>
        </thead>
        <tbody>
            @foreach($returns as $return)
                @foreach($return->lines as $line)
                <tr>
                    <td>{{ $return->stock_no }}</td>
                    <td>{{ \Carbon\Carbon::parse($return->stock_date)->format('d-m-Y') }}</td>
                    <td>{{ $line->material_no }} - {{ $line->name }}</td>
                    <td class="text-right">{{ $qty($line->quantity) }} {{ $line->unit }}</td>
                </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
</div>
@endif
@endsection
