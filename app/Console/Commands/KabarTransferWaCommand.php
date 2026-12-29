<?php

namespace App\Console\Commands;

use App\Services\KabarTransferKm;
use Illuminate\Console\Command;

class KabarTransferWaCommand extends Command
{
    protected $signature = 'wa:kabar-transfer';

    protected $description = 'Kabari admin lewat WhatsApp bila Finance KM sudah mentransfer & settle';

    public function handle(KabarTransferKm $kabar): int
    {
        if (! KabarTransferKm::aktif()) {
            $this->warn('Saklar WA_DONASI_ENABLED mati: tidak ada yang dikirim.');

            return self::SUCCESS;
        }
        $this->info('Terkirim: '.$kabar->kirim().' pesan.');

        return self::SUCCESS;
    }
}
