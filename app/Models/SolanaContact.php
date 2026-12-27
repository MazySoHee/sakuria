<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

/** Buku alamat Solana: hanya alamat yang sudah terbukti menerima kiriman yang disimpan */
class SolanaContact extends Model
{
    use BelongsToUser;

    protected $fillable = ['user_id', 'name', 'address'];
}
