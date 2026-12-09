<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\StoreOrderNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The safety net behind the order feed: every minute, tell each kitchen about
 * the paid orders it has not been told about yet.
 *
 * It is also the manual lever — `php artisan whatsapp:notify-stores` on a host
 * with no scheduler answers "did any store get this order?" without waiting.
 */
class NotifyStores extends Command
{
    protected $signature = 'whatsapp:notify-stores
        {--limit=20 : Maximum orders to look at in one pass}
        {--order= : Only this order id}';

    protected $description = 'Send new paid orders to their restaurant over WhatsApp';

    public function handle(StoreOrderNotifier $notifier): int
    {
        $stats = $notifier->run((int) $this->option('limit'), $this->option('order'));

        $this->info(sprintf(
            'Store notifications — sent: %d, skipped: %d, failed: %d',
            $stats['sent'],
            $stats['skipped'],
            $stats['failed'],
        ));

        Log::info('whatsapp.notify_stores_run', $stats);

        return self::SUCCESS;
    }
}
