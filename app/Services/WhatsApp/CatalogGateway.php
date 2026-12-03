<?php

namespace App\Services\WhatsApp;

/**
 * Everything the bot needs from the platform. Kept behind an interface so the
 * conversation engine can be tested without a network or a database.
 *
 * Identity is deliberately not "the phone number matches a user": numbers get
 * recycled, and a recycled number would hand someone else's wallet and order
 * history to a stranger. A WhatsApp account is only trusted once it has
 * redeemed a code issued to the signed-in app user.
 */
interface CatalogGateway
{
    /** @return array<int, array{id:string,name:string,city:?string}> */
    public function stores(): array;

    /** @return array<int, array{id:string,name:string,price:float,description:?string}> */
    public function menuItems(string $restaurantId): array;

    /** The platform user this WhatsApp account is linked to, if any. */
    public function linkedUser(string $waId): ?array;

    /** @return array{user_id:?string,address_id:?string}|null */
    public function customerFor(string $userId): ?array;

    /**
     * Redeem a 6-digit code the user generated in the app.
     *
     * @return array{ok:bool,remaining?:int,user?:array{user_id:string,address_id:?string}}
     */
    public function redeemCode(string $waId, string $code): array;

    /**
     * Price the cart before an order exists.
     *
     * @return array{subtotal:float,service_fee:float,platform_adjustment_total:float,delivery_fee:float,discount:float,total:float,distance_km?:float}|null
     */
    public function quote(string $userId, string $restaurantId, array $items, string $addressId): ?array;

    /** Create a Paystack checkout for a cart and return the authorisation URL. */
    public function createPaymentLink(string $userId, string $restaurantId, array $items, string $addressId): ?string;
}
