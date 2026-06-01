<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Services\CheckoutService;
use Exception;

class CheckoutController extends Controller
{
    protected CheckoutService $checkoutService;

    public function __construct(CheckoutService $checkoutService)
    {
        $this->checkoutService = $checkoutService;
    }

    /**
     * Memproses pesanan dari keranjang pengguna
     */
    public function checkout(CheckoutRequest $request)
    {
        try {
            // Logika bisnis utama ditangani oleh Service
            $order = $this->checkoutService->processCheckout(auth()->id(), $request->validated());

            return response()->json([
                'message' => 'Checkout berhasil',
                'order' => $order
            ]);
            
        } catch (Exception $e) {
            // Error handling terpusat yang aman
            $statusCode = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return response()->json([
                'message' => $e->getMessage()
            ], $statusCode);
        }
    }
}
