<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$weeklyKsiazkiSeed = hexdec(substr(hash('sha256', 'books:fetch-ksiazki:'.now()->format('o-W')), 0, 8));
$weeklyKsiazkiMinuteOfDay = $weeklyKsiazkiSeed % 1440;
$weeklyKsiazkiTime = sprintf(
    '%02d:%02d',
    intdiv($weeklyKsiazkiMinuteOfDay, 60),
    $weeklyKsiazkiMinuteOfDay % 60,
);

Schedule::command('books:fetch-rss')->hourly()->withoutOverlapping();
Schedule::command('books:fetch-ksiazki')->weeklyOn(0, $weeklyKsiazkiTime)->withoutOverlapping();
