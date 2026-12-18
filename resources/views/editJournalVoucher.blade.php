@extends('index')
@section('content')
@include('journalVoucherForm', ['title' => 'Edit Journal Voucher ' . $voucher->jv_no, 'action' => route('journalVoucher.update', $voucher->journal_voucher_id)])
@endsection
