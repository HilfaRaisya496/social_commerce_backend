<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\DB;

class SellerController extends Controller
{
    public function statistics()
    {
        $sellerId = auth()->id();

        // 1. Basic Stats
        $totalProducts = Product::where('seller_id', $sellerId)->count();
        $pendingOrders = Order::where('seller_id', $sellerId)->where('status', 'pending')->count();
        $completedOrders = Order::where('seller_id', $sellerId)->where('status', 'completed')->count();

        $revenue = Order::where('seller_id', $sellerId)
            ->where('status', 'completed')
            ->sum('final_price');

        // 2. Growth (based on month-over-month revenue)
        $currentMonthRevenue = Order::where('seller_id', $sellerId)
            ->where('status', 'completed')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->sum('final_price');

        $lastMonthRevenue = Order::where('seller_id', $sellerId)
            ->where('status', 'completed')
            ->whereMonth('created_at', now()->subMonth()->month)
            ->whereYear('created_at', now()->subMonth()->year)
            ->sum('final_price');

        $growth = 0;
        if ($lastMonthRevenue > 0) {
            $growth = (($currentMonthRevenue - $lastMonthRevenue) / $lastMonthRevenue) * 100;
        } elseif ($currentMonthRevenue > 0) {
            $growth = 100;
        }

        // 3. Recent Orders
        $recentOrders = Order::with(['buyer', 'items.product'])
            ->where('seller_id', $sellerId)
            ->latest()
            ->take(5)
            ->get()
            ->map(function ($order) {
                // Get one product name from items for display
                $item = $order->items->first();
                $productName = $item && $item->product ? $item->product->name : 'No items';

                return [
                    'id' => '#' . str_pad($order->id, 5, '0', STR_PAD_LEFT),
                    'customer' => $order->buyer->name ?? 'Unknown',
                    'product' => $productName,
                    'amount' => 'Rp ' . number_format($order->final_price, 0, ',', '.'),
                    'status' => $order->status
                ];
            });

        // 4. Top Products
        $topProducts = Product::where('seller_id', $sellerId)
            ->withCount([
                'orderItems as total_sales' => function ($query) {
                    $query->whereHas('order', function ($q) {
                        $q->where('status', 'completed');
                    });
                }
            ])
            ->orderByDesc('total_sales')
            ->take(5)
            ->get()
            ->map(function ($product) {
                return [
                    'name' => $product->name,
                    'sales' => $product->total_sales ?? 0,
                    'price' => 'Rp ' . number_format($product->price, 0, ',', '.'),
                    'image' => $product->image_url
                ];
            });

        // 5. Monthly Revenue for Chart
        $chartLabels = [];
        $chartData = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = now()->subMonths($i);
            $chartLabels[] = $month->format('M');
            $chartData[] = (int) Order::where('seller_id', $sellerId)
                ->where('status', 'completed')
                ->whereMonth('created_at', $month->month)
                ->whereYear('created_at', $month->year)
                ->sum('final_price');
        }

        // 6. Recent Chats
        $recentChats = DB::table('messages')
            ->join('users', 'messages.sender_id', '=', 'users.id')
            ->where('messages.receiver_id', $sellerId)
            ->select('users.id', 'users.name', 'users.profile_image', 'messages.message', 'messages.created_at', 'messages.is_read')
            ->orderBy('messages.created_at', 'desc')
            ->get()
            ->unique('id')
            ->take(5)
            ->map(function ($chat) {
                // Manually handle profile image URL if it's not a full URL
                $avatar = $chat->profile_image;
                if ($avatar && !filter_var($avatar, FILTER_VALIDATE_URL)) {
                    $avatar = asset('storage/' . $avatar);
                }

                return [
                    'user_id' => $chat->id,
                    'name' => $chat->name,
                    'avatar' => $avatar,
                    'last_message' => \Illuminate\Support\Str::limit($chat->message, 30),
                    'time' => \Carbon\Carbon::parse($chat->created_at)->diffForHumans(),
                    'is_read' => $chat->is_read
                ];
            })->values();

        return response()->json([
            'total_products' => $totalProducts,
            'pending_orders' => $pendingOrders,
            'completed_orders' => $completedOrders,
            'revenue' => 'Rp ' . number_format($revenue, 0, ',', '.'),
            'growth' => round($growth, 1),
            'recent_orders' => $recentOrders,
            'top_products' => $topProducts,
            'recent_chats' => $recentChats,
            'chart' => [
                'labels' => $chartLabels,
                'data' => $chartData
            ]
        ]);
    }
    public function transactions()
    {
        $sellerId = auth()->id();

        $platformFeeRate = 0.02; // 2% fee

        $completedBruto = Order::where('seller_id', $sellerId)
            ->where('status', 'completed')
            ->sum(\Illuminate\Support\Facades\DB::raw('total_price - discount_amount'));

        $pendingBruto = Order::where('seller_id', $sellerId)
            ->whereIn('status', ['pending', 'processed', 'shipped'])
            ->sum(\Illuminate\Support\Facades\DB::raw('total_price - discount_amount'));

        $totalRevenue = $completedBruto * (1 - $platformFeeRate);
        $pendingRevenue = $pendingBruto * (1 - $platformFeeRate);
        $totalFees = ($completedBruto + $pendingBruto) * $platformFeeRate;

        $transactions = Order::with(['buyer'])
            ->where('seller_id', $sellerId)
            ->latest()
            ->get()
            ->map(function ($order) use ($platformFeeRate) {
                $sellerBruto = $order->total_price - $order->discount_amount;
                $fee = $sellerBruto * $platformFeeRate;
                return [
                    'transaction_id' => 'TRX-' . str_pad($order->id, 7, '0', STR_PAD_LEFT),
                    'order_number' => '#' . str_pad($order->id, 5, '0', STR_PAD_LEFT),
                    'customer' => $order->buyer->name ?? 'Pembeli',
                    'amount' => 'Rp ' . number_format($sellerBruto, 0, ',', '.'),
                    'fee' => 'Rp ' . number_format($fee, 0, ',', '.'),
                    'net' => 'Rp ' . number_format($sellerBruto - $fee, 0, ',', '.'),
                    'status' => $order->status,
                    'date' => $order->created_at->format('d M Y, H:i')
                ];
            });

        return response()->json([
            'stats' => [
                'total_revenue' => 'Rp ' . number_format($totalRevenue, 0, ',', '.'),
                'pending_revenue' => 'Rp ' . number_format($pendingRevenue, 0, ',', '.'),
                'platform_fees' => 'Rp ' . number_format($totalFees, 0, ',', '.')
            ],
            'transactions' => $transactions
        ]);
    }

    public function notifications()
    {
        $sellerId = auth()->id();

        // 1. New Orders Notif
        $newOrders = Order::with('buyer')
            ->where('seller_id', $sellerId)
            ->where('status', 'processed')
            ->latest('updated_at')
            ->take(5)
            ->get()
            ->map(function ($order) {
                // Check if marked as read in cache
                $cacheKey = "notif_read_order_{$order->id}";
                if (cache()->has($cacheKey))
                    return null;

                return [
                    'id' => 'order_' . $order->id,
                    'type' => 'order',
                    'title' => 'Pesanan Baru!',
                    'message' => 'Pesanan #' . str_pad($order->id, 5, '0', STR_PAD_LEFT) . ' dari ' . ($order->buyer->name ?? 'Pembeli') . ' perlu diproses.',
                    'time' => $order->updated_at->diffForHumans(),
                    'raw_time' => $order->updated_at, // Add raw time for better sorting
                    'is_read' => false,
                    'icon' => 'shopping-bag',
                    'bg_color' => 'bg-blue-100',
                    'text_color' => 'text-blue-600'
                ];
            })->filter();

        // 2. New Reviews Notif
        $newReviews = DB::table('reviews')
            ->join('products', 'reviews.product_id', '=', 'products.id')
            ->join('users', 'reviews.buyer_id', '=', 'users.id')
            ->where('products.seller_id', $sellerId)
            ->select('reviews.*', 'products.name as product_name', 'users.name as buyer_name')
            ->latest()
            ->take(5)
            ->get()
            ->map(function ($review) {
                // Check if marked as read in cache
                $cacheKey = "notif_read_review_{$review->id}";
                if (cache()->has($cacheKey))
                    return null;

                return [
                    'id' => 'review_' . $review->id,
                    'type' => 'review',
                    'title' => 'Ulasan Produk',
                    'message' => $review->buyer_name . ' memberikan rating ' . $review->rating . ' pada ' . $review->product_name,
                    'time' => \Carbon\Carbon::parse($review->created_at)->diffForHumans(),
                    'raw_time' => $review->created_at, // Add raw time for better sorting
                    'is_read' => false,
                    'icon' => 'star',
                    'bg_color' => 'bg-green-100',
                    'text_color' => 'text-green-600'
                ];
            })->filter();

        // 3. Low Stock Notif (Example)
        $lowStock = Product::where('seller_id', $sellerId)
            ->where('stock', '<', 5)
            ->take(5)
            ->get()
            ->map(function ($product) {
                // Check if marked as read in cache
                $cacheKey = "notif_read_stock_{$product->id}";
                if (cache()->has($cacheKey))
                    return null;

                return [
                    'id' => 'stock_' . $product->id,
                    'type' => 'stock',
                    'title' => 'Stok Menipis',
                    'message' => 'Stok ' . $product->name . ' tersisa ' . $product->stock . ' unit.',
                    'time' => 'Sekarang',
                    'is_read' => false,
                    'icon' => 'alert-triangle',
                    'bg_color' => 'bg-orange-100',
                    'text_color' => 'text-orange-600'
                ];
            })->filter();

        // 4. Chat Notifications (Unread Messages)
        $newChats = DB::table('messages')
            ->join('users', 'messages.sender_id', '=', 'users.id')
            ->where('messages.receiver_id', $sellerId)
            ->where('messages.is_read', 0)
            ->select('messages.*', 'users.name as sender_name', 'users.profile_image', 'users.role')
            ->orderBy('messages.created_at', 'desc')
            ->take(5)
            ->get()
            ->map(function ($chat) {
                // Check if marked as read in cache (for real-time persistence)
                $cacheKey = "notif_read_chat_{$chat->id}";
                if (cache()->has($cacheKey))
                    return null;

                return [
                    'id' => 'chat_' . $chat->id,
                    'sender_id' => $chat->sender_id, // Add sender_id for deep linking
                    'type' => 'chat',
                    'title' => 'Pesan Baru',
                    'message' => 'Pesan dari ' . $chat->sender_name . ': "' . \Illuminate\Support\Str::limit($chat->message, 40) . '"',
                    'time' => \Carbon\Carbon::parse($chat->created_at)->diffForHumans(),
                    'raw_time' => $chat->created_at, // Add raw time for better sorting
                    'is_read' => false,
                    'icon' => 'message-square',
                    'bg_color' => 'bg-purple-100',
                    'text_color' => 'text-purple-600'
                ];
            })->filter();

        // 5. Withdrawal Success Notifications
        $approvedWithdrawals = \App\Models\Withdrawal::where('user_id', $sellerId)
            ->where('status', 'approved')
            ->latest()
            ->take(5)
            ->get()
            ->map(function ($wd) {
                $cacheKey = "notif_read_withdrawal_{$wd->id}";
                if (cache()->has($cacheKey)) return null;

                return [
                    'id' => 'withdrawal_' . $wd->id,
                    'type' => 'withdrawal',
                    'title' => 'Pencairan Berhasil!',
                    'message' => 'Pencairan dana sebesar Rp ' . number_format($wd->amount, 0, ',', '.') . ' telah berhasil ditransfer ke rekening Anda.',
                    'time' => $wd->updated_at->diffForHumans(),
                    'raw_time' => $wd->updated_at,
                    'is_read' => false,
                    'icon' => 'check-circle',
                    'bg_color' => 'bg-emerald-100',
                    'text_color' => 'text-emerald-600'
                ];
            })->filter();

        $notifications = $newOrders->concat($newReviews)->concat($lowStock)->concat($newChats)->concat($approvedWithdrawals);

        // Ensure accurate count and sorting
        $notifications = $notifications->sortByDesc(function ($notif) {
            // Priority sort: Use the raw 'created_at' if available, otherwise fallback
            if (isset($notif['raw_time'])) {
                return \Carbon\Carbon::parse($notif['raw_time'])->timestamp;
            }
            if ($notif['time'] === 'Sekarang')
                return now()->timestamp;

            // Try to parse the relative time string back to timestamp (less reliable but safe)
            try {
                return \Carbon\Carbon::parse($notif['time'])->timestamp;
            } catch (\Exception $e) {
                return 0;
            }
        })->values();

        return response()->json([
            'count' => $notifications->count(),
            'notifications' => $notifications
        ]);
    }

    public function markNotificationAsRead($id)
    {
        $parts = explode('_', $id);
        $type = $parts[0];
        $realId = $parts[1] ?? null;

        if ($realId) {
            // Use cache to persist the "read" state for 24 hours
            // This avoids DB migration issues while still preventing re-appearance
            cache()->put("notif_read_{$type}_{$realId}", true, now()->addHours(24));
        }

        return response()->json(['success' => true]);
    }
}
