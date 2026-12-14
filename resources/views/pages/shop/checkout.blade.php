@php
    $context = $this->cartContext;
    $cart = $this->cart;
    $thumbnailCollection = config('shopper.media.storage.thumbnail_collection');
@endphp

<div>
    <x-container class="py-8 sm:py-12">
        <flux:heading size="xl">{{ __('Checkout') }}</flux:heading>

        @if ($errors->has('payment') || $errors->has('order'))
            <flux:callout variant="danger" icon="x-circle" class="mt-6">
                {{ $errors->first('payment') ?: $errors->first('order') }}
            </flux:callout>
        @endif

        <nav class="mt-8 mb-10" aria-label="{{ __('Checkout steps') }}">
            <ol class="flex items-center gap-2">
                @foreach ([1 => __('Shipping'), 2 => __('Delivery'), 3 => __('Payment')] as $stepNum => $stepLabel)
                    <li class="flex items-center gap-2" wire:key="step-{{ $stepNum }}">
                        <button
                            type="button"
                            wire:click="goToStep({{ $stepNum }})"
                            @disabled($stepNum > $step)
                            @if ($step === $stepNum) aria-current="step" @endif
                            @class([
                                'flex items-center gap-2 text-sm font-medium transition',
                                'text-zinc-900 dark:text-white' => $step === $stepNum,
                                'text-green-600 dark:text-green-400' => $step > $stepNum,
                                'text-zinc-400 dark:text-zinc-500' => $step < $stepNum,
                            ])
                        >
                            <span @class([
                                'flex size-7 items-center justify-center rounded-full text-xs font-bold',
                                'bg-accent text-accent-foreground' => $step === $stepNum,
                                'bg-green-100 text-green-600 dark:bg-green-500/15 dark:text-green-400' => $step > $stepNum,
                                'bg-zinc-100 text-zinc-400 dark:bg-zinc-800 dark:text-zinc-500' => $step < $stepNum,
                            ])>
                                @if ($step > $stepNum)
                                    <flux:icon.check variant="micro" class="size-4" />
                                @else
                                    {{ $stepNum }}
                                @endif
                            </span>
                            {{ $stepLabel }}
                        </button>

                        @if ($stepNum < 3)
                            <flux:icon.chevron-right variant="micro" class="size-4 text-zinc-300 dark:text-zinc-600" />
                        @endif
                    </li>
                @endforeach
            </ol>
        </nav>

        <div class="lg:grid lg:grid-cols-12 lg:gap-x-12">
            <div class="lg:col-span-7">
                @if ($step === 1)
                    @if ($this->savedAddresses->isNotEmpty())
                        <div class="mb-8">
                            <flux:heading size="lg">{{ __('Saved Addresses') }}</flux:heading>
                            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                                @foreach ($this->savedAddresses as $address)
                                    <button
                                        type="button"
                                        wire:key="saved-address-{{ $address->id }}"
                                        wire:click="selectAddress({{ $address->id }})"
                                        @class([
                                            'rounded-xl text-left transition',
                                            'ring-2 ring-accent' => $selectedAddressId === $address->id,
                                            'ring-1 ring-zinc-200 hover:ring-zinc-400 dark:ring-zinc-700 dark:hover:ring-zinc-500' => $selectedAddressId !== $address->id,
                                        ])
                                    >
                                        <x-card>
                                            <p class="text-sm font-medium text-zinc-900 dark:text-white">
                                                {{ $address->first_name }} {{ $address->last_name }}
                                            </p>
                                            <p class="mt-1 text-xs text-zinc-500">
                                                {{ $address->street_address }}, {{ $address->city }} {{ $address->postal_code }}
                                            </p>
                                            <p class="text-xs text-zinc-500">{{ $address->country?->name }}</p>

                                            @if ($address->isShippingDefault())
                                                <flux:badge size="sm" class="mt-2">{{ __('Default') }}</flux:badge>
                                            @endif
                                        </x-card>
                                    </button>
                                @endforeach
                            </div>

                            @if ($selectedAddressId)
                                <button type="button" wire:click="clearAddress" class="mt-3 text-sm text-zinc-500 underline transition hover:text-zinc-900 dark:hover:text-white">
                                    {{ __('Use a new address instead') }}
                                </button>
                            @endif

                            <flux:separator class="my-6" />
                        </div>
                    @endif

                    <form wire:submit="saveShippingAddress" class="space-y-5">
                        <flux:heading size="lg">{{ __('Shipping Address') }}</flux:heading>

                        <div class="grid grid-cols-2 gap-4">
                            <flux:field>
                                <flux:label>{{ __('First name') }}</flux:label>
                                <flux:input wire:model="shippingFirstName" :aria-describedby="$errors->has('shippingFirstName') ? 'shippingFirstName-error' : null" />
                                <flux:error name="shippingFirstName" id="shippingFirstName-error" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Last name') }}</flux:label>
                                <flux:input wire:model="shippingLastName" :aria-describedby="$errors->has('shippingLastName') ? 'shippingLastName-error' : null" />
                                <flux:error name="shippingLastName" id="shippingLastName-error" />
                            </flux:field>
                        </div>

                        <flux:field>
                            <flux:label>{{ __('Address') }}</flux:label>
                            <flux:input wire:model="shippingAddress" :aria-describedby="$errors->has('shippingAddress') ? 'shippingAddress-error' : null" />
                            <flux:error name="shippingAddress" id="shippingAddress-error" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Apartment, suite, etc. (optional)') }}</flux:label>
                            <flux:input wire:model="shippingAddressPlus" :aria-describedby="$errors->has('shippingAddressPlus') ? 'shippingAddressPlus-error' : null" />
                            <flux:error name="shippingAddressPlus" id="shippingAddressPlus-error" />
                        </flux:field>

                        <div class="grid grid-cols-2 gap-4">
                            <flux:field>
                                <flux:label>{{ __('City') }}</flux:label>
                                <flux:input wire:model="shippingCity" :aria-describedby="$errors->has('shippingCity') ? 'shippingCity-error' : null" />
                                <flux:error name="shippingCity" id="shippingCity-error" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Postal code') }}</flux:label>
                                <flux:input wire:model="shippingPostalCode" :aria-describedby="$errors->has('shippingPostalCode') ? 'shippingPostalCode-error' : null" />
                                <flux:error name="shippingPostalCode" id="shippingPostalCode-error" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('State / Province') }}</flux:label>
                                <flux:input wire:model="shippingState" :aria-describedby="$errors->has('shippingState') ? 'shippingState-error' : null" />
                                <flux:error name="shippingState" id="shippingState-error" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Country') }}</flux:label>
                                <flux:select wire:model="shippingCountryId" :placeholder="__('Select a country')" :aria-describedby="$errors->has('shippingCountryId') ? 'shippingCountryId-error' : null">
                                    @foreach ($this->cart?->zone?->countries ?? [] as $country)
                                        <flux:select.option :value="$country->id">{{ $country->name }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:error name="shippingCountryId" id="shippingCountryId-error" />
                            </flux:field>
                        </div>

                        <flux:field>
                            <flux:label>{{ __('Phone (optional)') }}</flux:label>
                            <flux:input type="tel" wire:model="shippingPhone" :aria-describedby="$errors->has('shippingPhone') ? 'shippingPhone-error' : null" />
                            <flux:error name="shippingPhone" id="shippingPhone-error" />
                        </flux:field>

                        <flux:button type="submit" variant="primary">
                            {{ __('Continue to Delivery') }}
                        </flux:button>
                    </form>
                @endif

                @if ($step === 2)
                    @if (count($deliveryOptions) === 0)
                        <div class="flex items-center gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                            <flux:icon.shopping-bag variant="outline" class="size-5 text-zinc-400" />
                            <flux:text>{{ __('No delivery option available for your address.') }}</flux:text>
                        </div>
                        <button type="button" wire:click="goToStep(1)" class="mt-4 text-sm text-zinc-500 transition hover:text-zinc-900 dark:hover:text-white">
                            <span>&larr;</span> {{ __('Return to shipping') }}
                        </button>
                    @else
                        <form wire:submit="saveShippingOption" class="space-y-5">
                            <flux:heading size="lg">{{ __('Delivery Method') }}</flux:heading>
                            <flux:error name="selectedDeliveryOption" />

                            @foreach ($deliveryWarnings as $warning)
                                <flux:callout variant="warning" icon="exclamation-triangle">{{ $warning }}</flux:callout>
                            @endforeach

                            <flux:radio.group wire:model="selectedDeliveryOption" variant="cards" class="flex-col">
                                @foreach ($deliveryOptions as $option)
                                    <flux:radio value="{{ $option['id'] }}" class="w-full" wire:key="delivery-{{ $option['id'] }}">
                                        <div class="flex w-full items-center justify-between">
                                            <div class="flex items-start gap-3">
                                                @if ($option['carrier_logo'])
                                                    <img src="{{ $option['carrier_logo'] }}" alt="{{ $option['carrier_name'] }}" class="mt-0.5 size-6 rounded-full object-cover" />
                                                @endif
                                                <div class="flex flex-col">
                                                    <span class="font-heading text-sm font-medium">{{ $option['name'] }}</span>
                                                    @if ($option['estimated_days'])
                                                        <span class="text-sm text-zinc-500">{{ __(':days days delivery', ['days' => $option['estimated_days']]) }}</span>
                                                    @elseif ($option['description'])
                                                        <span class="text-sm text-zinc-500">{{ $option['description'] }}</span>
                                                    @endif
                                                </div>
                                            </div>
                                            <span class="text-sm font-medium text-zinc-900 dark:text-white">
                                                {{ shopper_money_format($option['amount'], $option['currency']) }}
                                            </span>
                                        </div>
                                    </flux:radio>
                                @endforeach
                            </flux:radio.group>

                            <flux:button type="submit" variant="primary">
                                {{ __('Continue to Payment') }}
                            </flux:button>
                        </form>
                    @endif
                @endif

                @if ($step === 3)
                    <form wire:submit="placeOrder" class="space-y-5">
                        <div>
                            <flux:heading size="lg">{{ __('Payment Method') }}</flux:heading>
                            <flux:subheading>{{ __('All transactions are secure and encrypted.') }}</flux:subheading>
                        </div>

                        <flux:error name="paymentMethodId" />

                        @if (count($paymentOptions) === 0)
                            <flux:text>{{ __('No payment methods available for your region.') }}</flux:text>
                        @else
                            <flux:radio.group wire:model="paymentMethodId" variant="cards" class="flex-col">
                                @foreach ($paymentOptions as $method)
                                    <flux:radio value="{{ $method['id'] }}" class="w-full" wire:key="payment-{{ $method['id'] }}">
                                        <div class="flex w-full items-center justify-between gap-6">
                                            <span class="font-heading text-sm font-medium">{{ $method['title'] }}</span>
                                            @if ($method['logo'])
                                                <img src="{{ $method['logo'] }}" alt="{{ $method['title'] }}" class="h-5 w-auto object-cover" />
                                            @endif
                                        </div>
                                    </flux:radio>
                                @endforeach
                            </flux:radio.group>

                            <p class="text-sm/5 text-zinc-500">
                                {{ __("By clicking 'Place my order', you confirm that you have read and accepted our terms of use and returns policy.") }}
                            </p>
                        @endif

                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" :disabled="count($paymentOptions) === 0">
                            <span wire:loading.remove wire:target="placeOrder">{{ __('Place my order') }}</span>
                            <span wire:loading wire:target="placeOrder">{{ __('Processing...') }}</span>
                        </flux:button>
                    </form>
                @endif
            </div>

            <div class="mt-8 lg:col-span-5 lg:mt-0">
                <x-card class="p-6">
                    <flux:heading size="lg" class="font-heading text-lg font-semibold">{{ __('Order Summary') }}</flux:heading>

                    @if ($cart)
                        <ul role="list" class="mt-4 divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach ($cart->lines as $line)
                                @continue(! $line->purchasable)
                                @php
                                    $purchasable = $line->purchasable;
                                    $image = $purchasable->getFirstMediaUrl($thumbnailCollection);
                                    $fallback = shopper_fallback_url();
                                @endphp

                                <li class="flex gap-3 py-3" wire:key="checkout-line-{{ $line->id }}">
                                    <div class="size-14 shrink-0 overflow-hidden rounded-lg bg-zinc-100 dark:bg-zinc-800">
                                        <img src="{{ $image ?: $fallback }}" alt="{{ $purchasable->name }}" class="size-full object-cover" />
                                    </div>
                                    <div class="flex flex-1 justify-between">
                                        <div>
                                            <flux:text class="text-sm! font-medium text-zinc-900! dark:text-white!">{{ $purchasable->name }}</flux:text>
                                            <flux:text size="xs">{{ __('Qty: :qty', ['qty' => $line->quantity]) }}</flux:text>
                                        </div>
                                        <flux:text class="text-sm! font-medium text-zinc-900! dark:text-white!">
                                            {{ shopper_money_format($line->unit_price_amount * $line->quantity, $cart->currency_code) }}
                                        </flux:text>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @php
                        $currency = $cart?->currency_code;
                        $deliveryPrice = $cart?->shipping_option_id ? ($context?->shippingTotal ?? 0) : null;
                    @endphp

                    <dl class="mt-4 space-y-3 border-t border-zinc-200 pt-4 text-sm text-zinc-500 dark:border-zinc-700">
                        <div class="flex items-center justify-between border-b border-zinc-200 pb-3 dark:border-zinc-700">
                            <dt>{{ __('Tax') }}</dt>
                            <dd class="text-base text-zinc-900 dark:text-white">{{ shopper_money_format($context?->taxTotal ?? 0, $currency) }}</dd>
                        </div>

                        <div class="flex items-center justify-between border-b border-zinc-200 pb-3 dark:border-zinc-700">
                            <dt>{{ __('Delivery') }}</dt>
                            <dd class="text-base text-zinc-900 dark:text-white">
                                @if ($deliveryPrice !== null)
                                    {{ $deliveryPrice > 0 ? shopper_money_format($deliveryPrice, $currency) : __('Free') }}
                                @else
                                    {{ __('Calculated at next step') }}
                                @endif
                            </dd>
                        </div>

                        @if($context && $context->discountTotal > 0)
                            <div class="flex items-center justify-between border-b border-zinc-200 pb-3 dark:border-zinc-700">
                                <dt>{{ __('Discount') }}</dt>
                                <dd class="text-emerald-600 dark:text-emerald-400">-{{ shopper_money_format($context->discountTotal, $currency) }}</dd>
                            </div>
                        @endif

                        <div class="flex items-center justify-between pt-1">
                            <dt class="text-base font-semibold text-zinc-900 dark:text-white">
                                {{ __('Total') }} {{ current_tax_label() }}
                            </dt>
                            <dd class="text-base font-semibold text-zinc-900 dark:text-white">
                                {{ shopper_money_format($context?->total ?? 0, $currency) }}
                            </dd>
                        </div>
                    </dl>
                </x-card>
            </div>
        </div>
    </x-container>
</div>
