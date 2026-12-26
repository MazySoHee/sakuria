@extends('layouts.app')

@section('title', 'Minta Bayar')
@section('back', route('payment-requests.index'))

@section('content')
@include('payment-requests._qr')

@if ($pr->paid_at)
    <a href="{{ route('crypto.index') }}" class="btn btn-ghost btn-block" style="margin-top: 12px"><x-icon name="trending-up" size="18" /> Sudah masuk Aset Crypto</a>
@else
    <section class="panel share-pay" style="margin-top: 12px">
        <label class="label" for="share-link">Tautan bayar</label>
        <p class="hint" style="margin-top: 0">Kirim ke yang membayar. Mereka bisa membuka QR dan tombol wallet di HP-nya tanpa akun Sakuria.</p>
        <input class="input" id="share-link" type="url" readonly value="{{ $pr->shareUrl() }}" onfocus="this.select()">
        <div class="btn-row">
            <button type="button" class="btn btn-ghost" style="flex: 1" data-share>Bagikan</button>
            <a class="btn btn-ghost" style="flex: 1" target="_blank" rel="noopener"
               href="https://wa.me/?text={{ rawurlencode('Bayar ' . rtrim(rtrim(number_format((float) $pr->amount, 9, ',', '.'), '0'), ',') . ' ' . $pr->symbol() . ($pr->note ? ' untuk ' . $pr->note : '') . ': ' . $pr->shareUrl()) }}">WhatsApp</a>
        </div>
        <p class="hint" id="share-msg" aria-live="polite"></p>
    </section>
    <script>
        document.querySelector('[data-share]').addEventListener('click', async function () {
            var link = document.getElementById('share-link').value, msg = document.getElementById('share-msg');
            try {
                if (navigator.share) { await navigator.share({ title: 'Minta bayar', url: link }); return; }
                await navigator.clipboard.writeText(link);
                msg.textContent = 'Tautan disalin.';
            } catch (e) { if (e.name !== 'AbortError') msg.textContent = 'Salin tautan di atas secara manual.'; }
        });
    </script>
@endif

<form method="POST" action="{{ route('payment-requests.destroy', $pr) }}" style="margin-top: 12px" onsubmit="return confirm('Hapus permintaan bayar ini dari Sakuria?')">
    @csrf @method('DELETE')
    <button type="submit" class="btn btn-ghost btn-block">Hapus</button>
</form>


@endsection
