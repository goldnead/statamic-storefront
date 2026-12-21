<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicPayments\Support\PaymentDetails;
use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;

class OrderDocumentsController extends CpController
{
    public function deliveryNote(int $order)
    {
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
        $ids = $this->ids($request);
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
        $ids = $this->ids($request);
        $userId = User::current()->getAuthIdentifier();
        $count = DB::transaction(function () use ($ids, $userId) {
            $orders = Order::forCp()->whereKey($ids)->where('status', 'paid')->orderBy('id')->lockForUpdate()->get();
            foreach ($orders as $order) {
                $order->transition('packed', $userId);
            }

            return $orders->count();
        });

        return redirect(cp_route('utilities.orders.packing-list', ['ids' => $ids]))
            ->with('packed_message', __('storefront::orders.packed_count', ['count' => $count]));
    }

    private function ids(Request $request): ?array
    {
        return $request->validate([
            'ids' => [$request->isMethod('post') ? 'required' : 'sometimes', 'array', 'min:1'],
            'ids.*' => ['integer', 'min:1'],
        ])['ids'] ?? null;
    }

    private function physicalItems(Order $order)
    {
        $payment = $order->payment;

        return $payment->items->filter(fn ($item) => ! $item->isShipping()
            && isset($payment->meta['storefront_cart_lines'][$item->product])
            && ! ($item->meta['digital'] ?? false));
    }
}
