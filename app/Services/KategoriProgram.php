<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\KmDonation;
use App\Models\KmProgramGroup;
use App\Models\KmProgramKategori;
use App\Models\Penerimaan;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Models\Vihara;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kategori dana donasi KM yang diatur organisasi per program.
 *
 * KM hanya mengirim donasi umum / terikat, jadi semua program terikat jatuh ke
 * Dana Bhikkhu. Pengaturan ini menggantinya untuk donasi berikutnya, dan bila
 * diminta memindahkan donasi yang sudah masuk. Bila pembatasannya berubah,
 * pendapatannya dipindah dengan jurnal koreksi (mis. Dr 4110 / Kr 4120)
 * bertanggal donasinya, supaya laporan tiap bulan tetap sama dengan rekapnya.
 */
class KategoriProgram
{
    /** Penanda jurnal koreksi; reference_id = penerimaan. */
    public const REFERENSI = 'penerimaan_kategori';

    public const PILIHAN = ['dana_operasional', 'dana_paramita', 'dana_bhikkhu', 'dana_perayaan'];

    /** Kategori yang berlaku untuk donasi program ini; tanpa pengaturan = dari KM. */
    public static function untuk(?KmProgramGroup $group, int $viharaId, string $dariKm): string
    {
        return ($group ? self::pengaturan($group->id, $viharaId)?->kategori : null) ?? $dariKm;
    }

    public static function pengaturan(int $groupId, int $viharaId): ?KmProgramKategori
    {
        return KmProgramKategori::query()
            ->where('program_group_id', $groupId)->where('vihara_id', $viharaId)
            ->latest('id')->first();
    }

    /** @return array{dipindahkan: int, total: float, jurnal: int, terkunci: int, biaya: int, dilepas: float, biaya_terkunci: int} */
    public static function atur(KmProgramGroup $group, Vihara $vihara, ?string $kategori, bool $pindahkan, User $user): array
    {
        return DB::transaction(function () use ($group, $vihara, $kategori, $pindahkan, $user) {
            [$hasil, $pelepasan] = $pindahkan
                ? self::pindahkan($group, $vihara, $kategori, $user)
                : [['dipindahkan' => 0, 'total' => 0.0, 'jurnal' => 0, 'terkunci' => 0, 'biaya' => 0, 'dilepas' => 0.0, 'biaya_terkunci' => 0], []];

            KmProgramKategori::create([
                'program_group_id' => $group->id,
                'program' => $group->name,
                'vihara_id' => $vihara->id,
                'kategori' => $kategori,
                'dipindahkan' => $hasil['dipindahkan'],
                'total' => $hasil['total'],
                'jurnal_pelepasan' => $pelepasan ?: null,
                'user_id' => $user->id,
            ]);

            return $hasil;
        });
    }

    /** Program digabung: pengaturannya ikut, kecuali tujuannya sudah punya sendiri. */
    public static function gabung(KmProgramGroup $dari, KmProgramGroup $ke): void
    {
        KmProgramKategori::query()
            ->where('program_group_id', $dari->id)
            ->whereNotIn('vihara_id', KmProgramKategori::query()->where('program_group_id', $ke->id)->select('vihara_id'))
            ->update(['program_group_id' => $ke->id]);
    }

    /** @return array{0: array<string, int|float>, 1: list<int>} hasil & id jurnal pelepasannya */
    private static function pindahkan(KmProgramGroup $group, Vihara $vihara, ?string $kategori, User $user): array
    {
        $donasi = KmDonation::query()
            ->where('program_group_id', $group->id)->where('vihara_id', $vihara->id)
            ->whereRaw('category <> COALESCE(?, kategori_km, category)', [$kategori])
            ->whereHas('penerimaan', fn ($q) => $q->where('status', 'posted'))
            ->orderBy('id')->lockForUpdate()->get()->load('penerimaan');

        $tutup = [];
        [$terkunci, $bisa] = $donasi->partition(function (KmDonation $d) use (&$tutup) {
            $p = $d->penerimaan;
            $tanggal = (string) $p->date;

            return $tutup[$p->entity_id.'|'.substr($tanggal, 0, 7)]
                ??= AccountingPeriod::isLocked((int) $p->entity_id, $p->date);
        });
        // Biaya lama yang dulu ikut dihitung karena program ini dipindahkan
        // dilepaskan lagi dari dana yang sekarang ditinggalkannya.
        $asal = $bisa->pluck('category')->unique();
        $jurnalLama = KmProgramKategori::query()
            ->where('program_group_id', $group->id)->where('vihara_id', $vihara->id)
            ->get()->pluck('jurnal_pelepasan')->flatten()->filter()->values();
        $asal->each(fn (string $k) => PelepasanPembatasanService::balikkanDariPemindahan($k, $jurnalLama, $user));
        self::pastikanBelumDipakai($bisa, $vihara);

        $jurnal = 0;
        foreach ($bisa as $d) {
            $jurnal += self::pindahkanSatu($d, $kategori ?? $d->kategori_km, $group, $user) ? 1 : 0;
        }

        // Biaya sejenis yang sudah tercatat ikut memakai dana yang baru masuk.
        // Donasi yang tertinggal karena tutup buku tetap membiayai dana asalnya.
        $biaya = $bisa->concat($terkunci->whereIn('category', $asal))
            ->groupBy('category')
            ->map(fn (Collection $k, string $dana) => PelepasanPembatasanService::untukBebanLama(
                $dana,
                $vihara->id,
                $k->map(fn (KmDonation $d) => [
                    'tanggal' => \Carbon\Carbon::parse($d->penerimaan->date)->toDateString(), 'nilai' => (float) $d->amount,
                ])->toBase(),
                $user,
            ));
        $pelepasan = $biaya->pluck('jurnal')->flatten(1);

        return [[
            'dipindahkan' => $bisa->count(),
            'total' => round((float) $bisa->sum(fn ($d) => (float) $d->amount), 2),
            'jurnal' => $jurnal,
            'terkunci' => $terkunci->count(),
            'biaya' => $pelepasan->pluck('reference_id')->unique()->count(),
            'dilepas' => round((float) $pelepasan->sum('total_debit'), 2),
            'biaya_terkunci' => (int) $biaya->sum('terkunci'),
        ], $pelepasan->pluck('id')->all()];
    }

    /** @return bool true bila perlu jurnal koreksi (pembatasannya berubah) */
    private static function pindahkanSatu(KmDonation $d, string $tujuan, KmProgramGroup $group, User $user): bool
    {
        $p = $d->penerimaan;
        $akunLama = $p->credit_account_code;
        $akunBaru = Penerimaan::creditCodeFor($tujuan, $p->method);

        if ($akunBaru !== $akunLama) {
            KmSettlementPosting::postJournal(
                entityId: (int) $p->entity_id,
                viharaId: (int) $p->vihara_id,
                entryDate: \Carbon\Carbon::parse($p->date)->toDateString(),
                referenceType: self::REFERENSI,
                referenceId: $p->id,
                description: "Pindah kategori {$p->code} — ".self::label($d->category).' → '.self::label($tujuan),
                debitCode: $akunLama,
                creditCode: $akunBaru,
                amount: (float) $p->amount,
                userId: $user->id,
            );
        }
        $d->update(['category' => $tujuan]);
        $p->update([
            'category' => $tujuan,
            'credit_account_code' => $akunBaru,
            // Nama penerimaan milik kategori lama tidak berlaku lagi.
            'name' => KmProgramGrouper::transactionNameFor($d->name, $group, $tujuan, $d->vihara_id),
        ]);

        return $akunBaru !== $akunLama;
    }

    /**
     * Dana terikat yang sudah dipakai membiayai kegiatannya tidak boleh
     * dikeluarkan dari kategorinya: pelepasan pembatasannya sudah dijurnal.
     */
    private static function pastikanBelumDipakai(Collection $donasi, Vihara $vihara): void
    {
        foreach ($donasi->groupBy('category') as $kategori => $kelompok) {
            if ((Penerimaan::CATEGORIES[$kategori]['restriction'] ?? null) !== 'dp') {
                continue;
            }
            $keluar = round((float) $kelompok->sum(fn ($d) => (float) $d->amount), 2);
            $sisa = round(PelepasanPembatasanService::saldoTerikat($kategori, $vihara->id), 2);
            if ($keluar > $sisa) {
                $rp = fn (float $n) => 'Rp '.number_format($n, 0, ',', '.');
                throw ValidationException::withMessages(['pindahkan' => [
                    'Donasi yang sudah masuk tidak bisa dipindahkan: '.self::label($kategori)." yang belum dipakai tinggal {$rp($sisa)}, "
                    ."sedangkan yang akan dipindahkan {$rp($keluar)}. Pengaturan untuk donasi berikutnya tetap bisa disimpan.",
                ]]);
            }
        }
    }

    private static function label(string $kategori): string
    {
        return TransactionCategory::labelPenerimaan($kategori) ?? $kategori;
    }
}
