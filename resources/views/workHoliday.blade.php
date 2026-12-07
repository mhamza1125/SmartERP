@extends('index')
@section('content')
@php
  $monthName = fn ($month) => \Carbon\Carbon::createFromFormat('Y-m', $month)->format('M Y');
  // Which modal to open again after a validation error: the add form, or the holiday being edited
  $reopen = $errors->any() ? (old('editing_id') ? 'holidayModal' . old('editing_id') : 'holidayModalAdd') : null;
  $value = fn ($item, $field) => old('editing_id') == $item->work_holiday_id ? old($field, $item->$field) : $item->$field;
@endphp
<section class="section">
  <div class="section-body">
    <div class="row">
      <div class="col-12">
        <div class="card">
          <div class="card-header">
            <h4>Work Holidays</h4>
            <div class="card-header-action">
              @can('create', App\Models\Attendance::class)<button type="button" class="btn btn-primary" data-toggle="modal" data-target="#holidayModalAdd">Add Holiday</button>@endcan
            </div>
          </div>
          <div class="card-body">
            @if(session('warning'))
              <div class="alert alert-warning">{{ session('warning') }}</div>
            @endif
            @if($errors->any())
              <div class="alert alert-danger">
                <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
              </div>
            @endif
            <ul class="text-muted small pl-3">
              <li>Paid holidays for all employees: national / public holidays and extra days off given by the company.</li>
              <li>Nobody is marked absent on these dates, and the payroll pays them like normal working days.</li>
              <li>Each month's payroll counts only the holiday days in that month. Sundays are already off and are not counted again.</li>
              <li>A holiday can cross two months, e.g. 27 Dec to 5 Jan: December's payroll pays the December days, January's the January days.</li>
              <li>An already saved payroll keeps its old figures until it is saved again.</li>
            </ul>
            <div class="table-responsive">
              <table class="table table-striped table-hover" id="tableExport" style="width:100%;">
                <thead>
                  <tr>
                    <th>Sr.</th>
                    <th>Holiday</th>
                    <th>From Date</th>
                    <th>To Date</th>
                    <th class="text-right">Days</th>
                    <th>Paid Holidays per Payroll Month</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  @foreach($holidays as $item)
                    <tr>
                      <td>{{ $loop->iteration }}</td>
                      <td style="max-width:260px">{{ $item->description }}</td>
                      <td data-order="{{ $item->date_from }}">{{ formatDate($item->date_from) }}</td>
                      <td data-order="{{ $item->date_to }}">{{ formatDate($item->date_to) }}</td>
                      <td class="text-right" title="Calendar days; paid holidays leave out Sundays">{{ $item->days }}</td>
                      <td>
                        @foreach($item->months as $month => $paid)
                          <span class="d-inline-block mr-2 text-nowrap">{{ $monthName($month) }}: <strong>{{ $paid }}</strong>@if(in_array($month, $item->saved_months, true))
                            <small class="text-warning" title="This month's payroll is saved; open it and press Update Payroll to apply changes">(payroll saved)</small>@endif</span>
                        @endforeach
                      </td>
                      <td class="text-nowrap">
                        @can('edit', App\Models\Attendance::class)<button type="button" class="btn btn-primary btn-sm" data-toggle="modal" data-target="#holidayModal{{ $item->work_holiday_id }}">Edit</button>@endcan
                        @can('delete', App\Models\Attendance::class)@include('deleteButton', ['url' => route('holiday.destroy', $item->work_holiday_id), 'check' => route('holiday.deleteCheck', $item->work_holiday_id), 'label' => 'Holiday ' . $item->description])@endcan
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

@can('create', App\Models\Attendance::class)
  @include('workHolidayForm', [
    'modalId' => 'holidayModalAdd', 'title' => 'Add Holiday', 'action' => route('holiday.store'), 'method' => 'POST', 'editingId' => null,
    'from' => old('editing_id') ? '' : old('date_from'), 'to' => old('editing_id') ? '' : old('date_to'), 'name' => old('editing_id') ? '' : old('description'),
  ])
@endcan
@can('edit', App\Models\Attendance::class)
  @foreach($holidays as $item)
    @include('workHolidayForm', [
      'modalId' => 'holidayModal' . $item->work_holiday_id, 'title' => 'Edit Holiday', 'action' => route('holiday.update', $item->work_holiday_id),
      'method' => 'PUT', 'editingId' => $item->work_holiday_id,
      'from' => $value($item, 'date_from'), 'to' => $value($item, 'date_to'), 'name' => $value($item, 'description'),
    ])
  @endforeach
@endcan
@endsection

@push('scripts')
<script>
  (function () {
    // One-day holiday: To follows From until it is changed
    document.querySelectorAll('.js-holiday-from').forEach(function (from) {
      from.addEventListener('change', function () {
        var to = from.closest('form').querySelector('.js-holiday-to');
        if (to.value === '' || to.value < from.value) to.value = from.value;
      });
    });
    @if($reopen)
      $('#{{ $reopen }}').modal('show');
    @endif
  })();
</script>
@endpush
