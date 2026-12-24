<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('nvr:sync-cameras')->everyMinute()->withoutOverlapping()->runInBackground();
