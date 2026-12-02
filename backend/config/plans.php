<?php

/*
|--------------------------------------------------------------------------
| Subscription plans
|--------------------------------------------------------------------------
|
| Each plan turns modules on (read through Laravel Pennant, scoped to the
| tenant) and sets usage limits. A tenant can override both: the
| `features` and `limits` columns of `tenants` win over its plan.
| A null limit means unlimited.
|
*/

return [

    'default' => env('TENANCY_DEFAULT_PLAN', 'starter'),

    // Optional modules. The CRM base and the platform are always on.
    'modules' => ['b2c', 'b2b', 'analytics'],

    'plans' => [
        'starter' => [
            'modules' => [],
            'limits' => ['users' => 5, 'api_requests_per_minute' => 120],
        ],
        'growth' => [
            'modules' => ['b2c', 'analytics'],
            'limits' => ['users' => 25, 'api_requests_per_minute' => 300],
        ],
        'enterprise' => [
            'modules' => ['b2c', 'b2b', 'analytics'],
            'limits' => ['users' => null, 'api_requests_per_minute' => 1200],
        ],
    ],

];
