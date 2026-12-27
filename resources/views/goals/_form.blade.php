@foreach ([
    ['name', 'Nama target', 'text', 'Contoh: Mudik Lebaran', true],
    ['target_amount', 'Jumlah target (Rp)', 'number', '5000000', true],
    ['saved_amount', 'Sudah terkumpul (Rp)', 'number', '0', false],
    ['target_date', 'Tenggat', 'date', '', false],
] as [$field, $label, $type, $placeholder, $required])
    <div class="field">
        <label class="label" for="{{ $field }}">{{ $label }} @unless ($required)<span class="label-opt">(opsional)</span>@endunless</label>
        <input class="input @error($field) is-invalid @enderror" type="{{ $type }}" name="{{ $field }}" id="{{ $field }}"
               placeholder="{{ $placeholder }}" @if ($type === 'number') inputmode="decimal" step="1" min="0" @endif
               @if ($field === 'name') maxlength="100" @endif @if ($required) required @endif
               value="{{ old($field, match (true) {
                   ! $goal => '',
                   $field === 'target_date' => $goal->target_date?->format('Y-m-d'),
                   $type === 'number' => (float) $goal->$field,
                   default => $goal->$field,
               }) }}"
               @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror>
        @error($field) <div class="error-text" id="{{ $field }}-error">{{ $message }}</div> @enderror
    </div>
@endforeach
@if ($wallets->isNotEmpty())
    <div class="field">
        <label class="label" for="wallet_address_id">Hitung dari wallet crypto <span class="label-opt">(opsional)</span></label>
        <select class="input @error('wallet_address_id') is-invalid @enderror" name="wallet_address_id" id="wallet_address_id" aria-describedby="wallet-hint">
            <option value="">Tidak, saya catat sendiri</option>
            @foreach ($wallets as $w)
                <option value="{{ $w->id }}" @selected((string) old('wallet_address_id', $goal?->wallet_address_id) === (string) $w->id)>{{ $w->label ?: $w->shortAddress() }}</option>
            @endforeach
        </select>
        <div class="hint" id="wallet-hint">Bila dipilih, "Sudah terkumpul" otomatis mengikuti nilai Rupiah isi wallet itu (harga CoinGecko).</div>
        @error('wallet_address_id') <div class="error-text">{{ $message }}</div> @enderror
    </div>
@endif
<p class="hint">Target tabungan hanya catatan progres. Saldo kartu dan wallet tidak berubah.</p>
<button type="submit" class="btn btn-block">{{ $submitLabel }}</button>
