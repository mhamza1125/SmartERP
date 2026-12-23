@extends('print.layout')

@section('title', 'Employee_Ledger_' . ($employee['employee_no'] ?? 'N/A') . '_' . ($dfrom ?? 'All') . '_to_' . ($dto ?? 'Current'))
@section('doc_title', 'Employee Ledger')
@section('doc_no', $employee['employee_no'] ?? '')

@section('content')
{{-- Employee Information --}}
<div class="meta-band meta-band--grid">
    <div class="meta-group">
        <div class="meta-field">
            <span class="meta-label">Employee No</span>
            <span class="meta-value">{{ $employee['employee_no'] ?? 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Employee Name</span>
            <span class="meta-value">{{ $employee['name'] ?? 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Department</span>
            <span class="meta-value">{{ $employee['dname'] ?? 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Employee Type</span>
            <span class="meta-value">{{ $employee['etname'] ?? 'N/A' }}</span>
        </div>
    </div>
    
    <div class="meta-group">
        <div class="meta-field">
            <span class="meta-label">Report Period</span>
            <span class="meta-value">{{ $dfrom ?? 'All Time' }} to {{ $dto ?? 'Current' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Opening Balance</span>
            <span class="meta-value amount">{{ number_format($oBalance ?? 0, 2) }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">Phone</span>
            <span class="meta-value">{{ $employee['phone'] ?? 'N/A' }}</span>
        </div>
        <div class="meta-field">
            <span class="meta-label">CNIC</span>
            <span class="meta-value">{{ $employee['cnic'] ?? 'N/A' }}</span>
        </div>
    </div>
</div>

{{-- Ledger Transactions Table --}}
@if(isset($detail) && $detail->count() > 0)
<div class="avoid-break">
    <h3>Transaction History</h3>
    <table class="print-table">
        <thead>
            <tr>
                <th style="width: 10%">Date</th>
                <th style="width: 13%">Reference</th>
                <th style="width: 41%">Description</th>
                <th class="num" style="width: 12%">Debit</th>
                <th class="num" style="width: 12%">Credit</th>
                <th class="num" style="width: 12%">Balance</th>
            </tr>
        </thead>
        <tbody>
            @php
                $runningBalance = $oBalance ?? 0;
            @endphp
            
            @if($oBalance != 0)
            <tr style="background-color: #f9f9f9;">
                <td>{{ $dfrom ?? 'Start' }}</td>
                <td>-</td>
                <td><strong>Opening Balance</strong></td>
                <td class="text-right">-</td>
                <td class="text-right">-</td>
                <td class="text-right amount"><strong>{{ number_format($runningBalance, 2) }}</strong></td>
            </tr>
            @endif
            
            @foreach($detail as $rowKey => $transaction)
                @php
                    $debit = $transaction->debit ?? 0;
                    $credit = $transaction->credit ?? 0;

                    // For employee ledger (liability account):
                    // DB debit (displayed as Credit) = work done, increases liability = ADD to balance
                    // DB credit (displayed as Debit) = payments made, decreases liability = SUBTRACT from balance
                    // Every row counts, as on the screen: a salary paid comes with the salary owed for it
                    $runningBalance += $debit - $credit;

                    // For employee ledger, reverse the display (DB debit shown in credit column, DB credit shown in debit column)
                    $displayDebit = $credit;
                    $displayCredit = $debit;
                @endphp
                <tr>
                    <td>{{ $transaction->transaction_date ? \Carbon\Carbon::parse($transaction->transaction_date)->format('d-m-Y') : 'N/A' }}</td>
                    <td>
                        @if(isset($transaction->transaction_id))
                            {{ voucherNo($transaction->transaction_id, $transaction->transaction_date, 'TXN') }}
                        @elseif(isset($transaction->stock_no))
                            {{ $transaction->stock_no }}
                        @elseif(isset($transaction->reference))
                            {{ $transaction->reference }}
                        @else
                            -
                        @endif
                    </td>
                    <td>{{ $notes[$rowKey] ?? strip_tags($transaction->description ?? 'Transaction') }}</td>
                    @php $sumDebit = ($sumDebit ?? 0) + $displayDebit; $sumCredit = ($sumCredit ?? 0) + $displayCredit; @endphp
                    <td class="text-right amount">{{ $displayDebit > 0 ? number_format($displayDebit, 2) : '-' }}</td>
                    <td class="text-right amount">{{ $displayCredit > 0 ? number_format($displayCredit, 2) : '-' }}</td>
                    <td class="text-right amount">{{ number_format($runningBalance, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr style="font-weight: bold; background-color: #f5f5f5;">
                <td colspan="3" class="text-right">Total / Closing Balance:</td>
                <td class="text-right amount">{{ number_format($sumDebit ?? 0, 2) }}</td>
                <td class="text-right amount">{{ number_format($sumCredit ?? 0, 2) }}</td>
                <td class="text-right amount">{{ number_format($balance ?? 0, 2) }}</td>
            </tr>
        </tfoot>
    </table>
</div>
@endif

@endsection
