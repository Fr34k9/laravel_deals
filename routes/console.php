<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('crawl:start --source=schedule')->everyFifteenMinutes()->withoutOverlapping();

Schedule::command('model:prune')->daily();
