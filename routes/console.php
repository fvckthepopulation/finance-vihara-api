<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Kirim ulang kabar settlement KM yang sudah direkon (yang gagal saat rekon selesai).
Schedule::command('km:kirim-kabar-rekon')->everyMinute()->withoutOverlapping();

// Kabar WhatsApp saat Finance KM sudah mentransfer & settle. Tidak berbuat apa-apa selama
// WA_DONASI_ENABLED mati; jeda antar pesan & jam malam diatur di KabarTransferKm.
Schedule::command('wa:kabar-transfer')->everyMinute()->withoutOverlapping();
