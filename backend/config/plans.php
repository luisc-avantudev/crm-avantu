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
| Prices are placeholders until the commercial terms are set: change them
| here (or per tenant, on its subscription) without touching code.
|
*/

return [

    'default' => env('TENANCY_DEFAULT_PLAN', 'starter'),

    // Optional modules. The CRM base and the platform are always on.
    'modules' => ['b2c', 'b2b', 'analytics'],

    'plans' => [
        'starter' => [
            'label' => 'Starter',
            'modules' => [],
            // Subscription price per billing cycle, in billing.currency (config/billing.php).
            'prices' => ['monthly' => 190000, 'yearly' => 1900000],
            'limits' => ['users' => 5, 'api_requests_per_minute' => 120],
        ],
        'growth' => [
            'label' => 'Growth',
            'modules' => ['b2c', 'analytics'],
            'prices' => ['monthly' => 490000, 'yearly' => 4900000],
            'limits' => ['users' => 25, 'api_requests_per_minute' => 300],
        ],
        'enterprise' => [
            'label' => 'Enterprise',
            'modules' => ['b2c', 'b2b', 'analytics'],
            'prices' => ['monthly' => 1290000, 'yearly' => 12900000],
            'limits' => ['users' => null, 'api_requests_per_minute' => 1200],
        ],
    ],

];
