{{--
  Add / edit modal of a company holiday (workHoliday.blade.php).
  Params: modalId, title, action, method (POST / PUT), editingId (null when adding), from, to, name.
--}}
<div class="modal fade" id="{{ $modalId }}" tabindex="-1" role="dialog" aria-labelledby="{{ $modalId }}Title" aria-hidden="true">
  <div class="modal-dialog" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="{{ $modalId }}Title">{{ $title }}</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <form action="{{ $action }}" method="POST" class="needs-validation" novalidate>
        @csrf
        @if($method !== 'POST') @method($method) @endif
        @if($editingId)<input type="hidden" name="editing_id" value="{{ $editingId }}">@endif
        <div class="modal-body">
          <div class="row">
            <div class="form-group col-md-6">
              <label>From Date <span class="text-danger">*</span></label>
              <input type="date" class="form-control js-holiday-from" name="date_from" value="{{ $from }}" required>
              <div class="invalid-feedback">Enter the first holiday date</div>
            </div>
            <div class="form-group col-md-6">
              <label>To Date <span class="text-danger">*</span></label>
              <input type="date" class="form-control js-holiday-to" name="date_to" value="{{ $to }}" required>
              <div class="invalid-feedback">Enter the last holiday date</div>
              <small class="form-text text-muted">Same as From for a one-day holiday. May be in the next month.</small>
            </div>
            <div class="form-group col-md-12">
              <label>Holiday <span class="text-danger">*</span></label>
              <input type="text" class="form-control" name="description" value="{{ $name }}" maxlength="255" required
                     placeholder="e.g. Eid ul Fitr, Independence Day, Annual closure">
              <div class="invalid-feedback">Enter the holiday name</div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
          <button class="btn btn-primary">Save</button>
        </div>
      </form>
    </div>
  </div>
</div>
