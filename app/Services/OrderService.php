<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class OrderService
{
    /**
     * Memperbarui status pesanan dari 'shipped' menjadi 'completed' secara otomatis 
     * setelah 7 hari sejak terakhir di-update.
     */
    public function autoCompleteShippedOrders(): void
    {
        $threshold = now()->subDays(7);
        
        $orders = Order::where('status', 'shipped')
             ->where('updated_at', '<=', $threshold)
             ->get();

        foreach ($orders as $order) {
            $platformFeeRate = 0.02; // 2% fee
            $sellerBruto = $order->total_price - $order->discount_amount;
            $fee = $sellerBruto * $platformFeeRate;
            $netRevenue = $sellerBruto - $fee;

            $seller = \App\Models\User::find($order->seller_id);
            if ($seller) {
                $seller->balance += $netRevenue;
                $seller->save();
            }

            $order->status = 'completed';
            $order->save();
        }
    }

    /**
     * Mengirimkan notifikasi Telegram kepada Admin untuk verifikasi pembayaran
     * 
     * @param Order $order
     */
    public function sendAdminPaymentNotification(Order $order): void
    {
        $orderNumber = '#' . str_pad($order->id, 5, '0', STR_PAD_LEFT);
        $message = "🔔 *Notifikasi Pembayaran Baru*\n\n"
                 . "Order ID: `{$orderNumber}`\n"
                 . "Pembeli: `{$order->buyer->name}`\n"
                 . "Total Pembayaran: *Rp " . number_format($order->final_price, 0, ',', '.') . "*\n"
                 . "Status: *Checking Admin*\n\n"
                 . "Silakan verifikasi bukti pembayaran di Admin Panel.";

        $botToken = env('TELEGRAM_BOT_TOKEN');
        $chatIds = env('TELEGRAM_CHAT_ID');

        if ($botToken && $chatIds) {
            $chatIdArray = explode(',', $chatIds);
            foreach ($chatIdArray as $chatId) {
                $chatId = trim($chatId);
                if (!empty($chatId)) {
                    // Menggunakan dispatch queue atau request async lebih disarankan
                    // Namun di sini kita set timeout agar tidak memblokir API jika Telegram lambat
                    try {
                        Http::timeout(3)->post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                            'chat_id' => $chatId,
                            'text' => $message,
                            'parse_mode' => 'Markdown'
                        ]);
                    } catch (Exception $e) {
                        Log::error("Failed to send Telegram notification to {$chatId}: " . $e->getMessage());
                    }
                }
            }
        }
    }

    /**
     * Memperbarui status pesanan.
     * 
     * @param Order $order
     * @param string $newStatus
     * @param int $userId ID pengguna yang melakukan request
     */
    public function updateOrderStatus(Order $order, string $newStatus, int $userId): void
    {
        $isSeller = ($order->seller_id === $userId);
        $isBuyer = ($order->buyer_id === $userId);

        if (!$isSeller && !$isBuyer) {
            throw new Exception('Akses ditolak', 403);
        }

        // Proteksi untuk Buyer: Hanya boleh mengubah status ke 'completed'
        if ($isBuyer && !$isSeller) {
            if ($newStatus !== 'completed') {
                throw new Exception('Pembeli hanya diizinkan untuk menyelesaikan pesanan.', 400);
            }
            if ($order->status !== 'shipped') {
                throw new Exception('Pesanan belum dikirim, tidak dapat diselesaikan.', 400);
            }
        }

        // Proteksi untuk Seller: Validasi alur pesanan
        if ($isSeller && !$isBuyer) {
            if ($newStatus === 'processed' && $order->status !== 'pending') {
                throw new Exception('Pesanan tidak dalam status pending.', 400);
            }
            if ($newStatus === 'shipped' && $order->status !== 'processed') {
                throw new Exception('Pesanan harus diproses terlebih dahulu sebelum dikirim.', 400);
            }
            if ($newStatus === 'completed') {
                throw new Exception('Hanya pembeli yang dapat menyelesaikan pesanan secara manual.', 400);
            }
        }

        if ($newStatus === 'completed' && $order->status !== 'completed') {
            $platformFeeRate = 0.02; // 2% fee
            $sellerBruto = $order->total_price - $order->discount_amount;
            $fee = $sellerBruto * $platformFeeRate;
            $netRevenue = $sellerBruto - $fee;

            $seller = \App\Models\User::find($order->seller_id);
            if ($seller) {
                $seller->balance += $netRevenue;
                $seller->save();
            }
        }

        $order->status = $newStatus;
        $order->save();
    }

    /**
     * Memperpanjang masa garansi pesanan (reset waktu auto-complete menjadi 7 hari ke depan).
     * 
     * @param Order $order
     * @param int $userId
     */
    public function extendWarranty(Order $order, int $userId): void
    {
        if ($order->buyer_id !== $userId) {
            throw new Exception('Akses ditolak', 403);
        }
        
        if ($order->status !== 'shipped') {
            throw new Exception('Hanya pesanan dalam pengiriman yang dapat diperpanjang garansinya.', 400);
        }
        
        $order->touch();
    }
}
