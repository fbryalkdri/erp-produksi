<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Phone and browser notifications (Web Push) without extra packages. Each push is sent without a payload, signed with
 * the server's VAPID key; the service worker then fetches the user's newest notices from the server and shows them.
 */
class PushNotifications
{
    /** Roles that are told about new and repeat orders. */
    public const ORDER_ROLES = ['owner', 'admin', 'sales', 'production'];

    public static function ready(): bool
    {
        return Schema::hasTable('push_subscriptions') && Schema::hasTable('user_notifications');
    }

    /**
     * The VAPID key pair, created once and kept in storage.
     *
     * @return array{public: string, private: string}
     */
    public function keys(): array
    {
        $path = storage_path('app/webpush-vapid.json');
        if (is_file($path)) {
            $keys = json_decode((string) file_get_contents($path), true);
            if (is_array($keys) && isset($keys['public'], $keys['private'])) {
                return $keys;
            }
        }
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false || ! openssl_pkey_export($key, $private)) {
            throw new RuntimeException('Kunci notifikasi tidak dapat dibuat.');
        }
        $ec = openssl_pkey_get_details($key)['ec'];
        $keys = ['public' => self::base64Url("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)), 'private' => $private];
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, json_encode($keys), LOCK_EX);
        @chmod($path, 0600);

        return $keys;
    }

    public function subscribe(int $userId, string $endpoint, ?string $device): void
    {
        $hash = hash('sha256', $endpoint);
        DB::table('push_subscriptions')->updateOrInsert(['endpoint_hash' => $hash], [
            'user_id' => $userId, 'endpoint' => $endpoint, 'device' => $device === null ? null : mb_substr($device, 0, 160),
            'updated_at' => now(), 'created_at' => now(),
        ]);
    }

    public function unsubscribe(int $userId, string $endpoint): void
    {
        DB::table('push_subscriptions')->where(['user_id' => $userId, 'endpoint_hash' => hash('sha256', $endpoint)])->delete();
    }

    /**
     * Tell owner, admin and sales, except the person who made the order, that an order came in. Production hears about
     * it once the order is confirmed (orderReady): it cannot open a draft and must not see the order value.
     */
    public function orderCreated(int $orderId, int $actor, bool $repeat = false): void
    {
        if (! self::ready()) {
            return;
        }
        $order = DB::table('sales_orders as orders')->leftJoin('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('orders.id', $orderId)->first(['orders.id', 'orders.number', 'orders.customer_id', 'orders.total', 'customers.name as customer']);
        if (! $order) {
            return;
        }
        $repeat = $repeat || DB::table('sales_orders')->where('customer_id', $order->customer_id)->where('id', '<>', $orderId)
            ->whereNotIn('status', ['draft', 'cancelled'])->exists();
        $users = DB::table('users')->where('active', true)->whereIn('role', array_diff(self::ORDER_ROLES, ['production']))->where('id', '<>', $actor)->pluck('id')->all();
        $this->notify($users, ($repeat ? 'Repeat order' : 'Order baru').' dari '.($order->customer ?? 'customer'),
            $order->number.' · Rp'.number_format((int) $order->total, 0, ',', '.'), route('sales-orders.show', $order->id));
    }

    /** Tell production that a confirmed order is waiting for them, without its value. */
    public function orderReady(int $orderId, int $actor): void
    {
        if (! self::ready()) {
            return;
        }
        $order = DB::table('sales_orders as orders')->leftJoin('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('orders.id', $orderId)->first(['orders.id', 'orders.number', 'orders.target_on', 'customers.name as customer']);
        if (! $order) {
            return;
        }
        $users = DB::table('users')->where('active', true)->where('role', 'production')->where('id', '<>', $actor)->pluck('id')->all();
        $this->notify($users, 'Order siap dikerjakan dari '.($order->customer ?? 'customer'),
            $order->number.($order->target_on ? ' · Target '.date('d/m/Y', strtotime($order->target_on)) : ''), route('sales-orders.show', $order->id));
    }

    /**
     * Save a notice for each user and wake their devices.
     *
     * @param  array<int, int>  $userIds
     */
    public function notify(array $userIds, string $title, string $body, string $url): void
    {
        if ($userIds === [] || ! self::ready()) {
            return;
        }
        $now = now();
        DB::table('user_notifications')->insert(array_map(fn (int $id): array => [
            'user_id' => $id, 'title' => mb_substr($title, 0, 160), 'body' => mb_substr($body, 0, 255), 'url' => $url,
            'created_at' => $now, 'updated_at' => $now,
        ], array_values(array_unique($userIds))));
        $subscriptions = DB::table('push_subscriptions')->whereIn('user_id', $userIds)->get(['id', 'endpoint']);
        if ($subscriptions->isEmpty()) {
            return;
        }
        defer(fn () => $this->wake($subscriptions->all()));
    }

    /**
     * Send an empty push to each device; forget devices the push service says are gone.
     *
     * @param  array<int, object{id: int, endpoint: string}>  $subscriptions
     */
    public function wake(array $subscriptions): void
    {
        foreach ($subscriptions as $subscription) {
            try {
                $response = Http::timeout(8)->withHeaders([
                    'TTL' => '86400', 'Urgency' => 'high', 'Authorization' => $this->authorization($subscription->endpoint),
                ])->withBody('', 'application/octet-stream')->post($subscription->endpoint);
                if (in_array($response->status(), [404, 410], true)) {
                    DB::table('push_subscriptions')->where('id', $subscription->id)->delete();
                }
            } catch (Throwable $error) {
                Log::warning('Notifikasi push gagal dikirim.', ['error' => $error->getMessage()]);
            }
        }
    }

    /**
     * The newest notices not yet shown on a device, marked as shown.
     *
     * @return array<int, array{title: string, body: string, url: string}>
     */
    public function takeFor(int $userId): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('user_notifications')->where('user_id', $userId)->whereNull('delivered_at')
            ->where('created_at', '>=', now()->subDay())->orderByDesc('id')->limit(5)->get(['id', 'title', 'body', 'url']);
        DB::table('user_notifications')->whereIn('id', $rows->pluck('id'))->update(['delivered_at' => now()]);

        return $rows->map(fn (object $row): array => ['title' => $row->title, 'body' => $row->body, 'url' => $row->url])->all();
    }

    private function authorization(string $endpoint): string
    {
        $keys = $this->keys();
        $parts = parse_url($endpoint);
        $audience = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
        $subject = str_starts_with((string) config('app.url'), 'https://') ? (string) config('app.url') : 'https://contoh.local';
        $header = self::base64Url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::base64Url(json_encode(['aud' => $audience, 'exp' => time() + 43200, 'sub' => $subject]));
        if (! openssl_sign($header.'.'.$claims, $der, $keys['private'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Tanda tangan notifikasi gagal dibuat.');
        }

        return 'vapid t='.$header.'.'.$claims.'.'.self::base64Url(self::derToRaw($der)).', k='.$keys['public'];
    }

    /** Turn an OpenSSL ECDSA signature (DER) into the 64-byte r||s form JWT expects. */
    private static function derToRaw(string $der): string
    {
        $offset = 3 + (ord($der[1]) & 0x80 ? (ord($der[1]) & 0x7F) : 0);
        $rLength = ord($der[$offset]);
        $r = substr($der, $offset + 1, $rLength);
        $offset += $rLength + 2;
        $s = substr($der, $offset + 1, ord($der[$offset]));

        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
