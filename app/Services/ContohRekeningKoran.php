<?php

namespace App\Services;

use App\Models\BankStatementLine;
use App\Models\ReconciliationRun;

/**
 * Mode latihan: menyusun CONTOH rekening koran (format BCA) dari transaksi
 * yang belum dicocokkan di sebuah run, supaya admin bisa berlatih rekonsiliasi
 * tanpa menunggu file dari bank. Hanya membaca data — yang mengubah pembukuan
 * tetap alur biasa: unggah, cocokkan, approve.
 *
 * Mutasi yang sudah ada di run ikut ditulis lagi (dilewati saat diunggah), jadi
 * file kedua tampak seperti lanjutan file pertama dan saldonya bersambung.
 */
class ContohRekeningKoran
{
    public const COCOK = 'cocok';

    public const TIDAK_COCOK = 'tidak_cocok';

    /** Penanda di kepala file; unggahannya ditolak bila mode latihan mati. */
    public const PENANDA = 'REKENING KORAN CONTOH - MODE LATIHAN';

    private const BIAYA_ADMIN = ['BIAYA ADM', 6500.0, 'keluar'];

    private const BUNGA = ['BUNGA', 1275.0, 'masuk'];

    private const TAK_DIKENAL = ['TRSF E-BANKING CR SETORAN', 137250.0, 'masuk'];

    public static function aktif(): bool
    {
        return (bool) config('app.mode_latihan');
    }

    public static function csv(ReconciliationRun $run, string $jenis): string
    {
        $lama = $run->bankLines()->orderBy('date')->orderBy('id')->get();
        $mutasi = $lama->map(fn (BankStatementLine $l) => [
            'date' => $l->date->toDateString(),
            'ket' => $l->description,
            'nilai' => (float) $l->debit - (float) $l->credit,
        ])->all();

        $systemRows = BankReconMatchingService::systemRows($run);
        // Yang sudah punya saran pasangan berarti mutasinya sudah diunggah.
        $belum = BankReconMatchingService::preview($run, $systemRows)['only_system'];
        foreach (self::mutasiBaru($run, $belum, $jenis) as $baris) {
            // Sudah diunggah dari contoh sebelumnya tapi belum dipasangkan.
            if (! $lama->contains(fn ($l) => $l->matched_type === null && $l->description === $baris['ket']
                && abs((float) $l->debit - (float) $l->credit - $baris['nilai']) < 0.01)) {
                $mutasi[] = $baris;
            }
        }
        foreach (self::mutasiLain($run, $jenis) as $baris) {
            // Biaya admin & bunga cukup sekali sebulan, walau diunduh berulang.
            if (! $lama->contains(fn ($l) => $l->description === $baris['ket'])) {
                $mutasi[] = $baris;
            }
        }
        usort($mutasi, fn ($a, $b) => $a['date'] <=> $b['date']);

        return self::tulis($run, $mutasi, self::saldoAwal($run, $lama, $systemRows));
    }

    /** @param array<int, array<string, mixed>> $belum */
    private static function mutasiBaru(ReconciliationRun $run, array $belum, string $jenis): array
    {
        $awal = $run->period_start->toDateString();
        $akhir = $run->period_end->toDateString();
        // Transfer berkode boleh jatuh di tanggal saldo terakhir, supaya saldo
        // file yang baru selalu menggantikan yang lama.
        $lanjutan = max($awal, $run->bank_balance_date?->toDateString() ?? $awal);

        $hasil = [];
        $ke = 0;
        foreach ($belum as $row) {
            $nilai = (float) $row['amount'] * ($row['direction'] === 'masuk' ? 1 : -1);
            $tanggal = min(max($row['date'], $awal), $akhir);
            if ($row['type'] !== BankStatementLine::TIPE_KM_SETTLEMENT) {
                // Transaksi lama di luar jangkauan pencocokan dibiarkan: tetap
                // tampil sebagai "belum ada di rekening koran".
                if (\Carbon\Carbon::parse($row['date'])->diffInDays($tanggal) <= BankReconMatchingService::DATE_WINDOW_DAYS) {
                    $hasil[] = ['date' => $tanggal, 'ket' => self::rapi(
                        ($nilai > 0 ? 'TRSF E-BANKING CR ' : 'TRSF E-BANKING DB ').$row['name']
                        // Pembeda: dua transaksi bernama & bernominal sama
                        // tidak boleh dianggap baris dobel saat diunggah.
                        ." REF {$row['type']}-{$row['id']}"
                    ), 'nilai' => $nilai];
                }

                continue;
            }

            $masalah = $jenis === self::TIDAK_COCOK ? $ke++ : null;
            if ($masalah === 2) {
                continue; // transfer yang uangnya tidak ada di rekening koran
            }
            $hasil[] = match ($masalah) {
                0 => ['date' => min(max($tanggal, $lanjutan), $akhir), 'ket' => "TRSF E-BANKING CR {$row['ref']} KALYANAMITTA", 'nilai' => floor($nilai * 0.9)],
                1 => ['date' => $tanggal, 'ket' => 'TRSF E-BANKING CR KALYANAMITTA', 'nilai' => $nilai],
                default => ['date' => min(max($tanggal, $lanjutan), $akhir), 'ket' => "TRSF E-BANKING CR {$row['ref']} KALYANAMITTA", 'nilai' => $nilai],
            };
        }

        return $hasil;
    }

    private static function rapi(string $teks): string
    {
        return trim(preg_replace('/\s+/', ' ', $teks));
    }

    /** Mutasi yang bukan dari KalyanaMitta dan belum ada di aplikasi. */
    private static function mutasiLain(ReconciliationRun $run, string $jenis): array
    {
        $tanggal = min(
            $run->period_end->toDateString(),
            max(now()->toDateString(), $run->period_start->toDateString()),
        );
        $daftar = [self::BIAYA_ADMIN, self::BUNGA];
        if ($jenis === self::TIDAK_COCOK) {
            array_unshift($daftar, self::TAK_DIKENAL);
        }

        return array_map(fn ($m) => [
            'date' => $tanggal, 'ket' => $m[0], 'nilai' => $m[2] === 'masuk' ? $m[1] : -$m[1],
        ], $daftar);
    }

    /**
     * Saldo sebelum mutasi pertama, diturunkan dari saldo buku: dikurangi
     * mutasi yang sudah dibukukan dan tercocokkan di run ini, serta transaksi
     * aplikasi yang belum. Dengan begitu selisihnya nol begitu semua cocok.
     */
    private static function saldoAwal(ReconciliationRun $run, $lama, array $systemRows): float
    {
        $saldo = RekeningJurnal::saldoPerRekening($run->period_end->toDateString())[$run->bank_account_id] ?? 0.0;
        foreach ($lama as $l) {
            $jurnalSaatApprove = $l->matched_type === BankStatementLine::TIPE_KM_SETTLEMENT
                || in_array($l->matched_type, BankStatementLine::TIPE_TANDA, true);
            if ($l->matched_type !== null && ! ($jurnalSaatApprove && $l->approved_at === null)) {
                $saldo -= (float) $l->debit - (float) $l->credit;
            }
        }
        foreach ($systemRows as $row) {
            if (! $row['matched'] && $row['type'] !== BankStatementLine::TIPE_KM_SETTLEMENT) {
                $saldo -= (float) $row['amount'] * ($row['direction'] === 'masuk' ? 1 : -1);
            }
        }

        return round($saldo, 2);
    }

    /** @param array<int, array{date: string, ket: string, nilai: float}> $mutasi */
    private static function tulis(ReconciliationRun $run, array $mutasi, float $awal): string
    {
        $tgl = fn ($d) => \Carbon\Carbon::parse($d)->format('d/m/Y');
        $rp = fn (float $n) => number_format($n, 2, '.', ',');
        $out = fopen('php://temp', 'r+');
        $tambah = fn (array $kolom) => fputcsv($out, $kolom, ',', '"', '\\');

        $tambah([self::PENANDA]);
        $tambah(['No. rekening : '.BankStatementImportService::digit($run->bankAccount?->account_number)]);
        $tambah(["Periode : {$tgl($run->period_start)} - {$tgl($run->period_end)}"]);
        $tambah(['Kode Mata Uang : IDR']);
        $tambah(['Tanggal Transaksi', 'Keterangan', 'Cabang', 'Jumlah', 'CR/DB', 'Saldo']);
        $saldo = $awal;
        foreach ($mutasi as $m) {
            $saldo = round($saldo + $m['nilai'], 2);
            $tambah([
                $tgl($m['date']), self::rapi($m['ket']), '0000',
                $rp(abs($m['nilai'])), $m['nilai'] >= 0 ? 'CR' : 'DB', $rp($saldo),
            ]);
        }
        $tambah(['Saldo Awal', '', '', $rp($awal)]);
        $tambah(['Saldo Akhir', '', '', $rp($saldo)]);

        rewind($out);

        return (string) stream_get_contents($out);
    }
}
