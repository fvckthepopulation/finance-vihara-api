<?php

namespace App\Services;

use App\Models\BankStatementLine;
use App\Models\KmSettlement;
use App\Models\ReconciliationRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Auto-matcher rekonsiliasi bank: baris rekening koran vs dokumen sistem
 * (penerimaan / pembayaran / topup kas kecil / settlement KM / transfer antar
 * rekening / jurnal manual) yang posted lewat rekening fisik run tersebut.
 *
 * Periode: dokumen bertanggal dalam periode run, PLUS dokumen periode
 * sebelumnya yang belum pernah dicocokkan (mis. pembayaran 30 Nov yang baru
 * tercatat di bank 2 Des) — ditandai `carried`. Batas bawahnya awal run
 * pertama rekening itu, supaya transaksi sebelum rekonsiliasi dipakai tidak
 * ikut terseret. Dokumen yang sudah dicocokkan di run lain tidak muncul lagi.
 *
 * Aturan (diadaptasi dari HomeMade):
 * - hanya baris & dokumen yang belum matched; arah dana harus sesuai
 *   (line.debit>0 = uang masuk ↔ dokumen 'masuk');
 * - jendela tanggal ±3 hari;
 * - 'cocok'  bila |selisih| ≤ max(Rp1, 0,5% nominal sistem);
 * - 'selisih' bila |selisih| ≤ 2% (kasus biaya admin bank);
 * - di atas 2% ditolak; kandidat terbaik = selisih terkecil, lalu jarak
 *   tanggal terkecil; tiap sisi hanya dikonsumsi sekali.
 */
class BankReconMatchingService
{
    public const DATE_WINDOW_DAYS = 3;
    public const SUGGESTION_WINDOW_DAYS = 7;
    private const COCOK_PCT = 0.005;
    private const SELISIH_PCT = 0.02;
    private const SUGGESTION_PCT = 0.05;

    /**
     * Baris sistem untuk sebuah run — dokumen posted rekening itu dalam
     * periode. Shape: {type,id,date,name,amount,direction,matched,matched_line_id}.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function systemRows(ReconciliationRun $run): array
    {
        $bankId = $run->bank_account_id;
        $start = $run->period_start->toDateString();
        $end = $run->period_end->toDateString();
        // Batas bawah dokumen yang terbawa: awal run pertama rekening ini.
        $floor = ReconciliationRun::query()
            ->where('bank_account_id', $bankId)
            ->min('period_start');
        $floor = $floor !== null ? min(substr((string) $floor, 0, 10), $start) : $start;

        $rows = [];

        $penerimaan = DB::table('penerimaan')
            ->where('status', 'posted')
            ->where('bank_account_id', $bankId)
            ->whereBetween('date', [$floor, $end])
            ->get(['id', 'date', 'name', 'code', 'amount']);
        foreach ($penerimaan as $r) {
            $rows[] = self::row('penerimaan', $r->id, $r->date, $r->name ?? $r->code, (float) $r->amount, 'masuk');
        }

        $pembayaran = DB::table('pembayaran')
            ->where('status', 'posted')
            ->where('bank_account_id', $bankId)
            ->whereBetween('date', [$floor, $end])
            ->get(['id', 'date', 'name', 'code', 'amount']);
        foreach ($pembayaran as $r) {
            $rows[] = self::row('pembayaran', $r->id, $r->date, $r->name ?? $r->code, (float) $r->amount, 'keluar');
        }

        $topups = DB::table('petty_cash_movements as m')
            ->leftJoin('petty_cash_pics as p', 'p.id', '=', 'm.pic_id')
            ->where('m.status', 'posted')
            ->where('m.subtype', 'topup')
            ->where('m.source_bank_account_id', $bankId)
            ->whereBetween('m.movement_date', [$floor, $end])
            ->get(['m.id', 'm.movement_date as date', 'm.amount', 'p.name as pic_name', 'm.recipient']);
        foreach ($topups as $r) {
            $pic = $r->pic_name ?? $r->recipient ?? '-';
            $rows[] = self::row('petty_topup', $r->id, $r->date, "Pengisian Kas Kecil — {$pic}", (float) $r->amount, 'keluar');
        }

        // Transfer settlement KM (net) ke rekening ini: yang masih menunggu
        // rekon (tanpa batas awal periode — transfer bulan lalu yang belum
        // tercocokkan tetap boleh dicocokkan), plus yang sudah dibukukan
        // lewat baris koran run ini. Hanya settlement yang rekening tujuannya
        // persis rekening ini — tidak pernah "rekening mana pun".
        $runLineIds = $run->bankLines()->pluck('id')->all();
        $settlements = KmSettlement::query()
            ->where(function ($q) use ($bankId, $end) {
                $q->where('status', KmSettlement::STATUS_MENUNGGU_REKON)
                    ->where('settled_at', '<=', "{$end} 23:59:59")
                    ->where('bank_account_id', $bankId);
            })
            ->when($runLineIds !== [], fn ($q) => $q->orWhereIn('bank_statement_line_id', $runLineIds))
            ->get(['id', 'ref', 'net', 'settled_at']);
        foreach ($settlements as $s) {
            $rows[] = self::row(
                BankStatementLine::TIPE_KM_SETTLEMENT,
                $s->id,
                $s->settled_at->setTimezone(config('app.timezone'))->toDateString(),
                "Settlement KM {$s->ref}",
                (float) $s->net,
                'masuk',
            ) + ['ref' => $s->ref];
        }

        // Transfer antar rekening & jurnal manual ke rekening ini (jurnal
        // saldo awal tidak — itu bukan mutasi di rekening koran). Setoran kas
        // tunai juga tidak: jurnalnya lahir DARI baris koran rekonsiliasi.
        $jurnal = RekeningJurnal::baris([RekeningJurnal::TRANSFER, RekeningJurnal::MANUAL])
            ->where('jl.bank_account_id', $bankId)
            ->where('je.saldo_awal', false)
            ->whereBetween('je.entry_date', [$floor, $end])
            ->get();
        foreach ($jurnal as $r) {
            $masuk = (float) $r->masuk > 0;
            $rows[] = self::row(
                BankStatementLine::TIPE_JURNAL,
                $r->id,
                $r->date,
                RekeningJurnal::nama($r),
                $masuk ? (float) $r->masuk : (float) $r->keluar,
                $masuk ? 'masuk' : 'keluar',
            );
        }

        // Flag matched: ada baris koran run ini yang menunjuk (matched_type,
        // matched_id). Yang sudah dicocokkan di run LAIN dibuang.
        $matchedMap = $run->bankLines()
            ->whereNotNull('matched_type')
            ->get(['id', 'matched_type', 'matched_id'])
            ->mapWithKeys(fn ($l) => ["{$l->matched_type}:{$l->matched_id}" => $l->id]);
        $runLain = BankStatementLine::query()
            ->where('reconciliation_run_id', '!=', $run->id)
            ->whereIn('matched_type', BankStatementLine::MATCHED_TYPES)
            ->get(['matched_type', 'matched_id'])
            ->mapWithKeys(fn ($l) => ["{$l->matched_type}:{$l->matched_id}" => true]);

        $rows = array_values(array_filter(
            $rows,
            fn ($row) => ! isset($runLain["{$row['type']}:{$row['id']}"]),
        ));

        foreach ($rows as &$row) {
            $lineId = $matchedMap["{$row['type']}:{$row['id']}"] ?? null;
            $row['matched'] = $lineId !== null;
            $row['matched_line_id'] = $lineId;
            // Dokumen periode sebelumnya yang belum tercocokkan.
            $row['carried'] = $row['date'] < $start;
        }
        unset($row);

        usort($rows, fn ($a, $b) => [$a['date'], $a['type'], $a['id']] <=> [$b['date'], $b['type'], $b['id']]);

        return $rows;
    }

    /**
     * Baris sistem yang termasuk mutasi buku periode run (bukan yang terbawa
     * dari periode sebelumnya) — dasar total & saldo sistem run.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function dalamPeriode(array $rows): array
    {
        return array_values(array_filter($rows, fn ($r) => ! ($r['carried'] ?? false)));
    }

    /** Cari satu baris sistem dari daftar run (untuk validasi manual match). */
    public static function findSystemRow(ReconciliationRun $run, string $type, int $id): ?array
    {
        foreach (self::systemRows($run) as $row) {
            if ($row['type'] === $type && (int) $row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Preview auto-match (tidak disimpan):
     * {matched:[{system,line,diff,status}], only_system:[...], only_koran:[...]}.
     */
    public static function preview(ReconciliationRun $run, ?array $systemRows = null): array
    {
        $systemRows ??= self::systemRows($run);

        $lines = $run->bankLines()->orderBy('date')->orderBy('id')->get();
        $freeLines = $lines->filter(fn ($l) => $l->matched_type === null)->values();
        $freeRows = array_values(array_filter($systemRows, fn ($r) => ! $r['matched']));

        $used = [];
        $matched = [];
        $onlyKoran = [];

        // Saran yang pernah dilepas admin tidak disarankan lagi.
        $ditolak = DB::table('rekon_saran_ditolak')
            ->whereIn('bank_statement_line_id', $freeLines->pluck('id'))
            ->get(['bank_statement_line_id', 'matched_type', 'matched_id'])
            ->mapWithKeys(fn ($r) => ["{$r->bank_statement_line_id}|{$r->matched_type}|{$r->matched_id}" => true]);

        foreach ($freeLines as $line) {
            $lineAmount = (float) ($line->debit > 0 ? $line->debit : $line->credit);
            $direction = $line->debit > 0 ? 'masuk' : 'keluar';
            $best = null;
            $boleh = fn (array $row) => ! isset($ditolak["{$line->id}|{$row['type']}|{$row['id']}"]);

            // Settlement KM: dicocokkan lewat KODE GROUP di berita transfer
            // (+ nominal net harus sama), tanpa jendela tanggal. Tanpa kode,
            // settlement tidak pernah dicocokkan otomatis — terlalu berisiko
            // salah menandai donasi settled.
            foreach ($freeRows as $idx => $row) {
                if (isset($used[$idx]) || $row['type'] !== BankStatementLine::TIPE_KM_SETTLEMENT || ! $boleh($row)
                    || $direction !== 'masuk' || ! self::beritaMemuatKode($line->description, $row['ref'] ?? '')) {
                    continue;
                }
                $diff = abs($lineAmount - (float) $row['amount']);
                if (self::classify($diff, (float) $row['amount']) === 'cocok') {
                    $best = ['idx' => $idx, 'diff' => $diff, 'days' => 0, 'status' => 'cocok'];
                    break;
                }
            }

            foreach ($best === null ? $freeRows : [] as $idx => $row) {
                if (isset($used[$idx]) || $row['direction'] !== $direction || ! $boleh($row)
                    || $row['type'] === BankStatementLine::TIPE_KM_SETTLEMENT) {
                    continue;
                }
                $days = (int) round(abs(Carbon::parse($row['date'])->diffInDays($line->date, false)));
                if ($days > self::DATE_WINDOW_DAYS) {
                    continue;
                }
                $sysAmount = (float) $row['amount'];
                $diff = abs($lineAmount - $sysAmount);
                $status = self::classify($diff, $sysAmount);
                if ($status === null) {
                    continue;
                }
                if ($best === null || $diff < $best['diff']
                    || ($diff === $best['diff'] && $days < $best['days'])) {
                    $best = ['idx' => $idx, 'diff' => $diff, 'days' => $days, 'status' => $status];
                }
            }

            if ($best !== null) {
                $used[$best['idx']] = true;
                $matched[] = [
                    'system' => $freeRows[$best['idx']],
                    'line' => self::lineArray($line),
                    'diff' => number_format($best['diff'], 2, '.', ''),
                    'status' => $best['status'],
                ];
            } else {
                $onlyKoran[] = self::lineArray($line);
            }
        }

        $onlySystem = array_values(array_filter(
            $freeRows,
            fn ($row, $idx) => ! isset($used[$idx]),
            ARRAY_FILTER_USE_BOTH,
        ));

        return ['matched' => $matched, 'only_system' => $onlySystem, 'only_koran' => $onlyKoran];
    }

    /**
     * Persist preview auto-match saat ini. Idempotent: baris yang sudah
     * matched (atau dokumen yang keburu diambil baris lain) dilewati.
     */
    public static function applyMatches(ReconciliationRun $run): int
    {
        $preview = self::preview($run);
        $applied = 0;

        DB::transaction(function () use ($run, $preview, &$applied) {
            foreach ($preview['matched'] as $pair) {
                $line = BankStatementLine::query()
                    ->where('id', $pair['line']['id'])
                    ->where('reconciliation_run_id', $run->id)
                    ->lockForUpdate()
                    ->first();
                if ($line === null || $line->matched_type !== null) {
                    continue; // sudah matched — skip (idempotent)
                }

                $taken = BankStatementLine::query()
                    ->where('reconciliation_run_id', $run->id)
                    ->where('matched_type', $pair['system']['type'])
                    ->where('matched_id', $pair['system']['id'])
                    ->exists();
                if ($taken) {
                    continue;
                }

                $line->update([
                    'matched_type' => $pair['system']['type'],
                    'matched_id' => $pair['system']['id'],
                    'status' => 'matched',
                ]);
                $applied++;
            }
        });

        return $applied;
    }

    /**
     * Top-3 kandidat sistem untuk satu baris koran, dengan confidence +
     * alasan berbahasa Indonesia. Jendela lebih longgar dari auto-matcher
     * (±7 hari, selisih ≤5%) supaya operator tetap dapat saran.
     */
    public static function suggestions(ReconciliationRun $run, BankStatementLine $line): array
    {
        $lineAmount = (float) ($line->debit > 0 ? $line->debit : $line->credit);
        $direction = $line->debit > 0 ? 'masuk' : 'keluar';

        $candidates = [];
        foreach (self::systemRows($run) as $row) {
            if ($row['matched'] || $row['direction'] !== $direction) {
                continue;
            }
            $days = (int) round(abs(Carbon::parse($row['date'])->diffInDays($line->date, false)));
            $kodeCocok = $row['type'] === BankStatementLine::TIPE_KM_SETTLEMENT
                && self::beritaMemuatKode($line->description, $row['ref'] ?? '');
            if ($days > self::SUGGESTION_WINDOW_DAYS && ! $kodeCocok) {
                continue;
            }
            $sysAmount = (float) $row['amount'];
            $diff = abs($lineAmount - $sysAmount);
            $pct = $sysAmount > 0 ? $diff / $sysAmount : 1.0;
            if ($pct > self::SUGGESTION_PCT) {
                continue;
            }

            $exact = $diff <= max(1.0, self::COCOK_PCT * $sysAmount);
            $confidence = match (true) {
                $kodeCocok && $exact => 'high',
                $exact && $days <= self::DATE_WINDOW_DAYS => 'high',
                ($pct <= self::SELISIH_PCT && $days <= self::DATE_WINDOW_DAYS) || $exact => 'medium',
                default => 'low',
            };

            $reasons = [];
            if ($kodeCocok) {
                $reasons[] = 'Berita transfer memuat kode ' . $row['ref'];
            }
            $reasons[] = $exact
                ? 'Jumlah sama persis'
                : 'Selisih Rp' . number_format($diff, 0, ',', '.');
            $reasons[] = $days === 0 ? 'Tanggal sama' : "Selisih {$days} hari";

            $candidates[] = [
                'system' => $row,
                'diff' => number_format($diff, 2, '.', ''),
                'days' => $days,
                'confidence' => $confidence,
                'reasons' => $reasons,
                '_sort' => [$kodeCocok ? 0 : 1, $diff, $days],
            ];
        }

        usort($candidates, fn ($a, $b) => $a['_sort'] <=> $b['_sort']);
        $candidates = array_slice($candidates, 0, 3);
        foreach ($candidates as &$c) {
            unset($c['_sort']);
        }

        return $candidates;
    }

    /** Catat saran yang dilepas admin (idempoten). */
    public static function tolak(BankStatementLine $line, string $type, int $id, ?int $userId): void
    {
        DB::table('rekon_saran_ditolak')->insertOrIgnore([
            'bank_statement_line_id' => $line->id,
            'matched_type' => $type,
            'matched_id' => $id,
            'user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Serialisasi baris koran (dipakai preview & endpoint show). */
    public static function lineArray(BankStatementLine $line): array
    {
        return [
            'id' => $line->id,
            'date' => $line->date->toDateString(),
            'description' => $line->description,
            'debit' => number_format((float) $line->debit, 2, '.', ''),
            'credit' => number_format((float) $line->credit, 2, '.', ''),
            'source' => $line->source,
            'status' => $line->status,
            'matched_type' => $line->matched_type,
            'matched_id' => $line->matched_id,
            // Penanda tanpa dokumen (setoran tunai / penyesuaian): organisasi,
            // akun lawan, dan apakah jurnalnya sudah dibuat (run selesai).
            'setoran_vihara_id' => $line->setoran_vihara_id,
            'penyesuaian_account_code' => $line->penyesuaian_account_code,
            'penyesuaian_vihara_id' => $line->penyesuaian_vihara_id,
            'journal_entry_id' => $line->setoran_journal_entry_id ?? $line->penyesuaian_journal_entry_id,
            // Pasangan sudah di-approve (jurnal rekonsiliasinya sudah diposting).
            'approved_at' => $line->approved_at?->toIso8601String(),
        ];
    }

    /**
     * Berita/deskripsi rekening koran memuat kode group KM? Bandingkan tanpa
     * spasi, strip, titik, dan huruf besar/kecil — bank sering memotong atau
     * mengubah format berita ("GRP 2612 001", "grp-2612-001").
     */
    public static function beritaMemuatKode(?string $berita, string $kode): bool
    {
        $norm = fn (string $v) => strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $v));
        $kode = $norm($kode);

        return $kode !== '' && str_contains($norm((string) $berita), $kode);
    }

    /** Vihara yang boleh memakai rekening ini (pivot kosong = semua vihara yayasannya). */
    public static function viharaPenggunaRekening(\App\Models\ViharaBankAccount $rekening): array
    {
        $pengguna = $rekening->viharas()->pluck('viharas.id')->all();
        if ($pengguna !== []) {
            return $pengguna;
        }

        return DB::table('viharas')->where('entity_id', $rekening->entity_id)->pluck('id')->all();
    }

    /** 'cocok' | 'selisih' | null (tolak). */
    private static function classify(float $diff, float $sysAmount): ?string
    {
        if ($diff <= max(1.0, self::COCOK_PCT * $sysAmount)) {
            return 'cocok';
        }
        if ($sysAmount > 0 && $diff / $sysAmount <= self::SELISIH_PCT) {
            return 'selisih';
        }

        return null;
    }

    private static function row(string $type, int $id, mixed $date, string $name, float $amount, string $direction): array
    {
        return [
            'type' => $type,
            'id' => $id,
            'date' => substr((string) $date, 0, 10),
            'name' => $name,
            'amount' => number_format($amount, 2, '.', ''),
            'direction' => $direction,
        ];
    }
}
