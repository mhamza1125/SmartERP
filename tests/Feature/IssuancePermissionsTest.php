<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Stock;
use App\Models\User;
use App\Repositories\GeneralIssuanceRepository;
use App\Repositories\StockItemRepository;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Machine Material Issuance and General Issuance have their own permissions (machine_issuances_*,
 * general_issuances_*), separate from PTC & Issuances (issuances_*). User decision 2026-12-15.
 */
class IssuancePermissionsTest extends TestCase
{
    use DatabaseTransactions;

    private function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Issuance perm test '.uniqid()]);
        foreach (DB::table('permissions')->whereIn('name', $permissions)->pluck('id') as $id) {
            DB::table('permission_role')->insert(['role_id' => $role->id, 'permission_id' => $id]);
        }
        $this->assertCount(count($permissions), DB::table('permission_role')->where('role_id', $role->id)->get(), 'all permission names exist');

        return User::create(['name' => 'Perm Tester', 'email' => uniqid().'@test.local', 'password' => 'secret123', 'role_id' => $role->id]);
    }

    private function all(string $module): array
    {
        return array_map(fn ($a) => "{$module}_{$a}", ['access', 'show', 'create', 'edit', 'delete']);
    }

    /** A machine issuance and a general issuance to open (made as the admin). */
    private function documents(): array
    {
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $repo = app(StockItemRepository::class);
        $materialId = 0;
        foreach (DB::table('materials')->orderBy('material_id')->pluck('material_id') as $id) {
            if ($repo->materialStock((int) $id) >= 2) {
                $materialId = (int) $id;
                break;
            }
        }
        if (! $materialId) {
            $this->markTestSkipped('needs a material in stock');
        }
        $machineId = Stock::create([
            'stock_no' => 'ZZMM-'.uniqid(), 'stock_type' => 2, 'stock_status' => Stock::STATUS_MACHINE_MATERIAL, 'order_id' => 0,
            'table_name' => 'employee', 'employee_id' => (int) DB::table('employees')->value('employee_id'),
            'machine_id' => (int) DB::table('machines')->value('machine_id'), 'stock_date' => now()->toDateString(), 'issue_for' => 0, 'created_by' => auth()->id(),
        ])->stock_id;
        $generalId = app(GeneralIssuanceRepository::class)->store([
            'stock_date' => now()->toDateString(), 'issued_to' => '', 'order_id' => 0, 'lines' => [['material_id' => $materialId, 'quantity' => 1]],
        ]);

        return [$machineId, $generalId];
    }

    public function test_the_two_modules_are_listed_separately_on_roles_and_permissions(): void
    {
        $modules = collect(PermissionCatalog::SECTIONS)->collapse();
        $this->assertSame('Machine Material Issuance', $modules['machine_issuances'][0]);
        $this->assertSame('General Issuance', $modules['general_issuances'][0]);
        $this->assertStringNotContainsString('machine', strtolower($modules['issuances'][1]));
        foreach (array_merge($this->all('machine_issuances'), $this->all('general_issuances')) as $name) {
            $this->assertTrue(DB::table('permissions')->where('name', $name)->exists(), "$name exists");
        }

        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->orderBy('id')->firstOrFail());
        $roleId = DB::table('roles')->where('id', '!=', User::ROLE_ADMIN)->value('id');
        $this->get(route('role.edit', $roleId))->assertOk()->assertSee('Machine Material Issuance')->assertSee('General Issuance');
    }

    public function test_ptc_permissions_no_longer_open_machine_or_general_issuance(): void
    {
        [$machineId, $generalId] = $this->documents();
        $this->actingAs($this->userWith($this->all('issuances')));

        $this->get(route('ptc'))->assertOk();
        $this->get(route('dashboard'))->assertOk()->assertDontSee(route('missue'))->assertDontSee(route('generalIssuance'));
        foreach ([route('missue'), route('mstock.add'), route('mstock.show', $machineId), route('mstock.edit', $machineId), route('missue.print', $machineId),
            route('generalIssuance'), route('generalIssuance.add'), route('generalIssuance.show', $generalId), route('print.generalIssuance', $generalId)] as $url) {
            $this->assertSame(403, $this->get($url)->getStatusCode(), $url);
        }
        $this->assertSame(403, $this->getJson(route('stock.deleteCheck', $machineId))->getStatusCode(), 'machine issuance delete check');
        $this->assertSame(403, $this->delete(route('stock.destroy', $machineId), ['confirmed' => 1])->getStatusCode());
    }

    public function test_machine_issuance_permissions_open_only_machine_issuance(): void
    {
        [$machineId, $generalId] = $this->documents();
        $this->actingAs($this->userWith($this->all('machine_issuances')));

        $this->get(route('dashboard'))->assertOk()->assertSee(route('missue'))->assertDontSee(route('generalIssuance'));
        foreach ([route('missue'), route('mstock.add'), route('mstock.show', $machineId), route('mstock.edit', $machineId), route('missue.print', $machineId)] as $url) {
            $this->get($url)->assertOk();
        }
        $this->getJson(route('stock.deleteCheck', $machineId))->assertOk();
        $this->assertSame(403, $this->get(route('ptc'))->getStatusCode());
        $this->assertSame(403, $this->get(route('generalIssuance'))->getStatusCode());

        // The machine pages open machine issuances only, not other documents
        $this->assertSame(404, $this->get(route('mstock.show', $generalId))->getStatusCode());
        $this->assertSame(404, $this->get(route('mstock.edit', $generalId))->getStatusCode());

        $this->delete(route('stock.destroy', $machineId), ['confirmed' => 1])->assertSessionMissing('fails');
        $this->assertNull(Stock::find($machineId));
    }

    public function test_general_issuance_permissions_open_only_general_issuance(): void
    {
        [$machineId, $generalId] = $this->documents();
        $this->actingAs($this->userWith($this->all('general_issuances')));

        $this->get(route('dashboard'))->assertOk()->assertSee(route('generalIssuance'))->assertDontSee(route('missue'));
        foreach ([route('generalIssuance'), route('generalIssuance.add'), route('generalIssuance.show', $generalId),
            route('generalIssuance.edit', $generalId), route('generalIssuance.return.add', $generalId), route('print.generalIssuance', $generalId)] as $url) {
            $this->get($url)->assertOk();
        }
        $this->assertSame(403, $this->get(route('ptc'))->getStatusCode());
        $this->assertSame(403, $this->get(route('missue'))->getStatusCode());

        // View only: no create / delete
        $this->actingAs($this->userWith(['general_issuances_access', 'general_issuances_show']));
        $this->get(route('generalIssuance.show', $generalId))->assertOk()->assertDontSee(route('generalIssuance.edit', $generalId));
        $this->assertSame(403, $this->get(route('generalIssuance.add'))->getStatusCode());
        $this->assertSame(403, $this->delete(route('generalIssuance.destroy', $generalId), ['confirmed' => 1])->getStatusCode());
    }
}
