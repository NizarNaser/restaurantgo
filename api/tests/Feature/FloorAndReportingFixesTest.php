<?php

use App\Models\Branch;
use App\Models\Hall;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\QrCode;
use App\Models\Table;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed();
    $this->owner = User::where('email', 'owner@demo.com')->firstOrFail();
    $this->tenant = Tenant::find($this->owner->tenant_id);
    $this->hall = Hall::create(['tenant_id' => $this->tenant->id, 'name' => 'Main Hall']);
    Sanctum::actingAs($this->owner, ['*']);
});

describe('tables', function () {
    it('rejects a second table with the same number in the same hall', function () {
        $this->postJson('/api/tables', ['hall_id' => $this->hall->id, 'table_number' => '1'])->assertCreated();

        $this->postJson('/api/tables', ['hall_id' => $this->hall->id, 'table_number' => '1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['table_number' => 'A table with this number already exists in this hall.']);

        expect(Table::where('hall_id', $this->hall->id)->count())->toBe(1);
    });

    it('allows the same number in a different hall', function () {
        $terrace = Hall::create(['tenant_id' => $this->tenant->id, 'name' => 'Terrace']);
        $this->postJson('/api/tables', ['hall_id' => $this->hall->id, 'table_number' => '1'])->assertCreated();

        $this->postJson('/api/tables', ['hall_id' => $terrace->id, 'table_number' => '1'])->assertCreated();
    });

    it('rejects renaming a table to a number already used in its hall', function () {
        Table::create(['tenant_id' => $this->tenant->id, 'hall_id' => $this->hall->id, 'table_number' => '1']);
        $second = Table::create(['tenant_id' => $this->tenant->id, 'hall_id' => $this->hall->id, 'table_number' => '2', 'pos_x' => 200]);

        $this->putJson("/api/tables/{$second->id}", ['table_number' => '1'])->assertUnprocessable();
        $this->putJson("/api/tables/{$second->id}", ['table_number' => '2', 'pos_x' => 300])->assertOk();
    });

    it('places each new table on a free spot instead of on top of the previous one', function () {
        $first = $this->postJson('/api/tables', ['hall_id' => $this->hall->id, 'table_number' => '1'])->json();
        $second = $this->postJson('/api/tables', ['hall_id' => $this->hall->id, 'table_number' => '2'])->json();

        expect([$first['pos_x'], $first['pos_y']])->not->toBe([$second['pos_x'], $second['pos_y']]);
    });

    it('does not move a table into another restaurant\'s hall', function () {
        $other = Tenant::create(['name' => 'Other', 'slug' => 'other-floor', 'subdomain' => 'other-floor', 'plan_id' => $this->tenant->plan_id, 'status' => 'active', 'default_locale' => 'en']);
        $foreignHall = Hall::create(['tenant_id' => $other->id, 'name' => 'Foreign']);
        $tableId = $this->postJson('/api/tables', ['hall_id' => $this->hall->id, 'table_number' => '1'])->assertCreated()->json('id');

        $this->putJson("/api/tables/{$tableId}", ['hall_id' => $foreignHall->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['hall_id']);
    });

    it('updates the hall\'s table count as soon as a table is added', function () {
        $this->postJson('/api/tables', ['hall_id' => $this->hall->id, 'table_number' => '1'])->assertCreated();

        expect(collect($this->getJson('/api/halls')->json())->firstWhere('id', $this->hall->id)['tables_count'])->toBe(1);
    });

    it('shows the table number on orders and invoices opened from a table', function () {
        $table = Table::create(['tenant_id' => $this->tenant->id, 'hall_id' => $this->hall->id, 'table_number' => '1']);
        $order = $this->postJson("/api/tables/{$table->id}/open")->assertCreated()->json('order');

        expect($order['table_number'])->toBe('1');
        expect(collect($this->getJson('/api/orders')->json('data'))->firstWhere('id', $order['id'])['table_number'])->toBe('1');
    });
});

describe('online ordering availability', function () {
    it('tells the cart that delivery is unavailable before the customer fills the form', function () {
        $this->tenant->update(['cash_payments_enabled' => true]);

        $this->getJson("/api/v1/public/{$this->tenant->slug}/info")
            ->assertOk()
            ->assertJsonPath('data.payment_options', ['online' => false, 'cash' => false]);
    });
});

describe('restaurant time zone', function () {
    it('counts a sale at 00:29 local time on the restaurant\'s own day', function () {
        $this->tenant->update(['timezone' => 'Europe/Berlin']);
        $category = MenuCategory::create(['tenant_id' => $this->tenant->id, 'sort_order' => 0, 'is_active' => true]);
        MenuItem::create(['tenant_id' => $this->tenant->id, 'menu_category_id' => $category->id, 'base_price' => 10, 'is_available' => true]);

        // 14.12 00:29 in Berlin is 13.12 23:29 UTC.
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'type' => 'dine_in', 'source' => 'staff', 'status' => 'completed',
            'subtotal' => 10, 'total' => 10, 'currency' => 'USD', 'tracking_code' => 'LATENITE',
            'payment_status' => Order::PAYMENT_STATUS_PAID, 'paid_at' => now(),
        ]);
        $order->forceFill(['created_at' => Carbon::parse('2026-12-13 23:29:00', 'UTC')])->save();

        $this->getJson('/api/reports/sales/summary?from=2026-12-14&to=2026-12-14')
            ->assertOk()->assertJsonPath('orders_count', 1);
        $this->getJson('/api/reports/sales/summary?from=2026-12-13&to=2026-12-13')
            ->assertOk()->assertJsonPath('orders_count', 0);

        $chart = collect($this->getJson('/api/reports/sales/chart-data?from=2026-12-13&to=2026-12-14')->json());
        expect($chart->firstWhere('key', '2026-12-14')['income'])->toEqual(10)
            ->and($chart->firstWhere('key', '2026-12-13')['income'])->toEqual(0);
    });

    it('accepts any IANA zone such as Europe/Berlin in settings and rejects a made-up one', function () {
        $settings = $this->getJson('/api/settings')->json();
        $payload = ['name' => $settings['name'], 'default_currency' => 'EUR', 'default_locale' => 'en', 'supported_locales' => ['en']];

        $this->putJson('/api/settings', [...$payload, 'timezone' => 'Europe/Berlin'])->assertOk();
        expect($this->tenant->fresh()->timezone)->toBe('Europe/Berlin');

        $this->putJson('/api/settings', [...$payload, 'timezone' => 'Mars/Olympus'])
            ->assertUnprocessable()->assertJsonValidationErrors(['timezone']);
    });

    it('sends the restaurant time zone with the logged-in user', function () {
        $this->tenant->update(['timezone' => 'Europe/Berlin']);

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('tenant_timezone', 'Europe/Berlin');
    });
});

describe('sign-up defaults', function () {
    it('takes the time zone, country and currency from the sign-up instead of UTC/US/USD', function () {
        $this->app['auth']->forgetGuards();

        $response = $this->postJson('/api/auth/register', [
            'restaurant_name' => 'Berlin Bistro', 'subdomain' => 'berlin-bistro', 'name' => 'Owner',
            'email' => 'berlin@example.com', 'password' => 'Passw0rd123', 'password_confirmation' => 'Passw0rd123',
            'supported_locales' => ['de'], 'timezone' => 'Europe/Berlin', 'country' => 'de', 'currency' => 'eur',
        ])->assertCreated();

        $tenant = Tenant::find($response->json('tenant.id'));
        expect($tenant->timezone)->toBe('Europe/Berlin')
            ->and($tenant->default_currency)->toBe('EUR')
            ->and(Branch::where('tenant_id', $tenant->id)->value('country'))->toBe('DE');
    });
});

describe('table QR codes', function () {
    it('creates one QR code per existing table and skips tables that already have one', function () {
        Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main', 'is_active' => true]);
        foreach (['1', '2', '3'] as $number) {
            Table::create(['tenant_id' => $this->tenant->id, 'hall_id' => $this->hall->id, 'table_number' => $number, 'pos_x' => (int) $number * 100]);
        }

        $this->postJson('/api/qr-codes/from-tables')->assertCreated()->assertJsonCount(3);
        $this->postJson('/api/qr-codes/from-tables')->assertCreated()->assertJsonCount(0);

        expect(QrCode::where('tenant_id', $this->tenant->id)->where('type', 'table')->pluck('table_number')->sort()->values()->all())
            ->toBe(['1', '2', '3']);
    });

    it('does not let a waiter manage QR codes', function () {
        $waiter = User::create(['tenant_id' => $this->tenant->id, 'name' => 'W', 'email' => 'qr-waiter@example.com', 'password' => bcrypt('password'), 'is_active' => true]);
        $waiter->assignRole('waiter');
        Sanctum::actingAs($waiter, ['*']);

        $this->postJson('/api/qr-codes/from-tables')->assertForbidden();
    });
});
