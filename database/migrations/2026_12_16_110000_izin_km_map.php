<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Izin `km.map`: memetakan organisasi KalyanaMitta yang belum dikenal.
 *
 * Panel pemetaan memperlihatkan organisasi KM dari luar yayasan pengguna,
 * jadi hanya untuk operator sistem (superadmin) — bukan admin milik
 * yayasan/organisasi. Lewat migration, bukan menjalankan ulang RbacSeeder,
 * supaya isi matrix role yang sudah diatur di instance hidup tidak tertimpa.
 */
return new class extends Migration
{
    public function up(): void
    {
        $perm = Permission::firstOrCreate(['name' => 'km.map', 'guard_name' => 'web']);
        if ($role = Role::where('name', 'superadmin')->where('guard_name', 'web')->first()) {
            $role->givePermissionTo($perm);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'km.map')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
