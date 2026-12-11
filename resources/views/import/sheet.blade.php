@extends('layouts.master')

@section('title') Import Orders @endsection

@section('content')
<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <h4 class="card-title">Import orders from a spreadsheet</h4>
                <p class="text-muted mb-3">One row is one delivery. Upload the file, look over the rows as they were read, then create the orders. Nothing is created until you press Create on the next page.</p>
                @if($alert!='')
                    <div class="alert alert-danger" role="alert" id="sheet-alert">{{ $alert }}</div>
                @endif
                <form method="post" action="{{ route('orders.import.check', $pharmacy_id) }}" enctype="multipart/form-data" id="sheet-form">
                    @csrf
                    <div class="row mb-3">
                        <label for="sheet" class="col-sm-3 col-form-label">Spreadsheet</label>
                        <div class="col-sm-9">
                            <input class="form-control" type="file" name="sheet" id="sheet" required accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv">
                            <small class="text-muted">An Excel workbook (.xlsx) or a CSV file, up to {{ $most }} rows and 5 MB. The first row names the columns.</small>
                        </div>
                    </div>
                    <div class="row mb-3">
                        <label for="delivery_time" class="col-sm-3 col-form-label">Delivery time</label>
                        <div class="col-sm-9">
                            <select class="form-select" name="delivery_time" id="delivery_time">
                                @foreach($delivery_times as $time)
                                    <option value="{{ $time->id }}">{{ $time->name }}</option>
                                @endforeach
                            </select>
                            <small class="text-muted">For rows whose "Delivery time" cell is empty.</small>
                        </div>
                    </div>
                    <div class="row mb-3">
                        <label for="delivery_method" class="col-sm-3 col-form-label">Delivery option</label>
                        <div class="col-sm-9">
                            <select class="form-select" name="delivery_method" id="delivery_method">
                                @foreach($delivery_methods as $method)
                                    <option value="{{ $method->id }}">{{ $method->name }}</option>
                                @endforeach
                            </select>
                            <small class="text-muted">For rows whose "Delivery option" cell is empty.</small>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary" id="sheet-send"><i class="mdi mdi-file-upload"></i> Check the file</button>
                    <a href="{{ route('orders.import.template', $pharmacy_id) }}" class="btn btn-outline-secondary ms-2" id="sheet-template"><i class="mdi mdi-download"></i> Download the template</a>
                    <a href="/orders/{{ $pharmacy_id }}" class="btn btn-link">Back to Orders</a>
                </form>
            </div>
        </div>
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">The columns</h5>
                <p class="mb-2">Your own file works as long as its first row uses these headings; the order of the columns does not matter, and other columns are ignored.</p>
                <p class="mb-1"><b>Needed:</b> First name and Last name (or one Customer name), Phone, Delivery address, RX numbers.</p>
                <p class="mb-2"><b>Optional:</b>
                    {{ collect($columns)->except(['first_name', 'last_name', 'full_name', 'phone', 'address', 'rx'])->map(fn ($column) => $column[0])->implode(', ') }}.</p>
                <ul class="mb-0">
                    <li>Several RX numbers go in one cell, separated by commas. Rows for the same customer, address and delivery time become one order.</li>
                    <li>A phone that is already one of your customers puts the order under that customer. Any other phone adds a new customer.</li>
                    <li>Every address is looked up on the map. A row with a problem is left out and listed with the reason, and the other rows are still made.</li>
                    <li>A prescription that is already on an open order of the same customer is not ordered again, so a corrected file can be uploaded a second time.</li>
                </ul>
            </div>
        </div>
    </div>
</div>
<script>
    document.getElementById('sheet-form').addEventListener('submit', function () {
        var button = document.getElementById('sheet-send');
        button.disabled = true;
        button.textContent = 'Checking the rows…';
    });
</script>
@endsection
