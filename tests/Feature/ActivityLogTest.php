<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Role;
use App\Models\User;
use App\Support\ActivitySubjects;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Activity Log (Settings > Activity Log + history under record pages): model changes are recorded
 * with the user, lines are tied to their document, the pages show them, and only users with the
 * activity_log permissions see the log. Rolled back after each test.
 */
class ActivityLogTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        ActivitySubjects::flushCache();
        $admin = User::where('role_id', User::ROLE_ADMIN)->first();
        if (! $admin) {
            $this->markTestSkipped('Needs an admin user.');
        }
        $this->admin = $admin;
        $this->actingAs($admin);
    }

    public function test_create_update_and_delete_are_logged_with_the_user(): void
    {
        $category = Category::create(['name' => 'Activity Test Category', 'created_by' => $this->admin->id]);

        $created = ActivityLog::where('subject_type', Category::class)->where('subject_id', $category->getKey())->where('event', 'created')->first();
        $this->assertNotNull($created);
        $this->assertSame($this->admin->id, (int) $created->causer_id);
        $this->assertSame('settings', $created->log_name);
        $this->assertSame('Activity Test Category', $created->properties['attributes']['name']);
        $this->assertArrayNotHasKey('created_at', $created->properties['attributes']);

        $category->update(['name' => 'Activity Test Renamed']);
        $updated = ActivityLog::where('subject_type', Category::class)->where('subject_id', $category->getKey())->where('event', 'updated')->first();
        $this->assertSame(['name' => 'Activity Test Renamed'], $updated->properties['attributes']);
        $this->assertSame(['name' => 'Activity Test Category'], $updated->properties['old']);

        // Saving without a real change (timestamps only) writes nothing
        $before = ActivityLog::count();
        $category->touch();
        $this->assertSame($before, ActivityLog::count());

        $category->delete();
        $this->assertTrue(ActivityLog::where('subject_type', Category::class)->where('subject_id', $category->getKey())->where('event', 'deleted')->exists());
    }

    public function test_an_order_line_change_shows_in_the_order_history(): void
    {
        if (! ActivitySubjects::hasParentColumns()) {
            $this->markTestSkipped('Run migration 2026_12_11_000001 on smarterp_test first.');
        }
        $item = OrderItem::first();
        if (! $item) {
            $this->markTestSkipped('Needs an order with lines.');
        }
        $item->update(['quantity' => (float) $item->quantity + 1]);

        $entry = ActivityLog::where('subject_type', OrderItem::class)->where('subject_id', $item->getKey())->latest('id')->first();
        $this->assertSame(Order::class, $entry->parent_type);
        $this->assertSame((int) $item->order_id, (int) $entry->parent_id);

        $this->get(route('order.show', $item->order_id))
            ->assertOk()
            ->assertSee('Last change: Updated order line by', false)
            ->assertSee('activityHistoryList', false)
            ->assertSee(route('activityLog.index', ['record' => 'Order:'.$item->order_id]), false);

        $this->get(route('activityLog.index', ['record' => 'Order:'.$item->order_id]))
            ->assertOk()
            ->assertSee('Order Line')
            ->assertSee('Quantity');

        $this->get(route('activityLog.show', $entry->id))->assertOk()->assertSee('Before')->assertSee('After');
    }

    public function test_the_log_page_filters_and_validates(): void
    {
        Category::create(['name' => 'Activity Filter Category', 'created_by' => $this->admin->id]);

        $this->get(route('activityLog.index', ['module' => 'settings', 'event' => 'created', 'user_id' => $this->admin->id, 'q' => 'Activity Filter']))
            ->assertOk()
            ->assertSee('Activity Filter Category');

        $this->get(route('activityLog.index', ['module' => 'orders', 'dfrom' => '2026-12-11', 'dto' => '2026-12-01']))
            ->assertSessionHasErrors(['module', 'dto']);
    }

    public function test_users_without_the_permission_see_only_who_created_the_record(): void
    {
        $role = Role::where('id', '!=', User::ROLE_ADMIN)->first();
        $user = $role ? User::where('role_id', $role->id)->first() : null;
        if (! $user) {
            $this->markTestSkipped('Needs a user with a non-admin role.');
        }
        DB::table('permission_role')->where('role_id', $role->id)
            ->whereIn('permission_id', DB::table('permissions')->where('name', 'like', 'activity_log_%')->pluck('id'))
            ->delete();
        $this->actingAs($user);

        $this->get(route('activityLog.index'))->assertForbidden();

        $order = Order::first();
        if ($order && $user->can('show', Order::class)) {
            $this->get(route('order.show', $order->order_id))
                ->assertOk()
                ->assertSee('fa-history', false)                // who created / changed it: shown to everyone
                ->assertDontSee('activityHistoryList', false);  // the change list: Activity Log access only
        }
    }

    public function test_a_login_is_logged(): void
    {
        $before = ActivityLog::where('log_name', 'auth')->count();
        event(new Login('web', $this->admin, false));

        $entry = ActivityLog::where('log_name', 'auth')->latest('id')->first();
        $this->assertSame($before + 1, ActivityLog::where('log_name', 'auth')->count());
        $this->assertSame('login', $entry->event);
        $this->assertSame($this->admin->id, (int) $entry->causer_id);
    }
}
