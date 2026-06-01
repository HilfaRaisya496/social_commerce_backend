<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use Illuminate\Http\Request;

class VoucherController extends Controller
{
    public function index()
    {
        $vouchers = Voucher::latest()->get();
        return response()->json($vouchers);
    }

    public function store(Request $request)
    {
        try {
            $request->validate([
                'code' => 'required|unique:vouchers',
                'discount_percent' => 'required|numeric',
                'max_discount' => 'required|numeric',
                'start_date' => 'required',
                'end_date' => 'required',
                'quota' => 'required|numeric'
            ]);

            $voucher = Voucher::create([
                'code' => $request->code,
                'discount_percent' => $request->discount_percent,
                'max_discount' => $request->max_discount,
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'quota' => $request->quota,
                'used' => 0
            ]);

            return response()->json([
                'message' => 'Voucher berhasil dibuat',
                'data' => $voucher
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal membuat voucher: ' . $e->getMessage()
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $voucher = Voucher::findOrFail($id);

            $request->validate([
                'code' => 'required|unique:vouchers,code,' . $id,
                'discount_percent' => 'required|numeric',
                'max_discount' => 'required|numeric',
                'start_date' => 'required',
                'end_date' => 'required',
                'quota' => 'required|numeric'
            ]);

            $voucher->update([
                'code' => $request->code,
                'discount_percent' => $request->discount_percent,
                'max_discount' => $request->max_discount,
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'quota' => $request->quota
            ]);

            return response()->json([
                'message' => 'Voucher berhasil diubah',
                'data' => $voucher
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal mengubah voucher: ' . $e->getMessage()
            ], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $voucher = Voucher::findOrFail($id);
            $voucher->delete();

            return response()->json([
                'message' => 'Voucher berhasil dihapus'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal menghapus voucher: ' . $e->getMessage()
            ], 500);
        }
    }

    public function check(Request $request)
    {
        $request->validate([
            'code' => 'required'
        ]);

        $voucher = Voucher::where('code', $request->code)
            ->where('start_date', '<=', now())
            ->where('end_date', '>=', now())
            ->first();

        if (!$voucher) {
            return response()->json([
                'message' => 'Voucher tidak valid atau sudah kadaluarsa'
            ], 400);
        }

        if ($voucher->used >= $voucher->quota) {
            return response()->json([
                'message' => 'Kuota voucher sudah habis'
            ], 400);
        }

        return response()->json($voucher);
    }

    public function active()
    {
        $vouchers = Voucher::where('start_date', '<=', now())
            ->where('end_date', '>=', now())
            ->whereColumn('used', '<', 'quota')
            ->latest()
            ->get();
        return response()->json($vouchers);
    }
}
