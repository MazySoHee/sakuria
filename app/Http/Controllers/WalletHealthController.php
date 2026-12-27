<?php

namespace App\Http\Controllers;

use App\Models\CryptoHolding;
use App\Models\WalletAddress;
use App\Support\Solana;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Cek kesehatan wallet tertaut: saldo SOL untuk biaya, akun token kosong yang sewanya bisa diambil kembali,
 * dan token tak dikenal (sering airdrop penipuan). Menutup akun: server menyusun, wallet menandatangani,
 * server memverifikasi di blockchain.
 */
class WalletHealthController extends Controller
{
    /** Batas akun per transaksi agar ukurannya aman di bawah 1232 byte */
    private const MAX_CLOSE = 12;

    /** Di bawah ini (0,001 SOL) wallet terancam tidak bisa membayar biaya transaksi berikutnya */
    private const LOW_SOL = 1_000_000;

    public function index(Request $request)
    {
        $owner = $request->user()->solana_address;
        $scan = null;
        if ($owner) {
            try {
                $scan = $this->scan($owner);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return view('wallet-health.index', [
            'owner' => $owner,
            'scan' => $scan,
            'cluster' => config('services.solana.send_cluster'),
            'lowSol' => self::LOW_SOL,
            'maxClose' => self::MAX_CLOSE,
        ]);
    }

    /** Langkah 1: daftar akun kosong dibaca ulang dari blockchain (bukan dari browser), lalu transaksi disusun */
    public function prepare(Request $request)
    {
        $owner = $request->user()->solana_address;
        if (! $owner) {
            throw ValidationException::withMessages(['wallet' => 'Tautkan wallet-mu dulu di menu Saya.']);
        }
        $url = config('services.solana.send_rpc_url');
        try {
            $scan = $this->scan($owner);
            $latest = Solana::rpc($url, 'getLatestBlockhash', [['commitment' => 'confirmed']])['value'];
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['wallet' => 'Jaringan Solana sedang tidak bisa dihubungi. Coba lagi sebentar lagi.']);
        }

        $close = array_slice($scan['closable'], 0, self::MAX_CLOSE);
        if ($close === []) {
            throw ValidationException::withMessages(['wallet' => 'Tidak ada akun token kosong untuk ditutup.']);
        }
        if (bccomp($scan['balance'], (string) Solana::BASE_FEE_LAMPORTS) < 0) {
            throw ValidationException::withMessages(['wallet' => 'Saldo SOL wallet-mu tidak cukup untuk biaya jaringan (±0,000005 SOL).']);
        }

        $accounts = array_column($close, 'pubkey');
        $request->session()->put('wallet_health', [
            'from' => $owner,
            'accounts' => $accounts,
            'reclaim' => array_reduce($close, fn ($sum, $a) => bcadd($sum, $a['lamports']), '0'),
            'last_valid' => (int) $latest['lastValidBlockHeight'],
        ]);

        return response()->json([
            'transaction' => base64_encode(Solana::closeAccountsTransaction($owner, $accounts, $latest['blockhash'])),
            'chain' => 'solana:'.config('services.solana.send_cluster'),
            'from' => $owner,
        ]);
    }

    /** Langkah 2: pastikan semua akun yang disiapkan benar-benar ditutup ke wallet pemiliknya. 202 = belum terkonfirmasi. */
    public function confirm(Request $request)
    {
        $request->validate(['signature' => ['required', 'string', 'max:200']]);
        $pending = $request->session()->get('wallet_health');
        $sigBytes = base64_decode($request->input('signature'), true);
        if (! $pending || $sigBytes === false || strlen($sigBytes) !== 64) {
            throw ValidationException::withMessages(['wallet' => 'Tidak ada pembersihan wallet yang sedang diproses.']);
        }
        $signature = Solana::base58Encode($sigBytes);
        $url = config('services.solana.send_rpc_url');
        $fail = function (string $message) use ($request) {
            $request->session()->forget('wallet_health');
            throw ValidationException::withMessages(['wallet' => $message]);
        };

        try {
            $tx = Solana::getTransaction($url, $signature);
            if ($tx === null) {
                if (Solana::rpc($url, 'getBlockHeight', [['commitment' => 'confirmed']]) > $pending['last_valid']) {
                    $fail('Transaksi kedaluwarsa sebelum masuk ke jaringan. Tidak ada yang berubah, silakan coba lagi.');
                }

                return response()->json(['pending' => true], 202);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['pending' => true], 202);
        }

        if (($tx['meta']['err'] ?? null) !== null) {
            $fail('Transaksi gagal di jaringan Solana. Akun token tidak berubah (hanya biaya jaringan yang terpakai).');
        }
        if (! $this->closesAll($tx, $pending)) {
            $fail('Transaksi di jaringan tidak sesuai dengan pembersihan yang disiapkan.');
        }

        $request->session()->forget('wallet_health');
        $sol = rtrim(rtrim(number_format((float) bcdiv($pending['reclaim'], Solana::LAMPORTS_PER_SOL, 9), 9, ',', '.'), '0'), ',');
        session()->flash('success', count($pending['accounts'])." akun token kosong ditutup. ±{$sol} SOL kembali ke wallet-mu.");

        return response()->json(['redirect' => route('wallet-health.index')]);
    }

    /**
     * Isi wallet di jaringan kirim: saldo SOL (lamports), akun kosong yang bisa ditutup,
     * token dikenal, dan token tak dikenal yang bersaldo.
     *
     * shortcut: hanya Token Program klasik; akun Token-2022 tidak diperiksa. Tambah programId Token-2022 bila perlu.
     */
    private function scan(string $owner): array
    {
        $url = config('services.solana.send_rpc_url');
        $balance = (string) Solana::rpc($url, 'getBalance', [$owner, ['commitment' => 'confirmed']])['value'];
        $accounts = Solana::rpc($url, 'getTokenAccountsByOwner', [$owner, ['programId' => Solana::TOKEN_PROGRAM], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']])['value'];

        $known = WalletAddress::SOLANA_TOKENS + array_flip(array_map(fn ($t) => $t[0], Solana::SEND_TOKENS[config('services.solana.send_cluster')] ?? []));
        $out = ['balance' => $balance, 'closable' => [], 'known' => [], 'unknown' => [], 'frozen' => 0];
        foreach ($accounts as $acc) {
            $info = $acc['account']['data']['parsed']['info'] ?? [];
            $row = [
                'pubkey' => $acc['pubkey'],
                'mint' => $info['mint'] ?? '',
                'lamports' => (string) ($acc['account']['lamports'] ?? 0),
                'amount' => $info['tokenAmount']['uiAmountString'] ?? '0',
                'symbol' => isset($known[$info['mint'] ?? '']) ? CryptoHolding::COINS[$known[$info['mint']]][0] : null,
            ];
            if (($info['state'] ?? '') === 'frozen') {
                $out['frozen']++;
            } elseif (($info['tokenAmount']['amount'] ?? '') === '0') {
                // Akun dengan otoritas tutup orang lain tidak bisa ditutup pemiliknya
                if (in_array($info['closeAuthority'] ?? null, [null, $owner], true)) {
                    $out['closable'][] = $row;
                }
            } else {
                $out[$row['symbol'] ? 'known' : 'unknown'][] = $row;
            }
        }
        $out['reclaim'] = array_reduce($out['closable'], fn ($sum, $a) => bcadd($sum, $a['lamports']), '0');

        return $out;
    }

    /** Pembayar biaya = pemilik, dan setiap akun yang disiapkan ditutup dengan tujuan & otoritas pemilik */
    private function closesAll(array $tx, array $pending): bool
    {
        $payer = $tx['transaction']['message']['accountKeys'][0] ?? [];
        if (($payer['pubkey'] ?? null) !== $pending['from'] || ! ($payer['signer'] ?? false)) {
            return false;
        }
        $closed = [];
        foreach ($tx['transaction']['message']['instructions'] ?? [] as $ix) {
            $info = $ix['parsed']['info'] ?? [];
            if (($ix['program'] ?? null) === 'spl-token' && ($ix['parsed']['type'] ?? null) === 'closeAccount'
                && ($info['destination'] ?? null) === $pending['from'] && ($info['owner'] ?? null) === $pending['from']) {
                $closed[] = $info['account'] ?? null;
            }
        }

        return array_diff($pending['accounts'], $closed) === [];
    }
}
