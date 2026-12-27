<?php

namespace Tests\Feature;

use App\Models\CryptoHolding;
use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PaymentRequestTest extends TestCase
{
    use RefreshDatabase;

    private const ME = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';    // wallet penerima (pengguna)

    private const PAYER = 'Es9vMFrzaCERmJfrF4H2FYD4KCoNpDvsPBvVnuoZp8Rr';

    private const USDC = '4zMMC9srt5Ri5X14GAgXhaHii3GnPAEERYPJgZJDncDU';

    private User $user;

    /** Jawaban RPC tiruan: transaksi yang menyebut reference */
    private ?array $chainTx = null;

    private bool $rpcDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['solana_address' => self::ME]);
        $this->actingAs($this->user);

        Http::fake(function (Request $req) {
            if ($this->rpcDown) {
                return Http::response('down', 503);
            }
            $result = match ($req['method']) {
                'getSignaturesForAddress' => $this->chainTx ? [['signature' => 'SIG1', 'err' => null]] : [],
                'getTransaction' => $this->chainTx,
            };

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
        });
    }

    private function solTx(int $received): array
    {
        return [
            'meta' => ['err' => null, 'preBalances' => [5_000_000_000, 1_000_000], 'postBalances' => [5_000_000_000 - $received - 5000, 1_000_000 + $received]],
            'transaction' => ['message' => ['accountKeys' => [['pubkey' => self::PAYER], ['pubkey' => self::ME]]]],
        ];
    }

    private function usdcTx(string $before, string $after): array
    {
        $bal = fn ($amount) => [['owner' => self::ME, 'mint' => self::USDC, 'uiTokenAmount' => ['amount' => $amount]]];

        return [
            'meta' => ['err' => null, 'preTokenBalances' => $before === '' ? [] : $bal($before), 'postTokenBalances' => $bal($after), 'preBalances' => [], 'postBalances' => []],
            'transaction' => ['message' => ['accountKeys' => [['pubkey' => self::PAYER]]]],
        ];
    }

    public function test_sol_request_shows_solana_pay_qr_and_detects_payment(): void
    {
        $this->post(route('payment-requests.store'), ['coin' => 'solana', 'amount' => '0.25', 'note' => 'patungan makan'])
            ->assertRedirect(route('payment-requests.show', $pr = PaymentRequest::sole()));

        $this->assertMatchesRegularExpression('/^solana:'.self::ME.'\?amount=0\.25&reference=[1-9A-HJ-NP-Za-km-z]{32,44}&label=Sakuria&message=patungan%20makan$/', $pr->solanaPayUrl());
        $this->get(route('payment-requests.show', $pr))->assertOk()->assertSee('data:image/svg+xml;base64,', false)->assertSee('0,25 SOL')->assertSee('Menunggu pembayaran');

        $this->getJson(route('payment-requests.status', $pr))->assertOk()->assertJson(['paid' => false]); // belum ada transaksi
        $this->chainTx = $this->solTx(240_000_000);                                                         // kurang bayar
        $this->getJson(route('payment-requests.status', $pr))->assertJson(['paid' => false]);

        $this->chainTx = $this->solTx(250_000_000);
        $this->getJson(route('payment-requests.status', $pr))->assertJson(['paid' => true]);
        $this->assertSame(['SIG1', self::PAYER], [$pr->fresh()->tx_signature, $pr->fresh()->payer]);
        $this->get(route('payment-requests.show', $pr))->assertSee('Pembayaran diterima')->assertDontSee('data:image/svg+xml', false);
        $this->get(route('payment-requests.index'))->assertSee('Lunas')->assertSee('+0,25 SOL');
    }

    public function test_usdc_request_uses_spl_token_and_token_balance_change(): void
    {
        $this->post(route('payment-requests.store'), ['coin' => 'usd-coin', 'amount' => '1.5']);
        $pr = PaymentRequest::sole();
        $this->assertStringContainsString('amount=1.5&spl-token='.self::USDC.'&reference=', $pr->solanaPayUrl());

        $this->chainTx = $this->usdcTx('', '1000000'); // akun token baru, hanya 1 USDC
        $this->getJson(route('payment-requests.status', $pr))->assertJson(['paid' => false]);
        $this->chainTx = $this->usdcTx('2000000', '3500000');
        $this->getJson(route('payment-requests.status', $pr))->assertJson(['paid' => true]);
    }

    public function test_validation_and_wallet_required(): void
    {
        $this->post(route('payment-requests.store'), ['coin' => 'usd-coin', 'amount' => '0.0000001'])->assertSessionHasErrors('amount'); // > 6 desimal
        $this->post(route('payment-requests.store'), ['coin' => 'tether', 'amount' => '1'])->assertSessionHasErrors('coin');            // tidak ada di devnet
        $this->post(route('payment-requests.store'), ['coin' => 'solana', 'amount' => '0'])->assertSessionHasErrors('amount');

        $this->user->forceFill(['solana_address' => null])->save();
        $this->get(route('payment-requests.index'))->assertSee('Tautkan wallet dulu');
        $this->post(route('payment-requests.store'), ['coin' => 'solana', 'amount' => '1'])->assertSessionHasErrors('amount');
        $this->assertSame(0, PaymentRequest::count());
    }

    public function test_other_users_cannot_see_request_and_rpc_failure_is_not_paid(): void
    {
        $this->post(route('payment-requests.store'), ['coin' => 'solana', 'amount' => '1']);
        $pr = PaymentRequest::sole();

        $this->rpcDown = true;
        $this->getJson(route('payment-requests.status', $pr))->assertOk()->assertJson(['paid' => false]);

        $this->actingAs(User::factory()->create());
        $this->get(route('payment-requests.show', $pr))->assertNotFound();
        $this->getJson(route('payment-requests.status', $pr))->assertNotFound();
        $this->delete(route('payment-requests.destroy', $pr))->assertNotFound();
    }

    private function request(): PaymentRequest
    {
        $this->post(route('payment-requests.store'), ['coin' => 'solana', 'amount' => '0.25', 'note' => 'patungan makan']);

        return PaymentRequest::sole();
    }

    public function test_paid_amount_is_added_to_crypto_holdings_once(): void
    {
        $pr = $this->request();
        $this->chainTx = $this->solTx(250_000_000);
        $this->getJson(route('payment-requests.status', $pr))->assertJson(['paid' => true]);
        $this->getJson(route('payment-requests.status', $pr))->assertJson(['paid' => true]);

        $holding = CryptoHolding::sole();
        $this->assertSame(['solana', '0.2500000000', 'Minta bayar: patungan makan', $this->user->id], [$holding->coin, $holding->quantity, $holding->note, $holding->user_id]);
        $this->get(route('payment-requests.show', $pr))->assertSee('Sudah masuk Aset Crypto')->assertDontSee('Tautan bayar');
    }

    public function test_share_link_lets_payer_pay_without_account(): void
    {
        $pr = $this->request();
        $link = $pr->shareUrl();
        $this->get(route('payment-requests.show', $pr))->assertSee('Tautan bayar')->assertSee(e($link), false)->assertSee('wa.me');

        auth()->logout();
        $this->get($link)->assertOk()->assertSee(strtok($this->user->name, ' ').' meminta pembayaran')
            ->assertSee('0,25 SOL')->assertSee('data:image/svg+xml;base64,', false)->assertDontSee($this->user->phone);

        // Tanpa tanda tangan atau dengan id lain: ditolak
        $this->get(route('pay.show', $pr->id))->assertForbidden();
        $this->get(str_replace('/bayar/'.$pr->id, '/bayar/'.($pr->id + 1), $link))->assertForbidden();

        // Pembayar memantau dari HP-nya; aset tetap masuk ke pemilik permintaan
        $status = URL::signedRoute('pay.status', $pr->id);
        $this->getJson($status)->assertJson(['paid' => false]);
        $this->chainTx = $this->solTx(250_000_000);
        $this->getJson($status)->assertJson(['paid' => true]);
        $this->assertSame($this->user->id, CryptoHolding::sole()->user_id);
        $this->get($link)->assertSee('Pembayaran diterima')->assertDontSee('data:image/svg+xml', false);
    }

    public function test_other_logged_in_user_can_pay_via_link_but_not_manage(): void
    {
        $pr = $this->request();

        $this->actingAs(User::factory()->create(['phone' => '089999999996']));
        $this->get($pr->shareUrl())->assertOk()->assertSee('0,25 SOL');
        $this->get(route('payment-requests.show', $pr))->assertNotFound();
        $this->delete(route('payment-requests.destroy', $pr))->assertNotFound();
    }

    public function test_status_explains_why_found_transaction_does_not_count(): void
    {
        $pr = $this->request();
        $other = '6yFBqWcSeXbWUpMiwzSHBSSDmZkz98S22QU9j2vUVkoa';
        $tx = fn (array $keys, array $pre, array $post, $err = null) => [
            'meta' => ['err' => $err, 'preBalances' => $pre, 'postBalances' => $post],
            'transaction' => ['message' => ['accountKeys' => array_map(fn ($k) => ['pubkey' => $k], $keys)]],
        ];

        $this->getJson(route('payment-requests.status', $pr))->assertExactJson(['paid' => false, 'problem' => null]);

        // Bayar ke diri sendiri dari wallet penerima: saldo hanya berkurang biaya
        $this->chainTx = $tx([self::ME], [4_000_000_000], [3_999_995_000]);
        $this->getJson(route('payment-requests.status', $pr))->assertJson(['paid' => false, 'problem' => 'Transaksi ditemukan, tapi dikirim dari wallet penerima sendiri. Bayar dari wallet lain.']);

        // Dikirim ke alamat lain
        $this->chainTx = $tx([self::PAYER, $other], [5_000_000_000, 0], [4_749_995_000, 250_000_000]);
        $this->getJson(route('payment-requests.status', $pr))->assertJsonPath('problem', 'Transaksi ditemukan, tapi tujuannya bukan wallet penerima. Jangan ubah alamat tujuan di wallet.');

        $this->chainTx = $this->solTx(100_000_000);
        $this->getJson(route('payment-requests.status', $pr))->assertJsonPath('problem', 'Transaksi ditemukan, tapi jumlahnya kurang dari yang diminta.');

        $this->chainTx = $tx([self::PAYER, self::ME], [5_000_000_000, 0], [5_000_000_000, 0], ['InstructionError' => [0, 'Custom']]);
        $this->getJson(route('payment-requests.status', $pr))->assertJsonPath('problem', 'Transaksi ditemukan tapi gagal di blockchain. Coba bayar lagi.');

        $this->assertNull($pr->fresh()->paid_at);
        $this->assertSame(0, CryptoHolding::count());
    }
}
