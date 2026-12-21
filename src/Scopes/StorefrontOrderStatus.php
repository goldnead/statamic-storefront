<?php

namespace Goldnead\StatamicStorefront\Scopes;

use Statamic\Query\Builder;
use Statamic\Query\Scopes\Filter;

class StorefrontOrderStatus extends Filter
{
    public $pinned = true;

    public static function title()
    {
        return __('storefront::orders.status');
    }

    public function visibleTo($key)
    {
        return $key === 'storefront-orders';
    }

    public function fieldItems()
    {
        $options = [];
        foreach (['open', 'paid', 'packed', 'shipped', 'partially_returned', 'returned', 'cancelled', 'all'] as $status) {
            $options[$status] = __('storefront::orders.'.$status);
        }

        return ['status' => ['type' => 'select', 'placeholder' => $options['all'], 'options' => $options]];
    }

    /** @param \Illuminate\Database\Eloquent\Builder|Builder $query */
    public function apply($query, $values)
    {
        $status = $values['status'] ?? null;
        if (in_array($status, ['paid', 'packed', 'shipped', 'partially_returned', 'returned', 'cancelled'], true)) {
            $query->where('status', $status);
        } elseif ($status === 'open') {
            $query->whereIn('status', ['paid', 'packed']);
        }
    }

    public function badge($values)
    {
        return $this->fieldItems()['status']['options'][$values['status'] ?? ''] ?? null;
    }
}
