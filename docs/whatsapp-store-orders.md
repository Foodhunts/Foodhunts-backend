# WhatsApp for restaurants — order feed and kitchen actions

The bot has a second audience. Customers order; kitchens work the order. This is the runbook.

## What it does

1. A paid order lands (any channel: app, card, wallet, WhatsApp).
2. The kitchen's WhatsApp number receives a card with the order number, the items,
   the total, the customer's name and phone, the delivery address and any note.
3. The kitchen acts **in the chat** — Accept → Preparing → Ready for pickup (or Reject with a
   reason). Each action writes the same `orders.status` + `order_tracking` row the dashboard writes,
   so the customer's app, dispatch and support all see it with no new plumbing.
4. Every write is optimistic (`status=eq.<current>`) so a customer cancelling at the same moment is
   never overwritten by a late store tap.

## Where a store's number comes from

Two sources, in this order:

| Source | How it is established | Trust level |
|---|---|---|
| `whatsapp_links` where `user_id = restaurants.owner_id` | The owner redeemed a 6-digit code issued to their signed-in account | verified |
| `restaurants.phone_number` | The number published on the store's own listing | bootstrap |

Both are used when both exist. A store with neither is **skipped, not failed**: the order is left
unstamped for three hours, so if the store links a number within that window the next sweep still
delivers the waiting order.

> Numbers are not identity — a recycled number must never inherit a restaurant. The verified path is
> the code redemption; the phone fallback only sends that store's *own* orders to that store's *own*
> published number, and never grants any other access.

## Env (Laravel Cloud, per environment)

```
WHATSAPP_NOTIFY_STORES=true            # set false to stop the whole feed
WHATSAPP_STORE_ORDER_LOOKBACK=180      # minutes; how far back the sweep looks
WHATSAPP_STORE_ORDER_BATCH=20          # orders per pass
WHATSAPP_STORE_READY_STATUSES=ready_for_pickup,ready
WHATSAPP_STORE_HOOK_SECRET=<random>    # enables POST /api/whatsapp/store-orders
```

`WHATSAPP_STORE_HOOK_SECRET` unset is **deny**, not "skip the check".

## Delivery paths

- **Scheduled sweep — always on.** `whatsapp:notify-stores` runs every minute
  (`routes/console.php`). Idempotency lives on the order: `metadata.whatsapp_store.sent_at`.
- **Instant hook — optional.** Supabase → Database → Webhooks → table `orders`, event `INSERT`,
  type HTTP request:
  - URL `https://<host>/api/whatsapp/store-orders`
  - header `x-store-hook-secret: <WHATSAPP_STORE_HOOK_SECRET>`

  The body is ignored except for an optional order id, so sending the whole row is fine. The endpoint
  queues the send and answers 202.
- **Manual:** `php artisan whatsapp:notify-stores --order=<uuid>` answers "did this store get it?"

## Order statuses — and the one that does not exist

The live Supabase enum is `pending, confirmed, rejected, preparing, out_for_delivery, delivered,
cancelled`. There is no `ready` state.

| Chat action | Written status | Note |
|---|---|---|
| Accept | `confirmed` | same as the dashboard's "Accept Order" |
| Preparing | `preparing` | |
| Ready for pickup | first value in `WHATSAPP_STORE_READY_STATUSES` the API accepts | if the enum rejects every candidate, the desk writes an `order_tracking` row with note **"Ready for pickup"** and leaves the status alone — and says so |
| Reject (+ reason) | `rejected` | the reason goes on the timeline; no money moves |

If the platform gains a real ready state: `ALTER TYPE order_status ADD VALUE IF NOT EXISTS
'ready_for_pickup';` then set `WHATSAPP_STORE_READY_STATUSES=ready_for_pickup` — the bot picks it up
with no deploy.

Nothing auto-dispatches a rider on READY. That matches the dashboard today (a store assigns delivery
or a rider accepts from dzpatch); the bot does not call `dzpatch-redispatch`, because that would bill
a dispatch the store did not ask for.

## Chat commands

```
ORDERS                  live orders
ACCEPT <n|ref>          accept a new order
PREPARING <n|ref>       start cooking
READY <n|ref>           packed, ready for pickup
REJECT <n|ref>          then send a short reason (CANCEL keeps the order)
DETAILS <n|ref>         customer, address, items
MENU                    hand the number back to the customer flow
```

Buttons on each card do the same thing (`ord:<order-id>:accept|reject|details|preparing|ready`). The
button id, not the label, is what the webhook acts on — labels are display copy.

A restaurant owner can still order their own food: `MENU` switches the same number to the customer
engine, and an active cart is never hijacked by the partner desk.

## Proving it

```bash
php artisan whatsapp:notify-stores              # sent / skipped / failed
curl -s -o /dev/null -w "%{http_code}\n" -X POST https://<host>/api/whatsapp/store-orders \
  -H "x-store-hook-secret: <secret>" -d '{}'    # 202 (403 = secret missing or wrong)
```

Log lines to grep: `whatsapp.store_notified`, `whatsapp.store_notify_no_number`,
`whatsapp.store_notify_send_failed`, `whatsapp.store_status_stale`.

`whatsapp.store_notify_no_number` is the one to watch after go-live — it means a live order reached a
kitchen that has no WhatsApp number on file.

## Limits

- **The 24-hour window is the real gate on day one.** Outside 24 hours of the store's last message,
  Meta refuses a business-initiated free-form message (`131047`); the fix is an approved **utility
  template**, not code. Practically: a store opens the window by messaging the bot (redeeming a link
  code does exactly that) and keeps it warm by acting on orders. A store that goes quiet for a day
  stops receiving cards — the log line is `whatsapp.store_cold_number`. Submitting a utility template
  (`new_order_alert`, body params: order ref, total, item summary) is the next account-side task.
- Test number (`+1 555-…`) can only reach the allow-list, so on the sandbox only allow-listed kitchen
  numbers receive cards.
