{{-- What happened to the order because of the customer's requests: the same rows for the pharmacy, dispatch and the super admin. --}}
@if(count($timeline) > 0)
<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <h1>Delivery changes</h1>
                {{-- The order page gives every table cell half the width; these three columns take their own. --}}
                <style>#order-timeline { min-width: 560px; } #order-timeline th, #order-timeline td { width: auto; }</style>
                <div class="table-responsive">
                    <table class="table table-striped" id="order-timeline">
                        <thead><tr><th style="width: 18%;">Date/time</th><th style="width: 22%;">Who</th><th style="width: 60%;">What</th></tr></thead>
                        <tbody>
                        @foreach($timeline as $event)
                            <tr>
                                <td>{{ date('m/d/Y g:i A', strtotime($event->created_at)) }}</td>
                                <td>{{ $event->actor_name }}@if($event->actor_role && $event->actor_role !== 'system') <span class="text-muted">({{ $event->actor_role }})</span>@endif</td>
                                <td>{{ $event->text }}
                                    @if(! empty($event->file))
                                        <a href="{{ $event->file }}" target="_blank" rel="noopener" class="ms-1">{{ str_contains($event->file, '/signature/') ? 'Signature' : 'Photo' }}</a>
                                    @endif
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
@endif
