<?php

namespace Tests\Feature;

use App\Events\NewOrderReceived;
use App\Events\OrderStatusUpdated;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Table;
use App\Models\User;
use App\Services\CloudinaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ManualPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_order_goes_straight_to_kasir(): void
    {
        Event::fake([NewOrderReceived::class]);
        [$table, $item] = $this->fixture();

        $response = $this->postJson(route('menu.order.store', $table->slug), [
            'items' => [['id' => $item->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ]);

        $response->assertOk()->assertJsonStructure(['redirect', 'order_number']);

        $order = Order::firstOrFail();
        $this->assertSame('cash', $order->payment_method);
        $this->assertSame('unpaid', $order->payment_status);
        $this->assertSame(40000, $order->total_amount);
        $this->assertSame(2, $order->items()->first()->quantity);
        Event::assertDispatched(NewOrderReceived::class);
    }

    public function test_qris_order_waits_for_cashier_verification(): void
    {
        Event::fake([NewOrderReceived::class, OrderStatusUpdated::class]);
        [$table, $item] = $this->fixture();

        $this->postJson(route('menu.order.store', $table->slug), [
            'items' => [['id' => $item->id, 'qty' => 1]],
            'payment_method' => 'qris',
        ])->assertOk();

        $order = Order::firstOrFail();
        Event::assertNotDispatched(NewOrderReceived::class);

        $this->get(route('menu.order.status', [$table->slug, $order->order_number]))
            ->assertOk()
            ->assertSee('Kirim Bukti Pembayaran');

        $proofUrl = 'https://res.cloudinary.com/demo/image/upload/websoto/payment-proofs/proof.jpg';
        $this->mock(CloudinaryService::class, function ($mock) use ($proofUrl) {
            $mock->shouldReceive('upload')->once()
                ->withArgs(fn ($file, $folder) => $folder === 'websoto/payment-proofs')
                ->andReturn($proofUrl);
        });

        $this->post(route('menu.order.check-payment', [$table->slug, $order->order_number]), [
            'payment_proof' => UploadedFile::fake()->image('proof.jpg'),
        ])->assertRedirect();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame($proofUrl, $order->fresh()->payment_proof_path);
        Event::assertDispatched(NewOrderReceived::class);

        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)
            ->post(route('kasir.orders.mark-paid', $order))
            ->assertRedirect();

        $this->assertSame('paid', $order->fresh()->payment_status);
        Event::assertDispatched(OrderStatusUpdated::class);
    }

    public function test_qris_order_requires_payment_proof(): void
    {
        Event::fake([NewOrderReceived::class]);
        [$table, $item] = $this->fixture();

        $this->postJson(route('menu.order.store', $table->slug), [
            'items' => [['id' => $item->id, 'qty' => 1]],
            'payment_method' => 'qris',
        ])->assertOk();

        $order = Order::firstOrFail();

        $this->post(route('menu.order.check-payment', [$table->slug, $order->order_number]), [])
            ->assertSessionHasErrors('payment_proof');

        $this->assertSame('unpaid', $order->fresh()->payment_status);
        Event::assertNotDispatched(NewOrderReceived::class);
    }

    public function test_kasir_can_cancel_unpaid_order(): void
    {
        Event::fake([OrderStatusUpdated::class]);
        [$table] = $this->fixture();
        $order = Order::create([
            'table_id' => $table->id,
            'order_number' => 'A-001',
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'qris',
            'total_amount' => 20000,
        ]);
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($cashier)
            ->get(route('kasir.orders'))
            ->assertSee('A-001');

        $this->post(route('kasir.orders.cancel', $order))
            ->assertRedirect();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('failed', $order->fresh()->payment_status);
        $this->get(route('menu.order.status', [$table->slug, $order->order_number]))
            ->assertSee('Pesanan Dibatalkan');
        Event::assertDispatched(OrderStatusUpdated::class);
    }

    public function test_kasir_cannot_cancel_paid_order(): void
    {
        [$table] = $this->fixture();
        $order = Order::create([
            'table_id' => $table->id,
            'order_number' => 'A-002',
            'status' => 'completed',
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'total_amount' => 20000,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'cashier']))
            ->post(route('kasir.orders.cancel', $order))
            ->assertRedirect();

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_cancelled_order_cannot_be_marked_paid(): void
    {
        [$table] = $this->fixture();
        $order = Order::create([
            'table_id' => $table->id,
            'order_number' => 'A-003',
            'status' => 'cancelled',
            'payment_status' => 'failed',
            'payment_method' => 'cash',
            'total_amount' => 20000,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'cashier']))
            ->post(route('kasir.orders.mark-paid', $order))
            ->assertRedirect();

        $this->assertSame('failed', $order->fresh()->payment_status);
    }

    private function fixture(): array
    {
        $table = Table::create([
            'name' => 'Meja 1',
            'slug' => 'meja-1',
            'is_active' => true,
        ]);

        $category = Category::create([
            'name' => 'Makanan',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $item = MenuItem::create([
            'category_id' => $category->id,
            'name' => 'Soto Ayam',
            'price' => 20000,
            'is_available' => true,
        ]);

        return [$table, $item];
    }
}
