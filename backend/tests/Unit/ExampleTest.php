<?php

/*
| Phase 0 smoke test for the Unit suite (no Laravel boot, pure PHP).
*/

it('runs on PHP 8.3 or newer', function () {
    expect(version_compare(PHP_VERSION, '8.3.0', '>='))->toBeTrue();
});
