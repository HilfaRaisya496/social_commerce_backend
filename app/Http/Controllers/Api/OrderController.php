<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Exception;

class OrderController extends Controller
{
    protected OrderService $orderService;

    public function __construct(OrderService $orderService)
    {
        $this->orderService = $orderService;
    }

    /**
     * Daftar pesanan milik pembeli
     */
    public function myOrders()
    {
        $this->orderService->autoCompleteShippedOrders();

        $orders = Order::with(['items.product', 'transaction'])
            ->where('buyer_id', auth()->id())
            ->latest()
            ->get();

        return response()->json($orders);
    }

    /**
     * Detail pesanan
     */
    public function show($id)
    {
        $this->orderService->autoCompleteShippedOrders();

        $orderQuery = Order::with(['items.product', 'seller', 'buyer', 'transaction'])
            ->where('id', $id);

        if (auth()->user()->role !== 'admin') {
            $orderQuery->where(function ($query) {
                $query->where('buyer_id', auth()->id())
                    ->orWhere('seller_id', auth()->id());
            });
        }

        $order = $orderQuery->firstOrFail();

        return response()->json($order);
    }

    /**
     * Daftar pesanan untuk penjual
     */
    public function sellerOrders(Request $request)
    {
        $this->orderService->autoCompleteShippedOrders();

        $search = $request->query('search');
        $cleanSearch = str_replace('#', '', $search);
        $numericSearch = ltrim($cleanSearch, '0');

        $orders = Order::with(['items.product', 'buyer'])
            ->where('seller_id', auth()->id())
            ->when($search, function ($query) use ($cleanSearch, $numericSearch) {
                $query->where(function ($q) use ($cleanSearch, $numericSearch) {
                    $q->where('id', 'like', "%$cleanSearch%")
                        ->orWhere('id', 'like', "%$numericSearch%")
                        ->orWhereHas('buyer', function ($bq) use ($cleanSearch) {
                            $bq->where('name', 'like', "%$cleanSearch%");
                        })
                        ->orWhereHas('items.product', function ($pq) use ($cleanSearch) {
                            $pq->where('name', 'like', "%$cleanSearch%");
                        });
                });
            })
            ->latest()
            ->paginate(5);

        return response()->json($orders);
    }

    /**
     * Memperbarui status pesanan
     */
    public function updateStatus(UpdateOrderStatusRequest $request, $id)
    {
        try {
            $order = Order::with('transaction')->findOrFail($id);
            
            $this->orderService->updateOrderStatus($order, $request->status, auth()->id());

            // Pemicu notifikasi setelah status dikirim
            if ($request->status === 'shipped') {
                $order->load('buyer');
            }

            return response()->json([
                'message' => 'Status pesanan berhasil diperbarui',
                'order' => $order
            ]);

        } catch (Exception $e) {
            $statusCode = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return response()->json(['message' => $e->getMessage()], $statusCode);
        }
    }

    /**
     * Memperbarui status transaksi setelah admin menyetujui
     */
    public function updateTransactionStatus(Request $request, $id)
    {
        // Fitur ini hanya untuk ADMIN
        if (auth()->user()->role !== 'admin') {
            return response()->json(['message' => 'Akses ditolak'], 403);
        }

        $request->validate([
            'payment_status' => 'required|in:pending,paid,failed'
        ]);

        $order = Order::with('transaction')->findOrFail($id);

        if (!$order->transaction) {
            return response()->json(['message' => 'Transaksi tidak ditemukan'], 404);
        }

        $order->transaction->payment_status = $request->payment_status;
        $order->transaction->save();

        if ($request->payment_status === 'paid') {
            $order->status = 'processed';
            $order->save();
        }

        return response()->json([
            'message' => 'Status transaksi berhasil diperbarui'
        ]);
    }

    /**
     * Unggah bukti bayar
     */
    public function uploadPaymentProof(Request $request, $id)
    {
        $request->validate([
            'payment_proof' => 'required|image|mimes:jpeg,png,jpg|max:2048'
        ]);

        $order = Order::with(['transaction', 'buyer'])->findOrFail($id);

        if ($order->buyer_id != auth()->id()) {
            return response()->json(['message' => 'Akses ditolak'], 403);
        }

        $path = $request->file('payment_proof')->store('payments', 'public');

        if (!$order->transaction) {
            $order->transaction()->create([
                'payment_method' => 'Transfer Bank',
                'payment_status' => 'checking',
                'payment_proof' => $path
            ]);
        } else {
            $order->transaction->update([
                'payment_proof' => $path,
                'payment_status' => 'checking'
            ]);
        }

        // Delegate notifikasi ke Service
        $this->orderService->sendAdminPaymentNotification($order);

        return response()->json([
            'message' => 'Bukti pembayaran berhasil diunggah',
            'payment_proof_url' => asset('storage/' . $path)
        ]);
    }

    /**
     * Perpanjang Garansi
     */
    public function extendWarranty($id)
    {
        try {
            $order = Order::findOrFail($id);
            $this->orderService->extendWarranty($order, auth()->id());
            
            return response()->json([
                'message' => 'Garansi berhasil diperpanjang. Waktu konfirmasi otomatis di-reset menjadi 7 hari dari sekarang.',
                'auto_complete_at' => now()->addDays(7)->format('Y-m-d H:i:s')
            ]);
        } catch (Exception $e) {
            $statusCode = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return response()->json(['message' => $e->getMessage()], $statusCode);
        }
    }
}
