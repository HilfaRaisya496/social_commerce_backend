<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MidtransWebhookController extends Controller
{
    /**
     * Handle incoming Midtrans webhook notification.
     */
    public function handle(Request $request)
    {
        $payload = $request->all();

        Log::info('Midtrans Webhook Received', $payload);

        $serverKey = config('midtrans.server_key');
        
        $orderId = $payload['order_id'] ?? '';
        $statusCode = $payload['status_code'] ?? '';
        $grossAmount = $payload['gross_amount'] ?? '';
        $signatureKey = $payload['signature_key'] ?? '';

        // Verify Signature
        $calculatedSignatureKey = hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);
        
        if ($calculatedSignatureKey !== $signatureKey) {
            Log::warning('Midtrans Invalid Signature', ['calculated' => $calculatedSignatureKey, 'received' => $signatureKey]);
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $transactionStatus = $payload['transaction_status'];
        $type = $payload['payment_type'] ?? 'midtrans';
        $fraudStatus = $payload['fraud_status'] ?? null;

        // Parse internal order ID
        $parts = explode('-', $orderId);
        $internalOrderId = count($parts) > 1 ? $parts[1] : str_replace('ORDER-', '', $orderId);
        $order = Order::find($internalOrderId);

        if (!$order) {
            Log::error('Order not found from Webhook', ['order_id' => $internalOrderId]);
            return response()->json(['message' => 'Order not found'], 404);
        }

        $transaction = Transaction::where('order_id', $order->id)->first();
        if (!$transaction) {
            Log::error('Transaction not found from Webhook', ['order_id' => $internalOrderId]);
            return response()->json(['message' => 'Transaction not found'], 404);
        }

        // Handle Status
        if ($transactionStatus == 'capture') {
            if ($fraudStatus == 'challenge') {
                $this->updateStatus($order, $transaction, 'pending', 'pending');
            } else if ($fraudStatus == 'accept') {
                $this->updateStatus($order, $transaction, 'processed', 'paid', $type);
            }
        } else if ($transactionStatus == 'settlement') {
            $this->updateStatus($order, $transaction, 'processed', 'paid', $type);
        } else if ($transactionStatus == 'cancel' || $transactionStatus == 'deny' || $transactionStatus == 'expire') {
            $this->updateStatus($order, $transaction, 'cancelled', 'failed', $type);
        } else if ($transactionStatus == 'pending') {
            $this->updateStatus($order, $transaction, 'pending', 'pending', $type);
        }

        return response()->json(['message' => 'Webhook processed successfully']);
    }

    private function updateStatus(Order $order, Transaction $transaction, $orderStatus, $paymentStatus, $paymentMethod = null)
    {
        $order->status = $orderStatus;
        $order->save();

        $transaction->payment_status = $paymentStatus;
        if ($paymentMethod) {
            $transaction->payment_method = $paymentMethod;
        }
        
        if ($paymentStatus == 'paid' && !$transaction->paid_at) {
            $transaction->paid_at = now();
        }
        
        $transaction->save();
        
        Log::info('Order status updated via Webhook', [
            'order_id' => $order->id,
            'new_status' => $orderStatus,
            'payment_status' => $paymentStatus
        ]);
    }
}
