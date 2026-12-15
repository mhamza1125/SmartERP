{{-- General issuances list (GeneralIssuanceController::index) --}}
@extends('index')
@section('content')
@php $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); @endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>General Issuance</h4>
            <div class="card-header-action">
              @can('create', App\Models\GeneralIssuance::class)<a href="{{ route('generalIssuance.add') }}" class="btn btn-primary">Add Issuance</a>@endcan
            </div>
          </div>
          <div class="card-body">
            <p class="text-muted small">
              Material issued for any purpose, without a PTC or product. The person and the order are optional.
              Whatever is not returned counts as used.
            </p>
            <div class="table-responsive">
              <table class="table table-striped table-hover" id="tableExport" style="width:100%;">
                <thead>
                  <tr>
                    <th>Sr.</th>
                    <th>Issuance No</th>
                    <th>Date</th>
                    <th>Issued To</th>
                    <th>Order</th>
                    <th class="text-right">Materials</th>
                    <th class="text-right">Issued</th>
                    <th class="text-right">Returned</th>
                    <th>Details</th>
                    <th>By</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  @foreach($issuances as $issuance)
                    <tr>
                      <td>{{ $loop->iteration }}</td>
                      <td>{{ $issuance->stock_no }}</td>
                      <td data-order="{{ $issuance->stock_date }}">{{ formatDate($issuance->stock_date) }}</td>
                      <td>{{ $issuance->issued_to ?? '-' }}</td>
                      <td>{{ $issuance->job_no ?? '-' }}</td>
                      <td class="text-right">{{ $issuance->line_count }}</td>
                      <td class="text-right">{{ $qty($issuance->issued) }}</td>
                      <td class="text-right">{{ (float) $issuance->returned > 0 ? $qty($issuance->returned) : '-' }}</td>
                      <td>{{ \Illuminate\Support\Str::limit($issuance->description, 50) }}</td>
                      <td>{{ $issuance->user_name ?? '-' }}</td>
                      <td class="text-nowrap">
                        @can('show', App\Models\GeneralIssuance::class)<a href="{{ route('generalIssuance.show', $issuance->stock_id) }}" class="btn btn-primary btn-sm">View</a>@endcan
                        @can('edit', App\Models\GeneralIssuance::class)<a href="{{ route('generalIssuance.edit', $issuance->stock_id) }}" class="btn btn-info btn-sm">Edit</a>@endcan
                        @can('delete', App\Models\GeneralIssuance::class)@include('deleteButton', ['url' => route('generalIssuance.destroy', $issuance->stock_id), 'check' => route('generalIssuance.deleteCheck', $issuance->stock_id), 'label' => 'General issuance '.$issuance->stock_no])@endcan
                      </td>
                    </tr>
                  @endforeach
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection
