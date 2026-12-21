<?php

namespace Goldnead\StatamicStorefront\Http\Controllers;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicStorefront\Models\Order;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Goldnead\StatamicStorefront\Support\Returns;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ReturnsController extends CpController
{
    public function items(int $order, Returns $returns)
    {
        $this->ensureReady();

        return response()->json(['lines' => array_values($returns->remaining(Order::forCp()->findOrFail($order)))]);
    }

    public function receive(Request $request, int $order, Returns $returns)
    {
        $this->ensureReady();
        $data = $request->validate([
            'lines' => ['required', 'array'],
            'lines.*.payment_item_id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'min:0'],
            'lines.*.resellable' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:5000'],
            'refund' => ['sometimes', 'boolean'],
        ]);
        $return = $returns->receive($order, $data, User::current()->getAuthIdentifier());
        $result = ['return_id' => $return->id];
        if ($data['refund'] ?? true) {
            try {
                $payment = $return->order->payment;
                $selection = $return->lines->map->only(['payment_item_id', 'quantity'])->all();
                $preview = $this->refunds($payment)->preview($payment, $selection);
                $request->session()->put("storefront.refund.$order", $preview['token']);
                $result['preview'] = $preview;
            } catch (Throwable $e) {
                $result['error'] = $this->refundError($e);
            }
        }

        return response()->json($result);
    }

    public function confirm(Request $request, int $order)
    {
        $this->ensureReady();
        $payment = Order::forCp()->findOrFail($order)->payment;
        $token = $request->validate(['token' => ['required', 'string']])['token'];
        $key = "storefront.refund.$order";
        abort_unless($request->session()->get($key) === $token, 409, __('storefront::returns.refund_error'));
        try {
            $this->refunds($payment)->confirm($payment, $token);
            $request->session()->forget($key);
        } catch (Throwable $e) {
            return response()->json(['message' => $this->refundError($e)], 409);
        }

        return response()->noContent();
    }

    private function refunds(Payment $payment): RefundRequests
    {
        $requests = app(RefundRequests::class);
        abort_unless($requests->ownsPayment($payment) && $requests->enabled($payment) && ! $requests->pending($payment), 409);

        return $requests;
    }

    private function refundError(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return $e->getMessage();
        }
        report($e);

        return $e instanceof HttpExceptionInterface && $e->getMessage() !== ''
            ? $e->getMessage() : __('storefront::returns.refund_error');
    }

    private function ensureReady(): void
    {
        abort_unless(ShopReturn::available() && Schema::hasTable('shop_orders') && Schema::hasTable('shop_order_events'),
            503, __('storefront::returns.setup'));
    }
}
