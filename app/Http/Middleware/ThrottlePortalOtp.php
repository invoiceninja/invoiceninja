<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * A separate priority allows these IP limits to run before sessions and tenant lookup.
 */
class ThrottlePortalOtp extends ThrottleRequests
{
}
