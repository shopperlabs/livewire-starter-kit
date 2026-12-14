<?php

declare(strict_types=1);

namespace App\Concerns;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Shopper\Cart\Exceptions\PaymentSessionCollectedException;
use Shopper\Core\Exceptions\PaymentProviderUnavailableException;
use Throwable;

/**
 * Every cart change waits for the payment session lock and releases the
 * pinned payment: a concurrent request, a payment already collected or a
 * provider that does not answer is shown to the customer, not as an error page.
 */
trait HandlesCartConflicts
{
    public function exception(Throwable $e, Closure $stopPropagation): void
    {
        $message = match (true) {
            $e instanceof LockTimeoutException => __('Your cart is being updated, please try again in a moment.'),
            $e instanceof PaymentSessionCollectedException => $e->getMessage(),
            $e instanceof PaymentProviderUnavailableException => __('The payment provider is unavailable, please try again in a moment.'),
            default => null,
        };

        if ($message === null) {
            return;
        }

        if ($e instanceof PaymentProviderUnavailableException) {
            report($e);
        }

        $this->dispatch('notify', type: 'error', message: $message);
        $stopPropagation();
    }
}
