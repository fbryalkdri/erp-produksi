<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SessionAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_must_set_up_google_authenticator_on_first_sign_in(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $this->post(route('session.store'), ['email' => $owner->email, 'password' => 'password'])
            ->assertRedirect(route('login.totp'));
        $this->assertGuest();
        $secret = session('erp_totp.secret');
        $this->get(route('login.totp'))->assertOk()->assertSee('Aktifkan Google Authenticator')->assertSee(substr($secret, 0, 4));
        $this->get(route('dashboard'))->assertRedirect(route('login'));

        $this->post(route('login.totp.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertNull($owner->fresh()->totp_secret);

        $this->post(route('login.totp.verify'), ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($owner);
        $this->assertSame($secret, $owner->fresh()->totp_secret);
        $this->assertDatabaseHas('audit_logs', ['action' => 'authenticator.provision', 'entity_id' => $owner->id]);
        $this->get(route('settings.profile'))->assertOk()->assertSee('Google Authenticator');
    }

    public function test_owner_with_authenticator_needs_a_fresh_code_that_cannot_be_replayed(): void
    {
        $google2fa = app(Google2FA::class);
        $secret = $google2fa->generateSecretKey();
        $owner = User::factory()->create(['role' => 'owner', 'totp_secret' => $secret]);
        $code = $google2fa->getCurrentOtp($secret);

        $this->post(route('session.store'), ['email' => $owner->email, 'password' => 'password'])
            ->assertRedirect(route('login.totp'));
        $this->get(route('login.totp'))->assertOk()->assertSee('Kode Google Authenticator')->assertDontSee($secret);
        $this->post(route('login.totp.verify'), ['code' => $code])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($owner);
        $this->post(route('logout'));

        $this->post(route('session.store'), ['email' => $owner->email, 'password' => 'password'])
            ->assertRedirect(route('login.totp'));
        $this->post(route('login.totp.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['action' => 'login.totp_failed', 'entity_id' => $owner->id]);

        $nextCode = $google2fa->oathTotp($secret, $google2fa->getTimestamp() + 1);
        $this->post(route('login.totp.verify'), ['code' => $nextCode])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($owner);
    }

    public function test_authenticator_step_expires_and_cannot_be_reached_without_password(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'totp_secret' => app(Google2FA::class)->generateSecretKey()]);

        $this->get(route('login.totp'))->assertRedirect(route('login'));
        $this->post(route('login.totp.verify'), ['code' => '123456'])->assertRedirect(route('login'));

        $this->post(route('session.store'), ['email' => $owner->email, 'password' => 'password']);
        $this->travel(6)->minutes();
        $this->post(route('login.totp.verify'), ['code' => app(Google2FA::class)->getCurrentOtp($owner->totp_secret)])
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_reset_command_removes_authenticator_and_revokes_sessions(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'totp_secret' => app(Google2FA::class)->generateSecretKey(), 'totp_last_step' => 5]);
        $version = $owner->session_version;

        $this->artisan('erp:totp-reset', ['email' => strtoupper($owner->email)])->assertSuccessful();

        $owner->refresh();
        $this->assertNull($owner->totp_secret);
        $this->assertNull($owner->totp_last_step);
        $this->assertSame($version + 1, $owner->session_version);
        $this->assertDatabaseHas('audit_logs', ['action' => 'authenticator.reset', 'entity_id' => $owner->id]);
        $this->artisan('erp:totp-reset', ['email' => 'tidak-ada@example.test'])->assertFailed();
    }

    public function test_admin_without_an_authenticator_can_sign_in_with_password_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->post(route('session.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_sign_in_opens_dashboard_even_when_a_protected_page_was_requested_first(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->get(route('master.index', 'products'))->assertRedirect(route('login'));

        $this->post(route('session.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);
        $this->assertNull(session('url.intended'));
    }

    public function test_signing_in_replaces_the_form_token_so_tabs_of_a_previous_account_cannot_submit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->get(route('login'));
        $before = session()->token();

        $this->post(route('session.store'), ['email' => $admin->email, 'password' => 'password'])->assertRedirect(route('dashboard'));

        $this->assertNotSame($before, session()->token());
        $this->get(route('dashboard'))->assertOk()->assertSee('data-account-id="'.$admin->id.'"', false);
    }

    public function test_a_form_from_a_tab_of_another_account_is_rejected_without_saving(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => $admin->session_version]);

        $this->post(route('master.store', 'customers'), ['_erp_account' => $owner->id, 'name' => 'Dari tab owner', 'address' => 'Alamat', 'active' => 1])
            ->assertRedirect(route('dashboard'))->assertSessionHasErrors('account');
        $this->assertDatabaseMissing('customers', ['name' => 'Dari tab owner']);

        $this->post(route('master.store', 'customers'), ['_erp_account' => $admin->id, 'name' => 'Dari tab admin', 'address' => 'Alamat', 'active' => 1])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customers', ['name' => 'Dari tab admin']);

        $this->post(route('logout'), ['_erp_account' => $owner->id])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_all_roles_are_logged_out_after_thirty_minutes_without_activity(): void
    {
        $user = User::factory()->create(['role' => 'production']);
        $this->post(route('session.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));

        $this->travel(31)->minutes();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_heartbeat_preserves_a_session_while_the_user_is_active(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->post(route('session.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));

        $this->travel(20)->minutes();
        $this->post(route('session.activity'))->assertNoContent();
        $this->travel(20)->minutes();

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_logout_invalidates_access_to_prior_page(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->post(route('session.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();

        $this->post(route('logout'))->assertRedirect(route('login'));

        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_failed_login_records_attempted_email_and_ip_and_is_limited_per_email(): void
    {
        $user = User::factory()->create(['role' => 'sales', 'email' => 'target@example.test']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->post(route('session.store'), ['email' => 'Target@Example.test', 'password' => 'salah-sekali'])
            ->assertSessionHasErrors('email');
        $failed = DB::table('audit_logs')->where('action', 'login.failed')->first();
        $this->assertSame(['email' => 'target@example.test', 'ip' => '203.0.113.10'], json_decode($failed->after, true));

        foreach (range(1, 4) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(20 + $attempt)])
                ->post(route('session.store'), ['email' => $user->email, 'password' => 'salah-'.$attempt]);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->post(route('session.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertTooManyRequests();
        $this->assertGuest();

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version])
            ->get(route('settings.audit'))->assertOk()->assertSee('target@example.test')->assertSee('203.0.113.10');
    }
}
