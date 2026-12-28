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
    // `mascotas` (pets: the Mascota object's filters, variables and columns
    // in Comunicaciones) is in no plan: the Retail mascotas pack turns it on
    // per tenant, and the superadmin can turn it on or off in Empresas.
    // `loyalty` (points per customer, docs/puntos.md) is in no plan either: the
    // superadmin turns it on in Empresas.
    'modules' => ['b2c', 'b2b', 'analytics', 'mascotas', 'loyalty'],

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
