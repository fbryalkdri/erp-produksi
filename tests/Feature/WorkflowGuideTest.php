<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkflowGuideTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role): self
    {
        $user = User::factory()->create(['role' => $role]);

        return $this->actingAs($user)->withSession(['erp_session_version' => $user->session_version]);
    }

    public function test_each_work_page_has_its_own_short_guide(): void
    {
        $this->as('owner');
        $this->get('/')->assertOk()->assertSee('Cara pakai untuk Owner')->assertSee('menu Keuangan')->assertDontSee('Panduan alur kerja');
        $this->get(route('sales-orders.index'))->assertOk()->assertSee('Tekan Buat order');
        $this->get(route('work-orders.index'))->assertOk()->assertSee('isi Selesaikan produksi');
        $this->get(route('deliveries.index'))->assertOk()->assertSee('Tekan Berangkatkan barang');
        $this->get(route('invoices.index'))->assertOk()->assertSee('tekan Tolak invoice');
        $this->get(route('master.index', 'products'))->assertOk()->assertSee('Konfirmasi masuk stok.');
        $this->get(route('purchase-orders.index'))->assertOk()->assertSee('Tandai Dikirim');
        $this->get(route('crm.pipeline'))->assertOk()->assertSee('Tekan Buat penawaran');
        $this->get(route('master.index', 'customers'))->assertOk()->assertDontSee('Cara pakai');
    }

    public function test_the_guide_is_written_for_each_role(): void
    {
        $this->as('admin')->get('/')->assertOk()->assertSee('Cara pakai untuk Admin')->assertSee('Alur harian');
        $this->get(route('invoices.index'))->assertOk()->assertSee('akun yang punya izin keuangan');

        $this->as('sales')->get('/')->assertOk()->assertSee('Cara pakai untuk Sales')->assertSee('langsung masuk ke Produksi');
        $this->get(route('sales-orders.index'))->assertOk()->assertSee('Order langsung masuk ke Produksi');
        $this->get(route('master.index', 'products'))->assertOk()->assertSee('stok bisa dipakai')->assertDontSee('Konfirmasi masuk stok.');
        $this->get(route('work-orders.index'))->assertOk()->assertSee('mengunggah desain');

        $this->as('production')->get('/')->assertOk()->assertSee('Cara pakai untuk Produksi')->assertSee('lalu Selesai setelah barangnya jadi');
        $this->get(route('sales-orders.index'))->assertOk()->assertSee('Data order hanya bisa dilihat');
        $this->get(route('work-orders.index'))->assertOk()
            ->assertSeeInOrder(['semua pekerjaan', 'Tekan Dikerjakan', 'Tekan Selesai'])->assertDontSee('Selesaikan produksi');
        $this->get(route('inventory.index'))->assertOk()->assertSee('pekerjaan produksi yang sedang berjalan');
    }
}
