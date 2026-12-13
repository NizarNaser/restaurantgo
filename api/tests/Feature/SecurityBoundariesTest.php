<?php

use App\Models\DiscountCard;
use App\Models\Hall;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Table;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed();
    $this->owner = User::where('email', 'owner@demo.com')->firstOrFail();
    $this->tenant = Tenant::find($this->owner->tenant_id);

    $this->otherTenant = Tenant::create([
        'name' => 'Restaurant B', 'slug' => 'restaurant-b', 'subdomain' => 'restaurant-b',
        'plan_id' => $this->tenant->plan_id, 'status' => 'active', 'default_locale' => 'en',
    ]);
    $otherCategory = MenuCategory::create(['tenant_id' => $this->otherTenant->id, 'sort_order' => 0, 'is_active' => true]);
    $this->otherItem = MenuItem::create(['tenant_id' => $this->otherTenant->id, 'menu_category_id' => $otherCategory->id, 'base_price' => 9, 'is_available' => true]);
    $this->otherOrder = Order::create([
        'tenant_id' => $this->otherTenant->id, 'type' => 'dine_in', 'source' => 'staff', 'status' => 'completed',
        'subtotal' => 9, 'total' => 9, 'currency' => 'USD', 'tracking_code' => 'BTENANT1',
        'payment_status' => Order::PAYMENT_STATUS_PAID, 'paid_at' => now(),
    ]);
    $this->otherCustomer = DiscountCard::create([
        'tenant_id' => $this->otherTenant->id, 'card_number' => 'DC-B0001',
        'customer_name' => 'B Customer', 'customer_phone' => '+49222222',
        'discount_percentage' => 10, 'accumulated_balance' => 0, 'is_active' => true,
    ]);
});

function tenantUser(Tenant $tenant, string $role, string $email): User
{
    $user = User::create([
        'tenant_id' => $tenant->id, 'name' => ucfirst($role), 'email' => $email,
        'password' => bcrypt('password'), 'is_active' => true,
    ]);
    $user->assignRole($role);

    return $user;
}

describe('tenant isolation', function () {
    it('hides another restaurant\'s {resource} from an owner who changes the id', function (string $method, Closure $uri, array $payload) {
        Sanctum::actingAs($this->owner, ['*']);

        $this->json($method, $uri($this), $payload)->assertNotFound();
    })->with([
        'order invoice' => ['GET', fn ($t) => "/api/orders/{$t->otherOrder->id}/invoice", []],
        'order status' => ['PUT', fn ($t) => "/api/orders/{$t->otherOrder->id}", ['status' => 'cancelled']],
        'invoice reversal' => ['POST', fn ($t) => "/api/orders/{$t->otherOrder->id}/reverse", ['reason' => 'Not mine']],
        'menu item read' => ['GET', fn ($t) => "/api/menu/items/{$t->otherItem->id}", []],
        'menu item update' => ['PUT', fn ($t) => "/api/menu/items/{$t->otherItem->id}", ['menu_category_id' => $t->otherItem->menu_category_id]],
        'menu item delete' => ['DELETE', fn ($t) => "/api/menu/items/{$t->otherItem->id}", []],
        'customer card edit' => ['PUT', fn ($t) => "/api/discount-cards/{$t->otherCustomer->id}", ['customer_name' => 'Hijacked']],
        'customer card del' => ['DELETE', fn ($t) => "/api/discount-cards/{$t->otherCustomer->id}", []],
    ]);

    it('leaves another restaurant\'s records untouched after such attempts', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $this->putJson("/api/orders/{$this->otherOrder->id}", ['status' => 'cancelled']);
        $this->deleteJson("/api/menu/items/{$this->otherItem->id}");
        $this->putJson("/api/discount-cards/{$this->otherCustomer->id}", ['customer_name' => 'Hijacked']);

        expect(Order::withoutGlobalScopes()->find($this->otherOrder->id)->status)->toBe('completed')
            ->and(MenuItem::withoutGlobalScopes()->find($this->otherItem->id))->not->toBeNull()
            ->and(DiscountCard::withoutGlobalScopes()->find($this->otherCustomer->id)->customer_name)->toBe('B Customer');
    });

    it('never lists another restaurant\'s orders or customers', function () {
        Sanctum::actingAs($this->owner, ['*']);

        expect(collect($this->getJson('/api/orders')->assertOk()->json('data'))->pluck('id'))->not->toContain($this->otherOrder->id);
        expect(collect($this->getJson('/api/discount-cards')->assertOk()->json('data'))->pluck('id'))->not->toContain($this->otherCustomer->id);
    });
});

describe('role permissions', function () {
    beforeEach(function () {
        $hall = Hall::create(['tenant_id' => $this->tenant->id, 'name' => 'Hall']);
        $this->table = Table::create(['tenant_id' => $this->tenant->id, 'hall_id' => $hall->id, 'table_number' => '7']);
        $this->paidOrder = Order::create([
            'tenant_id' => $this->tenant->id, 'type' => 'dine_in', 'source' => 'staff', 'status' => 'completed',
            'subtotal' => 5, 'total' => 5, 'currency' => 'USD', 'tracking_code' => 'APAID001',
            'payment_status' => Order::PAYMENT_STATUS_PAID, 'paid_at' => now(),
        ]);
    });

    it('refuses a {0} the endpoint {1}', function (string $role, string $label, string $method, Closure $uri) {
        Sanctum::actingAs(tenantUser($this->tenant, $role, "{$role}-perm@example.com"), ['*']);

        $this->json($method, $uri($this), ['reason' => 'x', 'name' => 'x'])->assertForbidden();
    })->with([
        ['waiter', 'reversing an invoice', 'POST', fn ($t) => "/api/orders/{$t->paidOrder->id}/reverse"],
        ['waiter', 'reading sales reports', 'GET', fn ($t) => '/api/reports/sales/summary'],
        ['waiter', 'editing the menu', 'POST', fn ($t) => '/api/menu/items'],
        ['waiter', 'managing staff accounts', 'GET', fn ($t) => '/api/staff-accounts'],
        ['kitchen_display', 'opening a table', 'POST', fn ($t) => "/api/tables/{$t->table->id}/open"],
        ['kitchen_display', 'listing orders', 'GET', fn ($t) => '/api/orders'],
        ['kitchen_display', 'editing the menu', 'POST', fn ($t) => '/api/menu/items'],
        ['kitchen_display', 'reading sales reports', 'GET', fn ($t) => '/api/reports/sales/summary'],
        ['manager', 'reversing an invoice', 'POST', fn ($t) => "/api/orders/{$t->paidOrder->id}/reverse"],
        ['staff', 'managing halls', 'POST', fn ($t) => '/api/halls'],
        ['waiter', 'reading finances', 'GET', fn ($t) => '/api/financial/summary'],
        ['waiter', 'running payroll', 'POST', fn ($t) => '/api/payroll/run'],
        ['waiter', 'reading employees', 'GET', fn ($t) => '/api/employees'],
        ['waiter', 'changing restaurant settings', 'PUT', fn ($t) => '/api/settings'],
        ['waiter', 'reading dashboard salary totals', 'GET', fn ($t) => '/api/dashboard/stats'],
        ['waiter', 'writing blog articles', 'POST', fn ($t) => '/api/articles'],
        ['manager', 'exporting all personal data', 'GET', fn ($t) => '/api/gdpr/export'],
        ['kitchen_display', 'requesting data erasure', 'POST', fn ($t) => '/api/gdpr/erasure-request'],
    ]);

    it('lets a waiter read the menu and open a table, and a kitchen screen read its tickets', function () {
        Sanctum::actingAs(tenantUser($this->tenant, 'waiter', 'waiter-ok@example.com'), ['*']);
        $this->getJson('/api/menu/items')->assertOk();
        $this->getJson('/api/menu/categories')->assertOk();
        $this->postJson("/api/tables/{$this->table->id}/open")->assertCreated();

        Sanctum::actingAs(tenantUser($this->tenant, 'kitchen_display', 'kds-ok@example.com'), ['*']);
        $this->getJson('/api/kds/departments')->assertOk();
    });

    it('lets the restaurant owner use the kitchen display', function () {
        Sanctum::actingAs($this->owner, ['*']);

        $this->getJson('/api/kds/departments')->assertOk();
        expect($this->owner->fresh()->can('use kitchen display'))->toBeTrue();
    });
});

describe('rate limiting', function () {
    it('throttles repeated login attempts', function () {
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/auth/login', ['email' => 'owner@demo.com', 'password' => 'wrong'])->assertUnprocessable();
        }

        $this->postJson('/api/auth/login', ['email' => 'owner@demo.com', 'password' => 'wrong'])->assertTooManyRequests();
    });

    it('throttles repeated sign-ups from one address', function () {
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/auth/register', []);
        }

        $this->postJson('/api/auth/register', [])->assertTooManyRequests();
    });

    it('throttles public reviews', function () {
        foreach (range(1, 5) as $attempt) {
            $this->postJson("/api/v1/public/{$this->tenant->slug}/reviews", ['customer_name' => 'A', 'rating' => 5]);
        }

        $this->postJson("/api/v1/public/{$this->tenant->slug}/reviews", ['customer_name' => 'A', 'rating' => 5])->assertTooManyRequests();
    });

    it('throttles public orders', function () {
        foreach (range(1, 20) as $attempt) {
            $this->postJson("/api/v1/public/{$this->tenant->slug}/orders", []);
        }

        $this->postJson("/api/v1/public/{$this->tenant->slug}/orders", [])->assertTooManyRequests();
    });
});

describe('uploads', function () {
    beforeEach(function () {
        Storage::fake('public');
        $this->category = MenuCategory::create(['tenant_id' => $this->tenant->id, 'sort_order' => 0, 'is_active' => true]);
        Sanctum::actingAs($this->owner, ['*']);
    });

    it('rejects a non-image file as a menu item photo', function () {
        $this->post('/api/menu/items', [
            'menu_category_id' => $this->category->id,
            'translations' => [['locale' => 'en', 'name' => 'Dish']],
            'images' => [UploadedFile::fake()->create('shell.php', 10, 'application/x-php')],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['images.0']);
    });

    it('rejects a menu item photo over 10 MB', function () {
        $this->post('/api/menu/items', [
            'menu_category_id' => $this->category->id,
            'translations' => [['locale' => 'en', 'name' => 'Dish']],
            'images' => [UploadedFile::fake()->image('huge.jpg')->size(10241)],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['images.0']);
    });

    it('rejects a logo with a disallowed extension or size', function (UploadedFile $file) {
        $this->post('/api/settings/images/logo', ['file' => $file], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);
    })->with([
        'html page' => fn () => UploadedFile::fake()->create('logo.html', 5, 'text/html'),
        'too large' => fn () => UploadedFile::fake()->image('logo.png')->size(2049),
    ]);

    it('rejects a non-image article cover', function () {
        $this->post('/api/articles', [
            'translations' => [['locale' => 'en', 'title' => 'Post', 'content' => 'Body']],
            'featured_image' => UploadedFile::fake()->create('cover.svg', 5, 'image/svg+xml'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['featured_image']);
    });
});

describe('login tokens', function () {
    it('gives a restaurant login token an expiry and revokes it on logout', function () {
        $token = $this->postJson('/api/auth/login', ['email' => 'owner@demo.com', 'password' => 'password'])
            ->assertOk()->json('token');

        $record = PersonalAccessToken::findToken($token);
        expect($record->expires_at)->not->toBeNull()
            ->and($record->expires_at->between(now()->addDays(6), now()->addDays(8)))->toBeTrue();

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        expect(PersonalAccessToken::findToken($token))->toBeNull();
    });

    it('refuses an expired token', function () {
        $token = $this->owner->issueApiToken('auth_token', ['*'], 1);
        $this->travel(2)->minutes();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    });
});
