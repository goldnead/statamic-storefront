<?php

namespace Goldnead\StatamicStorefront\Support;

use Goldnead\StatamicProducts\Support\Inventory;
use Goldnead\StatamicStorefront\Events\ReturnReceived;
use Goldnead\StatamicStorefront\Jobs\SendReturnNotice;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class Returns
{
    public function remaining(Order $order): array
    {
        if (! $order->allows('returned')) {
            throw ValidationException::withMessages(['status' => __('storefront::orders.invalid')]);
        }

        $received = DB::table('shop_return_lines')
            ->whereIn('return_id', ShopReturn::select('id')->where('order_id', $order->id)->where('status', 'received'))
            ->groupBy('payment_item_id')->selectRaw('payment_item_id, sum(quantity) as total')
            ->pluck('total', 'payment_item_id');

        $items = [];
        foreach ($order->physicalItems() as $item) {
            $items[$item->id] = [
                'payment_item_id' => $item->id,
                'sku' => $item->product,
                'name' => $item->name,
                'remaining' => $item->quantity - ($received[$item->id] ?? 0),
            ];
        }

        return $items;
    }

    public function receive(int $orderId, array $data, string $userId): ShopReturn
    {
        return DB::transaction(function () use ($orderId, $data, $userId) {
            $order = Order::forCp()->lockForUpdate()->findOrFail($orderId);
            $key = $data['request_key'] ?? null;
            if ($key && $existing = ShopReturn::where('request_key', $key)->first()) {
                abort_unless($existing->order_id === $order->id, 409, __('storefront::returns.invalid'));

                return $existing->setRelation('order', $order);
            }

            $items = $this->remaining($order);
            $lines = [];
            foreach ($data['lines'] as $row) {
                $id = (int) $row['payment_item_id'];
                $quantity = (int) $row['quantity'];
                if (! isset($items[$id]) || $quantity > $items[$id]['remaining'] || isset($lines[$id])) {
                    throw ValidationException::withMessages(['lines' => __('storefront::returns.invalid')]);
                }
                if ($quantity > 0) {
                    $lines[$id] = [
                        'payment_item_id' => $id,
                        'sku' => $items[$id]['sku'],
                        'quantity' => $quantity,
                        'resellable' => (bool) $row['resellable'],
                        'restocked_quantity' => $row['resellable'] ? null : 0,
                    ];
                }
            }
            if (! $lines) {
                throw ValidationException::withMessages(['lines' => __('storefront::returns.invalid')]);
            }

            $return = ShopReturn::where('order_id', $order->id)->where('status', 'announced')->oldest('id')->first()
                ?? new ShopReturn(['order_id' => $order->id]);
            $return->fill([
                'request_key' => $key, 'status' => 'received', 'received_at' => now(), 'user_id' => $userId, 'note' => $data['note'] ?? null,
            ])->save();
            $return->lines()->createMany(array_values($lines));

            $complete = array_sum(array_column($lines, 'quantity')) === array_sum(array_column($items, 'remaining'));
            $status = $complete ? 'returned' : 'partially_returned';
            if ($order->status !== $status) {
                $order->transition($status, $userId);
            }
            $return->setRelation('order', $order);
            DB::afterCommit(fn () => $this->notify($return));

            return $return;
        });
    }

    private function notify(ShopReturn $return): void
    {
        foreach ($return->lines as $line) {
            if ($line->resellable) {
                try {
                    DB::transaction(function () use ($return, $line) {
                        // Products restocks carry a reason but no payment ID. Serialize
                        // the per-order tally and the Products write together.
                        Order::lockForUpdate()->findOrFail($return->order_id);
                        $sold = DB::table('product_stock_movements')
                            ->where('payment_id', $return->order->payment_id)
                            ->where('handle', $line->sku)->where('type', 'sale')
                            ->whereColumn('stock_after', '<', 'stock_before')->sum('quantity');
                        $restocked = DB::table('shop_return_lines')
                            ->whereIn('return_id', ShopReturn::select('id')->where('order_id', $return->order_id))
                            ->where('sku', $line->sku)->sum('restocked_quantity');
                        $quantity = min($line->quantity, max(0, $sold - $restocked));
                        if ($quantity > 0) {
                            app(Inventory::class)->restock($line->sku, $quantity, 'Retoure #'.$return->id);
                        }
                        $line->update(['restocked_quantity' => $quantity]);
                    });
                } catch (Throwable $e) {
                    Log::error('Storefront restock failed', ['return_id' => $return->id, 'sku' => $line->sku, 'quantity' => $line->quantity]);
                    report($e);
                }
            }
        }

        try {
            SendReturnNotice::dispatch($return->order->payment_id, $return->id);
        } catch (Throwable $e) {
            report($e);
        }
        try {
            ReturnReceived::dispatch($return);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
