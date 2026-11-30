<?php

namespace App\Http\Controllers;

use App\Events\NewOrderReceived;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Table;
use App\Services\CloudinaryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function store(Request $request, Table $table)
    {
        abort_if(! $table->is_active, 404);

        $request->validate([
            'payment_method' => 'required|in:qris,cash',
            'notes' => 'nullable|string|max:300',
        ]);

        $items = $request->input('items');
        if (is_string($items)) {
            $items = json_decode($items, true);
        }

        if (empty($items) || ! is_array($items)) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Pilih menu terlebih dahulu.'], 422);
            }

            return back()->withErrors(['items' => 'Pilih menu terlebih dahulu.']);
        }

        $total = 0;
        $orderItems = [];

        foreach ($items as $item) {
            $qty = intval($item['qty'] ?? $item['quantity'] ?? 0);
            if ($qty < 1) {
                continue;
            }

            $menuItem = MenuItem::findOrFail($item['id']);
            $subtotal = $menuItem->price * $qty;
            $total += $subtotal;
            $orderItems[] = [
                'menu_item_id' => $menuItem->id,
                'quantity' => $qty,
                'unit_price' => $menuItem->price,
                'subtotal' => $subtotal,
            ];
        }

        if (empty($orderItems)) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Jumlah menu tidak valid.'], 422);
            }

            return back()->withErrors(['items' => 'Jumlah menu tidak valid.']);
        }

        $order = DB::transaction(function () use ($table, $total, $request, $orderItems) {
            $order = Order::create([
                'table_id' => $table->id,
                'order_number' => $this->generateOrderNumber(),
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'payment_method' => $request->payment_method,
                'notes' => $request->notes,
                'total_amount' => $total,
            ]);

            foreach ($orderItems as $oi) {
                $order->items()->create($oi);
            }

            return $order;
        });

        if ($request->payment_method === 'cash') {
            broadcast(new NewOrderReceived($order->load('table', 'items.menuItem')));
        }

        if ($request->wantsJson()) {
            return response()->json([
                'redirect' => route('menu.order.status', [$table->slug, $order->order_number]),
                'order_number' => $order->order_number,
            ]);
        }

        return redirect()->route('menu.order.status', [$table->slug, $order->order_number]);
    }

    public function status(Request $request, Table $table, string $orderNumber)
    {
        $order = Order::with(['items.menuItem', 'table'])
            ->where('order_number', $orderNumber)
            ->where('table_id', $table->id)
            ->firstOrFail();

        if ($request->expectsJson()) {
            return response()->json([
                'status' => $order->status,
                'payment_status' => $order->payment_status,
            ]);
        }

        return view('menu.status', compact('table', 'order'));
    }

    public function cancelOrder(Request $request, Table $table, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('table_id', $table->id)
            ->firstOrFail();

        if ($order->payment_status === 'paid') {
            return redirect()->route('menu.order.status', [$table->slug, $order->order_number])
                ->with('payment_error', 'Pesanan sudah dibayar, tidak bisa dibatalkan.');
        }

        $order->update([
            'status' => 'cancelled',
            'payment_status' => 'failed',
        ]);

        return redirect()->route('menu.index', $table->slug)
            ->with('success', 'Pesanan #'.$order->order_number.' berhasil dibatalkan.');
    }

    public function checkPayment(Request $request, Table $table, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('table_id', $table->id)
            ->firstOrFail();

        if ($order->payment_method !== 'qris') {
            $message = 'Pesanan tunai dibayarkan langsung ke kasir.';
        } elseif ($order->payment_status === 'unpaid') {
            $validated = $request->validate([
                'payment_proof' => 'required|image|mimes:jpeg,png,jpg,webp|max:2048',
            ]);

            try {
                $proofUrl = app(CloudinaryService::class)
                    ->upload($validated['payment_proof'], 'websoto/payment-proofs');
            } catch (\Throwable) {
                return $request->wantsJson()
                    ? response()->json(['message' => 'Gagal mengunggah bukti pembayaran. Silakan coba lagi.'], 500)
                    : back()->with('payment_error', 'Gagal mengunggah bukti pembayaran. Silakan coba lagi.');
            }

            $order->update([
                'payment_status' => 'pending',
                'payment_proof_path' => $proofUrl,
            ]);
            broadcast(new NewOrderReceived($order));
            $message = 'Bukti pembayaran diterima. Menunggu konfirmasi kasir.';
        } elseif ($order->payment_status === 'pending') {
            $message = 'Menunggu konfirmasi kasir.';
        } elseif ($order->payment_status === 'failed') {
            $message = 'Pesanan sudah dibatalkan.';
        } else {
            $message = 'Pembayaran sudah lunas.';
        }

        if ($request->wantsJson()) {
            return response()->json([
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'message' => $message,
            ]);
        }

        return redirect()->route('menu.order.status', [$table->slug, $order->order_number])
            ->with('success', $message);
    }

    private function generateOrderNumber(): string
    {
        do {
            $number = chr(rand(65, 90)).'-'.str_pad(rand(1, 999), 3, '0', STR_PAD_LEFT);
        } while (Order::where('order_number', $number)->whereDate('created_at', today())->exists());

        return $number;
    }
}
