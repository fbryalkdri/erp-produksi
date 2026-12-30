<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\Sales;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrderPushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, bool $active = true): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'active' => $active])->save();

        return $user;
    }

    public function test_a_device_can_be_added_and_removed(): void
    {
        $owner = $this->user('owner');
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);

        $this->get(route('dashboard'))->assertOk()->assertSee('data-push-key=', false)->assertSee('data-push-toggle', false);
        $endpoint = 'https://fcm.googleapis.com/fcm/send/abc123';
        $this->postJson(route('push.subscribe'), ['endpoint' => $endpoint, 'device' => 'Android Chrome'])->assertOk();
        $this->postJson(route('push.subscribe'), ['endpoint' => $endpoint])->assertOk();
        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->postJson(route('push.subscribe'), ['endpoint' => 'http://not-secure.test/x'])->assertUnprocessable();
        $this->deleteJson(route('push.unsubscribe'), ['endpoint' => $endpoint])->assertOk();
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_new_and_repeat_orders_wake_the_devices_of_owner_admin_and_sales_except_the_author(): void
    {
        $this->withoutDefer();
        Http::fake(['https://push.example.test/gone' => Http::response('', 410), '*' => Http::response('', 201)]);
        $owner = $this->user('owner');
        $admin = $this->user('admin');
        $sales = $this->user('sales');
        $production = $this->user('production');
        $inactive = $this->user('sales', false);
        foreach ([[$owner, 'owner-phone'], [$admin, 'admin-phone'], [$sales, 'gone'], [$production, 'production-phone'], [$inactive, 'inactive-phone']] as [$user, $device]) {
            DB::table('push_subscriptions')->insert(['user_id' => $user->id, 'endpoint' => 'https://push.example.test/'.$device,
                'endpoint_hash' => hash('sha256', 'https://push.example.test/'.$device), 'created_at' => now(), 'updated_at' => now()]);
        }
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Kopi Senja', 'address' => 'Jl. Uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-PUSH', 'type' => 'raw', 'sale_price' => 1000]);

        $this->actingAs($admin)->withSession(['erp_session_version' => 0])
            ->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => Documents::today(), 'items' => [['product_id' => $product, 'units' => 100]]])
            ->assertRedirect();

        $sent = Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->sort()->values()->all();
        $this->assertSame(['https://push.example.test/gone', 'https://push.example.test/owner-phone'], $sent);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->header('Authorization')[0] ?? '', 'vapid t=') && $request->header('TTL')[0] === '86400');
        $this->assertDatabaseMissing('push_subscriptions', ['endpoint' => 'https://push.example.test/gone']);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $owner->id, 'title' => 'Order baru dari Kopi Senja']);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $admin->id]);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $inactive->id]);

        $first = DB::table('sales_orders')->value('id');
        app(Sales::class)->confirmOrder($first, $owner->id);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0])
            ->post(route('sales-orders.bulk'), ['action' => 'repeat', 'ids' => [$first]])->assertRedirect();
        $this->assertDatabaseHas('user_notifications', ['user_id' => $admin->id, 'title' => 'Repeat order dari Kopi Senja']);

        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->getJson(route('push.latest'))->assertOk()->assertJsonPath('notifications.0.title', 'Repeat order dari Kopi Senja');
        $this->getJson(route('push.latest'))->assertOk()->assertJsonCount(0, 'notifications');
    }

    public function test_production_hears_about_an_order_once_it_is_confirmed_and_never_sees_its_value(): void
    {
        $admin = $this->user('admin');
        $production = $this->user('production');
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Kopi Senja', 'address' => 'Jl. Uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-READY', 'type' => 'raw', 'sale_price' => 1000]);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0])
            ->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => Documents::today(), 'items' => [['product_id' => $product, 'units' => 100]]])
            ->assertRedirect();
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $production->id]);

        $order = DB::table('sales_orders')->value('id');
        app(Sales::class)->confirmOrder($order, $admin->id);
        app(Sales::class)->confirmOrder($order, $admin->id);

        $notices = DB::table('user_notifications')->where('user_id', $production->id)->get();
        $this->assertCount(1, $notices);
        $this->assertSame('Order siap dikerjakan dari Kopi Senja', $notices[0]->title);
        $this->assertStringNotContainsString('Rp', $notices[0]->body);
        $this->actingAs($production)->withSession(['erp_session_version' => 0])->get($notices[0]->url)->assertOk();
    }

    public function test_the_signature_is_a_valid_es256_token(): void
    {
        $this->withoutDefer();
        Http::fake();
        $owner = $this->user('owner');
        DB::table('push_subscriptions')->insert(['user_id' => $owner->id, 'endpoint' => 'https://push.example.test/me',
            'endpoint_hash' => hash('sha256', 'https://push.example.test/me'), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0])->postJson(route('push.test'))->assertOk();

        $request = Http::recorded()->first()[0];
        preg_match('/vapid t=([^,]+), k=(.+)$/', $request->header('Authorization')[0], $match);
        [$header, $claims, $signature] = explode('.', $match[1]);
        $decode = fn (string $value): string => base64_decode(strtr($value, '-_', '+/'));
        $this->assertSame('https://push.example.test', json_decode($decode($claims), true)['aud']);
        $raw = $decode($signature);
        $this->assertSame(64, strlen($raw));
        $public = $decode($match[2]);
        $der = fn (string $int): string => "\x02".chr(strlen($int)).$int;
        $int = fn (string $bytes): string => (ord(ltrim($bytes, "\0")[0] ?? "\0") > 0x7F ? "\0" : '').ltrim($bytes, "\0");
        $sequence = $der($int(substr($raw, 0, 32))).$der($int(substr($raw, 32)));
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$public), 64)."-----END PUBLIC KEY-----\n";
        $this->assertSame(1, openssl_verify($header.'.'.$claims, "\x30".chr(strlen($sequence)).$sequence, $pem, OPENSSL_ALGO_SHA256));
    }
}
