<?php

use Tests\Concerns\RefreshDatabaseAsOwner;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test case
|--------------------------------------------------------------------------
|
| Feature tests run against PostgreSQL (database crm_test). Migrations run
| as crm_owner and the tests themselves as crm_app, like production.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabaseAsOwner::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');
