<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Support\Solana;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/** Permintaan bayar lewat QR Solana Pay; dianggap lunas setelah transaksinya ditemukan & cocok di blockchain */
class PaymentRequest extends Model
{
    use BelongsToUser;

    protected $fillable = ['recipient', 'coin', 'amount', 'note', 'network', 'reference'];

    protected $casts = ['amount' => 'decimal:10', 'paid_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function symbol(): string
    {
        return CryptoHolding::COINS[$this->coin][0];
    }

    /** [mint, desimal] untuk token SPL; null untuk SOL */
    public function token(): ?array
    {
        return $this->coin === 'solana' ? null : Solana::SEND_TOKENS[$this->network][$this->coin];
    }

    /** Jumlah tanpa nol di belakang, titik desimal: "1.5" */
    public function plainAmount(): string
    {
        return rtrim(rtrim((string) $this->amount, '0'), '.');
    }

    /** URL transfer request Solana Pay (spesifikasi: docs.solanapay.com/spec) */
    public function solanaPayUrl(): string
    {
        $query = array_filter([
            'amount' => $this->plainAmount(),
            'spl-token' => $this->token()[0] ?? null,
            'reference' => $this->reference,
            'label' => config('app.name'),
            'message' => $this->note,
        ]);

        return 'solana:'.$this->recipient.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** Tautan halaman bayar untuk dibagikan; ditandatangani agar id lain tidak bisa ditebak */
    public function shareUrl(): string
    {
        return URL::signedRoute('pay.show', $this->id);
    }

    public function explorerUrl(): ?string
    {
        return $this->tx_signature
            ? 'https://explorer.solana.com/tx/'.$this->tx_signature.($this->network === 'mainnet' ? '' : '?cluster='.$this->network)
            : null;
    }

    /**
     * Cari pembayaran lewat reference: transaksi sukses yang menambah saldo penerima minimal sebesar jumlahnya.
     * Sama dengan validateTransfer di @solana/pay. Mengembalikan true bila (sudah) lunas.
     */
    /** Alasan transaksi ber-reference yang ditemukan tidak dianggap lunas (diisi checkPayment, tidak disimpan) */
    public ?string $problem = null;

    public function checkPayment(): bool
    {
        if ($this->paid_at || $this->network !== config('services.solana.send_cluster')) {
            return (bool) $this->paid_at;
        }

        $url = config('services.solana.send_rpc_url');
        $signatures = Solana::rpc($url, 'getSignaturesForAddress', [$this->reference, ['limit' => 10, 'commitment' => 'confirmed']]);
        foreach ($signatures as $sig) {
            if ($sig['err'] !== null || ! ($tx = Solana::getTransaction($url, $sig['signature']))) {
                continue;
            }
            $received = ($tx['meta']['err'] ?? null) === null ? $this->received($tx) : '0';
            if (bccomp($received, $this->rawAmount()) < 0) {
                $this->problem ??= $this->mismatch($tx, $received);

                continue;
            }
            DB::transaction(function () use ($sig, $tx) {
                $this->forceFill([
                    'tx_signature' => $sig['signature'],
                    'payer' => $tx['transaction']['message']['accountKeys'][0]['pubkey'] ?? null,
                    'paid_at' => now(),
                ])->save();
                // Koin yang diterima langsung masuk Aset Crypto pemilik (user_id eksplisit: bisa dipanggil dari halaman bayar publik)
                CryptoHolding::create([
                    'user_id' => $this->user_id,
                    'coin' => $this->coin,
                    'quantity' => $this->amount,
                    'note' => mb_substr('Minta bayar'.($this->note ? ': '.$this->note : ''), 0, 100),
                ]);
            });

            return true;
        }

        return false;
    }

    /** Pesan untuk pengguna: kenapa transaksi ini tidak melunasi permintaan */
    private function mismatch(array $tx, string $received): string
    {
        $payer = $tx['transaction']['message']['accountKeys'][0]['pubkey'] ?? null;

        return match (true) {
            ($tx['meta']['err'] ?? null) !== null => 'Transaksi ditemukan tapi gagal di blockchain. Coba bayar lagi.',
            $payer === $this->recipient => 'Transaksi ditemukan, tapi dikirim dari wallet penerima sendiri. Bayar dari wallet lain.',
            bccomp($received, '0') <= 0 => 'Transaksi ditemukan, tapi tujuannya bukan wallet penerima. Jangan ubah alamat tujuan di wallet.',
            default => 'Transaksi ditemukan, tapi jumlahnya kurang dari yang diminta.',
        };
    }

    /** Jumlah dalam satuan terkecil (lamport / unit token) */
    private function rawAmount(): string
    {
        $decimals = $this->token()[1] ?? 9;

        return bcmul((string) $this->amount, bcpow('10', (string) $decimals, 0), 0);
    }

    /** Pertambahan saldo penerima dalam transaksi ini (satuan terkecil) */
    private function received(array $tx): string
    {
        $meta = $tx['meta'];
        if ($token = $this->token()) {
            $sum = fn (array $balances) => array_reduce($balances, fn ($carry, $b) => ($b['owner'] ?? null) === $this->recipient && $b['mint'] === $token[0]
                ? bcadd($carry, $b['uiTokenAmount']['amount']) : $carry, '0');

            return bcsub($sum($meta['postTokenBalances'] ?? []), $sum($meta['preTokenBalances'] ?? []));
        }

        $i = array_search($this->recipient, array_column($tx['transaction']['message']['accountKeys'], 'pubkey'), true);

        return $i === false ? '0' : bcsub((string) $meta['postBalances'][$i], (string) $meta['preBalances'][$i]);
    }
}
