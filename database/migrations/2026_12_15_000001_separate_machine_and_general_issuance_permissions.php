<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Machine Material Issuance and General Issuance get their own permissions (user decision
 * 2026-12-15); until now both used the PTC & Issuances ones (issuances_*).
 *
 * So nobody loses access on the day this runs, every role that has issuances_{action} also gets
 * machine_issuances_{action} and general_issuances_{action}. Take them away per role under
 * Settings > Roles & Permissions.
 */
return new class extends Migration
{
    private array $modules = ['machine_issuances', 'general_issuances'];

    private array $actions = ['access', 'show', 'create', 'edit', 'delete'];

    public function up(): void
    {
        $now = Carbon::now();
        foreach ($this->actions as $action) {
            $rolesWithIssuances = DB::table('permission_role')
                ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->where('permissions.name', "issuances_{$action}")
                ->pluck('permission_role.role_id');

            foreach ($this->modules as $module) {
                $name = "{$module}_{$action}";
                if (! DB::table('permissions')->where('name', $name)->exists()) {
                    DB::table('permissions')->insert(['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
                }
                $permissionId = DB::table('permissions')->where('name', $name)->value('id');
                foreach ($rolesWithIssuances as $roleId) {
                    if (! DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
                        DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        $names = [];
        foreach ($this->modules as $module) {
            foreach ($this->actions as $action) {
                $names[] = "{$module}_{$action}";
            }
        }
        $ids = DB::table('permissions')->whereIn('name', $names)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
