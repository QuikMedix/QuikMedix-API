<?php

namespace Tests\Feature\Support;

use App\Support\Notifications;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

/**
 * A web notice is saved for the bell and pushed through Pusher Beams. When the push service
 * fails, the action that sent the notice goes on.
 */
class WebPushFailureTest extends TestCase
{
    public function test_a_failing_push_service_is_reported_and_does_not_stop_the_action(): void
    {
        Exceptions::fake();
        config(['services.beams.instance_id' => 'instance', 'services.beams.secret_key' => 'secret']);

        // The client refuses an empty list of users before it asks the service: a failure without the network.
        Notifications::send_push_web([], 'QuikMedix', 'New order', '/orders/1');

        Exceptions::assertReportedCount(1);
    }
}
