<?php

namespace App\Services\WhatsApp;

/**
 * Everything the bot needs from the platform. Kept behind an interface so the
 * conversation engine can be tested without a network or a database.
 */
interface CatalogGateway
{
    /** @return array<int, array{id:string,name:string,city:?string}> */
    public function stores(): array;

    /** @return array<int, array{id:string,name:string,price:float,description:?string}> */
    public function menuItems(string $restaurantId): array;

    /** @return array{user_id:?string,address_id:?string,wallet_balance:float}|null */
    public function customerFor(string $waId): ?array;

    /** Create a Paystack checkout for a cart and return the authorisation URL. */
    public function createPaymentLink(string $waId, string $restaurantId, array $items, string $addressId): ?string;
}
