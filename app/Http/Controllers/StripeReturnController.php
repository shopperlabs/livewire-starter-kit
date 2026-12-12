<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Checkout\CompleteCheckout;
use App\Exceptions\CheckoutException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Shopper\Cart\CartManager;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\Contracts\Cart as CartContract;
use Shopper\Core\Contracts\PaymentSessionGateway;
use Shopper\Core\Exceptions\PaymentProviderUnavailableException;
use Shopper\Payment\Exceptions\PaymentException;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Throwable;

/**
 * Stripe sends the customer here after the payment element confirmed the
 * intent pinned on the cart. The order is created now; the payment status is
 * settled from the provider events, never from the browser round trip.
 */
final class StripeReturnController
{
    public const array PAID_STATUSES = ['authorized', 'captured', 'processing'];

    public function __invoke(Request $request): RedirectResponse
    {
        $intentId = (string) $request->query('payment_intent', '');

        if ($intentId === '') {
            return $this->fail('payment', __('Invalid payment session.'));
        }

        if ($orderId = $this->completedOrderId($intentId)) {
            return redirect()->route('shop.checkout.success', ['order' => $orderId]);
        }

        $cart = $this->findCart($intentId);

        if (! $cart) {
            return $this->fail('payment', __('Invalid payment session.'));
        }

        try {
            $payment = Payment::driver('stripe')->retrievePayment($intentId);
        } catch (PaymentException $exception) {
            report($exception);
            $payment = null;
        }

        if (! $payment?->success || ! in_array($payment->status, self::PAID_STATUSES, true)) {
            return $this->fail('payment', __('Payment was not completed. Please try again.'));
        }

        $isSessionCart = resolve(CartSessionManager::class)->current()?->is($cart) ?? false;

        try {
            $order = resolve(CompleteCheckout::class)->handle($cart);
        } catch (LockTimeoutException) {
            return redirect()->route('shop.cart')->withErrors(['order' => __('Your order is being processed, please check your orders in a moment.')]);
        } catch (CheckoutException $exception) {
            $this->release($cart);

            if ($cart->isCompleted()) {
                return redirect()->route('shop.checkout.success', ['order' => $cart->order_id]);
            }

            return redirect()->route('shop.cart')->withErrors(['order' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('shop.cart')->withErrors(['order' => __('Your order is being processed, please check your orders in a moment.')]);
        }

        if ($isSessionCart) {
            resolve(CartSessionManager::class)->forget();
        }

        return redirect()->route('shop.checkout.success', ['order' => $order->id]);
    }

    /**
     * A refreshed return URL after success: the order already exists.
     */
    private function completedOrderId(string $intentId): ?int
    {
        $orderId = PaymentTransaction::query()
            ->where('reference', $intentId)
            ->whereHas('order', fn ($query) => $query->where('customer_id', Auth::id()))
            ->value('order_id');

        return $orderId ? (int) $orderId : null;
    }

    /**
     * The session cart first; when the return opens in another browser or the
     * session expired, the customer's open cart pinned to this intent.
     */
    private function findCart(string $intentId): ?Cart
    {
        $cart = resolve(CartSessionManager::class)->current();

        if ($cart && ($cart->payment_session['reference'] ?? null) === $intentId) {
            return $cart;
        }

        return resolve(CartContract::class)::query()
            ->where('customer_id', Auth::id())
            ->whereNull('completed_at')
            ->where('payment_session->reference', $intentId)
            ->first();
    }

    /**
     * The order could not be created: give the money back and drop the
     * session so the next attempt opens a fresh intent. A payment the provider
     * cannot release yet stays pinned, so the customer is never charged twice.
     */
    private function release(Cart $cart): void
    {
        $manager = resolve(CartManager::class);

        try {
            $manager->withPaymentSessionLock($cart, function () use ($manager, $cart): void {
                $session = $cart->refresh()->payment_session;

                if ($session === null || $cart->isCompleted()) {
                    return;
                }

                try {
                    if (resolve(PaymentSessionGateway::class)->refund($session)) {
                        $manager->setPaymentSession($cart, null);

                        return;
                    }
                } catch (PaymentProviderUnavailableException $exception) {
                    report($exception);
                }

                report(new CheckoutException("Payment {$session['reference']} could not be released after a failed checkout."));
            });
        } catch (LockTimeoutException) {
            return;
        }
    }

    private function fail(string $key, string $message): RedirectResponse
    {
        return redirect()->route('shop.checkout')->withErrors([$key => $message]);
    }
}
