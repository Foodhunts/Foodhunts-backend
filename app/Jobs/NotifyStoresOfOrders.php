<?php

namespace App\Jobs;

use App\Services\WhatsApp\StoreOrderNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The instant path: a Supabase row webhook (or an operator curl) asks for one
 * order to be announced, and the send happens off the request so the caller is
 * not held open by Graph API latency.
 */
class NotifyStoresOfOrders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(
        public readonly ?string $orderId = null,
        public readonly int $limit = 20,
    ) {}

    public function handle(StoreOrderNotifier $notifier): void
    {
        $notifier->run($this->limit, $this->orderId);
    }
}
