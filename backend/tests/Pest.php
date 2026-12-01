<?php

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test setup shared by every Feature test
|--------------------------------------------------------------------------
|
| Feature tests boot the whole Laravel app. Before each one we block every
| outgoing HTTP request that a test has not explicitly faked. That makes it
| impossible for a test to reach the real DeepSeek or Pusher APIs (no surprise
| spending, no flaky network). A test that needs an API response must fake it
| with Http::fake([...]).
|
*/

pest()->extend(TestCase::class)
    ->beforeEach(function () {
        Http::preventStrayRequests();
    })
    ->in('Feature');
