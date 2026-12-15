<?php

namespace App\Services\WhatsApp;

/**
 * The restaurant side of the platform, as the bot sees it.
 *
 * Same rule as the customer engine: the bot never owns order data. It reads the
 * live order, asks the platform to move it, and repeats what the platform says.
 * Kept behind an interface so the desk is testable without a network.
 */
interface StoreGateway
{
    /**
     * The restaurant this WhatsApp account belongs to, if any.
     *
     * A link that was redeemed from a signed-in account wins; a published store
     * phone number is the fallback so a store can receive its own orders before
     * anyone has linked a number.
     *
     * @return array{id:string,name:string,city:?string,phone_number:?string}|null
     */
    public function storeForWaId(string $waId): ?array;

    /** Kitchen that owns an order id (button payloads carry the order id). */
    public function restaurantIdForOrder(string $orderId): ?string;

    /** A store by id, same shape as storeForWaId(). */
    public function storeById(string $restaurantId): ?array;


    /**
     * Orders that still need the kitchen to do something, newest first.
     *
     * @return array<int, array<string,mixed>>
     */
    public function liveOrders(string $restaurantId): array;

    /** One order, whatever its status, or null when it is not this store's. */
    public function orderFor(string $restaurantId, string $orderId): ?array;

    /**
     * Move an order along the platform's own lifecycle.
     *
     * @return array{ok:bool,status?:string,error?:string,order?:array<string,mixed>,degraded?:bool}
     */
    public function advance(string $restaurantId, string $orderId, string $action, ?string $note = null): array;

    /**
     * Paid orders that no store number has been told about yet.
     *
     * @return array<int, array<string,mixed>>
     */
    public function pendingForNotification(int $limit): array;

    /**
     * Every WhatsApp number that should receive this store's orders.
     *
     * @return array<int, string>
     */
    public function storeNumbers(string $restaurantId, ?string $phoneNumber = null): array;

    /** Stamp the order so a minute-by-minute sweep cannot send it twice. */
    public function markNotified(string $orderId, array $waIds): void;

    /**
     * Stamp the order once the dispatch numbers have been told. Kept separate
     * from the store stamp: a kitchen that cannot be reached must not silence
     * the people who call the rider.
     *
     * @param  array<int, string>  $waIds
     */
    public function markDispatchNotified(string $orderId, array $waIds): void;
}
