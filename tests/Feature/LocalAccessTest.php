<?php

test('the tool answers local requests to the herd domain', function () {
    $this->get('/inventory')->assertOk();
});

test('requests that came through a proxy or tunnel are refused', function () {
    $this->withHeader('X-Forwarded-For', '203.0.113.9')->get('/')->assertForbidden();
});

test('requests from another machine are refused', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.20'])->get('/')->assertForbidden();
});

test('requests to another hostname are refused', function () {
    $this->get('http://tunnel.example.com/')->assertForbidden();
});
