<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Sesi database harus memakai zona waktu aplikasi, apa pun zona bawaan
 * server Postgres-nya. Eloquent menyimpan waktu tanpa offset; kolom
 * timestamptz lalu menafsirkannya dengan zona sesi. Di server berzona UTC
 * (beta), waktu WIB jadi tersimpan 7 jam lebih maju.
 *
 * PGTZ meniru server berzona UTC: libpq memakainya sebagai zona sesi bawaan.
 */
class DatabaseTimezoneTest extends TestCase
{
    public function test_sesi_database_memakai_zona_waktu_aplikasi(): void
    {
        $lama = getenv('PGTZ');
        putenv('PGTZ=UTC');
        try {
            DB::purge();
            $zona = DB::selectOne('SHOW TIME ZONE')->TimeZone;
        } finally {
            $lama === false ? putenv('PGTZ') : putenv("PGTZ={$lama}");
            DB::purge();
        }

        $this->assertSame(config('app.timezone'), $zona);
    }
}
