<?php

namespace Goldnead\StatamicStorefront\Actions;

use Goldnead\StatamicStorefront\Models\Order;
use RuntimeException;
use Statamic\Actions\Action;
use Statamic\Facades\User;
use Throwable;

abstract class OrderAction extends Action
{
    abstract protected static function status(): string;

    public static function title()
    {
        return __('storefront::orders.'.static::status());
    }

    public function visibleTo($item)
    {
        return $item instanceof Order && $item->allows(static::status());
    }

    public function authorize($user, $item)
    {
        return $item instanceof Order && $user->can('manage storefront orders');
    }

    public function buttonText()
    {
        return static::title();
    }

    public function confirmationText()
    {
        return __('storefront::orders.confirm_'.static::status());
    }

    public function run($items, $values)
    {
        $failed = 0;
        $userId = User::current()->getAuthIdentifier();
        foreach ($items->sortBy('id') as $order) {
            try {
                $order->transition(static::status(), $userId, $values);
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        if ($failed > 0) {
            throw new RuntimeException(__('storefront::orders.failed', ['count' => $failed, 'total' => $items->count()]));
        }

        return __('storefront::orders.saved');
    }
}
