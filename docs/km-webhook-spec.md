# KM Finance → Vihara Finance Webhook Spec

Kontrak integrasi machine-to-machine antara **KM Finance (KalyanaMitta)** sebagai
pengirim dan **Vihara Finance API** sebagai penerima. Tim KM Finance
mengimplementasikan sender berdasarkan dokumen ini.

Base URL (dev): `http://localhost:8500`

## Autentikasi

Semua request memakai shared secret di header:

```
Authorization: Bearer <KM_WEBHOOK_TOKEN>
Content-Type: application/json
Accept: application/json
```

- Token disimpan di env `KM_WEBHOOK_TOKEN` di kedua sisi (generate:
  `openssl rand -hex 32`).
- Token salah/absen → `401 {"message":"Unauthenticated."}`.
- Endpoint webhook berada **di luar** auth Sanctum — tidak butuh user login.

## Prinsip umum

- **Idempotent** — KM boleh retry request yang timeout/gagal. Event yang sudah
  pernah diproses dijawab `200` dengan `"already_processed": true` (bukan error),
  tanpa efek samping ganda.
- **Kode bentrok ditolak** — `ref` yang sudah dipakai donasi/group **lain**
  (juga yang masih ditahan) bukan kiriman ulang: dijawab `422` dan tidak dicatat.
- **Validasi gagal** → `422` dengan bentuk standar Laravel:
  `{"message": "...", "errors": {"field": ["..."]}}`.
- Semua timestamp dikirim ISO-8601 dengan offset (mis. `2026-07-15T08:00:00+07:00`).
  Tanggal buku (jurnal) diambil dari tanggal timestamp tsb dalam **Asia/Jakarta**.
- **Vihara dikenali lewat `vihara_ulid`** (ULID organisasi di KalyanaMitta =
  `viharas.ulid` di Finance KM), bukan kode. Kode V-NNN dinomori sendiri oleh
  Finance KM dan Vihara Finance, jadi kodenya boleh berbeda. Lihat
  [Pencocokan vihara](#pencocokan-vihara).

## Pencocokan vihara

Field vihara di kedua event: `vihara_ulid`, `vihara_code`, `vihara_name`.

1. `vihara_ulid` sudah tertaut ke sebuah vihara (`viharas.km_ulid`, diisi di
   Master Vihara) → vihara itu. `vihara_code` diabaikan.
2. ULID belum tertaut, tapi ada vihara dengan `code` = `vihara_code` **dan**
   nama sama (`vihara_name`, abaikan besar-kecil & spasi) yang belum tertaut →
   vihara itu, dan ULID-nya ditautkan otomatis.
3. Selain itu → **event ditahan** (organisasi KM belum dipetakan). Satu
   environment Finance Organisasi bisa berisi beberapa yayasan dan payload KM
   tidak menyebut yayasan, jadi organisasi **tidak** dibuat otomatis. Event
   disimpan di `km_pending_events` dan dijawab `202` (lihat di bawah). Admin
   global memetakan ULID itu di Master Organisasi — tautkan ke organisasi yang
   ada, atau buat organisasi baru di yayasan yang dipilih — lalu semua event
   yang tertahan diproses sesuai urutan masuk.

Selama masih ada event ULID itu yang **menunggu**, event baru dari ULID yang
sama **ikut ditahan**, supaya urutan paid → settlement terjaga. Event yang
gagal saat diproses ulang tidak menahan event lain; admin memprosesnya ulang
atau menolaknya satu per satu. Penolakan berlaku per event: event yang
ditolak lalu dikirim ulang tetap dijawab `202` dengan `pending_status:
"ditolak"`, sedangkan event baru dari organisasi itu ditahan seperti biasa.

`202` — ditahan (bagi KM ini sukses; jangan kirim ulang):

```json
{
  "pending": true,
  "already_pending": false,
  "pending_event_id": 12,
  "pending_status": "menunggu",
  "message": "Organisasi KM belum dipetakan di Finance Organisasi; event disimpan dan diproses setelah dipetakan."
}
```

Event dengan `ref` yang sama dikirim ulang → `202` dengan `already_pending: true`.
`ref` sama tetapi donasinya (`km_donation_id` / `km_donation_ids`) lain → `422`.

Tanpa `vihara_ulid` (payload lama, masa peralihan) → dicari lewat
`vihara_code` saja; kode tak terdaftar → `422`.

Penerimaan & jurnal dicatat di yayasan (`entity_id`) milik vihara tersebut.

## Kelompok program

`donation.name` (nama produk KM) dikelompokkan otomatis oleh Finance
Organisasi: tanggal, tahun, "Minggu/Sesi ke-N", pola "13-12", dan awalan
"Donasi" dibuang, lalu dicocokkan ke kelompok yang sudah ada (sama persis
atau mirip ≥ 90%), atau dibuatkan kelompok baru. Contoh: "Donasi Puja Bakti
10 Desember 2026", "Puja Bakti Minggu 6", dan "Puja Bakti 13-12" masuk
kelompok **Puja Bakti**. Nama asli tetap disimpan sebagai sesi. Respons
`201` memuat `"program": "Puja Bakti"`. Operator dapat menggabungkan atau
mengganti nama kelompok; penggabungan berlaku juga untuk donasi berikutnya.
Nama Penerimaan diisi dari master bila nama mentah atau nama kelompoknya
cocok dengan master pada kategori yang sama.

## Mapping kategori (WAJIB)

KM Finance harus mengirim **key kategori milik Vihara Finance** di field
`category`. Hanya 4 kategori dana yang diizinkan (suspense
`donasi_belum_teridentifikasi` **tidak** boleh dikirim via webhook):

| Key                | Label                                 | Akun kredit JE                        |
| ------------------ | ------------------------------------- | ------------------------------------- |
| `dana_operasional` | Dana Operasional (Tanpa Pembatasan)   | 4110 · Donasi KM — Tanpa Pembatasan   |
| `dana_paramita`    | Dana Paramita (Tanpa Pembatasan)      | 4110 · Donasi KM — Tanpa Pembatasan   |
| `dana_bhikkhu`     | Dana Bhikkhu (Dengan Pembatasan)      | 4120 · Donasi KM — Dengan Pembatasan  |
| `dana_perayaan`    | Dana Perayaan (Dengan Pembatasan)     | 4120 · Donasi KM — Dengan Pembatasan  |

> COA ISAK 35 v2: akun pendapatan donasi = **kanal × pembatasan** (41x0 via
> KM, 42x0 transfer bank, 43x0 tunai). Semua donasi via webhook memakai kanal
> KM (41x0); kategori dana menentukan tanpa/dengan pembatasan.

---

## 1. `POST /api/webhooks/km/donations/paid`

Dikirim saat sebuah donasi **berhasil dibayar** di payment gateway KM.
Vihara Finance otomatis membuat Penerimaan posted:
**Dr 1160 Piutang KalyanaMitta / Kr 4110 (TP) atau 4120 (DP)** sesuai kategori.

### Payload

```json
{
  "donation": {
    "km_donation_id": 123,
    "ref": "KM-DON-26071501",
    "vihara_ulid": "01KGRXPVEFPF1NHZ37505ZG3RD",
    "vihara_code": "V-001",
    "vihara_name": "Vihāra Vipassanā Giriratana",
    "category": "dana_bhikkhu",
    "name": "Dana Catupacaya",
    "donor_name": "Bpk. Surya",
    "amount": 500000,
    "paid_at": "2026-07-15T08:00:00+07:00"
  }
}
```

| Field            | Tipe            | Aturan                                                        |
| ---------------- | --------------- | ------------------------------------------------------------- |
| `km_donation_id` | integer         | wajib, PK donasi di KM Finance, unik                          |
| `ref`            | string ≤100     | wajib, referensi unik donasi                                  |
| `vihara_ulid`    | string(26)\|null | ULID organisasi KM — kunci pencocokan vihara (disarankan)   |
| `vihara_code`    | string\|null    | kode vihara di KM; wajib bila `vihara_ulid` kosong            |
| `vihara_name`    | string\|null    | nama organisasi di KM; ditampilkan saat admin memetakan       |
| `category`       | string          | wajib, salah satu 4 key `dana_*` di atas → selain itu `422`   |
| `name`           | string\|null    | opsional — nama transaksi (lihat catatan di bawah)            |
| `donor_name`     | string\|null    | opsional                                                       |
| `amount`         | number > 0      | wajib, rupiah                                                  |
| `paid_at`        | ISO-8601        | wajib                                                          |

**Catatan `name`:** dicocokkan ke master `transaction_names` (type `penerimaan`,
kategori sama, case-sensitive). Kalau **tidak** terdaftar, donasi **tetap
diterima** — nama raw disimpan di `km_donations.name`, tapi `penerimaan.name`
dikosongkan dan respons memuat `"name_matched": false`.

### Responses

`201` — diproses:

```json
{
  "km_donation_id": 123,
  "penerimaan_id": 45,
  "journal_entry_id": 90,
  "name_matched": true,
  "vihara_code": "VVG",
  "vihara_linked": false
}
```

`200` — donasi yang sama sudah pernah diproses (`km_donation_id` DAN `ref` sama):

```json
{ "already_processed": true, "km_donation_id": 123, "penerimaan_id": 45 }
```

`202` organisasi belum dipetakan (lihat Pencocokan vihara) · `401` token
salah · `422` validasi gagal (tanpa ULID & kode tak dikenal, kategori bukan
`dana_*`, amount ≤ 0, periode akuntansi sudah tutup buku; `ref` sudah dipakai
donasi lain, atau `km_donation_id` sudah tercatat dengan `ref` lain).

### Efek di Vihara Finance

- Baris `km_donations` status `paid`.
- Penerimaan posted `RCV-YYMMNNN`, method `auto_credit`, tujuan 1160,
  `reference` = `ref`, description `KalyanaMitta | {name} | {donor} | Paid`,
  dibuat oleh sistem (`created_by`/`posted_by` null).
- Journal entry posted: Dr 1160 / Kr 4110 (TP) atau 4120 (DP) sebesar `amount`.
- Muncul di Rekonsiliasi Piutang KalyanaMitta sebagai baris **Escrow**.

### Contoh curl

```bash
curl -s -X POST http://localhost:8500/api/webhooks/km/donations/paid \
  -H "Authorization: Bearer $KM_WEBHOOK_TOKEN" \
  -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{
    "donation": {
      "km_donation_id": 123,
      "ref": "KM-DON-26071501",
      "vihara_code": "VVG",
      "category": "dana_bhikkhu",
      "name": "Dana Catupacaya",
      "donor_name": "Bpk. Surya",
      "amount": 500000,
      "paid_at": "2026-07-15T08:00:00+07:00"
    }
  }'
```

---

## 2. `POST /api/webhooks/km/settlements`

Dikirim saat payment gateway **mencairkan (payout)** sekumpulan donasi paid ke
rekening bank vihara. Vihara Finance otomatis:

1. Membuat Pembayaran komisi posted (kategori `komisi_platform`):
   **Dr 7140 Beban Komisi / Kr 1160** sebesar `komisi` (dilewati kalau komisi 0).
2. Membuat JE transfer net: **Dr 1130 Bank Donasi / Kr 1160** sebesar `net`
   (akun debit mengikuti `coa_account_code` rekening yang match).
3. Menandai donasi-donasi tsb `settled`.

### Payload

```json
{
  "settlement": {
    "ref": "KM-STL-260715-VVG-01",
    "vihara_ulid": "01KGRXPVEFPF1NHZ37505ZG3RD",
    "vihara_code": "V-001",
    "vihara_name": "Vihāra Vipassanā Giriratana",
    "bank_account_number": "6280-3488-88",
    "gross": 1500000,
    "komisi": 15000,
    "net": 1485000,
    "settled_at": "2026-07-15T17:00:00+07:00",
    "km_donation_ids": [123, 124, 125]
  }
}
```

| Field                 | Tipe          | Aturan                                                                 |
| --------------------- | ------------- | ---------------------------------------------------------------------- |
| `ref`                 | string ≤100   | wajib, unik — kunci idempotensi                                        |
| `vihara_ulid`         | string(26)\|null | ULID organisasi KM (lihat Pencocokan vihara)                         |
| `vihara_code`         | string\|null  | kode vihara di KM; wajib bila `vihara_ulid` kosong                      |
| `vihara_name`         | string\|null  | nama organisasi di KM                                                   |
| `bank_account_number` | string        | wajib cocok dengan rekening aktif organisasi di Master Rekening (lihat catatan) |
| `gross`               | number > 0    | wajib, **harus** = Σ amount donasi di `km_donation_ids` → selain itu `422` |
| `komisi`              | number ≥ 0    | wajib                                                                   |
| `net`                 | number ≥ 0    | wajib, **harus** = `gross − komisi` → selain itu `422`                  |
| `settled_at`          | ISO-8601      | wajib                                                                   |
| `km_donation_ids`     | int[] min 1   | wajib — `km_donation_id` KM (bukan id internal Vihara Finance)          |

Validasi donasi (semua → `422`): setiap id harus dikenal (sudah pernah dikirim
via `donations/paid`), milik vihara yang sama, dan berstatus `paid` (belum
pernah di-settle).

**Catatan rekening:** `bank_account_number` dibandingkan digit-only
(`6280-3488-88` == `628034888 8`) terhadap rekening **aktif** organisasi itu di
Master Rekening Finance Organisasi. Harus cocok persis — tidak ada fallback.
Kosong / tidak cocok:

- dengan `vihara_ulid`: event **ditahan** (`202`, `pending_status: "gagal"`,
  `message` berisi alasannya) dan tidak dicatat. Admin membereskan rekeningnya
  (di Master Rekening atau di Finance KM) lalu memproses ulang dari panel event
  KM tertahan di Master Organisasi.
- tanpa `vihara_ulid` (payload lama): `422` dengan error
  `settlement.bank_account_number`.

Settlement yang tercatat hanya bisa dicocokkan di rekonsiliasi rekening
tujuannya itu.

### Responses

`201` — diproses:

```json
{
  "settlement_id": 7,
  "journal_entry_id": 95,
  "komisi_pembayaran_id": 31,
  "donations_settled": 3,
  "bank_matched": true
}
```

(`komisi_pembayaran_id` null kalau komisi 0; `journal_entry_id` null kalau net 0.)

`200` — `ref` sudah pernah diproses dengan `km_donation_ids` yang sama (urutan bebas):

```json
{
  "already_processed": true,
  "settlement_id": 7,
  "journal_entry_id": 95,
  "komisi_pembayaran_id": 31
}
```

`202` organisasi belum dipetakan · `401` token salah · `422` validasi gagal
(termasuk `ref` yang sudah dipakai settlement lain dengan donasi berbeda).

### Contoh curl

```bash
curl -s -X POST http://localhost:8500/api/webhooks/km/settlements \
  -H "Authorization: Bearer $KM_WEBHOOK_TOKEN" \
  -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{
    "settlement": {
      "ref": "KM-STL-260715-VVG-01",
      "vihara_code": "VVG",
      "bank_account_number": "6280-3488-88",
      "gross": 1500000,
      "komisi": 15000,
      "net": 1485000,
      "settled_at": "2026-07-15T17:00:00+07:00",
      "km_donation_ids": [123, 124, 125]
    }
  }'
```

---

## 3. `GET /api/webhooks/km/organizations/{vihara_ulid}/bank-accounts`

Rekening resmi organisasi di Master Rekening Finance Organisasi. Dipakai Finance
KM untuk mengisi rekening organisasinya dan untuk mengecek rekening tujuan
sebelum grouping/settle. Isinya **persis** rekening yang diterima sebagai
`bank_account_number` settlement: rekening aktif yang boleh dipakai organisasi
itu. Auth sama dengan webhook (Bearer `KM_WEBHOOK_TOKEN`).

Hanya ULID yang sudah tertaut ke organisasi (`viharas.km_ulid`); endpoint ini
tidak pernah menautkan otomatis.

`200` — tertaut:

```json
{
  "mapped": true,
  "vihara_code": "V-002",
  "vihara_name": "Pariyattidhamma STI",
  "accounts": [
    { "bank_name": "BCA", "account_number": "11223344", "account_holder": "Pariyattidhamma" }
  ]
}
```

`200` — belum tertaut: `{"mapped": false, "accounts": []}`

`401` token salah · `422` format ULID salah.

`account_number` apa adanya dari master; bandingkan digit-only.

---

## Alur akuntansi lengkap (contoh 1 donasi 500rb, komisi 5rb)

| Event               | Jurnal                                        |
| ------------------- | --------------------------------------------- |
| donations/paid      | Dr 1160 Piutang KalyanaMitta 500.000 / Kr 4120 500.000 |
| settlements: komisi | Dr 7140 Komisi 5.000 / Kr 1160 5.000          |
| settlements: net    | Dr 1130 Bank Donasi 495.000 / Kr 1160 495.000 |

Setelah settle penuh, saldo 1160 kembali 0 untuk donasi tsb. Status di layar
Rekonsiliasi Piutang KalyanaMitta (`GET /api/reconciliation/pg-clearing`): donasi paid
tampil **Escrow**, setelah settlement hilang dari pending dan terhitung di
`settled` + daftar `settlements`.

## Urutan pengiriman & retry (untuk implementor KM)

1. Kirim `donations/paid` **sesaat setelah** payment gateway mengonfirmasi paid.
2. Kirim `settlements` setelah payout PG cair — semua `km_donation_ids` di
   dalamnya harus sudah pernah dikirim paid (kalau belum → `422`, kirim ulang
   donasinya dulu).
3. Timeout/5xx → retry dengan payload identik (idempotent). Jangan mengubah
   `ref` saat retry.
4. `422` = bug data di sisi pengirim — jangan retry buta; perbaiki payload.
