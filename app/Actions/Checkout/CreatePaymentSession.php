<?php

declare(strict_types=1);

namespace App\Actions\Checkout;

use App\Exceptions\CheckoutException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Str;
use Shopper\Cart\CartManager;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\MissingPriceException;
use Shopper\Cart\Exceptions\PaymentSessionCollectedException;
use Shopper\Cart\Exceptions\QuantityRuleViolationException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Pipelines\CartPipelineContext;
use Shopper\Core\Exceptions\PaymentProviderUnavailableException;
use Shopper\Payment\Contracts\PaymentDriver;
use Shopper\Payment\DataTransferObjects\PaymentResult;
use Shopper\Payment\Exceptions\PaymentException;
use Shopper\Payment\PaymentManager;
use Throwable;

final readonly class CreatePaymentSession
{
    public function __construct(
        private PaymentManager $paymentManager,
        private CartManager $cartManager,
        private RefreshShipping $refreshShipping,
    ) {}

    /**
     * Open a provider payment for the cart total, or resume the one already
     * pinned on the cart when nothing changed. Reference, amount and currency
     * are stored on the cart so the order can verify them before it exists.
     *
     * @throws CheckoutException
     * @throws CartCompletedException
     */
    public function handle(Cart $cart): PaymentResult
    {
        try {
            return $this->cartManager->withPaymentSessionLock($cart, fn (): PaymentResult => $this->pin($cart->unsetRelations()->refresh()));
        } catch (LockTimeoutException) {
            throw new CheckoutException(__('A payment is already being prepared for this cart, please try again in a moment.'));
        } catch (PaymentProviderUnavailableException $exception) {
            report($exception);

            throw new CheckoutException(__('The payment provider is unavailable, please try again in a moment.'));
        }
    }

    private function pin(Cart $cart): PaymentResult
    {
        if ($cart->isCompleted()) {
            throw new CartCompletedException;
        }

        $method = $cart->paymentMethod;

        if (! $method) {
            throw new CheckoutException(__('Select a payment method first.'));
        }

        $driverCode = $method->driver ?? 'manual';

        if (! $this->paymentManager->isConfigured($driverCode)) {
            report(PaymentException::notConfigured($driverCode));

            throw new CheckoutException(__(':method is not available right now.', ['method' => $method->title]));
        }

        $driver = $this->paymentManager->driver($driverCode);
        $retrieved = $this->retrieve($cart, $driver, $driverCode);

        if ($retrieved?->isCollected()) {
            return $retrieved;
        }

        try {
            $this->reprice($cart);
            $this->refreshShipping->handle($cart, fn (): bool => false);

            $totals = $this->collectableTotals($cart);

            if ($retrieved !== null && $this->resumable($cart, $retrieved, $totals->total)) {
                return $retrieved;
            }

            if ($cart->payment_session !== null) {
                $this->cartManager->releasePaymentSession($cart);
                $totals = $this->collectableTotals($cart);
            }

            return $this->open($cart, $driver, $driverCode, $totals);
        } catch (PaymentSessionCollectedException $exception) {
            $collected = $this->retrieve($cart, $driver, $driverCode);

            if ($collected?->isCollected()) {
                return $collected;
            }

            throw new CheckoutException($exception->getMessage());
        }
    }

    /**
     * The customer pays the current catalog price: a drop is taken silently,
     * an increase is shown on the cart before any payment opens.
     */
    private function reprice(Cart $cart): void
    {
        $changes = $this->cartManager->reprice($cart);

        try {
            $this->cartManager->assertSellable($cart);
        } catch (MissingPriceException|QuantityRuleViolationException $exception) {
            throw new CheckoutException($exception->getMessage());
        }

        if ($changes->contains(fn (array $change): bool => $change['to'] > $change['from'])) {
            throw new CheckoutException(__('shopper-cart::exceptions.price_changed'));
        }
    }

    private function collectableTotals(Cart $cart): CartPipelineContext
    {
        $totals = $this->cartManager->calculate($cart);

        if ($totals->total <= 0) {
            throw new CheckoutException(__('There is nothing to pay for this cart.'));
        }

        return $totals;
    }

    /**
     * Without retrieval the driver cannot tell whether the pinned session was
     * paid, so a fresh one is opened. A provider that does not answer stops
     * the checkout instead, as a second intent could be paid twice.
     */
    private function retrieve(Cart $cart, PaymentDriver $driver, string $driverCode): ?PaymentResult
    {
        $session = $cart->payment_session;

        if (! $session || ($session['driver'] ?? null) !== $driverCode || ! isset($session['reference']) || ! $driver->supportsRetrieval()) {
            return null;
        }

        try {
            return $driver->retrievePayment($session['reference']);
        } catch (Throwable $exception) {
            throw new PaymentProviderUnavailableException($exception);
        }
    }

    private function resumable(Cart $cart, PaymentResult $retrieved, int $amount): bool
    {
        $session = $cart->payment_session;

        return $retrieved->success
            && $session !== null
            && ($session['amount'] ?? null) === $amount
            && ($session['currency'] ?? $cart->currency_code) === $cart->currency_code
            && ! $this->cartManager->holdsLapsedPromotion($cart);
    }

    /**
     * Each attempt opens its intent under its own key, as the provider replays
     * the outcome of a key for a day, errors included.
     */
    private function open(Cart $cart, PaymentDriver $driver, string $driverCode, CartPipelineContext $totals): PaymentResult
    {
        try {
            $result = $driver->initiatePayment(
                amount: $totals->total,
                currency: $cart->currency_code,
                context: [
                    'idempotency_key' => "cart_{$cart->public_id}_".Str::ulid(),
                    'metadata' => ['cart_id' => (string) $cart->public_id],
                ],
            );
        } catch (PaymentException $exception) {
            report($exception);

            throw new CheckoutException(__('The payment provider is unavailable, please try again in a moment.'));
        }

        $stored = $this->cartManager->setPaymentSession($cart, [
            'driver' => $driverCode,
            'reference' => $result->reference,
            'amount' => $totals->total,
            'currency' => $cart->currency_code,
            'tax_inclusive' => $totals->taxInclusive,
        ]);

        if (! $stored) {
            rescue(fn (): PaymentResult => $driver->cancelPayment((string) $result->reference));

            throw new CartCompletedException;
        }

        return $result;
    }
}
