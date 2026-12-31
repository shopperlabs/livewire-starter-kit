<?php

declare(strict_types=1);

use App\Actions\Checkout\CompleteCheckout;
use App\Actions\GetCountriesByZone;
use App\Actions\ZoneSessionManager;
use App\DTO\CountryByZoneData;
use App\Exceptions\CheckoutException;
use App\Livewire\Pages\Checkout;
use App\Livewire\ZoneSelector;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Shopper\Cart\CartManager;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart as CartModel;
use Shopper\Core\Events\Orders\OrderCreated;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\TaxRate;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
use Shopper\Payment\Models\PaymentTransaction;
use Shopper\Shipping\DataTransferObjects\Address;
use Shopper\Shipping\DataTransferObjects\ShippingRate;
use Shopper\Shipping\Drivers\Driver;
use Shopper\Shipping\Facades\Shipping;

it('places an order from the cart with the delivery and payment frozen on it', function (): void {
    Livewire::test(Checkout::class)
        ->set('shippingFirstName', 'John')
        ->set('shippingLastName', 'Doe')
        ->set('shippingAddress', '1 Main Street')
        ->set('shippingPostalCode', '10001')
        ->set('shippingCity', 'New York')
        ->call('saveShippingAddress')
        ->assertSet('step', 2)
        ->assertSet('deliveryOptions.0.id', "main-carrier:{$this->option->public_id}")
        ->set('selectedDeliveryOption', "main-carrier:{$this->option->public_id}")
        ->call('saveShippingOption')
        ->assertSet('step', 3)
        ->set('paymentMethodId', $this->paymentMethod->id)
        ->call('placeOrder')
        ->assertHasNoErrors()
        ->assertRedirect();

    $order = Order::query()->sole();

    expect($order->price_amount)->toBe(5700)
        ->and($order->shipping_amount)->toBe(700)
        ->and($order->shipping_option_id)->toBe($this->option->id)
        ->and($order->payment_method_id)->toBe($this->paymentMethod->id)
        ->and($order->email)->toBe($this->user->email)
        ->and($order->shippingAddress->city)->toBe('New York')
        ->and($this->cart->refresh()->order_id)->toBe($order->id)
        ->and(PaymentTransaction::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('shows the carrier the order was placed with after its option moved to another carrier', function (): void {
    $order = Order::factory()->create([
        'customer_id' => $this->user->id,
        'currency_code' => 'USD',
        'shipping_option_id' => $this->option->id,
        'shipping_carrier_id' => $this->option->carrier_id,
        'shipping_amount' => 700,
        'price_amount' => 3200,
    ]);
    $this->option->update(['carrier_id' => Carrier::factory()->create(['name' => 'Other Carrier'])->id]);

    $this->get(route('account.orders.show', $order))
        ->assertOk()
        ->assertSee('Main Carrier')
        ->assertDontSee('Other Carrier');
});

it('freezes the service name of a live carrier rate on the order', function (): void {
    Shipping::extend('live', fn (): Driver => new class extends Driver
    {
        public function code(): string
        {
            return 'live';
        }

        public function name(): string
        {
            return 'Live';
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function calculateRates(Address $from, Address $to, array $packages): Collection
        {
            return collect([new ShippingRate('03', 'UPS Ground', 900, 'USD', 'live')]);
        }
    });
    $ups = Carrier::factory()->create(['name' => 'UPS', 'slug' => 'ups', 'driver' => 'live', 'is_enabled' => true]);
    $this->zone->carriers()->attach($ups);

    Livewire::test(Checkout::class)
        ->set('shippingFirstName', 'John')
        ->set('shippingLastName', 'Doe')
        ->set('shippingAddress', '1 Main Street')
        ->set('shippingPostalCode', '10001')
        ->set('shippingCity', 'New York')
        ->call('saveShippingAddress')
        ->set('selectedDeliveryOption', 'ups:03')
        ->call('saveShippingOption')
        ->assertSet('step', 3)
        ->set('paymentMethodId', $this->paymentMethod->id)
        ->call('placeOrder')
        ->assertHasNoErrors();

    expect(Order::query()->sole())
        ->shipping_carrier_id->toBe($ups->id)
        ->shipping_option_id->toBeNull()
        ->shipping_amount->toBe(900)
        ->shipping_service_name->toBe('UPS Ground');
});

it('ships to the zone country the customer chose', function (): void {
    $canada = Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']);
    $this->zone->countries()->attach($canada);

    Livewire::test(Checkout::class)
        ->set('shippingFirstName', 'John')
        ->set('shippingLastName', 'Doe')
        ->set('shippingAddress', '1 Main Street')
        ->set('shippingPostalCode', '10001')
        ->set('shippingCity', 'New York')
        ->set('shippingCountryId', $canada->id)
        ->call('saveShippingAddress')
        ->assertHasNoErrors()
        ->assertSet('step', 2);

    expect($this->cart->refresh()->shippingAddress()->country_id)->toBe($canada->id);
});

it('refuses a country outside the cart zone', function (): void {
    $france = Country::factory()->create(['cca2' => 'FR', 'name' => 'France']);

    Livewire::test(Checkout::class)
        ->set('shippingFirstName', 'John')
        ->set('shippingLastName', 'Doe')
        ->set('shippingAddress', '1 Main Street')
        ->set('shippingPostalCode', '10001')
        ->set('shippingCity', 'New York')
        ->set('shippingCountryId', $france->id)
        ->call('saveShippingAddress')
        ->assertHasErrors('shippingCountryId')
        ->assertSet('step', 1)
        ->assertSeeHtml('aria-describedby="shippingCountryId-error"')
        ->assertSeeHtml('id="shippingCountryId-error"');

    expect($this->cart->refresh()->shippingAddress())->toBeNull();
});

it('refuses an address without country when the session country is outside the cart zone', function (): void {
    $canada = Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']);
    $north = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->zone->currency_id]);
    $north->countries()->attach($canada);
    GetCountriesByZone::flush();
    ZoneSessionManager::setSession(CountryByZoneData::fromArray([
        'zone_id' => $north->id,
        'zone_name' => $north->name,
        'zone_code' => $north->code,
        'country_id' => $canada->id,
        'country_name' => $canada->name,
        'country_code' => 'CA',
        'country_flag' => '',
        'currency_code' => 'USD',
    ]));

    Livewire::test(Checkout::class)
        ->set('shippingFirstName', 'John')
        ->set('shippingLastName', 'Doe')
        ->set('shippingAddress', '1 Main Street')
        ->set('shippingPostalCode', '10001')
        ->set('shippingCity', 'New York')
        ->call('saveShippingAddress')
        ->assertHasErrors('shippingCountryId')
        ->assertSet('step', 1);

    expect($this->cart->refresh()->shippingAddress())->toBeNull();
});

it('opens the checkout on the address step after the cart moved to another zone', function (): void {
    $eur = Currency::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'format' => '1.234,56 €']);
    $france = Country::factory()->create(['cca2' => 'FR', 'name' => 'France']);
    Zone::factory()->create(['is_enabled' => true, 'currency_id' => $eur->id])->countries()->attach($france);
    GetCountriesByZone::flush();
    $this->product->prices()->create(['amount' => 2300, 'currency_id' => $eur->id]);
    prepareCartForPayment($this->cart, $this->paymentMethod);

    Livewire::test(ZoneSelector::class)->call('selectZone', $france->id);

    Livewire::test(Checkout::class)
        ->assertSet('step', 1)
        ->assertSet('shippingAddress', '1 Main Street')
        ->assertSet('shippingCountryId', $france->id);
});

it('sends the customer back to the address step when it left the cart zone', function (string $action): void {
    $component = Livewire::test(Checkout::class)
        ->set('shippingFirstName', 'John')
        ->set('shippingLastName', 'Doe')
        ->set('shippingAddress', '1 Main Street')
        ->set('shippingPostalCode', '10001')
        ->set('shippingCity', 'New York')
        ->call('saveShippingAddress')
        ->set('selectedDeliveryOption', "main-carrier:{$this->option->public_id}");

    if ($action === 'placeOrder') {
        $component->call('saveShippingOption')->set('paymentMethodId', $this->paymentMethod->id);
    }

    $this->zone->countries()->detach($this->country);

    $component->call($action)
        ->assertSet('step', 1)
        ->assertHasErrors('shippingCountryId')
        ->assertNoRedirect();

    expect(Order::query()->count())->toBe(0);
})->with(['saveShippingOption', 'placeOrder']);

it('sends the customer to the order when the cart was completed by another request', function (): void {
    $component = Livewire::test(Checkout::class)
        ->set('shippingFirstName', 'John')
        ->set('shippingLastName', 'Doe')
        ->set('shippingAddress', '1 Main Street')
        ->set('shippingPostalCode', '10001')
        ->set('shippingCity', 'New York')
        ->call('saveShippingAddress')
        ->set('selectedDeliveryOption', "main-carrier:{$this->option->public_id}")
        ->call('saveShippingOption')
        ->set('paymentMethodId', $this->paymentMethod->id);

    $order = Order::factory()->create(['customer_id' => $this->user->id]);
    Event::listen('eloquent.retrieved: '.CartModel::class, fn (CartModel $cart) => $cart->newQuery()->whereKey($cart->id)->update(['completed_at' => now(), 'order_id' => $order->id]));

    $component->call('placeOrder')
        ->assertRedirect(route('shop.checkout.success', ['order' => $order]));
});

it('keeps the customer on the address step when the address is incomplete', function (): void {
    Livewire::test(Checkout::class)
        ->set('shippingFirstName', '')
        ->set('shippingPhone', str_repeat('9', 30))
        ->call('saveShippingAddress')
        ->assertHasErrors(['shippingFirstName' => 'required', 'shippingPhone' => 'max'])
        ->assertSet('step', 1);
});

it('refuses to complete a cart without a payment method', function (): void {
    resolve(CompleteCheckout::class)->handle($this->cart);
})->throws(CheckoutException::class);

it('refuses a payment method that does not belong to the cart zone', function (): void {
    $foreign = PaymentMethod::factory()->create(['is_enabled' => true, 'driver' => 'manual']);
    $foreign->zones()->attach(Zone::factory()->create(['is_enabled' => true]));

    resolve(CompleteCheckout::class)->handle(prepareCartForPayment($this->cart, $foreign));
})->throws(CheckoutException::class, 'The selected payment method is not available');

it('refuses a delivery option that is no longer offered', function (): void {
    $cart = prepareCartForPayment($this->cart, $this->paymentMethod);
    $this->option->update(['is_enabled' => false]);

    resolve(CompleteCheckout::class)->handle($cart);
})->throws(CheckoutException::class, 'no longer available');

it('refuses a delivery price that went up since it was chosen', function (): void {
    $cart = prepareCartForPayment($this->cart, $this->paymentMethod);
    $this->option->update(['price' => 1500]);

    resolve(CompleteCheckout::class)->handle($cart);
})->throws(CheckoutException::class, 'delivery price changed');

it('refuses to sell more than the stock', function (): void {
    $cart = prepareCartForPayment($this->cart, $this->paymentMethod);
    $this->product->mutateStock($this->inventory->id, -99);

    resolve(CompleteCheckout::class)->handle($cart);
})->throws(CheckoutException::class, 'stock');

it('refuses a cart whose prices changed', function (): void {
    $cart = prepareCartForPayment($this->cart, $this->paymentMethod);
    $this->product->prices()->update(['amount' => 3000]);

    resolve(CompleteCheckout::class)->handle($cart);
})->throws(CheckoutException::class, 'price of an item in your cart has changed');

it('shows the order when a listener fails after the order was created', function (): void {
    Exceptions::fake();
    Event::listen(OrderCreated::class, fn () => throw new RuntimeException('Listener failed'));

    Livewire::test(Checkout::class)
        ->set('shippingFirstName', 'John')
        ->set('shippingLastName', 'Doe')
        ->set('shippingAddress', '1 Main Street')
        ->set('shippingPostalCode', '10001')
        ->set('shippingCity', 'New York')
        ->call('saveShippingAddress')
        ->set('selectedDeliveryOption', "main-carrier:{$this->option->public_id}")
        ->call('saveShippingOption')
        ->set('paymentMethodId', $this->paymentMethod->id)
        ->call('placeOrder')
        ->assertNotDispatched('notify')
        ->assertRedirect(route('shop.checkout.success', ['order' => Order::query()->sole()]));

    expect(PaymentTransaction::query()->where('order_id', Order::query()->sole()->id)->count())->toBe(1);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Listener failed');
});

it('does not create a second order for the same cart', function (): void {
    $cart = prepareCartForPayment($this->cart, $this->paymentMethod);

    $first = resolve(CompleteCheckout::class)->handle($cart);
    $second = resolve(CompleteCheckout::class)->handle($cart->refresh());

    expect($second->id)->toBe($first->id)
        ->and(Order::query()->count())->toBe(1);
});

it('adopts the guest cart when the customer logs in', function (): void {
    Auth::logout();
    $guestCart = cartSession();
    resolve(CartManager::class)->add($guestCart, $this->product, 1);

    Auth::login($this->user);

    expect($guestCart->refresh()->customer_id)->toBe($this->user->id);
});

it('moves the customer cart into the session zone on login', function (): void {
    $canada = Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']);
    $north = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->zone->currency_id]);
    $north->countries()->attach($canada);
    GetCountriesByZone::flush();
    $this->cart->update(['customer_id' => $this->user->id]);

    Auth::logout();
    resolve(CartSessionManager::class)->forget();
    Livewire::test(ZoneSelector::class)->call('selectZone', $canada->id);
    resolve(CartManager::class)->add(cartSession(), $this->product, 1);

    Auth::login($this->user);

    expect(cartSession()->id)->toBe($this->cart->id)
        ->and($this->cart->refresh()->zone_id)->toBe($north->id);
});

it('logs the customer in when the cart cannot follow the session zone', function (): void {
    Exceptions::fake();
    Sleep::fake(syncWithCarbon: true);
    $canada = Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']);
    $north = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->zone->currency_id]);
    $north->countries()->attach($canada);
    GetCountriesByZone::flush();

    Auth::logout();
    ZoneSessionManager::setSession(CountryByZoneData::fromArray([
        'zone_id' => $north->id,
        'zone_name' => $north->name,
        'zone_code' => $north->code,
        'country_id' => $canada->id,
        'country_name' => $canada->name,
        'country_code' => 'CA',
        'country_flag' => '',
        'currency_code' => 'USD',
    ]));
    Cache::lock("cart:payment-session:{$this->cart->public_id}", 180)->get();

    $this->post(route('login.store'), ['email' => $this->user->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($this->user);
    expect($this->cart->refresh()->zone_id)->toBe($this->zone->id);
    Exceptions::assertReported(LockTimeoutException::class);
});

it('tells the customer which items the login removed from the cart', function (): void {
    $cad = Currency::query()->firstOrCreate(['code' => 'CAD'], ['name' => 'Canadian Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
    $canada = Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']);
    $north = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $cad->id]);
    $north->countries()->attach($canada);
    GetCountriesByZone::flush();

    Auth::logout();
    ZoneSessionManager::setSession(CountryByZoneData::fromArray([
        'zone_id' => $north->id,
        'zone_name' => $north->name,
        'zone_code' => $north->code,
        'country_id' => $canada->id,
        'country_name' => $canada->name,
        'country_code' => 'CA',
        'country_flag' => '',
        'currency_code' => 'CAD',
    ]));

    $this->post(route('login.store'), ['email' => $this->user->email, 'password' => 'password']);

    $this->get(route('dashboard'))
        ->assertSee(__(':count item(s) not available in :currency were removed from your cart.', ['count' => 1, 'currency' => 'CAD']));

    $this->get(route('dashboard'))
        ->assertDontSee(__(':count item(s) not available in :currency were removed from your cart.', ['count' => 1, 'currency' => 'CAD']));
});

it('shows the items the login removed on the email verification page', function (): void {
    $this->user->forceFill(['email_verified_at' => null])->save();
    $cad = Currency::query()->firstOrCreate(['code' => 'CAD'], ['name' => 'Canadian Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
    $canada = Country::factory()->create(['cca2' => 'CA', 'name' => 'Canada']);
    $north = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $cad->id]);
    $north->countries()->attach($canada);
    GetCountriesByZone::flush();

    Auth::logout();
    ZoneSessionManager::setSession(CountryByZoneData::fromArray([
        'zone_id' => $north->id,
        'zone_name' => $north->name,
        'zone_code' => $north->code,
        'country_id' => $canada->id,
        'country_name' => $canada->name,
        'country_code' => 'CA',
        'country_flag' => '',
        'currency_code' => 'CAD',
    ]));

    $this->followingRedirects()
        ->post(route('login.store'), ['email' => $this->user->email, 'password' => 'password'])
        ->assertSee(__('Please verify your email address by clicking on the link we just emailed to you.'))
        ->assertSee(__(':count item(s) not available in :currency were removed from your cart.', ['count' => 1, 'currency' => 'CAD']));
});

it('drops the address country the new zone does not cover', function (): void {
    $taxZone = TaxZone::factory()->create(['country_id' => $this->country->id]);
    TaxRate::factory()->create(['tax_zone_id' => $taxZone->id, 'rate' => 10]);
    $eur = Currency::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'format' => '1.234,56 €']);
    $france = Country::factory()->create(['cca2' => 'FR', 'name' => 'France']);
    Zone::factory()->create(['is_enabled' => true, 'currency_id' => $eur->id])->countries()->attach($france);
    GetCountriesByZone::flush();
    $this->product->prices()->create(['amount' => 2300, 'currency_id' => $eur->id]);
    $cart = prepareCartForPayment($this->cart, $this->paymentMethod);

    expect(resolve(CartManager::class)->totals($cart)->taxTotal)->toBe(570);

    Livewire::test(ZoneSelector::class)->call('selectZone', $france->id);

    $cart = $cart->unsetRelations()->refresh();

    expect(resolve(CartManager::class)->totals($cart)->taxTotal)->toBe(0)
        ->and($cart->shippingAddress()->country_id)->toBeNull()
        ->and($cart->shippingAddress()->address_1)->toBe('1 Main Street')
        ->and($cart->billingAddress()->country_id)->toBeNull();
});

it('hides the confirmation page of another customer order', function (): void {
    $order = resolve(CompleteCheckout::class)->handle(prepareCartForPayment($this->cart, $this->paymentMethod));

    $this->actingAs(User::factory()->create())
        ->get(route('shop.checkout.success', $order))
        ->assertForbidden();
});

it('sends the customer back to the cart when it is empty', function (): void {
    resolve(CartManager::class)->clear($this->cart);

    Livewire::test(Checkout::class)->assertRedirect(route('shop.cart'));
});
