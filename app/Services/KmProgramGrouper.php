<?php

namespace App\Services;

use App\Models\KmDonation;
use App\Models\KmProgramAlias;
use App\Models\KmProgramGroup;
use App\Models\Penerimaan;
use App\Models\TransactionName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Normalizer;

/**
 * Mengelompokkan nama program donasi KM secara otomatis.
 *
 *  1. Bersihkan nama: buang tanggal ("10 Desember 2026", "13-12"), bulan+tahun,
 *     tahun, "Minggu/Sesi/Pekan ke-N", dan awalan "Donasi".
 *  2. Kunci bersih sudah dikenal (km_program_aliases) → kelompok itu.
 *  3. Belum dikenal tapi mirip ≥ 90% dengan kunci yang ada (salah ketik,
 *     "Puja Bhakti") → kelompok itu, dan kuncinya dicatat sebagai alias.
 *  4. Selain itu → kelompok baru.
 *
 * Batas 90% sengaja tinggi: "Pembangunan Dhammasala" vs "Renovasi
 * Dhammasala" (63%) dan "Puja Bakti" vs "Puja Bakti Waisak" (74%) harus
 * tetap terpisah. Singkatan ("PB Minggu 6") tidak tertangkap — operator
 * menggabungkannya sekali, lalu berlaku untuk donasi berikutnya.
 */
class KmProgramGrouper
{
    public const SIMILARITY = 90.0;

    private const BULAN = '(?:jan(?:uari)?|feb(?:ruari)?|mar(?:et)?|apr(?:il)?|mei|jun(?:i)?|jul(?:i)?|agu(?:stus)?|agt|sep(?:t|tember)?|okt(?:ober)?|nov(?:ember)?|des(?:ember)?)';

    /** Nama tampilan tanpa bagian yang berubah-ubah. "" bila tak tersisa apa pun. */
    public static function clean(string $raw): string
    {
        $s = ' ' . preg_replace('/\s+/u', ' ', trim($raw)) . ' ';
        $b = self::BULAN;
        $patterns = [
            '/^\s*(?:donasi|donation)\s+/iu',
            '/\b\d{1,2}\s*[-\/.]\s*\d{1,2}(?:\s*[-\/.]\s*\d{2,4})?\b/u',
            "/\\b\\d{1,2}\\s+{$b}\\b(?:\\s+\\d{4})?/iu",
            '/\b(?:minggu|pekan|sesi|batch|periode|tahap|bulan)\s*(?:ke\s*)?-?\s*\d+\b/iu',
            "/\\b{$b}\\s+\\d{4}\\b/iu",
            '/\b(?:19|20)\d{2}\b/u',
        ];
        foreach ($patterns as $p) {
            $s = preg_replace($p, ' ', $s);
        }
        $s = trim(preg_replace('/\s+/u', ' ', $s), " \t-–—·,.:/");

        // Semua huruf kecil (penulisan seadanya) → kapital tiap kata.
        if ($s !== '' && $s === mb_strtolower($s)) {
            $s = mb_convert_case($s, MB_CASE_TITLE, 'UTF-8');
        }

        return $s;
    }

    /** Kunci pembanding: huruf kecil, tanpa diakritik & tanda baca. */
    public static function key(string $name): string
    {
        $n = Normalizer::normalize(mb_strtolower($name), Normalizer::FORM_D);
        $n = preg_replace('/\p{Mn}+/u', '', (string) $n);
        $n = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $n);

        return trim(preg_replace('/\s+/', ' ', $n));
    }

    /** Kelompok untuk nama program dari KM; null bila nama kosong. */
    public static function groupFor(?string $raw): ?KmProgramGroup
    {
        $raw = $raw !== null ? trim($raw) : '';
        if ($raw === '') {
            return null;
        }

        $display = self::clean($raw);
        if ($display === '') {
            $display = $raw;
        }
        $key = self::key($display);
        if ($key === '') {
            return null;
        }

        if ($alias = KmProgramAlias::with('group')->where('key', $key)->first()) {
            return $alias->group;
        }

        // Mirip ≥ 90% dengan kunci yang sudah ada → kelompok itu.
        $best = null;
        $bestPct = 0.0;
        foreach (KmProgramAlias::query()->get(['key', 'group_id']) as $a) {
            similar_text($key, $a->key, $pct);
            if ($pct > $bestPct) {
                $bestPct = $pct;
                $best = $a;
            }
        }

        try {
            return DB::transaction(function () use ($best, $bestPct, $key, $display) {
                $group = $best && $bestPct >= self::SIMILARITY
                    ? KmProgramGroup::findOrFail($best->group_id)
                    : KmProgramGroup::create(['name' => $display]);
                KmProgramAlias::create(['key' => $key, 'group_id' => $group->id]);

                return $group;
            });
        } catch (UniqueConstraintViolationException) {
            // Webhook lain baru saja mencatat kunci yang sama.
            return KmProgramAlias::with('group')->where('key', $key)->firstOrFail()->group;
        }
    }

    /**
     * Nama Penerimaan (master) untuk donasi KM: nama mentah persis di master,
     * atau master yang ditautkan ke kelompoknya, atau master yang namanya
     * sama dengan kelompok — selalu pada kategori yang sama dan berlaku untuk
     * organisasi itu (vihara_id null = semua organisasi).
     */
    public static function transactionNameFor(?string $raw, ?KmProgramGroup $group, string $category, ?int $viharaId): ?string
    {
        $base = TransactionName::query()
            ->where('type', 'penerimaan')
            ->where('category', $category)
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('vihara_id')->when($viharaId, fn ($w) => $w->orWhere('vihara_id', $viharaId)));

        if ($raw !== null && $raw !== '' && (clone $base)->where('name', $raw)->exists()) {
            return $raw;
        }
        if (! $group) {
            return null;
        }
        if ($group->transaction_name_id) {
            $linked = (clone $base)->whereKey($group->transaction_name_id)->value('name');
            if ($linked !== null) {
                return $linked;
            }
        }
        $groupKey = self::key($group->name);

        return (clone $base)->get(['name'])->first(fn ($t) => self::key($t->name) === $groupKey)?->name;
    }

    /**
     * Kelompokkan donasi (yang belum berkelompok bila $onlyMissing) dan isi
     * nama penerimaannya bila kosong / berasal dari kelompok lama.
     *
     * @param  iterable<KmDonation>  $donations
     */
    public static function apply(iterable $donations, bool $regroup = false): int
    {
        $n = 0;
        foreach ($donations as $d) {
            if ($regroup || $d->program_group_id === null) {
                $group = self::groupFor($d->name);
                if ($group?->id !== $d->program_group_id) {
                    $d->update(['program_group_id' => $group?->id]);
                    $n++;
                }
            }
            self::refreshPenerimaanName($d);
        }

        return $n;
    }

    /** Isi penerimaan.name dari kelompok donasi KM (hanya penerimaan auto_credit). */
    public static function refreshPenerimaanName(KmDonation $d): void
    {
        $p = $d->penerimaan_id ? Penerimaan::find($d->penerimaan_id) : null;
        if (! $p || $p->method !== 'auto_credit') {
            return;
        }
        $group = $d->program_group_id ? KmProgramGroup::find($d->program_group_id) : null;
        $name = self::transactionNameFor($d->name, $group, $d->category, $d->vihara_id);
        if ($name !== null && $p->name !== $name) {
            $p->update(['name' => $name]);
        }
    }
}
