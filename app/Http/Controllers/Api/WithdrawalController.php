<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Withdrawal;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class WithdrawalController extends Controller
{
    // For Sellers: List their own withdrawals
    public function sellerIndex()
    {
        $sellerId = auth()->id();
        $withdrawals = Withdrawal::where('user_id', $sellerId)->latest()->get();
        $seller = User::find($sellerId);
        
        return response()->json([
            'balance' => $seller->balance,
            'withdrawals' => $withdrawals
        ]);
    }

    // For Sellers: Request a new withdrawal
    public function store(Request $request)
    {
        // Pengecekan Jam Operasional (08:00 - 21:00)
        $currentHour = (int) now()->format('H');
        if ($currentHour < 8 || $currentHour >= 21) {
            return response()->json(['message' => 'Penarikan dana hanya dapat dilakukan antara pukul 08:00 hingga 21:00 WIB'], 400);
        }

        $request->validate([
            'amount' => 'required|numeric|min:10000',
            'bank_name' => 'required|string',
            'account_number' => 'required|string',
            'account_name' => 'required|string',
        ]);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
            $seller = User::where('id', auth()->id())->lockForUpdate()->first();

            if ($seller->balance < $request->amount) {
                return response()->json(['message' => 'Saldo tidak mencukupi'], 400);
            }

            // Deduct balance immediately to prevent double spending
            $seller->balance -= $request->amount;
            $seller->save();

            $withdrawal = Withdrawal::create([
                'user_id' => $seller->id,
                'amount' => $request->amount,
                'bank_name' => $request->bank_name,
                'account_number' => $request->account_number,
                'account_name' => $request->account_name,
                'status' => 'pending'
            ]);

            return response()->json(['message' => 'Permintaan penarikan dana berhasil diajukan', 'withdrawal' => $withdrawal]);
        });
    }

    // For Admin: List all pending and past withdrawals
    public function adminIndex()
    {
        $withdrawals = Withdrawal::with('user')->latest()->get();
        return response()->json($withdrawals);
    }

    // For Admin: Approve a withdrawal
    public function approve(Request $request, $id)
    {
        $request->validate([
            'receipt_image' => 'required|image|max:4096'
        ]);

        $withdrawal = Withdrawal::findOrFail($id);

        if ($withdrawal->status !== 'pending') {
            return response()->json(['message' => 'Hanya penarikan berstatus pending yang dapat disetujui'], 400);
        }

        if ($request->hasFile('receipt_image')) {
            $path = $request->file('receipt_image')->store('withdrawals', 'public');
            $withdrawal->receipt_image = $path;
        }

        $withdrawal->status = 'approved';
        $withdrawal->admin_note = $request->admin_note;
        $withdrawal->save();

        return response()->json(['message' => 'Penarikan dana berhasil disetujui', 'withdrawal' => $withdrawal]);
    }
    
    // For Admin: Reject a withdrawal
    public function reject(Request $request, $id)
    {
        $request->validate([
            'admin_note' => 'required|string'
        ]);

        $withdrawal = Withdrawal::findOrFail($id);

        if ($withdrawal->status !== 'pending') {
            return response()->json(['message' => 'Hanya penarikan berstatus pending yang dapat ditolak'], 400);
        }

        $withdrawal->status = 'rejected';
        $withdrawal->admin_note = $request->admin_note;
        $withdrawal->save();

        // Refund the balance to seller
        $seller = User::find($withdrawal->user_id);
        $seller->balance += $withdrawal->amount;
        $seller->save();

        return response()->json(['message' => 'Penarikan dana ditolak dan saldo telah dikembalikan', 'withdrawal' => $withdrawal]);
    }
}
