{{-- One general issuance with its returns (GeneralIssuanceController::show) --}}
@extends('index')
@section('content')
@php $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); @endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>General Issuance {{ $issuance->stock_no }}</h4>
            <div class="card-header-action">
              <a href="{{ route('generalIssuance') }}" class="btn btn-primary">Back</a>
              <a href="{{ route('print.generalIssuance', $issuance->stock_id) }}" target="_blank" class="btn btn-secondary">Print</a>
              @if($lines->sum('used') > 0)
                @can('create', App\Models\GeneralIssuance::class)<a href="{{ route('generalIssuance.return.add', $issuance->stock_id) }}" class="btn btn-success">Receive Back</a>@endcan
              @endif
              @can('edit', App\Models\GeneralIssuance::class)<a href="{{ route('generalIssuance.edit', $issuance->stock_id) }}" class="btn btn-info">Edit</a>@endcan
              @can('delete', App\Models\GeneralIssuance::class)@include('deleteButton', ['url' => route('generalIssuance.destroy', $issuance->stock_id), 'check' => route('generalIssuance.deleteCheck', $issuance->stock_id), 'label' => 'General issuance '.$issuance->stock_no, 'class' => 'btn btn-danger'])@endcan
            </div>
          </div>
          <div class="card-body">
            <table class="table">
              <tbody>
                <tr>
                  <td><b>Issuance No:</b> {{ $issuance->stock_no }}</td>
                  <td><b>Date:</b> {{ formatDate($issuance->stock_date) }}</td>
                  <td><b>Issued To:</b> {{ $issuance->issued_to ?? '-' }}</td>
                </tr>
                <tr>
                  <td><b>Order:</b> {{ $issuance->job_no ?? '-' }}</td>
                  <td><b>Entered By:</b> {{ $issuance->user_name ?? '-' }}</td>
                  <td><b>Entered On:</b> {{ formatDateTime($issuance->created_at) }}</td>
                </tr>
                <tr>
                  <td colspan="3"><b>Details:</b> {{ $issuance->description ?: '-' }}</td>
                </tr>
              </tbody>
            </table>

            <h6>Materials</h6>
            <div class="table-responsive">
              <table class="table table-sm table-striped">
                <thead>
                  <tr>
                    <th>Sr.</th>
                    <th>Material</th>
                    <th class="text-right">Issued</th>
                    <th class="text-right">Returned</th>
                    <th class="text-right">Used / Not Returned</th>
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

            <h6 class="mt-4">Returns</h6>
            @forelse($returns as $return)
              <div class="border rounded p-2 mb-2">
                <div class="d-flex justify-content-between align-items-center">
                  <div>
                    <b>{{ $return->stock_no }}</b> &middot; {{ formatDate($return->stock_date) }} &middot; by {{ $return->user_name ?? '-' }}
                    @if($return->description)<span class="text-muted"> &middot; {{ $return->description }}</span>@endif
                  </div>
                  @can('delete', App\Models\GeneralIssuance::class)@include('deleteButton', ['url' => route('generalIssuance.return.destroy', $return->stock_id), 'check' => route('generalIssuance.return.deleteCheck', $return->stock_id), 'label' => 'Return '.$return->stock_no])@endcan
                </div>
                <ul class="mb-0 mt-1">
                  @foreach($return->lines as $line)
                    <li>{{ $line->material_no }} - {{ $line->name }}: {{ $qty($line->quantity) }} {{ $line->unit }}</li>
                  @endforeach
                </ul>
              </div>
            @empty
              <p class="text-muted">Nothing has come back yet.</p>
            @endforelse
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection
