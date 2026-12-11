# Backroom — MVP Specification

Backroom is a second-hand clothing shop with a coffee bar up front and the stock stored densely in a back-room archive. Customers browse the whole archive on in-store tablets and ask staff to bring items to a fitting room. Walk-in sellers can sell their old clothes to the shop for cash or store credit.

This document defines what the MVP (Assignment 2) must do, and, in "Assignment 3: repairs by Orderly Atelier", what was added for the integration with Orderly Atelier. It is based on the user stories and mockups from Assignment 1. Anything not listed here is out of scope.

## Users

| Role | Device | Login |
|---|---|---|
| Customer | Tablet at the coffee bar | No |
| Staff | Staff screen (laptop/tablet behind the counter) | Yes |
| Manager | Dashboard (laptop) | Yes, same staff login in the MVP |
| Seller | No screen: staff enter the buy-in for them | No |

## Item lifecycle

Every item has exactly one status. All screens read the same status from the database.

```
in_archive ──(customer requests it)──> requested ──(staff bring it)──> in_fitting_room
     ^                                                                    │
     └──────────────(not bought: back to archive)────────────────────────┤
                                                                          └──(bought)──> sold
```

- Only `in_archive` items are visible on the tablet.
- `sold` is final: a sold item never appears on the tablet again.

A try-on request has its own status: `new` → `fetching` → `ready` → `closed`.

## Core user stories (Must have)

### M1 — Browse and filter the archive
*As a customer, I want to filter the archive by size, category, colour and price, so I only see items I can wear.*
- Filters can be combined.
- Only items with status `in_archive` are shown.
- Results update without reloading the page.
- Each card shows photo, title, size and price.
- Empty result shows a friendly "nothing found" message.
- Item detail (`/item.php?id=`): the photo and title of a card open it. It shows a large photo, title, category, size, colour, condition and price, never the shelf code. It has the same "Try this on" toggle as the cards (same try-on list and 5-item limit) and a "Back to the archive" link that keeps the customer's filters. An item that is no longer `in_archive` (or doesn't exist) shows a friendly "This item has just been taken" message with a link back, never an error.

### M2 — Request a try-on
*As a customer, I want to send items to a fitting room, so I can try them on without searching the shop.*
- The customer adds 1 to 5 items to a try-on list and picks a fitting room (1–3).
- Sending the request sets every item to `requested`, so it disappears from other tablets at once.
- If an item was taken by someone else in the meantime, the customer sees which one and the rest of the request still goes through.
- The tablet is shared: an unsent try-on list is cleared after 10 minutes without interaction, so the next customer doesn't find someone else's list.

### M3 — Follow the request status
*As a customer, I want to see the status of my request, so I know when to go to the fitting room.*
- Shows `new` → `fetching` → `ready` and the fitting-room number.
- Updates automatically (polling every few seconds), no manual refresh.
- A clear "Back to the archive" button. The page returns to the archive by itself 60 seconds after the request is `ready` or `closed`, so the tablet is free for the next customer.

### M4 — Fetch queue
*As staff, I want a fetch queue with shelf locations, so I can bring items to the fitting room quickly.*
- Open requests are listed oldest first.
- Each request shows its items with shelf code, and the fitting room.
- One tap moves a request to the next status. When a request becomes `ready`, its items become `in_fitting_room`.

### M5 — Buy-in from a walk-in seller
*As staff, I want to register clothes bought from a walk-in seller, so they are in the archive the same day.*
- One buy-in can contain several items.
- Required per item: photo, title, category, size, colour (from the fixed list in Business rules), condition, purchase price (what the shop pays), sale price.
- Payout type: cash or store credit. Store credit = cash amount × 1.2, calculated by the system.
- A shelf code is suggested (next free spot) and can be changed.
- New items get status `in_archive`.
- Invalid input (missing field, negative price, sale price lower than purchase price, file not an image) shows a clear error and keeps what was typed.

### M6 — Mark items sold or back in the archive
*As staff, I want to mark an item as sold or back in the archive, so stock is always correct.*
- Items in a fitting room each have two buttons: "Sold" and "Back to archive".
- "Sold" creates a sale record with date and price and sets status `sold`.
- "Back to archive" sets status `in_archive` again, visible on the tablet straight away.
- When all items of a request are handled, the request is `closed`.

### M7 — Manager dashboard
*As a manager, I want to see stock, sales, margin and try-on conversion, so I can decide what to buy and mark down.*
- Numbers for today and this week: items in archive, items sold, revenue, gross margin, try-on → purchase conversion.
- Item funnel: requested → tried → bought, showing where every requested item is now (on its way, in a fitting room, bought, returned), so the numbers add up.
- Slow movers: items `in_archive` for more than 60 days, counted from the buy-in date.
- Store credit given out this week.

### Staff login
- Staff and manager screens require a login (email + password) at `/staff/login.php`. One role in the MVP: every staff member can also see the dashboard.
- The customer tablet requires no login (archive, request status, item photos and their endpoints stay public).
- An unknown email and a wrong password get the same message: "Email or password is incorrect."
- After 5 failed attempts for an email, every login for that email waits 1 minute (also with the right password).
- Without a login, a staff or manager page goes to the login page and, after logging in, back to that page (only local staff and manager paths). Endpoints answer 401.
- The staff header shows who is logged in and a "Log out" button. Buy-ins record the logged-in staff member.
- A session ends automatically after 8 hours without activity.

## Business rules

| Rule | Value |
|---|---|
| Store-credit bonus | × 1.2 of the cash amount |
| Max items per try-on request | 5 |
| Unsent try-on list | Cleared after 10 minutes without interaction |
| Login guessing limit | 5 failed attempts per email, then wait 1 minute |
| Staff session | Ends after 8 hours without activity |
| Request status page | Back to the archive 60 seconds after `ready` or `closed` |
| Items per buy-in | 1 to 10 |
| Item photo | JPEG, PNG or WebP, up to 8 MB. On save it is resized to at most 1200px wide, stored as a JPEG (about 80% quality) in the database |
| Fitting rooms | 3 |
| Slow mover | `in_archive` for more than 60 days, counted from the buy-in date (the clock does not restart when an item returns from a fitting room). Days are calendar days in Porto: 61 days or more |
| Colours | black, white, grey, navy, blue, green, red, pink, beige, brown |
| Gross margin | (sum of sale prices − sum of purchase prices) / sum of sale prices, over the items sold in the period: "of every euro taken in, how much is profit" |
| Item funnel | The items requested in the period, each counted once by where it is now: on their way (requested, not yet in a fitting room), in a fitting room (not decided yet), bought, returned. Tried = in a fitting room + bought + returned |
| Conversion (buy rate) | Of the items requested in the period: bought / decided (bought or returned). Items on their way or still undecided in a fitting room are left out |
| Shop time | Porto (Europe/Lisbon), also on servers that run in UTC |
| Today | 00:00 to now, Porto time |
| This week | Monday 00:00 to now, Porto time |

## Screens

| Screen | URL | Role |
|---|---|---|
| Archive (browse + filters + try-on list) | `/` | Customer |
| Item detail | `/item.php?id=` | Customer |
| Request status | `/request.php?id=` | Customer |
| Login | `/staff/login.php` | Staff |
| Fetch queue + fitting rooms | `/staff/` | Staff |
| Buy-in | `/staff/intake.php` | Staff |
| Dashboard | `/manager/` | Manager |

## Assignment 3: repairs by Orderly Atelier

Added on 2026-12-08, approved by Louisa. Backroom sends items to Orderly Atelier, a clothing repair workshop in Porto, through its REST API. The contract is `contract/openapi.json` (version 1.1.0, the same file and `.sha256` as in Orderly Atelier's repository; never change one side alone). Where this section and the contract differ, the contract wins.

### Item lifecycle (addition)

```
in_archive ──────(send to atelier)──> in_repair ──(received back, or cancelled by the atelier)──> in_archive
in_fitting_room ──(send to atelier)──> in_repair
```

- `in_repair` items are not on the tablet and not among the slow movers (both show only `in_archive`).
- An item keeps its shelf code while it is in repair.
- An item sent from a fitting room counts as **returned** for its try-on request (the request closes when every item is handled, as in M6) and in the funnel.

### R1 — API for the atelier
*As the atelier's system, I want to read an item's details, so the tailor sees what the piece is.*
- `GET /api/v1/health` without a key: `{"status": "ok"}`; it also wakes the database.
- `GET /api/v1/items/{item_id}` with the atelier's key (`Authorization: Bearer`): item_id, title, category, size, colour, condition, status and an absolute photo URL, for any status. Never a price or a shelf code.
- Unknown item: 404. No or wrong key: 401. Every error is Problem Details (`application/problem+json`, the types of the contract). Every answer carries `X-Request-ID`. No CORS headers, no redirects.
- Only the hash (SHA-256) of the atelier's key is stored, in an environment variable; two keys may be active at the same time (to replace one without downtime).

### R2 — Repair orders in the database
*As staff, I want every repair to be recorded, so I always know which items are at the atelier.*
- `items.status` gains `in_repair`.
- A table `repair_orders` records each trip to the atelier: item, the atelier's order number, a copy of the atelier's status, defect note, who sent it and when, last sync, repair cost and when the item came back. An item can be repaired more than once, but has at most one open repair order.
- Each status change is one function, in a transaction, that checks the current status first.

### R3 — Send to atelier
*As staff, I want to send an item to the atelier with what is wrong, so it can be repaired.*
- A "Send to atelier" link on an item in the archive (the item page, for logged-in staff), in a fitting room and among the slow movers.
- Form: 0-3 tasks from the atelier's price list and/or a description of the defect (at least one). It shows the estimate (sum of the tasks, excl. VAT) and the new margin; with only a description: "Assessment + quote to follow".
- A sleeping atelier is woken first: "The atelier is waking up (up to a minute)", trying every 5 s, up to 90 s.
- Backroom asks the atelier for the repair order first; only then, in one transaction, the item becomes `in_repair` and the repair order is stored. If the atelier can't be reached: a clear message, the item stays where it was, nothing is half saved.
- Sending the same item again (double click, retry) gives the same repair order, never a second one.

### R4 — Atelier tab
*As staff, I want to see where every item at the atelier is, so I can tell customers and plan.*
- A tab "Atelier" lists the open repair orders, refreshed every 15 s while it is open, with "Last updated …".

| Atelier status | Label | What staff can do |
|---|---|---|
| new, assigned | Waiting at the atelier | – |
| in_progress | Being repaired | answer approvals (R5) |
| ready_for_review | Repaired, invoice pending | – |
| invoiced | Ready to collect · repair cost €… | Receive from atelier (R6) |
| cancelled | Cancelled by the atelier | Back to archive |

- A status is never shown by colour alone.

### R5 — Decide on extra work
*As staff, I want to approve or decline extra work with its effect on the margin, so repairs stay worth it.*
- Each open approval of the atelier is a card, e.g. "Replace lining €15.00 → margin from 61% to 44%", with Approve and Decline. Every logged-in staff member may answer (one role, as in the MVP).
- Margin = (sale price − purchase price − repair costs) / sale price; the card shows it without and with the extra work.
- The answer goes to the atelier at once. The same answer twice changes nothing; an approval already answered or withdrawn shows a clear message.

### R6 — Receive from atelier
*As staff, I want to take a repaired item back, so it is for sale again.*
- Only for an invoiced order: staff see the shelf code; Backroom confirms the collection to the atelier, then the item becomes `in_archive` and the repair cost (the invoice total excl. VAT) is stored once.
- An order cancelled by the atelier: "Back to archive"; if the atelier charged work done, that invoice is the repair cost.

### R7 — Check with atelier
*As staff, I want to compare our items in repair with the atelier's orders, so nothing gets lost.*
- "Check with atelier" compares the items `in_repair` with the atelier's repair orders and shows every difference: an item in repair without an open order at the atelier, an order the atelier cancelled, an order invoiced but not received yet.

### R8 — Margin with repair cost, and the label
*As a manager, I want the margin to include repair costs, so I see whether repairs pay off.*
- Gross margin: the cost of an item sold = purchase price + its repair costs (excl. VAT, which a business recovers).
- New figure on the dashboard: "Repaired items sold".
- On the tablet (card and item page) an item that came back repaired shows "Repaired by our atelier".

### Business rules (Assignment 3)

| Rule | Value |
|---|---|
| Tasks per repair order | 0 to 3, and/or a defect description (at least one) |
| Defect description | up to 500 characters |
| Item title and category | at most 200 and 60 characters (the contract's limits); buy-in refuses longer ones |
| Atelier price list | cached for 10 minutes; the price on the order is binding |
| Atelier tab refresh | every 15 seconds while the tab is open |
| Waiting for a sleeping atelier | every 5 s, up to 90 s |
| Calls to the atelier | connect at most 2 s, answer at most 3 s; at most 2 retries (only after a time-out, 503 or 429, only for calls that are safe to repeat); after 3 failures in a row no call for 30 s ("Atelier unreachable"), then one trial call |
| Repair cost | the atelier's invoice total excl. VAT, copied once when the item is received |
| Cost of an item sold | purchase price + all its repair costs |
| Keys | environment variables only (`ATELIER_KEY`, `ORDERLY_API_KEY_HASH`); never in code, logs, the browser or chat |

### Screens (Assignment 3)

| Screen | URL | Role |
|---|---|---|
| Send to atelier | `/staff/atelier_send.php?item=` | Staff |
| Atelier tab | `/staff/atelier.php` | Staff |
| API for the atelier | `/api/v1/health`, `/api/v1/items/{id}` | The atelier's system (key) |

## Out of scope for the MVP
- Browsing or reserving from home, customer accounts, online payment.
- Consignment and seller accounts or payouts over time.
- Separate manager role and permissions.
- Printable shelf labels, sound alerts, suggested markdown prices.
- Coffee-bar sales.

## Definition of done (per user story)
1. All acceptance criteria above work on the real database.
2. Automated tests for the logic pass.
3. Checked by hand on desktop and on a phone-sized screen.
4. Committed to GitHub with a clear message.
