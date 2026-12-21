<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicStorefront\Http\Resources\OrdersCollection;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Scopes\StorefrontOrderStatus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Statamic\Facades\Scope;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Http\Requests\FilteredRequest;
use Statamic\Statamic;

class OrdersController extends CpController
{
    public function index(FilteredRequest $request)
    {
        Gate::authorize('manage storefront orders');

        $ready = Schema::hasTable('shop_orders') && Schema::hasTable('shop_order_events');
        if (! $ready) {
            Log::warning('Run the Storefront order migrations before opening Orders.');
        }

        if (! $request->wantsJson() || $request->header('X-Inertia')) {
            return Inertia::render('storefront::Orders', [
                'setup' => $ready ? null : __('storefront::orders.setup'),
                'title' => __('storefront::orders.title'),
                'returns' => __('storefront::returns'),
                'deliveryNote' => __('storefront::orders.delivery_note'),
                'packingList' => __('storefront::orders.packing_list'),
                'allPaid' => __('storefront::orders.all_paid'),
                'packingListUrl' => cp_route('utilities.orders.packing-list'),
                'listingUrl' => cp_route('utilities.orders'),
                'actionUrl' => cp_route('utilities.orders.actions'),
                'filters' => Scope::filters('storefront-orders', ['scope' => 'storefront-orders']),
            ]);
        }

        abort_unless($ready, 503, __('storefront::orders.setup'));

        $query = Order::forCp()->with('payment');
        $filter = new StorefrontOrderStatus;
        $values = (array) ($request->filters[$filter->handle()] ?? []);
        $filter->apply($query, $values);

        if ($search = trim($request->string('search'))) {
            $query->where(function ($query) use ($search) {
                $query->where('tracking_number', 'like', "%$search%")
                    ->orWhereHas('payment', fn ($q) => $q->where('name', 'like', "%$search%")->orWhere('email', 'like', "%$search%"));
            });
        }

        $column = in_array($request->sort, ['status', 'tracking_number'], true) ? $request->sort : 'created_at';
        $query->orderBy($column, $request->order === 'asc' ? 'asc' : 'desc')->orderByDesc('id');

        return (new OrdersCollection($query->paginate(Statamic::cpPerPage($request->get('perPage')))))
            ->additional(['meta' => ['activeFilterBadges' => array_filter([$filter->handle() => $filter->badge($values)])]]);
    }
}
