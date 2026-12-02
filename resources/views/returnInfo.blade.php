@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Return Info</h4>
            <div class="card-header-action">
              <div class="btn-group">
                <a class="btn btn-info" href="{{ route('return.print', $return['return_id']) }}" target="_blank">
                  <i class="fas fa-file-alt"></i> Print
                </a>
                <a href="{{ route('return') }}" class="btn btn-primary">Back</a>
                @can('edit', App\Models\Returns::class)<a href="{{ route('return.edit', $return['return_id']) }}" class="btn btn-primary">Edit</a>@endcan
@can('delete', App\Models\Returns::class)@include('deleteButton', ['url' => route('return.destroy', $return['return_id']), 'check' => route('return.deleteCheck', $return['return_id']), 'label' => 'Purchase return '.$return['return_no'], 'class' => 'btn btn-danger'])@endcan
              </div>
            </div>
          </div>
          <div class="card-body">
            <div class="row">
              <div class="col-md-7">
                <table class="table table-sm">
                  <tbody>
                    <tr><td><b>Return No:</b> {{$return['return_no']}}</td></tr>
                    <tr><td><b>Receive No:</b> {{$return['receive_no']}}</td></tr>
                    <tr><td><b>Vendor Name:</b> {{$return['fname']}}</td></tr>
                    <tr><td><b>Phone:</b> {{$return['phone1']}}</td></tr>
                    <tr><td><b>Address:</b> {{$return['address']}}</td></tr>
                    @if($return['desc'])<tr><td><b>Detail:</b></td></tr>
                    <tr><td>@php echo $return['desc'] @endphp</td></tr>@endif
                  </tbody>
                </table>
              </div>
              <div class="col-md-5">
                <table class="table table-sm">
                  <tbody>
                    <tr><td><b>P.O.#:</b> {{$return['purchase_no']}}</td></tr>
                    <tr><td><b>Job.#:</b> {{($return['job_no'])? $return['job_no']:'Default Purchase'}}</td></tr>
                    <tr><td><b>Received Date:</b> {{\Carbon\Carbon::parse($return['receive_date'])->format('d-m-Y')}}</td></tr>
                    <tr><td><b>Returned Date:</b> {{\Carbon\Carbon::parse($return['return_date'])->format('d-m-Y')}}</td></tr>
                    {{-- <tr><td><b>Date:</b> {{$return['purchase_date']}}</td></tr>
                    <tr><td><b>Required Date:</b> {{$return['require_date']}}</td></tr> --}}
                  </tbody>
                </table>
              </div>
            </div>
            <div class="row">
              <div class="col-md-12">
                <table class="table table-sm table-striped">
                  <thead>
                    <tr>
                      <th class="text-center">Sr.</th>
                      @if($return['purchase_type'] == 'material')
                        <th class="text-center">Material No</th>
                        <th>Material Name</th>
                        <th class="text-center">Unit</th>
                      @else
                        <th class="text-center">Article No</th>
                        <th>Product Name</th>
                        <th class="text-center">Size</th>
                        <th class="text-center">Returned From</th>
                      @endif
                      <th class="text-center">Return Qty</th>
                      <th class="text-center">Remarks</th>
                    </tr>
                  </thead>
                  <tbody>
                    @if($returnMaterial->count())
                      @php $loopIndex = 1; @endphp
                      @foreach($returnMaterial as $item)
                        @if($item->quantity)
                        <tr>
                          <td class="text-center">{{$loopIndex++}}</td>
                          @if($return['purchase_type'] == 'material')
                            <td class="text-center">{{ $item->material_no ?? '' }}</td>
                            <td>{{ $item->name ?? '' }}</td>
                          @else
                            <td class="text-center">{{ $item->article_no ?? '' }}</td>
                            <td>{{ $item->name ?? '' }}</td>
                          @endif
                          <td class="text-center">{{$item->hname}}</td>
                          @if($return['purchase_type'] != 'material')
                            <td class="text-center">{{ $item->from_stage_name ?? $item->sname }}</td>
                          @endif
                          <td class="text-center">{{ number_format((float) ($item->quantity ?? 0), 2) }}</td>
                          <td>{{$item->remarks}}</td>
                        </tr>
                        @endif
                      @endforeach
                    @endif
                  </tbody>
                  <tfoot>
                    <tr>
                      <th class="text-center">Sr.</th>
                      @if($return['purchase_type'] == 'material')
                        <th class="text-center">Material No</th>
                        <th>Material Name</th>
                        <th class="text-center">Unit</th>
                      @else
                        <th class="text-center">Article No</th>
                        <th>Product Name</th>
                        <th class="text-center">Size</th>
                        <th class="text-center">Returned From</th>
                      @endif
                      <th class="text-center">Return Qty</th>
                      <th class="text-center">Remarks</th>
                    </tr>
                  </tfoot>
                </table>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection