<?php

namespace Goldnead\StatamicStorefront\Jobs;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicStorefront\Mail\ReturnNotice;
use Goldnead\StatamicStorefront\Models\ShopReturn;
use Illuminate\Mail\Mailable;

class SendReturnNotice extends SendOrderMail
{
    protected string $kind = 'storefront_return_received';

    protected string $lock = 'storefront:returns';

    public function __construct(int $paymentId, public int $returnId)
    {
        parent::__construct($paymentId);
        $this->reference = (string) $returnId;
    }

    protected function mail(Payment $payment): ?Mailable
    {
        $return = ShopReturn::where('status', 'received')
            ->whereHas('order', fn ($query) => $query->where('payment_id', $payment->id))
            ->find($this->returnId);

        return $return ? new ReturnNotice($return, $payment) : null;
    }
}
