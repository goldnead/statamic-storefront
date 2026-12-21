<?php

namespace Goldnead\StatamicStorefront\Jobs;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentCommunication;
use Goldnead\StatamicPayments\Support\PaymentLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;
use RuntimeException;
use Throwable;

abstract class SendOrderMail implements ShouldQueue
{
    use Localizable, Queueable;

    protected string $kind;

    protected string $lock;

    protected ?string $reference = null;

    abstract protected function mail(Payment $payment): ?Mailable;

    public int $timeout = 60;

    public int $tries = 5;

    public array $backoff = [10, 60, 300, 900];

    public function __construct(public int $paymentId) {}

    public function handle(): void
    {
        Cache::lock($this->lock.':'.$this->paymentId, 120)->block(5, function () {
            if ($this->sent()) {
                return;
            }

            $payment = Payment::findOrFail($this->paymentId);
            if (! $payment->email) {
                return;
            }

            $this->withLocale($payment->meta['storefront_locale'] ?? null, function () use ($payment) {
                $mail = $this->mail($payment);
                if (! $mail) {
                    return;
                }
                $sent = Mail::to($payment->email)->send($mail);

                // Retrying a failed log write would send a second copy.
                try {
                    if ($sent === null) {
                        $this->record($payment, PaymentCommunication::STATUS_FAILED, $mail->subject, ['reason' => 'suppressed']);
                    } else {
                        $this->record($payment, PaymentCommunication::STATUS_SENT, $mail->subject);
                    }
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

    private function record(Payment $payment, string $status, ?string $subject = null, array $meta = []): void
    {
        if (app(PaymentLog::class)->mail($payment, $this->kind, $payment->email, $subject, $status, $meta, $this->reference) === null) {
            throw new RuntimeException('Could not log '.$this->kind);
        }
    }

    private function sent(): bool
    {
        return PaymentCommunication::where('payment_id', $this->paymentId)
            ->when($this->reference !== null, fn ($query) => $query->where('reference', $this->reference))
            ->where('kind', $this->kind)->where('status', PaymentCommunication::STATUS_SENT)->exists();
    }
}
