@extends('layouts.guest')

@section('title', 'Bayar')

@section('content')
<h1 class="auth-title">{{ $owner ? $owner . ' meminta pembayaran' : 'Permintaan pembayaran' }}</h1>

@include('payment-requests._qr')

<p class="hint" style="text-align: center; margin-top: 12px">
    Pembayaran dikirim langsung dari wallet-mu ke wallet penerima di jaringan Solana {{ $pr->network }}. Sakuria tidak pernah memegang dana atau kunci wallet.
</p>
@endsection
