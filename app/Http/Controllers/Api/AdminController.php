<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Product;
use App\Models\Order;
use App\Models\Transaction;

class AdminController extends Controller
{
    public function users(Request $request)
    {
        $search = $request->query('search');
        $users = User::whereIn('role', ['buyer', 'seller'])
            ->when($search, function ($query, $search) {
                return $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->get();
        return response()->json($users);
    }

    public function buyers(Request $request)
    {
        $search = $request->query('search');
        $buyers = User::where('role', 'buyer')
            ->when($search, function ($query, $search) {
                return $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->get();
        return response()->json($buyers);
    }

    public function showUser($id)
    {
        $user = User::with(['orders.seller', 'sellerOrders.buyer', 'products'])->find($id);
        if (!$user) {
            return response()->json(['message' => 'User not found'], 404);
        }
        return response()->json($user);
    }

    public function sellers(Request $request)
    {
        $search = $request->query('search');
        $sellers = User::where('role', 'seller')
            ->when($search, function ($query, $search) {
                return $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->get();
        return response()->json($sellers);
    }

    public function destroyUser($id)
    {
        $user = User::find($id);
        if (!$user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        // Jika dia seller, mungkin mau hapus produk dll, setidaknya cascade di DB
        $user->delete();

        return response()->json(['message' => 'User deleted successfully']);
    }

    public function products()
    {
        $products = Product::with('seller')->latest()->get();
        return response()->json($products);
    }

    public function destroyProduct($id)
    {
        $product = Product::find($id);
        if (!$product) {
            return response()->json(['message' => 'Produk tidak ditemukan'], 404);
        }

        // Hapus Gambar jika ada
        if ($product->image && \Illuminate\Support\Facades\Storage::disk('public')->exists($product->image)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($product->image);
        }

        $product->delete();
        return response()->json(['message' => 'Produk berhasil dihapus oleh admin']);
    }

    public function orders()
    {
        $orders = Order::with(['buyer', 'seller', 'transaction'])->latest()->get();
        return response()->json($orders);
    }

    public function statistics()
    {
        $totalUsers = User::whereIn('role', ['buyer', 'seller'])->count();
        $totalBuyers = User::where('role', 'buyer')->count();
        $totalProducts = Product::count();
        $totalOrders = Order::count();
        $totalTransactions = Order::count();
        $totalSellers = User::where('role', 'seller')->count();

        $totalRevenue = Order::where('status', 'completed')
            ->sum('final_price');

        // Growth calculation
        $currentMonthCount = User::whereIn('role', ['buyer', 'seller'])
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->count();

        $lastMonthCount = User::whereIn('role', ['buyer', 'seller'])
            ->whereMonth('created_at', now()->subMonth()->month)
            ->whereYear('created_at', now()->subMonth()->year)
            ->count();

        $growth = 0;
        if ($lastMonthCount > 0) {
            $growth = (($currentMonthCount - $lastMonthCount) / $lastMonthCount) * 100;
        } elseif ($currentMonthCount > 0) {
            $growth = 100;
        }

        // Chart Data (Last 6 months)
        $labels = [];
        $usersData = [];
        $sellersData = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = now()->subMonths($i);
            $labels[] = $month->format('M');
            $usersData[] = User::where('role', 'buyer')
                ->whereMonth('created_at', $month->month)
                ->whereYear('created_at', $month->year)
                ->count();
            $sellersData[] = User::where('role', 'seller')
                ->whereMonth('created_at', $month->month)
                ->whereYear('created_at', $month->year)
                ->count();
        }

        // Top Sellers
        $topSellers = User::where('role', 'seller')
            ->withCount([
                'sellerOrders as completed_orders' => function ($query) {
                    $query->where('status', 'completed');
                }
            ])
            ->withSum([
                'sellerOrders as revenue' => function ($query) {
                    $query->where('status', 'completed');
                }
            ], 'final_price')
            ->orderByDesc('revenue')
            ->take(5)
            ->get()
            ->map(function ($seller) {
                return [
                    'id' => $seller->id,
                    'name' => $seller->name,
                    'sales' => $seller->completed_orders,
                    'revenue' => 'Rp ' . number_format($seller->revenue ?? 0, 0, ',', '.'),
                    'avatar' => $seller->profile_image
                ];
            });

        // Recent Transactions
        $recentTransactions = Order::with(['buyer', 'seller'])
            ->latest()
            ->take(5)
            ->get()
            ->map(function ($order) {
                // Ensure statuses match UI expectations (e.g. completed, pending, cancelled)
                $status = strtolower($order->status);
                if (!in_array($status, ['completed', 'pending', 'cancelled'])) {
                    if ($status === 'success')
                        $status = 'completed';
                    else if ($status === 'failed')
                        $status = 'cancelled';
                    else
                        $status = 'pending';
                }

                return [
                    'id' => '#' . str_pad($order->id, 5, '0', STR_PAD_LEFT),
                    'raw_id' => $order->id,
                    'seller' => $order->seller->name ?? 'Unknown',
                    'buyer' => $order->buyer->name ?? 'Unknown',
                    'amount' => 'Rp ' . number_format($order->final_price, 0, ',', '.'),
                    'status' => $status
                ];
            });

        // Product Specific Stats
        $outOfStock = Product::where('stock', 0)->count();

        return response()->json([
            'total_users' => $totalUsers,
            'total_buyers' => $totalBuyers,
            'total_sellers' => $totalSellers,
            'total_products' => $totalProducts,
            'out_of_stock_products' => $outOfStock,
            'total_orders' => $totalOrders,
            'total_transactions' => $totalTransactions,
            'total_revenue' => $totalRevenue,
            'growth' => round($growth, 1),
            'chart_data' => [
                'labels' => $labels,
                'users' => $usersData,
                'sellers' => $sellersData
            ],
            'top_sellers' => $topSellers,
            'recent_transactions' => $recentTransactions
        ]);
    }

    public function notifications()
    {
        $adminId = auth()->id();
        $notifications = collect();

        // 1. Chat Notifications (Unread Messages)
        $newChats = \Illuminate\Support\Facades\DB::table('messages')
            ->join('users', 'messages.sender_id', '=', 'users.id')
            ->where('messages.receiver_id', $adminId)
            ->where('messages.is_read', 0)
            ->select('messages.*', 'users.name as sender_name', 'users.profile_image', 'users.role')
            ->orderBy('messages.created_at', 'desc')
            ->get()
            ->map(function ($chat) {
                // Check if marked as read in cache
                if (cache()->has("notif_read_chat_{$chat->id}"))
                    return null;

                return [
                    'id' => 'chat_' . $chat->id,
                    'type' => 'chat',
                    'title' => 'Pesan Baru',
                    'message' => 'Pesan dari ' . $chat->sender_name . ': "' . \Illuminate\Support\Str::limit($chat->message, 40) . '"',
                    'time' => \Carbon\Carbon::parse($chat->created_at)->format('Y-m-d H:i:s'),
                    'time_human' => \Carbon\Carbon::parse($chat->created_at)->diffForHumans(),
                    'is_read' => false,
                    'icon' => 'message-square',
                    'bg_color' => 'bg-purple-100',
                    'text_color' => 'text-purple-600'
                ];
            })->filter();
        $notifications = $notifications->concat($newChats);

        // 2. New Users (Last 24 Hours)
        $newUsers = User::where('created_at', '>=', now()->subDay())
            ->whereIn('role', ['buyer', 'seller'])
            ->latest()
            ->get()
            ->map(function ($user) {
                // Check if marked as read in cache
                if (cache()->has("notif_read_user_{$user->id}"))
                    return null;

                return [
                    'id' => 'user_' . $user->id,
                    'type' => 'user',
                    'title' => 'User Baru Terdaftar',
                    'message' => $user->name . ' (' . $user->role . ') baru saja bergabung.',
                    'time' => $user->created_at->format('Y-m-d H:i:s'),
                    'time_human' => $user->created_at->diffForHumans(),
                    'is_read' => false,
                    'icon' => 'user-plus',
                    'bg_color' => 'bg-blue-100',
                    'text_color' => 'text-blue-600'
                ];
            })->filter();
        $notifications = $notifications->concat($newUsers);

        // 3. Out of Stock Products (Recently updated to 0)
        $outOfStock = Product::where('stock', 0)
            ->where('updated_at', '>=', now()->subDay())
            ->with('seller')
            ->latest()
            ->get()
            ->map(function ($product) {
                // Check if marked as read in cache
                if (cache()->has("notif_read_stock_{$product->id}"))
                    return null;

                return [
                    'id' => 'stock_' . $product->id,
                    'type' => 'stock',
                    'title' => 'Stok Habis!',
                    'message' => 'Produk "' . $product->name . '" milik ' . ($product->seller->name ?? 'Seller') . ' telah habis.',
                    'time' => $product->updated_at->format('Y-m-d H:i:s'),
                    'time_human' => $product->updated_at->diffForHumans(),
                    'is_read' => false,
                    'icon' => 'package-x',
                    'bg_color' => 'bg-red-100',
                    'text_color' => 'text-red-600'
                ];
            })->filter();
        $notifications = $notifications->concat($outOfStock);

        // 4. Pending Payment Approvals Notif
        $pendingPayments = Order::with(['buyer', 'transaction'])
            ->whereHas('transaction', function ($query) {
                $query->where('payment_status', 'checking');
            })
            ->latest()
            ->get()
            ->map(function ($order) {
                // Check if marked as read in cache
                if (cache()->has("notif_read_payment_{$order->id}"))
                    return null;

                return [
                    'id' => 'payment_' . $order->id,
                    'type' => 'payment',
                    'title' => 'Verifikasi Pembayaran!',
                    'message' => 'Pesanan #' . str_pad($order->id, 5, '0', STR_PAD_LEFT) . ' dari ' . ($order->buyer->name ?? 'Pembeli') . ' memerlukan verifikasi bukti pembayaran.',
                    'time' => $order->transaction ? $order->transaction->updated_at->format('Y-m-d H:i:s') : $order->updated_at->format('Y-m-d H:i:s'),
                    'time_human' => $order->transaction ? $order->transaction->updated_at->diffForHumans() : $order->updated_at->diffForHumans(),
                    'is_read' => false,
                    'icon' => 'credit-card',
                    'bg_color' => 'bg-amber-100',
                    'text_color' => 'text-amber-600'
                ];
            })->filter();
        $notifications = $notifications->concat($pendingPayments);

        // 5. Pending Withdrawals Notif
        $pendingWithdrawals = \App\Models\Withdrawal::with('user')
            ->where('status', 'pending')
            ->latest()
            ->get()
            ->map(function ($wd) {
                if (cache()->has("notif_read_withdrawal_{$wd->id}")) return null;

                return [
                    'id' => 'withdrawal_' . $wd->id,
                    'type' => 'withdrawal',
                    'title' => 'Permintaan Pencairan!',
                    'message' => 'Penjual ' . ($wd->user->name ?? 'Unknown') . ' meminta pencairan dana sebesar Rp ' . number_format($wd->amount, 0, ',', '.'),
                    'time' => $wd->created_at->format('Y-m-d H:i:s'),
                    'time_human' => $wd->created_at->diffForHumans(),
                    'is_read' => false,
                    'icon' => 'banknote',
                    'bg_color' => 'bg-emerald-100',
                    'text_color' => 'text-emerald-600'
                ];
            })->filter();
        $notifications = $notifications->concat($pendingWithdrawals);

        // Sort by time
        $notifications = $notifications->sortByDesc('time')->values();

        return response()->json([
            'count' => $notifications->count(),
            'notifications' => $notifications
        ]);
    }

    public function markNotificationAsRead($id)
    {
        $parts = explode('_', $id);
        $type = $parts[0] ?? null;
        $realId = $parts[1] ?? null;

        if ($type && $realId) {
            // Persist read state for 24h
            cache()->put("notif_read_{$type}_{$realId}", true, now()->addHours(24));
        }

        return response()->json(['success' => true]);
    }

    public function confirmPayment(Request $request, $id)
    {
        $request->validate([
            'payment_status' => 'required|in:success,failed'
        ]);

        $order = Order::with('transaction')->findOrFail($id);
        $transaction = $order->transaction;

        if (!$transaction) {
            return response()->json([
                'message' => 'Data transaksi pembayaran tidak ditemukan.'
            ], 404);
        }

        $transaction->payment_status = $request->payment_status;
        
        if ($request->payment_status === 'success') {
            $transaction->paid_at = now();
            $order->status = 'processed'; // Automatically set order status to processed
        } else {
            $transaction->paid_at = null;
        }
        
        $transaction->save();
        $order->save();

        return response()->json([
            'message' => 'Konfirmasi pembayaran berhasil diperbarui menjadi ' . strtoupper($request->payment_status),
            'order' => $order->fresh(['transaction'])
        ]);
    }
}
