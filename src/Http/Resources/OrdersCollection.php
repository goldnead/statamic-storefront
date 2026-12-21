<?php

namespace Goldnead\StatamicStorefront\Http\Resources;

use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Goldnead\StatamicStorefront\Support\Products;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Statamic\CP\Column;
use Statamic\CP\Columns;
use Statamic\Facades\Action;
use Statamic\Http\Resources\CP\Concerns\HasRequestedColumns;

class OrdersCollection extends ResourceCollection
{
    use HasRequestedColumns;

    protected $columns;

    public function toArray($request)
    {
        $returns = ShopReturn::available();

        return $this->collection->map(function (Order $order) use ($returns) {
            $payment = $order->payment;

            return [
                'actions' => Action::for($order),
                'id' => $order->id,
                'created_at' => $order->created_at->toIso8601String(),
                'buyer' => $payment->name ?: $payment->email,
                'total' => Products::format($payment->amount_cent, $payment->currency),
                'status' => $order->status,
                'label' => __('storefront::orders.'.$order->status),
                'tracking_number' => $order->tracking_number,
                'payment' => $order->payment_id,
                'returnUrl' => $returns && $order->allows('returned')
                    ? cp_route('utilities.orders.returns', ['order' => $order->id]) : null,
                'deliveryNoteUrl' => cp_route('utilities.orders.delivery-note', ['order' => $order->id]),
                'paymentUrl' => cp_route('utilities.index').'/payments/'.$order->payment_id,
            ];
        })->all();
    }

    public function with($request)
    {
        $columns = [];
        foreach (['created_at', 'buyer', 'total', 'status', 'tracking_number', 'payment'] as $index => $field) {
            $columns[] = Column::make($field)->label(__('storefront::orders.'.$field))
                ->sortable(in_array($field, ['created_at', 'status', 'tracking_number'], true))->defaultOrder($index + 1);
        }
        $this->columns = (new Columns($columns))->setPreferred('storefront.orders.columns')->rejectUnlisted()->values();

        return ['meta' => ['columns' => $this->visibleColumns()]];
    }
}
