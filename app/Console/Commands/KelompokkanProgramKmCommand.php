<?php

namespace App\Console\Commands;

use App\Models\KmDonation;
use App\Services\KmProgramGrouper;
use Illuminate\Console\Command;

/**
 * Kelompokkan donasi KM yang belum punya kelompok program, lalu isi Nama
 * Penerimaan-nya bila cocok dengan master. Aman dijalankan berulang.
 */
class KelompokkanProgramKmCommand extends Command
{
    protected $signature = 'km:kelompokkan-program {--ulang : kelompokkan ulang semua donasi, bukan hanya yang belum berkelompok}';

    protected $description = 'Kelompokkan program donasi KM lama dan isi Nama Penerimaan-nya';

    public function handle(): int
    {
        $regroup = (bool) $this->option('ulang');
        $q = KmDonation::query()->orderBy('id');
        if (! $regroup) {
            $q->whereNull('program_group_id');
        }

        $total = 0;
        $changed = 0;
        $q->chunkById(200, function ($rows) use (&$total, &$changed, $regroup) {
            $total += $rows->count();
            $changed += KmProgramGrouper::apply($rows, $regroup);
        });

        $this->info("Donasi diperiksa: {$total}, kelompok berubah: {$changed}.");

        return self::SUCCESS;
    }
}
