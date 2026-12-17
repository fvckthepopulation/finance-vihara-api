<?php

namespace App\Models;

use App\Models\Concerns\SerializesDatesInAppTimezone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'code', 'date', 'method', 'destination_account_code', 'category', 'name',
    'entity_id', 'vihara_id', 'bank_account_id', 'source_payee_id', 'source_name', 'source_phone', 'received_by',
    'credit_account_code',
    'reference', 'amount', 'description', 'attachment_path',
    'status', 'journal_entry_id',
    'created_by_user_id', 'posted_by_user_id', 'posted_at',
])]
class Penerimaan extends Model
{
    use SerializesDatesInAppTimezone;

    protected $table = 'penerimaan';

    /**
     * Kategori penerimaan dana vihara — mengikuti COA ISAK 35 v2.
     * Dana tanpa pembatasan (TP): operasional + paramita; dengan pembatasan
     * (DP): bhikkhu + perayaan. Akun kredit TIDAK lagi fix per kategori —
     * ditentukan kanal penerimaan (method) via creditCodeFor(). Donasi yang
     * belum jelas peruntukannya masuk suspense 2310 sampai teridentifikasi.
     */
    public const CATEGORIES = [
        'dana_operasional'   => ['label' => 'Dana Operasional (Tanpa Pembatasan)', 'restriction' => 'tp'],
        'dana_paramita'      => ['label' => 'Dana Paramita (Tanpa Pembatasan)',    'restriction' => 'tp'],
        'dana_bhikkhu'       => ['label' => 'Dana Bhikkhu (Dengan Pembatasan)',    'restriction' => 'dp'],
        'dana_perayaan'      => ['label' => 'Dana Perayaan (Dengan Pembatasan)',   'restriction' => 'dp'],
        'donasi_belum_teridentifikasi' => ['label' => 'Donasi Belum Teridentifikasi', 'restriction' => null, 'default_credit' => '2310'],
    ];

    /** Kanal penerimaan → prefix akun pendapatan donasi (COA 4xxx). */
    public const CHANNEL_PREFIX = [
        'auto_credit' => '41', // via platform KM
        'transfer'    => '42', // transfer bank langsung
        'tunai'       => '43', // tunai / kotak donasi
    ];

    /**
     * Akun kredit penerimaan = kanal × pembatasan: 41x0 KM, 42x0 transfer,
     * 43x0 tunai; digit ke-3 = 1 (TP) / 2 (DP). Kategori tanpa restriction
     * (suspense) memakai default_credit tetap (2310).
     */
    public static function creditCodeFor(string $category, ?string $method): ?string
    {
        // Sejak FV-45 kategori dana boleh ditambah admin lewat master, jadi
        // kode yang sampai ke sini belum pasti ada di konstanta ini. Yang
        // tidak dikenal TIDAK bisa diturunkan — akunnya harus disebut di
        // master (akun bawaan kategori, atau COA di nama penerimaannya).
        // Mengembalikan null, bukan menebak, supaya kekosongannya tertangkap
        // pemeriksaan kelengkapan saat pengajuan/persetujuan.
        $meta = self::CATEGORIES[$category] ?? null;
        if ($meta === null) {
            return null;
        }
        if (($meta['restriction'] ?? null) === null) {
            return $meta['default_credit'] ?? null;
        }
        $prefix = self::CHANNEL_PREFIX[$method] ?? self::CHANNEL_PREFIX['transfer'];

        return $prefix . ($meta['restriction'] === 'dp' ? '2' : '1') . '0';
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'decimal:2',
            'posted_at' => 'datetime',
        ];
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    public function vihara(): BelongsTo
    {
        return $this->belongsTo(Vihara::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(ViharaBankAccount::class, 'bank_account_id');
    }

    public function sourcePayee(): BelongsTo
    {
        return $this->belongsTo(Payee::class, 'source_payee_id');
    }

    public function destinationAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'destination_account_code', 'code');
    }

    public function creditAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'credit_account_code', 'code');
    }

    /** Pembuat baris — yang berhak melanjutkan draftnya (FV-44/FV-45). */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_user_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** Donasi KM Finance yang membuat penerimaan ini (null = input manual). */
    public function kmDonation(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(KmDonation::class, 'penerimaan_id');
    }
}
