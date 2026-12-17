<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Kirim ulang kabar settlement KM yang sudah direkon (yang gagal saat rekon selesai).
Schedule::command('km:kirim-kabar-rekon')->everyFiveMinutes()->withoutOverlapping();
