<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DailyActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_logs_go_to_one_file_per_day(): void
    {
        $this->assertSame('stack', config('logging.default'));
        $this->assertSame(['daily'], config('logging.channels.stack.channels'));
    }

    public function test_each_request_is_recorded_without_form_contents(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        Log::spy();

        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version])
            ->get(route('sales-orders.index'))->assertOk();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'aktivitas'
            && $context['user'] === $owner->id.' '.$owner->name && $context['path'] === '/sales-orders'
            && $context['status'] === 200 && ! array_key_exists('input', $context))->once();
    }

    public function test_session_heartbeat_is_not_recorded(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        Log::spy();

        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version])
            ->post(route('session.activity'))->assertNoContent();

        Log::shouldNotHaveReceived('info');
    }
}
