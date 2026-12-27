@extends('layouts.app')

@section('title', 'Kesehatan Wallet')
@section('back', route('profile'))

@section('content')
@php
    $sol = fn ($lamports) => rtrim(rtrim(number_format((float) bcdiv((string) $lamports, \App\Support\Solana::LAMPORTS_PER_SOL, 9), 9, ',', '.'), '0'), ',');
    $short = fn ($a) => substr($a, 0, 4) . '…' . substr($a, -4);
@endphp

@if ($cluster !== 'mainnet')
    <div class="alert alert-warn" role="note">
        <x-icon name="alert-circle" size="20" />
        <span><strong>Mode uji coba ({{ $cluster }}).</strong> Yang diperiksa adalah isi wallet-mu di jaringan {{ $cluster }}.</span>
    </div>
@endif

@if (! $owner)
    <section class="panel empty">
        <span class="empty-icon"><x-icon name="shield" size="26" /></span>
        <strong>Tautkan wallet dulu</strong>
        <span>Kesehatan wallet diperiksa untuk wallet yang kamu tautkan di menu Saya.</span>
        <a href="{{ route('profile') }}" class="btn"><x-icon name="user" size="18" /> Buka Menu Saya</a>
    </section>
@elseif ($scan === null)
    <section class="panel empty">
        <span class="empty-icon"><x-icon name="alert-circle" size="26" /></span>
        <strong>Wallet belum bisa diperiksa</strong>
        <span>Jaringan Solana sedang tidak bisa dihubungi. Coba muat ulang sebentar lagi.</span>
    </section>
@else
    <p class="page-sub" style="margin-bottom: 12px">Wallet {{ $short($owner) }} · diperiksa langsung dari blockchain.</p>

    <ul class="panel list" aria-label="Hasil pemeriksaan wallet">
        @php $low = bccomp($scan['balance'], (string) $lowSol) < 0; @endphp
        <li class="list-item">
            <span class="cat-icon {{ $low ? 'expense' : 'income' }}" aria-hidden="true"><x-icon :name="$low ? 'alert-circle' : 'check-circle'" /></span>
            <span class="list-body">
                <span class="list-title">Saldo SOL untuk biaya: {{ $sol($scan['balance']) }} SOL</span>
                <span class="list-sub" style="white-space: normal">{{ $low ? 'Hampir habis. Setiap transaksi butuh ±0,000005 SOL; isi sedikit SOL agar wallet tetap bisa dipakai.' : 'Cukup untuk biaya transaksi.' }}</span>
            </span>
        </li>

        <li class="list-item">
            @php $n = count($scan['closable']); @endphp
            <span class="cat-icon {{ $n ? 'expense' : 'income' }}" aria-hidden="true"><x-icon :name="$n ? 'banknote' : 'check-circle'" /></span>
            <span class="list-body">
                <span class="list-title">{{ $n ? "{$n} akun token kosong" : 'Tidak ada akun token kosong' }}</span>
                <span class="list-sub" style="white-space: normal">
                    @if ($n)
                        Setiap akun token menahan ±0,002 SOL sebagai "sewa". Akun yang isinya 0 bisa ditutup, dan <strong>±{{ $sol($scan['reclaim']) }} SOL</strong> kembali ke wallet-mu.
                    @else
                        Tidak ada SOL yang tertahan di akun token kosong.
                    @endif
                </span>
            </span>
        </li>

        @if ($scan['unknown'])
            <li class="list-item">
                <span class="cat-icon expense" aria-hidden="true"><x-icon name="alert-circle" /></span>
                <span class="list-body">
                    <span class="list-title">{{ count($scan['unknown']) }} token tidak dikenal</span>
                    <span class="list-sub" style="white-space: normal">Token yang tiba-tiba muncul sering kiriman penipu. <strong>Jangan buka tautan di nama atau deskripsinya</strong> dan jangan menyetujui transaksi dari situsnya.
                        @foreach ($scan['unknown'] as $t)<br>{{ str_replace('.', ',', $t['amount']) }} token {{ $short($t['mint']) }}@endforeach
                    </span>
                </span>
            </li>
        @endif

        @foreach ($scan['known'] as $t)
            <li class="list-item">
                <span class="cat-icon income" aria-hidden="true"><x-icon name="check-circle" /></span>
                <span class="list-body">
                    <span class="list-title">{{ str_replace('.', ',', $t['amount']) }} {{ $t['symbol'] }}</span>
                    <span class="list-sub" style="white-space: normal">Token dikenal, akun aktif.</span>
                </span>
            </li>
        @endforeach

        @if ($scan['frozen'])
            <li class="list-item">
                <span class="cat-icon" aria-hidden="true"><x-icon name="lock" /></span>
                <span class="list-body">
                    <span class="list-title">{{ $scan['frozen'] }} akun token dibekukan</span>
                    <span class="list-sub" style="white-space: normal">Dibekukan oleh penerbit token, tidak bisa dipakai atau ditutup.</span>
                </span>
            </li>
        @endif
    </ul>

    @if ($scan['closable'])
        <form class="panel form-card" id="clean-form" style="margin-top: 14px" novalidate>
            <p class="hint">Kamu akan menyetujui transaksinya di wallet. Hanya akun yang isinya 0 yang ditutup; token lain tidak tersentuh.
                @if (count($scan['closable']) > $maxClose) Maksimal {{ $maxClose }} akun sekali jalan, ulangi untuk sisanya. @endif</p>
            <div class="error-text" id="wallet-error" role="alert"></div>
            <p class="hint" id="clean-status" aria-live="polite"></p>
            <button type="submit" class="btn btn-block" id="clean-btn"><x-icon name="banknote" size="18" /> Tutup akun kosong &amp; ambil ±{{ $sol($scan['reclaim']) }} SOL</button>
        </form>

        @include('partials.solana-send')
        <script>
            (function () {
                var form = document.getElementById('clean-form'), btn = document.getElementById('clean-btn');
                var status = document.getElementById('clean-status'), error = document.getElementById('wallet-error');
                form.addEventListener('submit', async function (e) {
                    e.preventDefault();
                    error.textContent = '';
                    var wallets = sakuriaWallets('solana:{{ $cluster }}');
                    if (!wallets.length) { error.textContent = 'Belum ada wallet yang terdeteksi. Pasang Phantom atau Solflare, atau buka halaman ini dari browser di aplikasi wallet-mu.'; return; }
                    btn.disabled = true;
                    try {
                        var result = await sakuriaSendSol(wallets[0], {}, function (text) { status.textContent = text; },
                            {prepare: '{{ route('wallet-health.prepare') }}', confirm: '{{ route('wallet-health.confirm') }}'});
                        location.href = result.redirect;
                    } catch (err) {
                        error.textContent = err.message;
                        status.textContent = '';
                        btn.disabled = false;
                    }
                });
            })();
        </script>
    @endif
@endif
@endsection
