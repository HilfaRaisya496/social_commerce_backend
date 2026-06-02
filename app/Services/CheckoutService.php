<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;
use Exception;
use Midtrans\Config;
use Midtrans\Snap;

class CheckoutService
{
    /**
     * Memproses checkout pengguna dan membuat pesanan baru
     * 
     * @param int $userId ID pembeli
     * @param array $validatedData Data yang sudah divalidasi dari CheckoutRequest
     * @return Order
     * @throws Exception Jika terjadi kesalahan validasi stok atau voucher
     */
    public function processCheckout(int $userId, array $validatedData): Order
    {
        DB::beginTransaction();

        try {
            $cart = Cart::where('user_id', $userId)->lockForUpdate()->first();

            if (!$cart) {
                throw new Exception('Keranjang belanja kosong', 400);
            }

            // Lock the items to prevent concurrent processing
            $cartItemsCount = $cart->items()->count();
            if ($cartItemsCount === 0) {
                throw new Exception('Keranjang belanja kosong', 400);
            }

            // We must eagerly load items to process them
            $cart->load('items.product');

            $itemsToProcess = $cart->items;
            if (!empty($validatedData['cart_item_ids'])) {
                $itemsToProcess = $cart->items->filter(function ($item) use ($validatedData) {
                    return in_array($item->id, $validatedData['cart_item_ids']);
                });

                if ($itemsToProcess->isEmpty()) {
                    throw new Exception('Item yang dipilih tidak ditemukan dalam keranjang', 400);
                }
            }

            $total = 0;

            // Pengecekan Stok dan Pemotongan dengan Lock
            foreach ($itemsToProcess as $item) {
                $product = Product::where('id', $item->product_id)->lockForUpdate()->first();

                if (!$product) {
                    throw new Exception('Produk tidak ditemukan', 400);
                }

                if ($item->quantity > $product->stock) {
                    throw new Exception('Stok produk ' . $product->name . ' tidak mencukupi', 400);
                }

                $total += $product->price * $item->quantity;
                $item->setRelation('product', $product);
            }

            $discount = 0;
            $voucherId = null;

            // Proses Voucher
            if (!empty($validatedData['voucher_code'])) {
                $voucher = Voucher::where('code', $validatedData['voucher_code'])
                    ->where('start_date', '<=', now())
                    ->where('end_date', '>=', now())
                    ->lockForUpdate()
                    ->first();

                if (!$voucher) {
                    throw new Exception('Voucher tidak valid', 400);
                }

                if ($voucher->used >= $voucher->quota) {
                    throw new Exception('Voucher telah habis', 400);
                }

                $discount = ($voucher->discount_percent / 100) * $total;

                if ($discount > $voucher->max_discount) {
                    $discount = $voucher->max_discount;
                }

                $voucher->increment('used');
                $voucherId = $voucher->id;
            }

            // Asumsi 1 seller per checkout
            $sellerId = $itemsToProcess->first()->product->seller_id;

            // Buat Pesanan
            $order = Order::create([
                'buyer_id' => $userId,
                'seller_id' => $sellerId,
                'total_price' => $total,
                'voucher_id' => $voucherId,
                'discount_amount' => $discount,
                'final_price' => $total - $discount + 1000, // +1000 untuk Biaya Layanan Aplikasi
                'status' => 'pending',
                'shipping_address' => $validatedData['shipping_address']
            ]);

            // Buat Order Items & Kurangi Stok
            foreach ($itemsToProcess as $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $item->product_id,
                    'quantity' => $item->quantity,
                    'price' => $item->product->price,
                    'subtotal' => $item->product->price * $item->quantity
                ]);

                $product = $item->product;
                $product->stock -= $item->quantity;
                $product->save();
            }

            // Buat Transaksi Pembayaran
            Transaction::create([
                'order_id' => $order->id,
                'payment_method' => 'Midtrans',
                'payment_status' => 'pending'
            ]);

            // Konfigurasi Midtrans
            Config::$serverKey = config('midtrans.server_key');
            Config::$isProduction = config('midtrans.is_production');
            Config::$isSanitized = config('midtrans.is_sanitized');
            Config::$is3ds = config('midtrans.is_3ds');

            $buyer = $order->buyer;

            $params = [
                'transaction_details' => [
                    'order_id' => 'ORDER-' . $order->id . '-' . time(),
                    'gross_amount' => $order->final_price,
                ],
                'customer_details' => [
                    'first_name' => $buyer->name,
                    'email' => $buyer->email,
                ],
            ];

            $snapToken = Snap::getSnapToken($params);
            
            $order->snap_token = $snapToken;
            $order->save();

            // Hapus Item dari Keranjang
            foreach ($itemsToProcess as $item) {
                $item->delete();
            }

            DB::commit();

            return $order;

        } catch (Exception $e) {
            DB::rollBack();
            // Jika error berasal dari lemparan Exception logika bisnis (code 400), teruskan.
            // Jika Exception bawaan Laravel (misal query error), beri 500.
            $code = $e->getCode() === 400 ? 400 : 500;
            $msg = $code === 400 ? $e->getMessage() : 'Terjadi kesalahan sistem saat checkout';
            throw new Exception($msg, $code);
        }
    }
}
