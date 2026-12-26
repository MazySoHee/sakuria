<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Cap laporan bulanan: sidik jari SHA-256 transaksi satu bulan yang ditulis sebagai memo di blockchain Solana
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7);
            $table->char('hash', 64);
            $table->unsignedInteger('transaction_count');
            $table->string('network', 16);
            $table->string('wallet', 64);
            $table->string('tx_signature', 100)->unique();
            $table->timestamps();
            $table->index(['user_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_proofs');
    }
};
