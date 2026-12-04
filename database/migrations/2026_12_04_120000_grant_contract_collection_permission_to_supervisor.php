<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION = 'ventas.contratos.cobros';

    public function up(): void
    {
        DB::transaction(function () {
            $now = now();
            DB::table('permissions')->insertOrIgnore([
                'name' => 'Gestionar notas y cobros de Servicios contrato',
                'slug' => self::PERMISSION,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $supervisorId = DB::table('roles')->where('slug', 'supervisor')->value('id');
            if ($supervisorId === null) {
                return;
            }

            $permissionId = DB::table('permissions')->where('slug', self::PERMISSION)->value('id');
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => $supervisorId,
                'permission_id' => $permissionId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        DB::table('permissions')->where('slug', self::PERMISSION)->delete();
    }
};
