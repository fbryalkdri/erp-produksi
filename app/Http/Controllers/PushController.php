<?php

namespace App\Http\Controllers;

use App\Domain\Erp\PushNotifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushController extends Controller
{
    public function __construct(private PushNotifications $push) {}

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'url:https', 'max:2000'],
            'device' => ['nullable', 'string', 'max:300'],
        ]);
        abort_unless(PushNotifications::ready(), 409, 'Fitur notifikasi belum aktif. Jalankan pembaruan database terlebih dahulu.');
        $this->push->subscribe($request->user()->id, $data['endpoint'], $data['device'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);
        if (PushNotifications::ready()) {
            $this->push->unsubscribe($request->user()->id, $data['endpoint']);
        }

        return response()->json(['ok' => true]);
    }

    /** Called by the service worker when a push arrives. */
    public function latest(Request $request): JsonResponse
    {
        return response()->json(['notifications' => $this->push->takeFor($request->user()->id)])
            ->header('Cache-Control', 'no-store');
    }

    public function test(Request $request): JsonResponse
    {
        abort_unless(PushNotifications::ready(), 409, 'Fitur notifikasi belum aktif.');
        $this->push->notify([$request->user()->id], 'Notifikasi aktif', 'Perangkat ini akan menerima kabar order baru dan repeat order.', route('dashboard'));

        return response()->json(['ok' => true]);
    }
}
