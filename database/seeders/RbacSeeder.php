<?php

namespace Database\Seeders;

use App\Models\Entity;
use App\Models\User;
use App\Models\Vihara;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * RBAC Vihara Finance.
 *
 * Dua sumbu yang sengaja dipisah:
 *
 *   ROLE  = APA yang boleh dilakukan (permission).
 *   SCOPE = DI MANA boleh dilakukan (users.scope_type + pivot user_vihara).
 *
 * Role yang sama bisa dipakai di tingkat yayasan maupun satu vihara; yang
 * membedakan jangkauannya adalah scope. Ini membuat "bendahara 2 vihara"
 * atau "pengawas seluruh yayasan" cukup diatur lewat data, tanpa role baru.
 */
class RbacSeeder extends Seeder
{
    /**
     * Canonical permission keys untuk Vihara Finance.
     * Format: <module>.<resource>.<action>. Mirrors the sidebar SECTIONS
     * layout in the frontend.
     */
    /**
     * Keterangan tiap hak, ditampilkan di matrix Admin -> Roles.
     *
     * Tanpa ini penyusun role harus menebak cakupan sebuah key — paling nyata
     * pada masters.manage, yang namanya tidak menjelaskan master apa saja
     * yang dicakup.
     */
    public const PERMISSION_DESCRIPTIONS = [
        'cash.view' => 'Lihat saldo & mutasi kas dan bank.',
        'cash.account.manage' => 'Kelola master rekening kas/bank.',
        'reconcile.view' => 'Lihat rekonsiliasi bank.',
        'reconcile.import' => 'Unggah rekening koran dan hapus barisnya.',
        'reconcile.match' => 'Cocokkan mutasi, termasuk reklasifikasi suspense 2310.',
        'reconcile.finalize' => 'Selesaikan (kunci) satu run rekonsiliasi.',
        'petty_cash.view' => 'Lihat saldo dan mutasi kas kecil.',
        'petty_cash.declare' => 'Catat penggunaan kas kecil, dan hapus yang masih draft.',
        'petty_cash.approve' => 'Setujui deklarasi kas kecil.',
        'petty_cash.replenish' => 'Isi kembali kas kecil.',
        'petty_cash.void' => 'Batalkan mutasi kas kecil terposting (jurnal pembalik).',
        'pembayaran.view' => 'Lihat pengeluaran.',
        'pembayaran.create' => 'Catat pengeluaran, dan hapus yang masih draft.',
        'pembayaran.approve' => 'Setujui / posting pengeluaran.',
        'pembayaran.void' => 'Batalkan pengeluaran terposting (jurnal pembalik).',
        'penerimaan.view' => 'Lihat penerimaan.',
        'penerimaan.create' => 'Catat penerimaan, dan hapus yang masih draft.',
        'penerimaan.approve' => 'Setujui / posting penerimaan.',
        'penerimaan.void' => 'Batalkan penerimaan terposting (jurnal pembalik).',
        'transaksi.view' => 'Buka menu Semua Transaksi (riwayat penerimaan + pengeluaran). Isinya tetap dibatasi jangkauan akses akun; mengunduh CSV butuh reports.export.',
        'reports.pl.view' => 'Lihat seluruh laporan ISAK 35 (posisi keuangan, penghasilan komprehensif, perubahan aset neto, arus kas, CALK), Laporan Penerimaan Dana, neraca saldo, dan Konsolidasi Yayasan. Konsolidasi tetap butuh jangkauan akses tingkat yayasan.',
        'reports.balance_sheet.view' => 'Lihat neraca ringkas.',
        'konsolidasi.view' => 'Buka menu Konsolidasi Yayasan — gabungan keuangan seluruh vihara dalam satu yayasan. Tetap butuh jangkauan akses tingkat yayasan: user berjangkauan Vihara tidak bisa melihatnya walau izin ini dicentang.',
        'reports.export' => 'Unduh laporan ke Excel.',
        'anggaran.view' => 'Lihat anggaran.',
        'anggaran.manage' => 'Susun dan ubah anggaran.',
        'tax.view' => 'Lihat rekap pajak.',
        'tax.compliance.manage' => 'Kelola kepatuhan pajak.',
        'journal.view' => 'Lihat jurnal dan buku besar.',
        'journal.create' => 'Buat jurnal manual, dan hapus yang masih draft.',
        'journal.approve' => 'Posting jurnal manual.',
        'journal.void' => 'Batalkan jurnal terposting (jurnal pembalik).',
        'entities.view' => 'Lihat daftar yayasan.',
        'entities.manage' => 'Tambah, ubah, hapus yayasan.',
        'users.manage' => 'Kelola pengguna dan jangkauan aksesnya.',
        'roles.manage' => 'Kelola role dan isi matrix ini.',
        'coa.view' => 'Lihat Chart of Accounts.',
        'coa.manage' => 'Ubah Chart of Accounts.',
        'masters.view' => 'Lihat master: vihara, akun kas/bank, yayasan, penerima (payee).',
        'masters.manage' => 'Kelola master: vihara (termasuk verifikasi), rekening bank vihara, dan PIC kas kecil.',
        'km.map' => 'Petakan organisasi KalyanaMitta yang donasinya tertahan ke organisasi & yayasan. Melihat organisasi KM dari luar yayasan sendiri — khusus operator sistem.',
    ];

    /**
     * Hak yang SENGAJA disembunyikan dari matrix.
     *
     * period.* ada di katalog sejak awal tapi tidak dipakai di mana pun —
     * nol route, nol halaman, nol middleware. Yang benar-benar menjaga
     * periode adalah PeriodLockService, yang bekerja tanpa izin ini.
     * Menampilkannya membuat penyusun role mengira sudah mengatur sesuatu.
     * Dibuka kembali bila fitur Tutup Buku jadi dikerjakan.
     */
    public const HIDDEN_PERMISSIONS = [
        'period.view',
        'period.close',
        'period.reopen',
    ];

    public const PERMISSIONS = [
        // Kas & Bank — multi-rekening
        'cash.view',
        'cash.account.manage',              // CRUD master rekening

        // Rekonsiliasi
        'reconcile.view',
        'reconcile.import',                 // upload rek koran
        'reconcile.match',                  // match / mark cocok
        'reconcile.finalize',               // selesaikan periode

        // Petty Cash
        'petty_cash.view',
        'petty_cash.declare',               // submit deklarasi pengeluaran
        'petty_cash.approve',
        'petty_cash.replenish',             // isi kembali imprest
        'petty_cash.void',

        // Pembayaran (operasional out)
        'pembayaran.view',
        'pembayaran.create',
        'pembayaran.approve',
        'pembayaran.void',                 // batalkan yg sudah terposting

        // Penerimaan (dana in)
        'penerimaan.view',
                'transaksi.view',
        'penerimaan.create',
        'penerimaan.approve',
        'penerimaan.void',

        // Riwayat transaksi gabungan (menu Semua Transaksi)
        'transaksi.view',

        // Laporan keuangan
        'reports.pl.view',
        'reports.balance_sheet.view',
        'reports.export',                   // unduh Excel
        'konsolidasi.view',                 // menu Konsolidasi Yayasan

        // Anggaran (budget per vihara per tahun)
        'anggaran.view',
        'anggaran.manage',

        // Pajak & komisi
        'tax.view',
        'tax.compliance.manage',

        // Jurnal & buku besar
        'journal.view',
        'journal.create',
        'journal.approve',
        'journal.void',

        // Accounting period (close / reopen)
        'period.view',
        'period.close',
        'period.reopen',

        // Yayasan (entity) — puncak hirarki tenant
        'entities.view',
        'entities.manage',

        // Admin
        'users.manage',
        'roles.manage',
        'coa.view',
        'coa.manage',
        'masters.view',
        'masters.manage',

        // Pemetaan organisasi KalyanaMitta (operator sistem saja)
        'km.map',
    ];

    /**
     * `default_scope` hanya anjuran untuk form tambah pengguna — bukan
     * penegakan. Penegakan sesungguhnya ada di users.scope_type.
     */
    public const ROLES = [
        'superadmin' => [
            'description' => 'Admin tertinggi — lintas yayasan, seluruh vihara, termasuk pengaturan RBAC.',
            'default_scope' => User::SCOPE_GLOBAL,
            'permissions' => '*',
        ],
        'admin_yayasan' => [
            'description' => 'Admin satu yayasan — mengelola transaksi, laporan, dan anggaran yayasannya sendiri. Tidak menyentuh bagan akun, yayasan, pengguna, maupun definisi role.',
            'default_scope' => User::SCOPE_ENTITY,
            // Disempitkan ke 26 key sheet Permission penguji (ENV-C v2).
            // Sebelumnya role ini praktis setara admin tertinggi: ia memegang
            // coa.manage, entities.manage, users.manage, masters.manage, dan
            // period.close/reopen. Sheet menempatkan semua itu di Super Admin /
            // Admin Teratas, dan Matriks Menu menulis Chart of Accounts, Users,
            // Entities, Vihara "Tidak tampil" untuk Admin Yayasan.
            //
            // Satu tambahan di luar 26 key: transaksi.view. Sheet Permission
            // memang tidak punya key untuk menu Semua Transaksi (di Mapping
            // v1→v2 menu itu dipetakan ke pembayaran.view + penerimaan.view),
            // tapi Matriks Menu menulis Semua Transaksi = "Penuh" untuk Admin
            // Yayasan. Di sistem ini menunya punya key sendiri (FV-28), jadi
            // key itu yang diberikan. konsolidasi.view TIDAK diberikan —
            // Matriks Menu menulisnya "Tidak tampil" untuk role ini.
            'permissions' => [
                'cash.view',
                'reconcile.view', 'reconcile.import', 'reconcile.match', 'reconcile.finalize',
                'petty_cash.view', 'petty_cash.declare', 'petty_cash.approve', 'petty_cash.replenish',
                'pembayaran.view', 'pembayaran.create', 'pembayaran.approve',
                'penerimaan.view', 'penerimaan.create', 'penerimaan.approve',
                'reports.pl.view', 'reports.balance_sheet.view', 'reports.export',
                'anggaran.view', 'anggaran.manage',
                'tax.view', 'tax.compliance.manage',
                'journal.view', 'journal.create',
                'period.view',
                'coa.view',
                'transaksi.view',
            ],
        ],
        'pengawas_yayasan' => [
            'description' => 'Pengawas/auditor tingkat yayasan — baca saja, tapi melihat SELURUH vihara di yayasannya termasuk konsolidasi.',
            'default_scope' => User::SCOPE_ENTITY,
            'permissions' => [
                'cash.view',
                'reconcile.view',
                'petty_cash.view',
                'pembayaran.view',
                'penerimaan.view',
                'transaksi.view',
                'journal.view',
                'reports.pl.view', 'reports.balance_sheet.view', 'reports.export',
                'konsolidasi.view',
                'anggaran.view',
                'tax.view',
                'period.view',
                'entities.view',
                'coa.view', 'masters.view',
            ],
        ],
        'bendahara' => [
            'description' => 'Day-to-day operasional — input pembayaran/penerimaan, deklarasi petty cash. Biasanya dibatasi ke satu atau beberapa vihara.',
            'default_scope' => User::SCOPE_VIHARA,
            'permissions' => [
                'cash.view',
                'reconcile.view', 'reconcile.import',
                'petty_cash.view', 'petty_cash.declare',
                'pembayaran.view', 'pembayaran.create',
                'penerimaan.view',
                'transaksi.view', 'penerimaan.create',
                'journal.view',
                'reports.pl.view', 'reports.balance_sheet.view',
                'anggaran.view', 'anggaran.manage',
                'period.view',
                'entities.view',
                'coa.view', 'masters.view',
            ],
        ],
        'approver' => [
            'description' => 'Approval & reconciliation — approve pembayaran/petty cash, finalize rekonsiliasi.',
            'default_scope' => User::SCOPE_VIHARA,
            'permissions' => [
                'cash.view',
                'reconcile.view', 'reconcile.match', 'reconcile.finalize',
                'petty_cash.view', 'petty_cash.approve', 'petty_cash.replenish',
                'pembayaran.view', 'pembayaran.approve',
                'penerimaan.view',
                'transaksi.view', 'penerimaan.approve',
                'journal.view', 'journal.approve',
                'reports.pl.view', 'reports.balance_sheet.view', 'reports.export',
                'anggaran.view',
                'tax.view',
                'period.view', 'period.close',
                'entities.view',
                'coa.view', 'masters.view',
            ],
        ],
        // ── Lima role dari matriks penguji (Test scenario Finance Vihara v2.1 +
        // User_Role_Permission_ENV-C v2). Daftar izinnya diturunkan langsung
        // dari kolom ✓/✗ sheet Permission; jumlahnya dicocokkan dengan baris
        // "Jumlah key ✓" di sheet itu (33 / 16 / 26 / 13).
        //
        // Role lama (bendahara, approver, viewer, pengawas_yayasan) sengaja
        // DIBIARKAN: akun produksi masih memakainya, dan menghapusnya akan
        // mencabut akses orang yang sedang bekerja.
        'admin_teratas' => [
            'description' => 'Satu tingkat di bawah superadmin: seluruh yayasan dan vihara, tapi tidak mengubah definisi role, yayasan, maupun bagan akun.',
            'default_scope' => User::SCOPE_GLOBAL,
            'permissions' => [
                'cash.view', 'cash.account.manage',
                'reconcile.view', 'reconcile.import', 'reconcile.match', 'reconcile.finalize',
                'petty_cash.view', 'petty_cash.declare', 'petty_cash.approve', 'petty_cash.replenish',
                'pembayaran.view', 'pembayaran.create', 'pembayaran.approve',
                'penerimaan.view', 'penerimaan.create', 'penerimaan.approve',
                'reports.pl.view', 'reports.balance_sheet.view', 'reports.export',
                'anggaran.view', 'anggaran.manage',
                'tax.view', 'tax.compliance.manage',
                'journal.view', 'journal.create', 'journal.approve',
                'period.view', 'period.close',
                'entities.view',
                'users.manage',
                'coa.view',
                'masters.view', 'masters.manage',
                // Di luar 37 key sheet: menu Semua Transaksi & Konsolidasi
                // punya izinnya sendiri di sistem ini (FV-28, FV-32), dan
                // pembatalan transaksi memang ada key-nya — itu yang dicari
                // temuan T-01, dan menurut usulan P-15 hanya untuk dua role
                // teratas.
                'transaksi.view', 'konsolidasi.view',
                'pembayaran.void', 'penerimaan.void', 'journal.void', 'petty_cash.void',
            ],
        ],
        'admin_konsolidasi' => [
            'description' => 'Melihat seluruh yayasan dan melakukan rekonsiliasi, tanpa boleh mencatat atau mengubah transaksi.',
            'default_scope' => User::SCOPE_GLOBAL,
            'permissions' => [
                'cash.view',
                'reconcile.view', 'reconcile.import', 'reconcile.match', 'reconcile.finalize',
                'petty_cash.view',
                'pembayaran.view',
                'penerimaan.view',
                'reports.pl.view', 'reports.balance_sheet.view', 'reports.export',
                'anggaran.view',
                'tax.view',
                'journal.view',
                'period.view',
                'coa.view',
                'transaksi.view', 'konsolidasi.view',
            ],
        ],
        'admin_vihara' => [
            'description' => 'Mencatat transaksi viharanya sendiri. Tidak melihat vihara lain maupun unit Umum yayasan.',
            'default_scope' => User::SCOPE_VIHARA,
            'permissions' => [
                'cash.view',
                'petty_cash.view', 'petty_cash.declare', 'petty_cash.replenish',
                'pembayaran.view', 'pembayaran.create',
                'penerimaan.view', 'penerimaan.create',
                'reports.pl.view', 'reports.balance_sheet.view', 'reports.export',
                'anggaran.view',
                'coa.view',
                'transaksi.view',
            ],
        ],
        'viewer' => [
            'description' => 'Read-only — dashboards + reports untuk stakeholder / auditor vihara.',
            'default_scope' => User::SCOPE_VIHARA,
            'permissions' => [
                'cash.view',
                'reconcile.view',
                'petty_cash.view',
                'pembayaran.view',
                'penerimaan.view',
                'transaksi.view',
                'journal.view',
                'reports.pl.view', 'reports.balance_sheet.view',
                'anggaran.view',
                'tax.view',
                'period.view',
                'entities.view',
                'coa.view', 'masters.view',
            ],
        ],
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $key) {
            Permission::firstOrCreate(['name' => $key, 'guard_name' => 'web']);
        }

        foreach (self::ROLES as $name => $config) {
            $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            $role->syncPermissions($config['permissions'] === '*' ? self::PERMISSIONS : $config['permissions']);
        }

        $entityId = Entity::where('code', 'YDI')->value('id');
        $vvg = Vihara::where('code', 'VVG')->value('id');
        $vbm = Vihara::where('code', 'VBM')->value('id');
        $vad = Vihara::where('code', 'VAD')->value('id');

        // Demo users — ganti password setelah deploy. Sengaja mencakup
        // setiap tingkat hirarki supaya isolasi bisa dibuktikan.
        $demo = [
            // Admin tertinggi: lintas yayasan.
            ['email' => 'admin@vihara.test', 'name' => 'Admin Sistem', 'role' => 'superadmin',
                'scope' => User::SCOPE_GLOBAL, 'viharas' => []],

            // Tingkat yayasan: seluruh vihara YDI.
            ['email' => 'yayasan@ydi.test', 'name' => 'Admin Yayasan YDI', 'role' => 'admin_yayasan',
                'scope' => User::SCOPE_ENTITY, 'viharas' => []],
            ['email' => 'pengawas@ydi.test', 'name' => 'Pengawas YDI', 'role' => 'pengawas_yayasan',
                'scope' => User::SCOPE_ENTITY, 'viharas' => []],

            // Tingkat vihara tunggal.
            ['email' => 'bendahara@vvg.test', 'name' => 'Bendahara VVG', 'role' => 'bendahara',
                'scope' => User::SCOPE_VIHARA, 'viharas' => [$vvg]],
            ['email' => 'approver@vvg.test', 'name' => 'Approver VVG', 'role' => 'approver',
                'scope' => User::SCOPE_VIHARA, 'viharas' => [$vvg]],
            ['email' => 'viewer@vvg.test', 'name' => 'Viewer VVG', 'role' => 'viewer',
                'scope' => User::SCOPE_VIHARA, 'viharas' => [$vvg]],

            // Vihara lain — pembanding untuk membuktikan isolasi.
            ['email' => 'bendahara@vbm.test', 'name' => 'Bendahara VBM', 'role' => 'bendahara',
                'scope' => User::SCOPE_VIHARA, 'viharas' => [$vbm]],

            // Beberapa vihara sekaligus (VVG + VAD, tanpa VBM).
            ['email' => 'bendahara.multi@ydi.test', 'name' => 'Bendahara VVG+VAD', 'role' => 'bendahara',
                'scope' => User::SCOPE_VIHARA, 'viharas' => [$vvg, $vad]],

            // Lima role matriks penguji — satu akun per role baru, supaya
            // skenario ENV-C bisa dijalankan apa adanya.
            ['email' => 'admin.teratas@ydi.test', 'name' => 'Admin Teratas', 'role' => 'admin_teratas',
                'scope' => User::SCOPE_GLOBAL, 'viharas' => []],
            ['email' => 'admin.konsolidasi@ydi.test', 'name' => 'Admin Konsolidasi', 'role' => 'admin_konsolidasi',
                'scope' => User::SCOPE_GLOBAL, 'viharas' => []],
            ['email' => 'admin.vihara@vvg.test', 'name' => 'Admin Vihara VVG', 'role' => 'admin_vihara',
                'scope' => User::SCOPE_VIHARA, 'viharas' => [$vvg]],
            // Akun uji nonaktif (C-ADM-05). Dibuat nonaktif sejak awal;
            // seeder tidak pernah mengubah status akun yang sudah ada.
            ['email' => 'uji.nonaktif@vvg.test', 'name' => 'Uji Nonaktif', 'role' => 'admin_vihara',
                'scope' => User::SCOPE_VIHARA, 'viharas' => [$vvg], 'active' => false],
        ];

        foreach ($demo as $u) {
            $user = User::firstOrNew(['email' => $u['email']]);

            // PASSWORD HANYA DISET SAAT AKUN BARU DIBUAT.
            //
            // Sebelumnya blok ini memakai updateOrCreate dengan
            // Hash::make('password') di dalamnya, sehingga MENJALANKAN SEEDER
            // DI INSTANCE YANG SUDAH HIDUP mengembalikan password seluruh
            // akun ke 'password'. Itu benar-benar terjadi di produksi: seeder
            // dijalankan untuk menambah permission baru, dan password yang
            // sudah diamankan ikut tertimpa.
            //
            // Seeder harus aman dijalankan ulang. Menambah permission atau
            // role tidak boleh menyentuh kredensial yang sudah ada.
            if (! $user->exists) {
                $user->password = Hash::make('password');
                $user->email_verified_at = now();
            }
        // Status aktif hanya diset saat akun dibuat — menjalankan seeder
        // di instance hidup tidak boleh menghidupkan kembali akun yang
        // sengaja dinonaktifkan admin.
        if (! $user->exists) {
            $user->active = $u['active'] ?? true;
        }

            $user->name = $u['name'];
            $user->entity_id = $entityId;
            $user->scope_type = $u['scope'];
            $user->save();

            $user->syncRoles([$u['role']]);
            $user->viharas()->sync(array_values(array_filter($u['viharas'])));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
