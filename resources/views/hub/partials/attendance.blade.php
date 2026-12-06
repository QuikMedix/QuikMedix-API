{{-- A day's driver check-ins. $sessions, $manager. --}}
                                    <div class="table-responsive">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Driver</th>
                                                    <th>Hub</th>
                                                    <th>Route</th>
                                                    <th>Checked in</th>
                                                    <th>License</th>
                                                    <th>Started</th>
                                                    <th>Returned</th>
                                                    <th>Checked out</th>
                                                    <th>Hours</th>
                                                    <th>Status</th>
                                                    <th class="text-right">By hand</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($sessions as $session)
                                                <tr data-session="{{ $session->id }}">
                                                    <td>@if(Auth::user()->hasRole('hub')){{ $session->driver }}@else<a href="/routes-list/driver/{{ $session->driver_id }}">{{ $session->driver }}</a>@endif <span class="text-muted">#{{ $session->driver_id }}</span></td>
                                                    <td>{{ $session->hub }}</td>
                                                    <td>{{ $session->route }}@if($session->bin) <span class="text-muted">bin {{ $session->bin }}</span>@endif</td>
                                                    <td>{{ \Illuminate\Support\Carbon::parse($session->checked_in_at)->format('g:i A') }}@if($session->check_in_by)<br><small class="text-muted">by {{ $session->checked_in_by_name }}: {{ $session->check_in_note }}</small>@elseif($session->check_in_distance_feet !== null)<br><small class="text-muted">{{ $session->check_in_distance_feet }} ft from the hub</small>@endif</td>
                                                    <td>@if($session->licensed)<span class="badge badge-success">OK</span>@elseif($session->license_result)<span class="badge badge-danger">Not verified</span>@else<span class="badge badge-secondary">Not scanned</span>@endif<br><small class="text-muted">{{ $session->license_line }}@if($session->license_note) {{ $session->license_note }}@endif</small></td>
                                                    <td>{{ $session->started_at ? \Illuminate\Support\Carbon::parse($session->started_at)->format('g:i A') : '' }}@if($session->load_accepted_by)<br><small class="text-muted">Left with a package not scanned: {{ $session->load_note }}</small>@endif</td>
                                                    <td>{{ $session->returned_at ? \Illuminate\Support\Carbon::parse($session->returned_at)->format('g:i A') : '' }}</td>
                                                    <td>{{ $session->checked_out_at ? \Illuminate\Support\Carbon::parse($session->checked_out_at)->format('g:i A') : '' }}@if($session->checked_out_by_name)<br><small class="text-muted">by {{ $session->checked_out_by_name }}</small>@endif</td>
                                                    <td>{{ $session->hours }}</td>
                                                    <td><span class="badge badge-{{ ['checked_out' => 'success', 'on_route' => 'primary', 'pending' => 'danger', 'returned' => 'warning'][$session->standing['key']] ?? 'info' }}" data-attendance-status>{{ $session->standing['label'] }}</span></td>
                                                    <td class="text-right" style="min-width: 260px;">
                                                        @if($session->checked_out_at === null)
                                                        @if($manager && ! $session->licensed)
                                                        <form method="POST" action="/hub/attendance/{{ $session->id }}/license" class="form-inline justify-content-end mb-1">
                                                            @csrf
                                                            <input type="text" name="note" class="form-control form-control-sm mr-1" placeholder="Why the license is accepted" required minlength="5" maxlength="400">
                                                            <button type="submit" class="btn btn-outline-secondary btn-sm waves-effect">Accept license</button>
                                                        </form>
                                                        @endif
                                                        @if($manager && $session->started_at === null && ! $session->load_accepted_by)
                                                        <form method="POST" action="/hub/attendance/{{ $session->id }}/load" class="form-inline justify-content-end mb-1">
                                                            @csrf
                                                            <input type="text" name="note" class="form-control form-control-sm mr-1" placeholder="Why it may leave short" required minlength="5" maxlength="400">
                                                            <button type="submit" class="btn btn-outline-secondary btn-sm waves-effect">Allow start</button>
                                                        </form>
                                                        @endif
                                                        <form method="POST" action="/hub/attendance/{{ $session->id }}/check-out" class="d-inline">
                                                            @csrf
                                                            <button type="submit" class="btn btn-primary btn-sm waves-effect">Check out</button>
                                                        </form>
                                                        @elseif($session->standing['key'] === 'pending')
                                                        <a href="/hub/checkout/{{ $session->driver_id }}" class="btn btn-outline-danger btn-sm waves-effect">Settle the difference</a>
                                                        @endif
                                                    </td>
                                                </tr>
                                                @empty
                                                <tr>
                                                    <td colspan="11" class="text-center text-muted">No driver checked in on this day.</td>
                                                </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
