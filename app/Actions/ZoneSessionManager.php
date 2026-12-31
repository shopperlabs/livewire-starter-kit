<?php

declare(strict_types=1);

namespace App\Actions;

use App\DTO\CountryByZoneData;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\CartManager;
use Shopper\Cart\Exceptions\MissingPriceException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartAddress;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Zone;

final class ZoneSessionManager
{
    public const string KEY = 'zone_country_code';

    public static function checkSession(): bool
    {
        return self::getSession() !== null;
    }

    public static function setSession(CountryByZoneData $zone): void
    {
        session()->put(self::KEY, $zone->countryCode);
    }

    public static function getSession(): ?CountryByZoneData
    {
        $rows = resolve(GetCountriesByZone::class)->rows();
        $countryCode = session()->get(self::KEY);

        $row = Arr::first($rows, fn (array $row): bool => $row['country_code'] === $countryCode)
            ?? (count($rows) === 1 ? $rows[0] : null);

        return $row ? CountryByZoneData::fromArray($row) : null;
    }

    /**
     * Carry the cart into the new zone: lines without a price in the new
     * currency are dropped, the rest is re-priced by the cart manager, which
     * also resets the delivery choice, the payment method of the old zone and
     * the payment session.
     */
    public static function moveCart(Cart $cart, CountryByZoneData $zone): void
    {
        $manager = resolve(CartManager::class);

        $dropped = $manager->withPaymentSessionLock($cart, function () use ($manager, $cart, $zone): Collection {
            $cart->unsetRelations()->refresh()->load('lines.purchasable', 'addresses');

            $dropped = $cart->lines->filter(
                fn (CartLine $line): bool => $line->purchasable?->getPrice($zone->currencyCode) === null,
            );

            $countries = Zone::query()->find($zone->zoneId)?->countries->modelKeys() ?? [];
            $outside = $cart->addresses->filter(
                fn (CartAddress $address): bool => $address->country_id !== null && ! in_array((int) $address->country_id, $countries, true),
            );

            if ($dropped->isNotEmpty() || $outside->isNotEmpty() || $cart->zone_id !== $zone->zoneId || $cart->currency_code !== $zone->currencyCode) {
                $manager->releasePaymentSession($cart);
            }

            return DB::transaction(function () use ($manager, $cart, $zone, $dropped, $outside): Collection {
                foreach ($dropped as $line) {
                    $manager->remove($cart, $line->id);
                }

                $manager->changeContext($cart, $zone->zoneId, $cart->channel_id);

                foreach ($outside as $address) {
                    $manager->addAddress($cart, $address->type, ['country_id' => null]);
                }

                if ($cart->currency_code !== $zone->currencyCode) {
                    try {
                        $manager->changeCurrency($cart, $zone->currencyCode);
                    } catch (MissingPriceException $exception) {
                        report($exception);
                        $dropped = $dropped->concat($cart->lines()->get());
                        $manager->clear($cart);
                        $manager->changeCurrency($cart, $zone->currencyCode);
                    }
                }

                $manager->revalidateCoupons($cart);

                return $dropped;
            });
        });

        if ($dropped->isNotEmpty()) {
            session()->put('notify', ['type' => 'error', 'message' => __(':count item(s) not available in :currency were removed from your cart.', [
                'count' => $dropped->count(),
                'currency' => $zone->currencyCode,
            ])]);
        }
    }
}
