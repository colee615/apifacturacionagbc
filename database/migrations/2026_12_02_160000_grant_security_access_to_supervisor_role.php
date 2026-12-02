<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')
            || ! Schema::hasTable('permissions')
            || ! Schema::hasTable('role_permission')
            || ! Schema::hasTable('views_access')
            || ! Schema::hasTable('role_view')) {
            return;
        }

        $roleId = DB::table('roles')->where('slug', 'supervisor')->value('id');

        if (! $roleId) {
            return;
        }

        $now = now();
        $permissionId = DB::table('permissions')->where('slug', 'rbac.manage')->value('id');

        if (! $permissionId) {
            $permissionId = DB::table('permissions')->insertGetId([
                'name' => 'Administrar roles y permisos',
                'slug' => 'rbac.manage',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $viewId = DB::table('views_access')->where('slug', 'seguridad')->value('id');

        if (! $viewId) {
            $viewId = DB::table('views_access')->insertGetId([
                'name' => 'Seguridad',
                'slug' => 'seguridad',
                'route' => '/panel/seguridad/',
                'description' => 'Administración de roles, permisos y vistas.',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $scopedPermissions = [
            'integration.tokens.manage' => 'Administrar integraciones',
            'ventas.anulacion.guard.manage' => 'Configurar bloqueo global de anulaciones',
        ];

        foreach ($scopedPermissions as $slug => $name) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $name,
                'slug' => $slug,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $rolesWithRbacManagement = DB::table('role_permission')
            ->join('roles', 'roles.id', '=', 'role_permission.role_id')
            ->where('role_permission.permission_id', $permissionId)
            ->where('roles.slug', '<>', 'supervisor')
            ->pluck('roles.id');

        foreach ($rolesWithRbacManagement as $existingRoleId) {
            foreach (array_keys($scopedPermissions) as $slug) {
                $scopedPermissionId = DB::table('permissions')->where('slug', $slug)->value('id');

                if ($scopedPermissionId) {
                    DB::table('role_permission')->insertOrIgnore([
                        'role_id' => $existingRoleId,
                        'permission_id' => $scopedPermissionId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        DB::table('role_permission')->insertOrIgnore([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('role_view')->insertOrIgnore([
            'role_id' => $roleId,
            'view_access_id' => $viewId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles')
            || ! Schema::hasTable('permissions')
            || ! Schema::hasTable('role_permission')
            || ! Schema::hasTable('views_access')
            || ! Schema::hasTable('role_view')) {
            return;
        }

        $roleId = DB::table('roles')->where('slug', 'supervisor')->value('id');
        $permissionId = DB::table('permissions')->where('slug', 'rbac.manage')->value('id');
        $viewId = DB::table('views_access')->where('slug', 'seguridad')->value('id');
        $scopedPermissionIds = DB::table('permissions')
            ->whereIn('slug', ['integration.tokens.manage', 'ventas.anulacion.guard.manage'])
            ->pluck('id');

        if ($scopedPermissionIds->isNotEmpty()) {
            DB::table('role_permission')->whereIn('permission_id', $scopedPermissionIds)->delete();
            DB::table('permissions')->whereIn('id', $scopedPermissionIds)->delete();
        }

        if ($roleId && $permissionId) {
            DB::table('role_permission')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->delete();
        }

        if ($roleId && $viewId) {
            DB::table('role_view')
                ->where('role_id', $roleId)
                ->where('view_access_id', $viewId)
                ->delete();
        }
    }
};
