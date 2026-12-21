<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicStorefront\Actions\CancelOrder;
use Goldnead\StatamicStorefront\Actions\PackOrder;
use Goldnead\StatamicStorefront\Actions\ShipOrder;
use Goldnead\StatamicStorefront\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Statamic\Http\Controllers\CP\ActionController;

class OrderActionsController extends ActionController
{
    public function run(Request $request)
    {
        $request->validate([
            'action' => ['required', 'string', Rule::in([PackOrder::handle(), ShipOrder::handle(), CancelOrder::handle()])],
            'values' => 'sometimes|array',
        ]);
        $request->mergeIfMissing(['values' => []]);

        return parent::run($request);
    }

    protected function getSelectedItems($items, $context)
    {
        $orders = Order::forCp()->whereKey($items->filter(fn ($id) => is_scalar($id) && ctype_digit((string) $id))->all())->get();
        abort_unless($orders->count() === $items->count(), 404);

        return $orders;
    }
}
