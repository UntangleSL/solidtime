<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| HR app connection (Untangle fork)
|--------------------------------------------------------------------------
|
| Read-only source of people, weekly hours, holiday calendars and approved
| absences (Phase 10). The key comes from the environment so it never reaches
| git. A blank value counts as "not set": App\Profitability\Hr\HrConfig decides
| whether the connection is configured.
|
*/

return [
    // https address without a path, for example https://hr.example.com
    'url' => env('HR_API_URL'),

    'token' => env('HR_API_TOKEN'),

    // Seconds
    'connect_timeout' => 5,
    'timeout' => 20,
];
