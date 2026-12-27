<?php

namespace Tests\Feature;

use App\Models\SavingsGoal;
use App\Models\User;
use App\Models\WalletAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SavingsGoalTest extends TestCase
{
    use RefreshDatabase;

    public function test_goal_progress_deposit_and_monthly_need(): void
    {
        $this->travelTo('2026-12-13');
        $this->actingAs(User::factory()->create());

        $this->post(route('goals.store'), ['name' => 'Mudik', 'target_amount' => 3000000, 'saved_amount' => '', 'target_date' => '2027-02-20'])
            ->assertRedirect(route('goals.index'));
        $goal = SavingsGoal::firstOrFail();
        $this->assertEquals(0, $goal->saved_amount);
        $this->assertSame(1000000.0, $goal->monthlyNeeded()); // Des, Jan, Feb = 3 bulan

        $this->post(route('goals.deposit', $goal), ['amount' => 1200000])->assertSessionHas('success', 'Setoran dicatat.');
        $goal->refresh();
        $this->assertSame(40, $goal->pct());
        $this->assertSame(600000.0, $goal->monthlyNeeded());
        $this->get(route('goals.index'))->assertSee('40% terkumpul')->assertSee('Rp 600.000/bulan');

        $this->post(route('goals.deposit', $goal), ['amount' => 0])->assertSessionHasErrors('amount');
        $this->post(route('goals.deposit', $goal), ['amount' => 2000000])->assertSessionHas('success', 'Selamat, target "Mudik" tercapai!');
        $this->assertSame(100, $goal->fresh()->pct());
        $this->assertNull($goal->fresh()->monthlyNeeded());

        $this->put(route('goals.update', $goal), ['name' => 'Mudik 2027', 'target_amount' => 4000000, 'saved_amount' => 3200000])
            ->assertRedirect(route('goals.index'));
        $this->assertSame(80, $goal->fresh()->pct());

        // Pengguna lain tidak bisa melihat atau menyetor
        $this->actingAs(User::factory()->create(['phone' => '089999999996']));
        $this->get(route('goals.edit', $goal))->assertNotFound();
        $this->post(route('goals.deposit', $goal), ['amount' => 1])->assertNotFound();
        $this->get(route('goals.index'))->assertDontSee('Mudik');
    }

    public function test_goal_linked_to_wallet_follows_wallet_value(): void
    {
        Cache::flush();
        $sol = 1_500_000_000; // 1,5 SOL
        Http::fake(function (Request $req) use (&$sol) {
            if (str_contains($req->url(), 'coingecko')) {
                return Http::response(['solana' => ['idr' => 2_000_000]]);
            }

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['value' => $req['method'] === 'getBalance' ? $sol : []]]);
        });
        $this->actingAs(User::factory()->create());
        $wallet = WalletAddress::create(['network' => 'solana', 'address' => 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA', 'label' => 'Phantom']);

        $this->post(route('goals.store'), ['name' => 'Laptop', 'target_amount' => 6000000, 'wallet_address_id' => $wallet->id])->assertRedirect();
        $goal = SavingsGoal::sole();

        // 1,5 SOL x Rp 2 juta = Rp 3 juta, tersimpan sehingga pencarian ikut benar
        $this->get(route('goals.index'))->assertSee('Rp 3.000.000 dari Rp 6.000.000 · dari wallet Phantom');
        $this->assertEquals(3000000, $goal->fresh()->saved_amount);
        $this->assertSame(50, $goal->fresh()->pct());

        // Setoran manual ditolak; halaman ubah menjelaskan alasannya
        $this->post(route('goals.deposit', $goal), ['amount' => 1000])->assertSessionHasErrors('amount');
        $this->get(route('goals.edit', $goal))->assertSee('Terhubung ke wallet')->assertDontSee('Tambah setoran');

        // Saldo wallet naik -> setelah cache 5 menit, target ikut naik
        $sol = 3_000_000_000;
        $this->travel(6)->minutes();
        $this->withSession(['pin_last_seen' => now()->timestamp])->get(route('goals.index'))->assertSee('Tercapai');

        // Wallet dihapus: target tetap dengan nilai terakhir dan bisa disetor manual lagi
        $wallet->delete();
        $this->assertNull($goal->fresh()->wallet_address_id);
        $this->assertEquals(6000000, $goal->fresh()->saved_amount);

        // Wallet milik pengguna lain tidak bisa dipakai
        $other = User::factory()->create(['phone' => '089999999996']);
        $theirs = WalletAddress::withoutGlobalScopes()->create(['user_id' => $other->id, 'network' => 'solana', 'address' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v']);
        $this->post(route('goals.store'), ['name' => 'Curang', 'target_amount' => 1000, 'wallet_address_id' => $theirs->id])->assertSessionHasErrors('wallet_address_id');
    }
}
