<?php

it('answers the health check endpoint', function () {
    $this->get('/up')->assertOk();
});

it('answers the API root with JSON', function () {
    $this->getJson('/')->assertOk()->assertJson(['status' => 'ok']);
});
