<?php

namespace App\Http\Controllers;

use App\Models\CryptoHolding;
use App\Models\SavingsGoal;
use App\Models\WalletAddress;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SavingsGoalController extends Controller
{
    public function index()
    {
        $goals = SavingsGoal::with('wallet')->orderBy('target_date')->orderBy('id')->get();
        // Target yang terhubung wallet: terkumpul diperbarui dari nilai wallet sekarang (disimpan, jadi pencarian ikut benar)
        if ($goals->contains(fn ($g) => $g->wallet)) {
            $prices = CryptoHolding::prices();
            foreach ($goals->filter(fn ($g) => $g->wallet) as $goal) {
                if (($value = $goal->wallet->value($prices)) !== null) {
                    $goal->update(['saved_amount' => round($value, 2)]);
                }
            }
        }

        return view('goals.index', compact('goals'));
    }

    public function create()
    {
        return view('goals.create', ['wallets' => WalletAddress::orderBy('id')->get()]);
    }

    public function store(Request $request)
    {
        SavingsGoal::create($this->validated($request));

        return redirect()->route('goals.index')->with('success', 'Target tabungan dibuat.');
    }

    public function edit(SavingsGoal $goal)
    {
        return view('goals.edit', ['goal' => $goal, 'wallets' => WalletAddress::orderBy('id')->get()]);
    }

    public function update(Request $request, SavingsGoal $goal)
    {
        $goal->update($this->validated($request));

        return redirect()->route('goals.index')->with('success', 'Target tabungan diperbarui.');
    }

    public function deposit(Request $request, SavingsGoal $goal)
    {
        if ($goal->wallet_address_id) {
            return back()->withErrors(['amount' => 'Target ini dihitung otomatis dari wallet. Isi wallet-nya untuk menambah tabungan.']);
        }
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:1', 'max:9999999999999']], [
            'amount.required' => 'Isi jumlah setoran.',
            'amount.min' => 'Setoran minimal Rp 1.',
        ]);
        $goal->increment('saved_amount', $data['amount']);

        $message = $goal->fresh()->remaining() <= 0 ? 'Selamat, target "'.$goal->name.'" tercapai!' : 'Setoran dicatat.';

        return redirect()->route('goals.index')->with('success', $message);
    }

    public function destroy(SavingsGoal $goal)
    {
        $goal->delete();

        return redirect()->route('goals.index')->with('success', 'Target tabungan dihapus.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'target_amount' => ['required', 'numeric', 'min:1', 'max:9999999999999'],
            'saved_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'target_date' => ['nullable', 'date'],
            'wallet_address_id' => ['nullable', 'integer'],
        ], [
            'name.required' => 'Nama target wajib diisi.',
            'target_amount.required' => 'Jumlah target wajib diisi.',
            'target_amount.min' => 'Jumlah target minimal Rp 1.',
            'saved_amount.min' => 'Jumlah terkumpul tidak boleh negatif.',
        ]);
        $data['saved_amount'] ??= 0; // kolom kosong dikirim sebagai null
        // Lewat scope pengguna: wallet milik orang lain dianggap tidak ada
        $data['wallet_address_id'] ??= null;
        if ($data['wallet_address_id'] && ! WalletAddress::find($data['wallet_address_id'])) {
            throw ValidationException::withMessages(['wallet_address_id' => 'Wallet tidak ditemukan.']);
        }

        return $data;
    }
}
