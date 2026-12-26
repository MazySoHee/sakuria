<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

/** Bukti laporan bulanan di blockchain: hanya hash yang dipublikasikan, isi laporan tetap di Sakuria */
class ReportProof extends Model
{
    use BelongsToUser;

    protected $fillable = ['user_id', 'month', 'hash', 'transaction_count', 'network', 'wallet', 'tx_signature'];

    /** Teks memo on-chain; hanya ASCII agar murah compute unit */
    public static function memo(string $month, string $hash): string
    {
        return "Sakuria laporan {$month} sha256:{$hash}";
    }

    public function explorerUrl(): string
    {
        return 'https://explorer.solana.com/tx/'.$this->tx_signature.($this->network === 'mainnet' ? '' : '?cluster='.$this->network);
    }
}
