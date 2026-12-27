<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Solana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WalletHealthTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';

    private const EMPTY1 = 'So11111111111111111111111111111111111111112';

    private const EMPTY2 = 'SysvarRent111111111111111111111111111111111';

    private const USDC_DEVNET = '4zMMC9srt5Ri5X14GAgXhaHii3GnPAEERYPJgZJDncDU';

    private const HASH = 'GHtXQBsoZHVnNFa9YevAzFr17DJjgHXk3ycTKD5xD3Zi';

    private int $balance = 50_000_000;

    private ?array $chainTx = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['solana_address' => self::OWNER]));

        $acc = fn ($pubkey, $mint, $amount, array $extra = []) => ['pubkey' => $pubkey, 'account' => ['lamports' => 2_039_280, 'data' => ['parsed' => ['info' => $extra + [
            'mint' => $mint, 'owner' => self::OWNER, 'state' => 'initialized',
            'tokenAmount' => ['amount' => $amount === '0' ? '0' : '25500000', 'uiAmountString' => $amount],
        ]]]]];

        Http::fake(function (Request $req) use ($acc) {
            $result = match ($req['method']) {
                'getBalance' => ['value' => $this->balance],
                'getTokenAccountsByOwner' => ['value' => [
                    $acc(self::EMPTY1, 'SpamMint1', '0'),                                       // kosong -> bisa ditutup
                    $acc(self::EMPTY2, self::USDC_DEVNET, '0'),                                 // kosong -> bisa ditutup
                    $acc('LockedEmpty1', 'SpamMint2', '0', ['closeAuthority' => 'SomeoneElse']), // otoritas tutup orang lain
                    $acc('UsdcAcc1', self::USDC_DEVNET, '25.5'),                                // token dikenal
                    $acc('SpamAcc1', 'SpamMint3', '1000'),                                      // token tak dikenal
                    $acc('FrozenAcc1', 'SpamMint4', '5', ['state' => 'frozen']),
                ]],
                'getLatestBlockhash' => ['value' => ['blockhash' => self::HASH, 'lastValidBlockHeight' => 1000]],
                'getTransaction' => $this->chainTx,
                'getBlockHeight' => 900,
            };

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
        });
    }

    private function closeTx(array $accounts, string $dest = self::OWNER): array
    {
        return ['meta' => ['err' => null], 'transaction' => ['message' => [
            'accountKeys' => [['pubkey' => self::OWNER, 'signer' => true]],
            'instructions' => array_map(fn ($a) => ['program' => 'spl-token', 'parsed' => ['type' => 'closeAccount',
                'info' => ['account' => $a, 'destination' => $dest, 'owner' => self::OWNER]]], $accounts),
        ]]];
    }

    public function test_health_report_lists_problems(): void
    {
        $this->get(route('wallet-health.index'))->assertOk()
            ->assertSee('0,05 SOL')->assertSee('Cukup untuk biaya transaksi.')
            ->assertSee('2 akun token kosong')->assertSee('±0,00407856 SOL', false)
            ->assertSee('1 token tidak dikenal')->assertSee('1000 token Spam…int3')
            ->assertSee('25,5 USDC')->assertSee('1 akun token dibekukan');

        $this->balance = 100;
        $this->get(route('wallet-health.index'))->assertSee('Hampir habis.');
    }

    public function test_close_empty_accounts_is_verified_on_chain(): void
    {
        $res = $this->postJson(route('wallet-health.prepare'))->assertOk()->assertJson(['from' => self::OWNER, 'chain' => 'solana:devnet']);
        // Akun dengan otoritas tutup orang lain tidak ikut ditutup
        $this->assertSame(Solana::closeAccountsTransaction(self::OWNER, [self::EMPTY1, self::EMPTY2], self::HASH), base64_decode($res->json('transaction')));

        $sig = base64_encode(random_bytes(64));
        $this->postJson(route('wallet-health.confirm'), ['signature' => $sig])->assertStatus(202);

        // SOL dikirim ke alamat lain: ditolak
        $this->chainTx = $this->closeTx([self::EMPTY1, self::EMPTY2], 'Attacker111');
        $this->postJson(route('wallet-health.confirm'), ['signature' => $sig])->assertStatus(422);

        $this->postJson(route('wallet-health.prepare'))->assertOk();
        $this->chainTx = $this->closeTx([self::EMPTY1]); // salah satu tidak ditutup
        $this->postJson(route('wallet-health.confirm'), ['signature' => $sig])->assertStatus(422);

        $this->postJson(route('wallet-health.prepare'))->assertOk();
        $this->chainTx = $this->closeTx([self::EMPTY1, self::EMPTY2]);
        $this->postJson(route('wallet-health.confirm'), ['signature' => $sig])->assertOk()->assertJson(['redirect' => route('wallet-health.index')]);
        $this->assertSame('2 akun token kosong ditutup. ±0,00407856 SOL kembali ke wallet-mu.', session('success'));
    }

    public function test_close_transaction_layout(): void
    {
        $tx = Solana::closeAccountsTransaction(self::OWNER, [self::EMPTY1, self::EMPTY2], self::HASH);
        $msg = substr($tx, 65);
        $this->assertSame("\x01\x00\x01\x04", substr($msg, 0, 4)); // header + 4 kunci
        $this->assertSame(Solana::base58Decode(Solana::TOKEN_PROGRAM), substr($msg, 4 + 96, 32));
        // dua instruksi CloseAccount: program #3, akun [i, pemilik, pemilik], data [9]
        $this->assertSame("\x02\x03\x03\x01\x00\x00\x01\x09\x03\x03\x02\x00\x00\x01\x09", substr($msg, 4 + 128 + 32));
    }

    public function test_requires_linked_wallet_and_fee(): void
    {
        $this->balance = 0;
        $this->postJson(route('wallet-health.prepare'))->assertStatus(422)->assertJsonValidationErrors('wallet');

        $this->actingAs(User::factory()->create(['phone' => '089999999996']));
        $this->get(route('wallet-health.index'))->assertOk()->assertSee('Tautkan wallet dulu')->assertDontSee('akun token kosong');
        $this->postJson(route('wallet-health.prepare'))->assertStatus(422);
        // Sesi pembersihan pengguna lain tidak bisa dikonfirmasi
        $this->postJson(route('wallet-health.confirm'), ['signature' => base64_encode(random_bytes(64))])->assertStatus(422);
    }
}
