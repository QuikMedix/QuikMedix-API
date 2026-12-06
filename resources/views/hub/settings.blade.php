@extends('layouts.master')

@section('title') {{ $title }} @endsection

@section('content')
                    <div class="row">
                        <div class="col-xl-12">
                            @include('hub.partials.tabs', ['base' => '/hub/settings', 'tabs' => ['locations' => 'Hub Locations', 'shelves' => 'Shelves & Storage', 'bins' => 'Bin Configuration', 'employees' => 'Hub Employees', 'operations' => 'Operational Settings']])
                            <div class="card">
                                <div class="card-body">
                                    <x-flash-messages />
                                    @foreach($errors->all() as $error)
                                    <div class="alert alert-danger" role="alert">{{ $error }}</div>
                                    @endforeach
                                    @unless($ready)
                                    <div class="alert alert-warning" role="alert">Shelves, bins and settings cannot be saved yet: the database migration has not run. The hub works as before until it has.</div>
                                    @endunless

                                    @if($tab === 'locations')
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h4 class="card-title mb-0">Hub locations</h4>
                                        @if(Auth::user()->hasRole('superadmin'))<a href="/offices" class="btn btn-dark waves-effect">Add or change a hub</a>@endif
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Hub</th><th>Address</th><th>Phone</th><th>Position</th></tr></thead>
                                            <tbody>
                                                @forelse($hubs as $hub)
                                                <tr><td><strong>{{ $hub->name }}</strong></td><td>{{ $hub->address }}</td><td>{{ $hub->phone }}</td><td>{{ $hub->location ?: 'Not set: check-in cannot measure the distance' }}</td></tr>
                                                @empty
                                                <tr><td colspan="4" class="text-center text-muted">No hub yet.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif

                                    @if($tab === 'shelves')
                                    <h4 class="card-title">Shelves and storage</h4>
                                    <p class="text-muted">Where bins stand, where refrigerated packages wait, and where a package with a problem is put. The sorting page tells staff the place in large letters.</p>
                                    <form method="POST" action="/hub/settings/shelves" class="form-inline mb-3">
                                        @csrf
                                        <select name="hub_office_id" class="form-control mr-2 mb-2" required aria-label="Hub">@foreach($hubs as $hub)<option value="{{ $hub->id }}">{{ $hub->name }}</option>@endforeach</select>
                                        <input type="text" name="name" class="form-control mr-2 mb-2" placeholder="Name, such as Shelf A or Fridge 1" required maxlength="60" aria-label="Name">
                                        <select name="kind" class="form-control mr-2 mb-2" aria-label="Used for">@foreach(\App\Support\HubSetup::KINDS as $kind => $label)<option value="{{ $kind }}">{{ $label }}</option>@endforeach</select>
                                        <button type="submit" class="btn btn-danger waves-effect mb-2" @unless($ready) disabled @endunless>Add</button>
                                    </form>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Name</th><th>Hub</th><th>Used for</th><th>Bins on it</th><th class="text-right">Action</th></tr></thead>
                                            <tbody>
                                                @forelse($shelves as $shelf)
                                                <tr>
                                                    <td><strong>{{ $shelf->name }}</strong></td><td>{{ $shelf->hub }}</td><td>{{ \App\Support\HubSetup::KINDS[$shelf->kind] ?? $shelf->kind }}</td><td>{{ $shelf->bins }}</td>
                                                    <td class="text-right">@if($shelf->bins === 0)<form method="POST" action="/hub/settings/shelves/{{ $shelf->id }}/remove" class="d-inline">@csrf<button type="submit" class="btn btn-outline-dark btn-sm waves-effect">Remove</button></form>@endif</td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="5" class="text-center text-muted">No shelf or storage place is set up.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif

                                    @if($tab === 'bins')
                                    <h4 class="card-title">Bin configuration</h4>
                                    <p class="text-muted">The bins of each hub and the shelf each stands on. A new route takes the first bin that is free. Until bins are set up here, bins are named A01, A02 and so on as routes are made.</p>
                                    <form method="POST" action="/hub/settings/bins" class="form-inline mb-3">
                                        @csrf
                                        <select name="hub_office_id" class="form-control mr-2 mb-2" required aria-label="Hub">@foreach($hubs as $hub)<option value="{{ $hub->id }}">{{ $hub->name }}</option>@endforeach</select>
                                        <input type="text" name="codes" class="form-control mr-2 mb-2" placeholder="A01 or A01-A20" required maxlength="40" aria-label="Bin or run of bins">
                                        <select name="shelf_id" class="form-control mr-2 mb-2" aria-label="Shelf"><option value="">No shelf</option>@foreach($shelves->where('kind', 'regular') as $shelf)<option value="{{ $shelf->id }}">{{ $shelf->name }} ({{ $shelf->hub }})</option>@endforeach</select>
                                        <button type="submit" class="btn btn-danger waves-effect mb-2" @unless($ready) disabled @endunless>Add bins</button>
                                    </form>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Bin</th><th>Hub</th><th>Bin code</th><th>Status</th><th>Shelf and use</th></tr></thead>
                                            <tbody>
                                                @forelse($bins as $bin)
                                                <tr>
                                                    <td class="hub-bin">{{ $bin->code }}</td>
                                                    <td>{{ $bin->hub }}</td>
                                                    <td><img src="data:image/png;base64,{{ DNS2D::getBarcodePNG('BIN-'.$bin->code, 'QRCODE', 4, 4, [0, 0, 0], [255, 255, 255]) }}" alt="BIN-{{ $bin->code }}" width="56" height="56"></td>
                                                    <td>@if(! $bin->active)<span class="badge badge-secondary">Out of use</span>@elseif($bin->route)<span class="badge badge-danger">Occupied by {{ $bin->route->code }}</span>@else<span class="badge badge-success">Available</span>@endif</td>
                                                    <td>
                                                        @if($bin->id)
                                                        <form method="POST" action="/hub/settings/bins/{{ $bin->id }}" class="form-inline">
                                                            @csrf
                                                            <select name="shelf_id" class="form-control form-control-sm mr-2" aria-label="Shelf of bin {{ $bin->code }}"><option value="">No shelf</option>@foreach($shelves->where('kind', 'regular')->where('hub_office_id', $bin->hub_office_id) as $shelf)<option value="{{ $shelf->id }}" @selected($bin->shelf_id == $shelf->id)>{{ $shelf->name }}</option>@endforeach</select>
                                                            <select name="active" class="form-control form-control-sm mr-2" aria-label="Use of bin {{ $bin->code }}"><option value="1" @selected($bin->active)>In use</option><option value="0" @selected(! $bin->active)>Out of use</option></select>
                                                            <button type="submit" class="btn btn-outline-dark btn-sm waves-effect">Save</button>
                                                        </form>
                                                        @else
                                                        <span class="text-muted">Named when its route was made. Add it above to give it a shelf.</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr><td colspan="5" class="text-center text-muted">No bins are set up.</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif

                                    @if($tab === 'employees')
                                    <h4 class="card-title">Hub employees</h4>
                                    <p class="text-muted">Everyone whose account can use the hub pages. Managers (superadmin, admin, dispatch admin) can also settle a check-out with a difference, accept a license or a short load, and change these settings. Accounts are added and changed under Settings.</p>
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Manager</th><th>Account</th></tr></thead>
                                            <tbody>
                                                @foreach($employees as $employee)
                                                <tr>
                                                    <td>{{ trim($employee->name.' '.$employee->last_name) }}</td><td>{{ $employee->email }}</td>
                                                    <td>{{ ['superadmin' => 'Superadmin', 'admin' => 'Admin', 'dispadmin' => 'Dispatch admin', 'logist' => 'Dispatcher'][$employee->role] ?? $employee->role }}</td>
                                                    <td>{{ $employee->role === 'logist' ? 'No' : 'Yes' }}</td>
                                                    <td>@if($employee->isactive && ! $employee->isblocked)<span class="badge badge-success">Active</span>@else<span class="badge badge-secondary">Off</span>@endif</td>
                                                </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @endif

                                    @if($tab === 'operations')
                                    <h4 class="card-title">Operational settings</h4>
                                    <p class="text-muted">These apply to every hub and every driver from the moment they are saved.</p>
                                    <form method="POST" action="/hub/settings/operations" style="max-width: 720px;">
                                        @csrf
                                        @foreach($settings as $key => $setting)
                                        <div class="form-group">
                                            <label for="setting-{{ $key }}" class="font-weight-bold">{{ $setting['label'] }}</label>
                                            @if($setting['type'] === 'bool')
                                            <select name="{{ $key }}" id="setting-{{ $key }}" class="form-control"><option value="1" @selected($setting['value'])>Yes</option><option value="0" @selected(! $setting['value'])>No: routes start without the hub steps</option></select>
                                            @else
                                            <input type="number" name="{{ $key }}" id="setting-{{ $key }}" class="form-control" value="{{ old($key, $setting['value']) }}" min="{{ $setting['min'] }}" max="{{ $setting['max'] }}" required>
                                            @endif
                                            <small class="text-muted">{{ $setting['saved'] ? 'Saved here.' : 'Not changed here: this is the value the server was installed with.' }}</small>
                                        </div>
                                        @endforeach
                                        <button type="submit" class="btn btn-danger waves-effect" @unless($ready) disabled @endunless>Save settings</button>
                                    </form>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
@endsection
