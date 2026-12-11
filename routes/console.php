<?php

use Illuminate\Support\Facades\Schedule;

// Проход раз в минуту. Работает при `php artisan schedule:work`; команда `wb:start`
// делает то же самое сама, а блокировка в сервисе не даёт им наложиться.
Schedule::command('wb:sync --by=schedule')->everyMinute()->withoutOverlapping(5);
