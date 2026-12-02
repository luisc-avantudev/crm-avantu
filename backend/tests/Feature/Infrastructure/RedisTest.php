<?php

use Illuminate\Support\Facades\Redis;

it('connects to redis', function () {
    expect(Redis::connection()->ping())->toBeTruthy();
});
