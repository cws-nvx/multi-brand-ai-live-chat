<?php

return [

    /*
    | One-click demo login (decision P1-05).
    |
    | Works ONLY when BOTH are true:
    |   - APP_ENV is "local" (checked on every request), and
    |   - DEMO_LOGIN is not "false".
    | In any other environment the demo endpoints answer 404, as if they did
    | not exist. Tests prove this.
    */
    'login_enabled' => (bool) env('DEMO_LOGIN', true),

];
