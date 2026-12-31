<?php

declare(strict_types=1);

use App\Actions\GetCountriesByZone;
use App\Actions\ZoneSessionManager;
use App\DTO\CountryByZoneData;
use App\Livewire\Pages\Cart;
use App\Livewire\ZoneSelector;
use App\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Shopper\Cart\CartManager;
use Shopper\Cart\Models\Cart as CartModel;
use Shopper\Core\Contracts\Priceable;
use Shopper\Core\Contracts\PriceResolver;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Zone;
use Shopper\Core\Pricing\CatalogPriceResolver;
use Shopper\Core\Pricing\PricingContext;
use Shopper\Core\Pricing\ResolvedPrice;

it('updates, removes and clears cart lines', function (): void {
    $line = $this->cart->lines()->sole();

    Livewire::test(Cart::class)
        ->call('updateQuantity', $line->id, 3)
        ->assertDispatched('cart-updated');

    expect($line->refresh()->quantity)->toBe(3);

    Livewire::test(Cart::class)->call('removeLine', $line->id);

    expect($this->cart->lines()->count())->toBe(0);
});

it('warns instead of failing when the quantity exceeds the stock', function (): void {
    $line = $this->cart->lines()->sole();

    Livewire::test(Cart::class)
        ->call('updateQuantity', $line->id, 500)
        ->assertDispatched('notify', type: 'error');

    expect($line->refresh()->quantity)->toBe(2);
});

it('shows cart amounts in the cart currency', function (): void {
    Currency::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'format' => '1.234,56 €']);
    $this->cart->update(['currency_code' => 'EUR']);

    Livewire::test(Cart::class)->assertSee(shopper_money_format(2500, 'EUR'));
});

it('applies a valid coupon and removes it', function (): void {
    Discount::factory()->create([
        'code' => 'WELCOME10',
        'is_active' => true,
        'type' => 'percentage',
        'value' => 10,
        'apply_to' => 'order',
        'min_required' => 'none',
        'eligibility' => 'everyone',
    ]);

    Livewire::test(Cart::class)
        ->set('couponCode', 'WELCOME10')
        ->call('applyCoupon')
        ->assertHasNoErrors()
        ->assertSet('couponCode', '');

    expect($this->cart->promotions()->where('code', 'WELCOME10')->exists())->toBeTrue();

    Livewire::test(Cart::class)->call('removeCoupon', 'WELCOME10');

    expect($this->cart->promotions()->where('code', 'WELCOME10')->exists())->toBeFalse();
});

it('answers the same way for unknown and inactive coupons', function (): void {
    Discount::factory()->create(['code' => 'EXPIRED', 'is_active' => false]);

    $unknown = Livewire::test(Cart::class)->set('couponCode', 'NOPE')->call('applyCoupon');
    $inactive = Livewire::test(Cart::class)->set('couponCode', 'EXPIRED')->call('applyCoupon');

    expect($unknown->errors()->first('couponCode'))->toBe($inactive->errors()->first('couponCode'))
        ->and($this->cart->promotions()->count())->toBe(0);
});

it('throttles coupon attempts', function (): void {
    $component = Livewire::test(Cart::class)->set('couponCode', 'GUESS');

    foreach (range(1, 5) as $attempt) {
        $component->call('applyCoupon');
    }

    $component->call('applyCoupon')
        ->assertHasErrors('couponCode');

    expect($component->errors()->first('couponCode'))->toContain('Too many attempts');
});

it('leaves the cart as it was when moving it to another zone fails', function (): void {
    $eur = Currency::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'format' => '1.234,56 €']);
    $france = Country::factory()->create(['cca2' => 'FR', 'name' => 'France']);
    $europe = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $eur->id]);
    $europe->countries()->attach($france);
    $this->product->prices()->create(['amount' => 2300, 'currency_id' => $eur->id]);
    $other = Product::factory()->standard()->publish()->create();
    $other->prices()->create(['amount' => 1000, 'currency_id' => $this->zone->currency_id]);
    $other->mutateStock($this->inventory->id, 10);
    resolve(CartManager::class)->add($this->cart, $other->refresh(), 1);
    $cart = prepareCartForPayment($this->cart, $this->paymentMethod);
    CartModel::updating(fn (CartModel $updated) => $updated->isDirty('currency_code') ? throw new RuntimeException('Connection lost') : null);

    expect(fn () => ZoneSessionManager::moveCart($cart, CountryByZoneData::fromArray([
        'zone_id' => $europe->id,
        'zone_name' => $europe->name,
        'zone_code' => $europe->code,
        'country_id' => $france->id,
        'country_name' => $france->name,
        'country_code' => 'FR',
        'country_flag' => '',
        'currency_code' => 'EUR',
    ])))->toThrow(RuntimeException::class, 'Connection lost');

    $cart = $cart->unsetRelations()->refresh();

    expect($cart->zone_id)->toBe($this->zone->id)
        ->and($cart->currency_code)->toBe('USD')
        ->and($cart->payment_method_id)->toBe($this->paymentMethod->id)
        ->and($cart->lines()->count())->toBe(2)
        ->and($cart->shippingAddress()->country_id)->toBe($this->country->id);
});

it('empties the cart into the new currency when a line has no price there', function (): void {
    $eur = Currency::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'format' => '1.234,56 €']);
    $france = Country::factory()->create(['cca2' => 'FR', 'name' => 'France']);
    $europe = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $eur->id]);
    $europe->countries()->attach($france);
    GetCountriesByZone::flush();
    $this->product->prices()->create(['amount' => 2300, 'currency_id' => $eur->id]);
    $other = Product::factory()->standard()->publish()->create();
    $other->prices()->create(['amount' => 1000, 'currency_id' => $this->zone->currency_id]);
    $other->mutateStock($this->inventory->id, 10);
    resolve(CartManager::class)->add($this->cart, $other->refresh(), 1);
    Exceptions::fake();
    app()->bind(PriceResolver::class, fn (): PriceResolver => new class implements PriceResolver
    {
        public function resolve(Priceable&Model $priceable, PricingContext $context): ?ResolvedPrice
        {
            return $context->currency() === 'EUR' ? null : resolve(CatalogPriceResolver::class)->resolve($priceable, $context);
        }
    });

    Livewire::test(ZoneSelector::class)->call('selectZone', $france->id);

    $this->cart->refresh();

    expect($this->cart->zone_id)->toBe($europe->id)
        ->and($this->cart->currency_code)->toBe('EUR')
        ->and($this->cart->lines()->count())->toBe(0)
        ->and(session('notify'))->toBe(['type' => 'error', 'message' => __(':count item(s) not available in :currency were removed from your cart.', ['count' => 2, 'currency' => 'EUR'])]);
});

it('re-prices the cart and resets the payment choice when the zone changes', function (): void {
    $eur = Currency::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'format' => '1.234,56 €']);
    $france = Country::factory()->create(['cca2' => 'FR', 'name' => 'France']);
    $europe = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $eur->id]);
    $europe->countries()->attach($france);
    GetCountriesByZone::flush();
    $this->product->prices()->create(['amount' => 2300, 'currency_id' => $eur->id]);

    $cart = prepareCartForPayment($this->cart, $this->paymentMethod);

    Livewire::test(ZoneSelector::class)->call('selectZone', $france->id);

    $cart->refresh();

    expect($cart->zone_id)->toBe($europe->id)
        ->and($cart->currency_code)->toBe('EUR')
        ->and($cart->payment_method_id)->toBeNull()
        ->and($cart->shipping_option_id)->toBeNull()
        ->and($cart->lines()->sole()->unit_price_amount)->toBe(2300)
        ->and(ZoneSessionManager::getSession()->currencyCode)->toBe('EUR');
});

it('ships to the only country of the store before the customer picks one', function (): void {
    session()->forget(ZoneSessionManager::KEY);

    expect(ZoneSessionManager::getSession()?->countryId)->toBe($this->country->id);

    $this->zone->countries()->attach(Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']));
    GetCountriesByZone::flush();

    expect(ZoneSessionManager::getSession())->toBeNull();
});

it('asks a new visitor for a country only when the store ships to several', function (): void {
    session()->forget(ZoneSessionManager::KEY);

    Livewire::test(ZoneSelector::class)->assertSet('showModal', false);

    $this->zone->countries()->attach(Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']));
    GetCountriesByZone::flush();

    Livewire::test(ZoneSelector::class)->assertSet('showModal', true);
});

it('finds the chosen country again in a session stored as JSON', function (): void {
    $this->zone->countries()->attach(Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']));
    GetCountriesByZone::flush();
    ZoneSessionManager::setSession(resolve(GetCountriesByZone::class)->handle()->firstWhere('countryCode', 'CA'));

    session()->replace(json_decode(json_encode(session()->all()), true));

    expect(ZoneSessionManager::getSession()?->countryCode)->toBe('CA');
});

it('finds the countries of a zone enabled just after a visit to the storefront', function (): void {
    $this->zone->update(['is_enabled' => false]);
    GetCountriesByZone::flush();

    expect(resolve(GetCountriesByZone::class)->handle())->toBeEmpty();

    $this->zone->update(['is_enabled' => true]);
    $this->travel(11)->seconds();
    app()->forgetScopedInstances();

    expect(resolve(GetCountriesByZone::class)->handle())->toHaveCount(1);
});
