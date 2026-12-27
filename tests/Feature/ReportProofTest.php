<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\ReportProof;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Solana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportProofTest extends TestCase
{
    use RefreshDatabase;

    private const WALLET = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';

    private ?array $chainTx = null;

    private int $balance = 1_000_000_000;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-27 10:00');
        $user = User::factory()->create(['solana_address' => self::WALLET]);
        $user->categories()->createMany(Category::DEFAULTS);
        $this->actingAs($user);
        $this->cash = Account::create(['name' => 'Kas kelas', 'type' => 'cash', 'balance' => 0]);
        $this->add('Iuran Budi', 20000);
        $this->add('Iuran Sari', 20000);

        Http::fake(function (Request $req) {
            $result = match ($req['method']) {
                'getBalance' => ['value' => $this->balance],
                'getLatestBlockhash' => ['value' => ['blockhash' => Solana::base58Encode(str_repeat("\1", 32)), 'lastValidBlockHeight' => 1000]],
                'getTransaction' => $this->chainTx,
                'getBlockHeight' => 900,
            };

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
        });
    }

    private function add(string $desc, int $amount): Transaction
    {
        return Transaction::record(['account_id' => $this->cash->id, 'category_id' => Category::where('name', 'Gaji')->value('id'),
            'type' => 'income', 'amount' => $amount, 'description' => $desc, 'transaction_date' => '2026-12-05']);
    }

    private function memoTx(string $memo, string $payer = self::WALLET): array
    {
        return [
            'meta' => ['err' => null],
            'transaction' => ['message' => [
                'accountKeys' => [['pubkey' => $payer, 'signer' => true]],
                'instructions' => [['program' => 'spl-memo', 'parsed' => $memo]],
            ]],
        ];
    }

    private function sig(): string
    {
        return base64_encode(str_repeat("\7", 64));
    }

    public function test_digest_changes_when_any_transaction_changes(): void
    {
        $before = Transaction::monthDigest('2026-12');
        $this->assertSame(2, $before['count']);
        $this->assertSame($before, Transaction::monthDigest('2026-12'));

        Transaction::where('description', 'Iuran Sari')->first()->update(['description' => 'Iuran Sari (lunas)']);
        $this->assertNotSame($before['hash'], Transaction::monthDigest('2026-12')['hash']);
    }

    public function test_stamp_report_then_detect_changes(): void
    {
        $prep = $this->postJson(route('report-proofs.prepare'), ['month' => '2026-12'])->assertOk()->json();
        $digest = Transaction::monthDigest('2026-12');
        $memo = ReportProof::memo('2026-12', $digest['hash']);
        $this->assertSame([self::WALLET, 'solana:devnet'], [$prep['from'], $prep['chain']]);
        $this->assertStringContainsString($memo, base64_decode($prep['transaction'])); // hash tertulis di transaksi, bukan isi laporan
        $this->assertStringNotContainsString('Iuran Budi', base64_decode($prep['transaction']));

        // Belum terlihat di jaringan: tunggu
        $this->postJson(route('report-proofs.confirm'), ['signature' => $this->sig()])->assertStatus(202);

        $this->chainTx = $this->memoTx($memo);
        $this->postJson(route('report-proofs.confirm'), ['signature' => $this->sig()])
            ->assertOk()->assertJson(['redirect' => route('reports.index', ['month' => '2026-12'])]);
        $proof = ReportProof::sole();
        $this->assertSame([$digest['hash'], 2, Solana::base58Encode(str_repeat("\7", 64))], [$proof->hash, $proof->transaction_count, $proof->tx_signature]);

        $this->get(route('reports.index', ['month' => '2026-12']))->assertSee('Cocok.')->assertSee($digest['hash'])->assertSee('cluster=devnet', false);

        $this->add('Iuran susulan', 20000);
        $this->get(route('reports.index', ['month' => '2026-12']))->assertSee('Berubah.')->assertSee('sekarang 3 transaksi');
    }

    public function test_rejections(): void
    {
        $this->postJson(route('report-proofs.prepare'), ['month' => '2027-01'])->assertJsonValidationErrors('month');
        $this->postJson(route('report-proofs.prepare'), ['month' => '2026-11'])->assertJsonValidationErrors(['month' => 'Belum ada transaksi']);
        $this->balance = 1000;
        $this->postJson(route('report-proofs.prepare'), ['month' => '2026-12'])->assertJsonValidationErrors('wallet');
        $this->postJson(route('report-proofs.confirm'), ['signature' => $this->sig()])->assertJsonValidationErrors(['wallet' => 'Tidak ada cap laporan']);

        // Memo berbeda atau ditandatangani wallet lain: tidak dicatat
        $this->balance = 1_000_000_000;
        $this->postJson(route('report-proofs.prepare'), ['month' => '2026-12'])->assertOk();
        $this->chainTx = $this->memoTx('Sakuria laporan 2026-12 sha256:palsu');
        $this->postJson(route('report-proofs.confirm'), ['signature' => $this->sig()])->assertJsonValidationErrors(['wallet' => 'tidak berisi cap laporan']);
        $this->assertSame(0, ReportProof::count());

        auth()->user()->forceFill(['solana_address' => null])->save();
        $this->postJson(route('report-proofs.prepare'), ['month' => '2026-12'])->assertJsonValidationErrors(['wallet' => 'Tautkan wallet']);
        $this->get(route('reports.index', ['month' => '2026-12']))->assertSee('Tautkan wallet');
    }

    public function test_other_user_does_not_see_proof(): void
    {
        ReportProof::create(['month' => '2026-12', 'hash' => str_repeat('a', 64), 'transaction_count' => 2, 'network' => 'devnet',
            'wallet' => self::WALLET, 'tx_signature' => 'SIGRAHASIA']);

        $this->actingAs(User::factory()->create(['phone' => '089999999996']));
        $this->get(route('reports.index', ['month' => '2026-12']))->assertOk()->assertDontSee('SIGRAHASIA')->assertDontSee('Cocok.');
    }
}
