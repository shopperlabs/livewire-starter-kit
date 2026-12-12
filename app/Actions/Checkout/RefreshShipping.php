<?php

declare(strict_types=1);

namespace App\Actions\Checkout;

use App\Exceptions\CheckoutException;
use App\Exceptions\ShippingAddressOutsideZoneException;
use Closure;
use Shopper\Cart\CartManager;
use Shopper\Cart\Models\Cart;

final readonly class RefreshShipping
{
    public function __construct(
        private FetchDeliveryRates $deliveryRates,
        private CartManager $cartManager,
    ) {}

    /**
     * Re-quote the chosen delivery option right before it is frozen: a vanished
     * option or a price increase is refused, a price drop is taken silently.
     * A payment already collected keeps the delivery price and the address it
     * was taken for.
     *
     * @param  Closure(): ?bool  $isCollected
     *
     * @throws CheckoutException
     */
    public function handle(Cart $cart, Closure $isCollected): void
    {
        if (! $this->deliveryRates->shipsToZone($cart) && $isCollected() === false) {
            throw new ShippingAddressOutsideZoneException;
        }

        if (! $this->deliveryRates->requiresShipping($cart)) {
            if ($cart->shipping_option_id !== null && $isCollected() === false) {
                $this->cartManager->removeShippingMethod($cart);
            }

            return;
        }

        if (! $cart->shipping_option_id) {
            throw new CheckoutException(__('Select a delivery method first.'));
        }

        $option = collect($this->deliveryRates->handle($cart)['options'])
            ->firstWhere('id', $cart->shipping_option_id);

        if (! $option && $cart->shipping_amount !== null && $isCollected() !== false) {
            return;
        }

        if (! $option) {
            throw new CheckoutException(__('The selected delivery method is no longer available.'));
        }

        $quoted = (int) $option['amount'];
        $frozen = $cart->shipping_amount;

        if ($frozen !== null && $quoted !== $frozen && $isCollected() !== false) {
            return;
        }

        if ($frozen !== null && $quoted > $frozen) {
            throw new CheckoutException(__('The delivery price changed, please choose your delivery method again.'));
        }

        if ($quoted !== $frozen) {
            $this->cartManager->setShippingMethod($cart, $cart->shipping_option_id, $quoted, $option['name']);
        }
    }
}
