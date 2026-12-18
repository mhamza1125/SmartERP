@extends('index')
@section('content')
@include('journalVoucherForm', ['title' => 'Add Journal Voucher', 'action' => route('journalVoucher.store')])
@endsection
