{{-- Material coming back from a general issuance (GeneralIssuanceController::createReturn) --}}
@extends('index')
@section('content')
@php $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); @endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Receive Back: {{ $issuance->stock_no }}</h4>
            <div class="card-header-action">
              <a href="{{ route('generalIssuance.show', $issuance->stock_id) }}" class="btn btn-primary">Back</a>
            </div>
          </div>
          <div class="card-body">
            <p class="text-muted small">
              Issued to {{ $issuance->issued_to ?? 'nobody in particular' }}{{ $issuance->job_no ? ', order '.$issuance->job_no : '' }}.
              Enter only what came back; the returned material goes back into stock. Leave the rest at 0.
            </p>
            <form action="{{ route('generalIssuance.return.store', $issuance->stock_id) }}" method="POST">
              @csrf
              <div class="row">
                <div class="col-md-3">
                  <div class="form-group">
                    <label>Date</label>
                    <input type="date" class="form-control" name="stock_date" required value="{{ old('stock_date', date('Y-m-d')) }}">
                  </div>
                </div>
                <div class="col-md">
                  <div class="form-group">
                    <label>Details <small class="text-muted">(optional)</small></label>
                    <input type="text" class="form-control" name="description" maxlength="2000" value="{{ old('description') }}">
                  </div>
                </div>
              </div>
              <div class="table-responsive">
                <table class="table table-sm">
                  <thead>
                    <tr>
                      <th>Material</th>
                      <th class="text-right">Issued</th>
                      <th class="text-right">Already Returned</th>
                      <th class="text-right">Still Out</th>
                      <th class="text-right" style="width: 180px">Returned Now</th>
                    </tr>
                  </thead>
                  <tbody>
                    @foreach($lines as $line)
                      <tr>
                        <td>{{ $line->material_no }} - {{ $line->name }} {{ $line->unit ? '('.$line->unit.')' : '' }}</td>
                        <td class="text-right">{{ $qty($line->issued) }}</td>
                        <td class="text-right">{{ $line->returned > 0 ? $qty($line->returned) : '-' }}</td>
                        <td class="text-right">{{ $qty($line->used) }}</td>
                        <td>
                          <input type="number" class="form-control form-control-sm text-right" name="quantities[{{ $line->material_id }}]"
                            min="0" max="{{ $line->used }}" step="0.01" value="{{ old('quantities.'.$line->material_id, 0) }}" @disabled($line->used <= 0)>
                        </td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
              <div class="text-right">
                <button class="btn btn-primary" type="submit">Save Return</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
@endsection
