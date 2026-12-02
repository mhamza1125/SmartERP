@extends('index')
@section('content')
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Issuance Group Info</h4>
            <div class="card-header-action">
              <div class="btn-group">
                <a class="btn btn-info" href="{{ route('igroup.print', $igroup['igroup_id']) }}" target="_blank">
                  <i class="fas fa-file-alt"></i> Print
                </a>
                <a href="{{ route('igroup') }}" class="btn btn-primary">Back</a>
                @can('edit', App\Models\Stock::class)<a href="{{ route('igroup.edit', $igroup['igroup_id']) }}" class="btn btn-primary">Edit</a>@endcan
              </div>
            </div>
          </div>
          <div class="card-body">
            <div class="row">
              <div class="col-md-12">
                <table class="table table-sm table-striped">
                  <thead>
                    <tr>
                      <th>Sr.</th>
                      <th>Article No</th>
                      <th>Material / Stage</th>
                      <th>Quantity</th>
                      <th>Available Stock</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr class="trow">
                      <th></th>
                      <th>Group No: &nbsp {{$igroup['igroup_no']}}</th>
                      {{-- <th>Order No: &nbsp {{$igroup['job_no']}}</th> --}}
                      <th></th>
                      <th></th>
                      <th></th>
                    </tr>
                    @if($igroupItem->count())
                      @foreach($igroupItem as $item)
                        <tr>
                          <td>{{$loop->index + 1}}</td>
                          <td>{{$item->article_no}} - Size {{$item->sname}}</td>
                          <td>{{($item->name)? $item->material_no." - ".$item->name:$item->stage}}</td>
                          <td>{{$item->quantity}} {{($item->uname)? $item->uname:$item->puname}}</td>
                          <td>
                            @php
                              if (isset($item->material_id)) {
                                $astock = $stock->where('material_id', $item->material_id)->first();
                              }else{
                                $astock = $pstock->where('product_type_id', $item->product_type_id)->where('stage_id', $item->stage_id)->first();
                              }
                            @endphp
                            @if (isset($item->material_id))
                              {{ number_format($astock->total_received + $astock->stockIn - $astock->stockOut - $astock->total_returned, 2) ?? 'N/A' }}
                            @else
                              {{ number_format($astock->stockIn - $astock->stockOut, 2) ?? 'N/A' }}
                            @endif
                          </td>
                        </tr>
                      @endforeach
                    @endif
                  </tbody>
                  <tfoot>
                    <tr>
                      <th>Sr.</th>
                      <th>Article No</th>
                      <th>Material / Stage</th>
                      <th>Quantity</th>
                      <th>Available Stock</th>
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