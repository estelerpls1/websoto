<?php

namespace App\Http\Controllers\Kasir;

use App\Events\OrderStatusUpdated;
use App\Models\Order;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class KasirOrderController extends Controller
{
    public function index()
    {
        $orders = Order::with(['table', 'items.menuItem'])
            ->whereDate('created_at', today())
            ->orderBy('created_at', 'desc')
            ->get();

        return view('kasir.orders', compact('orders'));
    }

    public function show(Order $order)
    {
        $order->load(['table', 'items.menuItem']);

        return view('kasir.show', compact('order'));
    }

    public function updateStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,confirmed,processing,ready,completed',
        ]);

        if ($order->status === 'cancelled') {
            return back()->with('error', 'Pesanan sudah dibatalkan.');
        }

        $data = ['status' => $validated['status']];

        if ($order->payment_method === 'cash' && $validated['status'] === 'confirmed') {
            $data['status'] = 'completed';
            $data['payment_status'] = 'paid';
        }

        $order->update($data);

        broadcast(new OrderStatusUpdated($order));

        return back()->with('success', 'Status order berhasil diperbarui.');
    }

    public function cancel(Order $order)
    {
        if ($order->payment_status === 'paid' || in_array($order->status, ['cancelled', 'completed'])) {
            return back()->with('error', 'Pesanan ini tidak bisa dibatalkan.');
        }

        $order->update([
            'status' => 'cancelled',
            'payment_status' => 'failed',
        ]);

        broadcast(new OrderStatusUpdated($order));

        return back()->with('success', 'Pesanan #'.$order->order_number.' berhasil dibatalkan.');
    }

    public function markPaid(Order $order)
    {
        if ($order->status === 'cancelled') {
            return back()->with('error', 'Pesanan sudah dibatalkan.');
        }

        $data = ['payment_status' => 'paid'];

        if ($order->payment_method === 'cash') {
            $data['status'] = 'completed';
        }

        $order->update($data);

        broadcast(new OrderStatusUpdated($order));

        return back()->with('success', 'Pembayaran berhasil ditandai lunas.');
    }
}
