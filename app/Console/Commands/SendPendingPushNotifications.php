<?php

namespace App\Console\Commands;

use App\Models\NotificationOutbox;
use App\Services\ExpoPushSender;
use Illuminate\Console\Command;

class SendPendingPushNotifications extends Command
{
    protected $signature = 'push:send-pending {--limit=200}';

    protected $description = 'Drain the notification_outbox and send pending pushes via Expo';

    public function handle(ExpoPushSender $sender): int
    {
        $limit = (int) $this->option('limit');
        $claimLeaseCutoff = now()->subMinutes(5);

        // Pending rows that are due, plus rows left in 'sending' by a crashed
        // worker whose 5-minute claim lease has expired (reclaimed safely below).
        $rows = NotificationOutbox::query()
            ->where(function ($query) use ($claimLeaseCutoff): void {
                $query->where(function ($pending): void {
                    $pending->where('status', NotificationOutbox::STATUS_PENDING)
                        ->where('available_at', '<=', now());
                })->orWhere(function ($stale) use ($claimLeaseCutoff): void {
                    $stale->where('status', NotificationOutbox::STATUS_SENDING)
                        ->whereNotNull('locked_at')
                        ->where('locked_at', '<', $claimLeaseCutoff);
                });
            })
            ->orderBy('created_at')
            ->limit($limit)
            ->get();

        $sent = 0;
        $failed = 0;

        foreach ($rows as $row) {
            // Atomic single-winner claim: only one worker flips pending → sending
            // (or reclaims a specific stale sending row with the exact locked_at).
            $claim = NotificationOutbox::query()->whereKey($row->id);

            if ($row->status === NotificationOutbox::STATUS_SENDING) {
                $claim->where('status', NotificationOutbox::STATUS_SENDING)
                    ->where('locked_at', $row->locked_at);
            } else {
                $claim->where('status', NotificationOutbox::STATUS_PENDING)
                    ->where('available_at', '<=', now());
            }

            $claimed = $claim->update([
                'status' => NotificationOutbox::STATUS_SENDING,
                'locked_at' => now(),
            ]);

            if ($claimed !== 1) {
                continue;
            }

            $result = $this->deliver($sender, $row);

            if ($result['ok']) {
                NotificationOutbox::query()->whereKey($row->id)->update([
                    'status' => NotificationOutbox::STATUS_SENT,
                    'sent_at' => now(),
                    'error' => null,
                    'locked_at' => null,
                ]);
                $sent++;
            } else {
                $failed++;
                $attempts = ($row->attempts ?? 0) + 1;
                $exceeded = $attempts >= NotificationOutbox::MAX_ATTEMPTS;

                NotificationOutbox::query()->whereKey($row->id)->update([
                    'status' => $exceeded ? NotificationOutbox::STATUS_DEAD : NotificationOutbox::STATUS_PENDING,
                    'attempts' => $attempts,
                    'available_at' => $exceeded ? null : now()->addSeconds(min(60 * (2 ** $attempts), 1800)),
                    'locked_at' => null,
                    'error' => $result['error'] ?? 'Push failed',
                ]);
            }
        }

        $this->info("Push outbox drain complete: {$sent} sent, {$failed} failed (of {$rows->count()} claimed).");

        return 0;
    }

    private function deliver(ExpoPushSender $sender, NotificationOutbox $row): array
    {
        if (! $row->user_id) {
            return ['ok' => true, 'sent' => 0, 'failed' => 0, 'skipped' => true, 'error' => null];
        }

        return $sender->sendToUser($row->user_id, [
            'title' => $row->title,
            'body' => $row->body,
            'data' => $row->data ?? [],
        ]);
    }
}
