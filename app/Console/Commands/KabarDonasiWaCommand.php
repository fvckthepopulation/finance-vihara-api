<?php

namespace App\Console\Commands;

use App\Services\KabarDonasiMasuk;
use Illuminate\Console\Command;

class KabarDonasiWaCommand extends Command
{
    protected $signature = 'wa:kabar-donasi';

    protected $description = 'Kabari admin lewat WhatsApp bila ada donasi KM yang sudah dibayar';

    public function handle(KabarDonasiMasuk $kabar): int
    {
        if (! KabarDonasiMasuk::aktif()) {
            $this->warn('Saklar WA_DONASI_ENABLED mati: tidak ada yang dikirim.');

            return self::SUCCESS;
        }
        $this->info('Terkirim: '.$kabar->kirim().' pesan.');

        return self::SUCCESS;
    }
}
