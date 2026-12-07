# WhatsApp ordering bot — what can go wrong

Written after the 6–7 Dec incidents. Each row is a real failure path in this
codebase, not a generic risk list. "Guard" is the smallest change that would
stop it, not a platform.

Severity: **P0** money or silent data loss · **P1** customer cannot complete an
order · **P2** confusing but recoverable · **P3** cosmetic.

---

## 1. Transport / Meta

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 1.1 | **System user has no WhatsApp asset** | Bot receives, never replies. `#10 Viewer cannot access the provided Paid Message Account` | Token is fine; the asset was never granted (a *linked messaging account*, not a "WhatsApp account") | Happened 7 Dec. Fixed in Business Settings. Add a weekly token probe that asserts a send to a canary number |
| 1.2 | **Test number recipient whitelist** | `#131030 Recipient phone number not in allowed list` | `+1 555-144-2737` is Meta's test number; only 5 verified recipients | **Current cap.** Real number + verification is the only fix |
| 1.3 | Permanent token revoked/rotated in Meta | Everything 401s at once | Laravel env holds the old token | Keep the probe in 1.1; alert on first 401 |
| 1.4 | **Duplicate webhook delivery** | Same "hello" answered twice, or an order created twice | Meta retries when it doesn't get a fast 200; no dedupe on `wa_message_id` | Store `wa_message_id` and ignore a repeat before queueing the job |
| 1.5 | 24-hour session window closes mid-order | Free-form replies rejected; only templates deliver | Meta business rule | Detect the 131047 error and send a template re-open message |
| 1.6 | Messaging tier / quality limit reached | Sends fail silently at scale | Tier starts low; quality drops with blocks | Watch `quality_rating`; alert below GREEN |
| 1.7 | Webhook signature check misconfigured | Every inbound rejected with 401 | `WHATSAPP_APP_SECRET` mismatch with Meta | Already signed (`WebhookSignature`); assert in a health check |

## 2. Queue and idempotency

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 2.1 | **Job retried after partial send** | Customer gets the same 3 messages again | Job sends, then throws before saving the session; `tries = 3` | Save the session before sending, and key sends by message id |
| 2.2 | Queue worker down | Nothing replies; Meta marks the number unhealthy | Laravel Cloud worker stopped or backlog | Health endpoint that reports queue depth |
| 2.3 | Webhook slow | Meta retries, doubling work | Catalogue query inside the request | Already queued (`ProcessWhatsAppMessage`) — keep it that way |

## 3. Session state

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 3.1 | Session lost / "reset" | Cart gone mid-order | Row evicted, or `reset`/`start` typed | Confirm before clearing a non-empty cart |
| 3.2 | **Stale `store_options` or `menu_options`** | Customer picks "2" but gets an item that is no longer sold, or at the old price | Options cached in the session; menu edited since | Re-resolve by id at add-to-cart, and re-price at quote (quote already server-side) |
| 3.3 | Store closes mid-session | Item added, then quote fails or store rejects | No availability re-check | Check `is_open` before review |
| 3.4 | Link code brute force | Someone links a stranger's account | 6 digits, 5 attempts, 10 min expiry | Already limited; log and alert on repeated failures per wa_id |

## 4. Money and pricing

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 4.1 | **Price drift between review and payment** | Customer is charged more than the message said | Vendor edits a price after the quote | Pass the quote id to payment; refuse if it changed |
| 4.2 | **Two payment links for one order** | Customer pays twice | "yes" (or CARD) sent twice creates two Paystack transactions | One open transaction per session; reuse or void the previous |
| 4.3 | Paid, but the bot never hears back | Money taken, order stuck `pending`, customer panics | Customer pays on Paystack and closes WhatsApp; no webhook to the bot | Paystack webhook → order state → proactive WhatsApp message |
| 4.4 | 6.5% adjustment shown as a line | Customer's arithmetic doesn't add up; support tickets | It is already inside item prices | **Fixed 7 Dec** — hidden from the customer, still computed |
| 4.5 | Rounding | Fee lines sum to a kobo more than the total | Float maths in PHP | Use integer kobo end-to-end; assert sum == total in a test |
| 4.6 | Discount + promo stacking | Total below vendor cost | Promo applied after adjustment | Already server-side; add a floor check |

## 5. Location

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 5.1 | Pin outside the 15 km zone | "313 km from the kitchen" — correct but feels like a bug | Distance validation working | Say which kitchen and offer the nearest city |
| 5.2 | Reverse geocode fails | Pin accepted, address text empty | Nominatim timeout/rate limit | Fall back to "Shared location" + coordinates; never block the order |
| 5.3 | Customer denies location permission | Location request does nothing | Native permission refused | Offer "type your address" as an alternative path |
| 5.4 | **Order for someone else uses the buyer's address** | Food sent to the wrong person | Recipient name/phone are collected, but `create_order_checkout` only takes `delivery_address_id` | **Open gap** — needs recipient fields on the order or a recipient address record |
| 5.5 | Pin saved as an address for the wrong user | Recipient's address lands on the buyer's profile | The location function writes under the linked user | Create with a `recipient` flag, or archive it after the order |

## 6. Payment plumbing

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 6.1 | **Bot token mismatch** | Every card order says "I could not open a payment link" | `x-bot-token` ≠ `WHATSAPP_APP_SECRET` on the function side | Compare on deploy; covered by the probe above |
| 6.2 | **Payload schema drift** | Same generic error | Laravel sent `items`; the function's zod wanted `cart` | Happened 6 Dec; contract test between the two repos |
| 6.3 | Missing email | No link for accounts without an email | `init-payment` requires it | Fall back to `<wa_id>@whatsapp.foodhunt.cc` |
| 6.4 | Link reused / expired | "Payment failed" on a valid link | Paystack authorisation URLs are single-use-ish | Always mint fresh; never resend an old URL |
| 6.5 | `init-payment` timeout | Generic error after 20 s | Cold start or Paystack latency | Retry once, then offer wallet |

## 7. Wallet

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 7.1 | **Balance race** | Two concurrent orders both pass the balance check | Check and debit are separate calls | Already atomic in `create_order_checkout`; keep it that way and never pre-check as authority |
| 7.2 | Thin balance | "does not cover this order" then silence | No fallback offered clearly | Already offers CARD; assert in a test |
| 7.3 | Debit succeeds, order insert fails | Money gone, no order | Partial failure inside the RPC | Must be one transaction; verify with a fault-injection test |

## 8. Orders, dispatch, refunds

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 8.1 | **No riders online** | Order confirmed, never moves | Partner supply | Check availability *before* taking payment, or warn at review |
| 8.2 | **Paid, then Dzpatch cancels** | Customer out of pocket (₦1,500 case, 1 Dec, still unrefunded) | Cancellation has no refund path | Auto-refund on partner cancel; alert if unmatched after 30 min |
| 8.3 | Store never accepts | Order sits `confirmed` until timeout | No store-side SLA | Auto-cancel + refund at the deadline |
| 8.4 | Store marks delivered without rider | Order closed, food not delivered | Guard exists for the store app | Keep the guard; audit handovers |

## 9. Support / handoff

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 9.1 | **Handoff with nobody watching** | "A person will reply shortly" — and nobody does | `human_handoff` is a session flag; nothing notifies an agent | Push to the admin WhatsApp inbox + a queue with an SLA timer |
| 9.2 | Agent replies outside the 24 h window | Agent's message fails | Session expired | Send a template to re-open |
| 9.3 | Two agents answer | Duplicate/contradicting replies | No assignment | `assigned_agent` exists in the migration — enforce it |

## 10. Abuse and privacy

| # | Scenario | Symptom | Root cause | Guard |
|---|---|---|---|---|
| 10.1 | Per-number flood | Cost, or a ban | No per-`wa_id` rate limit on the bot | Add a token bucket per wa_id (the `rate_limits` table already exists) |
| 10.2 | PII in logs | Phone numbers and addresses in Laravel logs | `Log::info` with context | Redact `wa_id`/phone to last 4 digits |
| 10.3 | Prompt-style injection in item names | Weird replies | Vendor-controlled names | Escape/sanitise catalogue text before composing messages |
| 10.4 | Screenshot sharing of payment links | Link forwarded and paid by someone else | Links are bearer URLs | Acceptable; note it in the T&Cs |

---

## The five I would fix next, in order

1. **8.2 refund on partner cancellation** — real money already lost, and it will recur.
2. **6.1/1.1 send probe** — a canary message per hour would have caught today's outage in minutes instead of a screenshot.
3. **5.4 recipient address** — the new "order for someone else" flow collects data the order cannot yet carry.
4. **9.1 handoff alerting** — the bot now promises a human; nothing tells one.
5. **4.2 one open payment link per session** — the cheapest way to cause a double charge.
