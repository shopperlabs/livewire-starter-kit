<?php

declare(strict_types=1);

namespace App\Exceptions;

final class ShippingAddressOutsideZoneException extends CheckoutException
{
    public function __construct()
    {
        parent::__construct(__('We do not deliver to this country from your region, please choose another address.'));
    }
}
