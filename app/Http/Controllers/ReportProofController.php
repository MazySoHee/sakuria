<?php

namespace App\Http\Controllers;

use App\Models\ReportProof;
use App\Models\Transaction;
use App\Support\Solana;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Cap laporan bulanan di blockchain: server menyusun transaksi memo berisi hash laporan,
 * wallet pengguna menandatangani & mengirim, server memverifikasi memo on-chain sebelum mencatat.
 */
class ReportProofController extends Controller
{
    /** Langkah 1: susun transaksi memo untuk bulan ini */
    public function prepare(Request $request)
    {
        $data = $request->validate(['month' => ['required', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')]],
            ['month.before_or_equal' => 'Bulan yang belum berjalan tidak bisa dicap.']);

        $from = $request->user()->solana_address;
        if (! $from) {
            throw ValidationException::withMessages(['wallet' => 'Tautkan wallet-mu dulu di menu Saya.']);
        }
        $digest = Transaction::monthDigest($data['month']);
        if ($digest['count'] === 0) {
            throw ValidationException::withMessages(['month' => 'Belum ada transaksi di bulan ini untuk dicap.']);
        }

        $url = config('services.solana.send_rpc_url');
        try {
            $balance = (string) Solana::rpc($url, 'getBalance', [$from, ['commitment' => 'confirmed']])['value'];
            $latest = Solana::rpc($url, 'getLatestBlockhash', [['commitment' => 'confirmed']])['value'];
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['wallet' => 'Jaringan Solana sedang tidak bisa dihubungi. Coba lagi sebentar lagi.']);
        }
        if (bccomp($balance, (string) Solana::BASE_FEE_LAMPORTS) < 0) {
            throw ValidationException::withMessages(['wallet' => 'Saldo SOL wallet-mu tidak cukup untuk biaya jaringan (±0,000005 SOL).']);
        }

        $memo = ReportProof::memo($data['month'], $digest['hash']);
        $request->session()->put('report_proof', [
            'month' => $data['month'], 'hash' => $digest['hash'], 'count' => $digest['count'],
            'from' => $from, 'memo' => $memo, 'last_valid' => (int) $latest['lastValidBlockHeight'],
        ]);

        return response()->json([
            'transaction' => base64_encode(Solana::memoTransaction($from, $latest['blockhash'], $memo)),
            'chain' => 'solana:'.config('services.solana.send_cluster'),
            'from' => $from,
        ]);
    }

    /** Langkah 2: pastikan memo yang sama sudah masuk blockchain, baru dicatat. 202 = belum terkonfirmasi. */
    public function confirm(Request $request)
    {
        $request->validate(['signature' => ['required', 'string', 'max:200']]);
        $pending = $request->session()->get('report_proof');
        $sigBytes = base64_decode($request->input('signature'), true);
        if (! $pending || $sigBytes === false || strlen($sigBytes) !== 64) {
            throw ValidationException::withMessages(['wallet' => 'Tidak ada cap laporan yang sedang diproses.']);
        }
        $signature = Solana::base58Encode($sigBytes);
        $url = config('services.solana.send_rpc_url');
        $fail = function (string $message) use ($request) {
            $request->session()->forget('report_proof');
            throw ValidationException::withMessages(['wallet' => $message]);
        };

        try {
            $tx = Solana::getTransaction($url, $signature);
            if ($tx === null) {
                if (Solana::rpc($url, 'getBlockHeight', [['commitment' => 'confirmed']]) > $pending['last_valid']) {
                    $fail('Transaksi kedaluwarsa sebelum masuk ke jaringan. Silakan coba lagi.');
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
            $fail('Transaksi gagal di jaringan Solana.');
        }
        if (! $this->containsMemo($tx, $pending)) {
            $fail('Transaksi di jaringan tidak berisi cap laporan yang disiapkan, jadi tidak dicatat.');
        }

        ReportProof::firstOrCreate(['tx_signature' => $signature], [
            'month' => $pending['month'], 'hash' => $pending['hash'], 'transaction_count' => $pending['count'],
            'network' => config('services.solana.send_cluster'), 'wallet' => $pending['from'],
        ]);
        $request->session()->forget('report_proof');
        session()->flash('success', 'Laporan '.$pending['month'].' sudah dicap di blockchain Solana.');

        return response()->json(['redirect' => route('reports.index', ['month' => $pending['month']])]);
    }

    /** Ditandatangani wallet tertaut (pembayar biaya) dan berisi instruksi Memo dengan teks yang persis sama */
    private function containsMemo(array $tx, array $pending): bool
    {
        $payer = $tx['transaction']['message']['accountKeys'][0] ?? [];
        if (($payer['pubkey'] ?? null) !== $pending['from'] || ! ($payer['signer'] ?? false)) {
            return false;
        }
        foreach ($tx['transaction']['message']['instructions'] ?? [] as $ix) {
            if (($ix['program'] ?? null) === 'spl-memo' && ($ix['parsed'] ?? null) === $pending['memo']) {
                return true;
            }
        }

        return false;
    }
}
