<?php

namespace App\Console\Commands;

use App\Services\KmRekonNotifier;
use Illuminate\Console\Command;

/**
 * Kirim ulang kabar "settlement KM sudah direkon" yang tertunda ke KM API.
 * --backfill: antrekan dulu settlement settled yang belum punya antrean
 * (settlement sebelum fitur ini ada).
 */
class KirimKabarRekonKmCommand extends Command
{
    protected $signature = 'km:kirim-kabar-rekon {--backfill : Antrekan settlement settled yang belum pernah dikabarkan}';

    protected $description = 'Kirim kabar settlement KM yang sudah direkon ke KM API';

    public function handle(): int
    {
        if ($this->option('backfill')) {
            $this->info('Diantrekan: '.KmRekonNotifier::backfill().' settlement.');
        }
        if (! KmRekonNotifier::aktif()) {
            $this->warn('Saklar KM_RECON_FEEDBACK_ENABLED mati atau KM_API_URL/KM_API_TOKEN kosong: tidak ada yang dikirim.');

            return self::SUCCESS;
        }
        $this->info('Terkirim: '.KmRekonNotifier::kirimTertunda(200).'.');

        return self::SUCCESS;
    }
}
