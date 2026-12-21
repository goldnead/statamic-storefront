<?php

namespace Goldnead\StatamicStorefront\Jobs;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentCommunication;
use Goldnead\StatamicPayments\Support\PaymentLog;
use Goldnead\StatamicStorefront\Mail\OrderConfirmation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;
use RuntimeException;
use Throwable;

class SendOrderConfirmation implements ShouldQueue
{
    use Localizable, Queueable;

    private const KIND = 'storefront_order_confirmation';

    public int $tries = 5;

    public array $backoff = [10, 60, 300, 900];

    public function __construct(public int $paymentId) {}

    public function handle(): void
    {
        Cache::lock('storefront:confirmation:'.$this->paymentId, 120)->block(5, function () {
            if ($this->sent()) {
                return;
            }

            $payment = Payment::findOrFail($this->paymentId);
            if (! $payment->email) {
                return;
            }

            $this->withLocale($payment->meta['storefront_locale'] ?? null, function () use ($payment) {
                $mail = new OrderConfirmation($payment);
                Mail::to($payment->email)->send($mail);

                // The mail is out: a failed log must not throw, or every retry
                // sends it again. ponytail: a crash or a lost log here lets a
                // later PaymentPaid send a second copy; a pending row written
                // before sending would close that.
                try {
                    $this->record($payment, PaymentCommunication::STATUS_SENT, $mail->subject);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
        });
    }

    public function failed(?Throwable $exception): void
    {
        if (! $this->sent()) {
            $payment = Payment::findOrFail($this->paymentId);
            $this->record($payment, PaymentCommunication::STATUS_FAILED);
        }
    }

    private function record(Payment $payment, string $status, ?string $subject = null): void
    {
        if (app(PaymentLog::class)->mail($payment, self::KIND, $payment->email, $subject, $status) === null) {
            throw new RuntimeException('Could not log the storefront order confirmation.');
        }
    }

    private function sent(): bool
    {
        return PaymentCommunication::where('payment_id', $this->paymentId)
            ->where('kind', self::KIND)->where('status', PaymentCommunication::STATUS_SENT)->exists();
    }
}
