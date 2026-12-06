<?php

declare(strict_types=1);

use Depfloy\Queue\Protocol;

// Merged by the service provider; publishing is not needed. Kept as config so that
// `php artisan config:cache` still carries values that only exist in `.env`.
return [
    'socket' => env(Protocol::SOCKET_ENV),
    'watch' => env(Protocol::WATCH_ENV),
];
