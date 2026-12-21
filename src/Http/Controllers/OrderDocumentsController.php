<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicPayments\Support\PaymentDetails;
use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use Throwable;

class OrderDocumentsController extends CpController
{
    public function deliveryNote(int $order)
    {
        $this->ensureReady();
        $order = Order::forCp()->with('payment.items')->findOrFail($order);
        $payment = $order->payment;

        return view('statamic-storefront::orders.delivery-note', [
            'order' => $order,
            'address' => PaymentDetails::shippingText($payment) ?: $payment->name."\n".$payment->email,
            'items' => $this->physicalItems($order),
        ]);
    }

    public function packingList(Request $request)
    {
        $this->ensureReady();
        $ids = $request->has('ids') ? $this->ids($request) : $request->session()->get('packing_list_ids');
        $query = Order::forCp()->with('payment.items')->orderBy('id');
        $orders = ($ids === null ? $query->where('status', 'paid') : $query->whereKey($ids))->get();

        $rows = [];
        foreach ($orders as $order) {
            foreach ($this->physicalItems($order) as $item) {
                $sku = $item->product;
                $rows[$sku] ??= ['name' => $item->name, 'quantity' => 0, 'orders' => []];
                $rows[$sku]['quantity'] += $item->quantity;
                $rows[$sku]['orders'][$order->id] = true;
            }
        }
        ksort($rows, SORT_NATURAL);

        return view('statamic-storefront::orders.packing-list', compact('orders', 'rows'));
    }

    public function pack(Request $request)
    {
        $this->ensureReady();
        $ids = $this->ids($request);
        $userId = User::current()->getAuthIdentifier();
        $count = 0;
        $errors = 0;
        foreach (Order::forCp()->whereKey($ids)->where('status', 'paid')->orderBy('id')->pluck('id') as $id) {
            try {
                $packed = DB::transaction(function () use ($id, $userId) {
                    $order = Order::forCp()->where('status', 'paid')->lockForUpdate()->find($id);
                    if (! $order) {
                        return false;
                    }

                    $order->transition('packed', $userId);

                    return true;
                });
            } catch (Throwable $exception) {
                report($exception);
                $errors++;
                // OrderPacked listeners can throw after the change has committed.
                $packed = Order::forCp()->whereKey($id)->where('status', 'packed')->exists();
            }
            if ($packed) {
                $count++;
            }
        }

        $message = __('storefront::orders.packed_count', ['count' => $count]);
        if ($errors) {
            $message .= ' '.__('storefront::orders.packing_errors', ['count' => $errors]);
        }

        return redirect(cp_route('utilities.orders.packing-list'))
            ->with('packing_list_ids', $ids)
            ->with('packed_message', $message);
    }

    private function ensureReady(): void
    {
        abort_unless(Schema::hasTable('shop_orders') && Schema::hasTable('shop_order_events'), 503, __('storefront::orders.setup'));
    }

    private function ids(Request $request): array
    {
        $value = $request->input('ids');
        abort_unless(is_string($value), 422, __('storefront::orders.invalid_ids'));

        $ids = [];
        foreach (explode(',', $value) as $id) {
            $number = (int) $id;
            abort_unless(ctype_digit($id) && $number >= 1 && (string) $number === ltrim($id, '0'), 422, __('storefront::orders.invalid_ids'));
            $ids[] = $number;
        }

        return $ids;
    }

    private function physicalItems(Order $order)
    {
        $payment = $order->payment;

        return $payment->items->filter(fn ($item) => ! $item->isShipping()
            && isset($payment->meta['storefront_cart_lines'][$item->product])
            && ! ($item->meta['digital'] ?? false));
    }
}
