<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Target tabungan: catatan progres saja, tidak memindahkan saldo. Bila terhubung wallet, terkumpul = nilai Rupiah isi wallet. */
class SavingsGoal extends Model
{
    use BelongsToUser;

    protected $fillable = ['user_id', 'wallet_address_id', 'name', 'target_amount', 'saved_amount', 'target_date'];

    protected $casts = [
        'target_amount' => 'decimal:2',
        'saved_amount' => 'decimal:2',
        'target_date' => 'date',
    ];

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(WalletAddress::class, 'wallet_address_id');
    }

    public function pct(): int
    {
        return (int) min(100, floor((float) $this->saved_amount / (float) $this->target_amount * 100));
    }

    public function remaining(): float
    {
        return max(0, (float) $this->target_amount - (float) $this->saved_amount);
    }

    /** Setoran per bulan agar target tercapai tepat waktu; null jika tanpa tenggat atau sudah tercapai */
    public function monthlyNeeded(): ?float
    {
        if (! $this->target_date || $this->remaining() <= 0) {
            return null;
        }
        // Bulan tersisa termasuk bulan ini; tenggat yang sudah lewat dihitung 1 bulan
        $months = max(1, (int) now()->startOfMonth()->diffInMonths($this->target_date->copy()->startOfMonth()) + 1);

        return ceil($this->remaining() / $months);
    }
}
