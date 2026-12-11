<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Activity Log module (2026-12-11):
 *  - activity_log.parent_type / parent_id: the document a line belongs to (an order line -> its
 *    order), so the history under a document also lists changes to its lines
 *  - index on created_at (the log page lists newest first and filters by date)
 *  - permissions activity_log_access (Activity Log page + change history under records) and
 *    activity_log_show (open one entry). Only the Admin role gets them here; other roles get them
 *    under Settings > Roles & Permissions.
 */
return new class extends Migration
{
    private array $permissions = ['activity_log_access', 'activity_log_show'];

    private function table(): string
    {
        return config('activitylog.table_name', 'activity_log');
    }

    public function up(): void
    {
        $table = $this->table();
        if (! Schema::hasColumn($table, 'parent_id')) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('parent_type')->nullable()->after('subject_id');
                $t->unsignedBigInteger('parent_id')->nullable()->after('parent_type');
                $t->index(['parent_type', 'parent_id'], 'activity_log_parent_index');
                $t->index('created_at', 'activity_log_created_at_index');
            });
        }

        $adminRoleId = DB::table('roles')->where('id', 1)->value('id');
        foreach ($this->permissions as $name) {
            if (! DB::table('permissions')->where('name', $name)->exists()) {
                DB::table('permissions')->insert(['name' => $name, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            }
            $permissionId = DB::table('permissions')->where('name', $name)->value('id');
            if ($adminRoleId && ! DB::table('permission_role')->where('role_id', $adminRoleId)->where('permission_id', $permissionId)->exists()) {
                DB::table('permission_role')->insert(['role_id' => $adminRoleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', $this->permissions)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        $table = $this->table();
        if (Schema::hasColumn($table, 'parent_id')) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex('activity_log_parent_index');
                $t->dropIndex('activity_log_created_at_index');
                $t->dropColumn(['parent_type', 'parent_id']);
            });
        }
    }
};
