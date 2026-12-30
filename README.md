# zenX Shipping Labels

Support: https://www.zen-cart.com/threads/207562
Download: Zen Cart Plugins Library (zenX Shipping Labels, latest release)

Buy and print ShipStation API v2 parcel labels and book LTL freight
from the Zen Cart admin order-edit page — no need to open ShipStation.

- Package type picker including USPS Flat Rate Envelope / Legal /
  Padded Envelope and Small / Medium / Large Flat Rate Box (fixed
  Priority Mail price up to 70 lb); Flat Rate variants also appear
  as separate, labelled rates and are bought with that package type
- Package count, weight and dimensions (prefilled from the order when
  package/product dimension data exists; editable either way)
- Live rate quote, pick a service, confirm the exact cost, then buy
- 4x6 PDF label opens for preview/printing (label printer, 4x6, Actual size 100%); stored for preview/reprint
- Tracking number, carrier, service and cost saved on the order panel
- On Shipped/Completed/Delivered orders the label/freight creator (and Add Funds) is hidden — tracking, reprint, void/BOL only. A Superuser (profile 1) can override with **Create another label**.
- Optional mark-as-shipped (status auto-detected, or set your own ID)
  with tracking in order history
- Void labels, audit log, admin-profile permissions (Superuser can
  never be locked out), idempotency guard against double-buying
- ShipStation Balance shown in the panel, low-balance warning below the
  selected label cost, Add Funds button (confirm amount, $10–$500)
- PO Box addresses: UPS rates hidden with a warning (UPS does not
  deliver to PO Boxes); FedEx/USPS preselected
- Demo mode: mock rates and a demo PDF, never calls ShipStation

## Requirements

- Zen Cart 2.0.0 through 2.2.3, encapsulated plugin, no core edits
- A ShipStation account with carriers connected and a **v2 API key**.
  Enter the key in **Tools > zenX Shipping Labels**, or, if zenX Shipping
  is installed, its key is used automatically. No other plugin is
  required; it works standalone on a stock store.
- Optional product dimension columns (`products_length/width/height`)
  and saved order-package data are used only when present.

## Install

1. Copy the `ZenxPrintLabels` folder from the zip into `zc_plugins/`
   (so the files sit at `zc_plugins/ZenxPrintLabels/v1.0.18/…`).
2. Admin > Modules > Plugin Manager > install **zenX Shipping Labels**.
3. Tools > zenX Shipping Labels: enter your ShipStation v2 API key and
   ship-from address, check allowed admin profiles.
4. Optional: turn on Demo mode first to see the flow with mock rates.
5. Optional: Tools > Layout Boxes Controller > enable `track_orders.php`
   for the Track Orders sidebox (added off by default; an existing Ty
   Package Tracker layout setting is reused).

## Use

Customers > Orders > Edit: in the **zenX Shipping Labels** panel,
pick the **Package type** (My box / package, or a USPS Flat Rate
   envelope/box such as Flat Rate Padded Envelope — fixed Priority
   Mail price up to 70 lb in the actual USPS packaging), check
   packages/weight/dimensions, **Get Rates**, pick a service
   (Flat Rate variants are listed with their package name),
confirm the exact cost, tick “Yes, buy this label”, then
**Buy & Print Label**. Tracking is saved; **Preview label**/**Reprint**/**Void** anytime.

## Freight (LTL) booking

The same order panel books pallet freight through the freight provider
connected in ShipStation (Worldwide Express/Unishippers):

1. Freight Step 1: **Ship from (BOL pickup)** — defaults to the
   vendor origin for the order's products from zenX Shipping vendor
   origins (store when none applies); rates and the BOL use the
   chosen pickup address. Then pallets, total weight, pallet L/W/H, pieces/cartons,
   freight class, NMFC (optional), description, delivery type
   (Residential, Commercial no dock/dock, Construction, Terminal
   pickup) and accessorials (liftgate, inside, appointment, notify,
   hold at terminal, residential/construction, pickup options).
   Class/NMFC prefill from product freight fields when present.
2. **Get Freight Rates** — carrier offers with total cost and transit.
3. Freight Step 2: pick a carrier, set pickup date and ready/close
   times, confirm the exact cost, tick "Yes, book this freight".
4. **Book Freight** — booking dispatches the carrier and charges the
   freight account. The BOL PDF opens for printing; BOL number, PRO
   number (often assigned after pickup — use **Refresh PRO**), pickup
   confirmation, cost and status are saved on the panel.
   **Print BOL** reprints documents; **Cancel Freight** cancels with
   the carrier (usually impossible after pickup).

Freight cannot deliver to a PO Box (use Terminal pickup or a street
address). Settings (Tools > zenX Shipping Labels): enable/disable freight,
Freight Provider Account ID (blank = auto-discover), default class,
pickup ready/close times. Demo mode mocks freight quotes/bookings/BOL
with no API call and no real booking. A quote is not a locked rate;
offers expire server-side, so book promptly or re-quote.

## ShipStation tracking (replaces Ty Package Tracker)

Buying a label saves tracking on the order (order-history `track_id`
slot, same format Ty Package Tracker used), shows it in the customer's
**My Account** order page and the Track Orders sidebox with a carrier
link and live status, and emails the customer the tracking link.
Status is kept current from ShipStation
(`GET /v2/labels/{label_id}/track`) by:

- **Poll** — cron URL in Tools > zenX Shipping Labels (run every 1–3 hours),
  Refresh buttons in the order panel / Tools page, and auto-refresh of
  stale tracking when an admin opens the order.
- **Webhook** — register the `track_event_v2` (+ freight) webhook from
  Tools > zenX Shipping Labels. Deliveries need the secret endpoint token
  and RSA-SHA256 signature verification; status is always re-fetched
  from the API, never trusted from the payload. If Cloudflare/a
  firewall blocks ShipStation's POSTs, the poll is the backup.

When tracking shows **Delivered** (and every package/freight shipment
on the order is delivered), the order moves to the Delivered status,
history is written, and the customer is emailed. Delivery-exception
email is optional (off by default). Labels bought on the ShipStation
website can be pulled in with **Import tracking from ShipStation** in
the order panel.

**Migrating from Ty Package Tracker:** install this plugin, verify
tracking on a test/demo order, then **disable** Ty in Plugin Manager
(do not uninstall — that deletes its carrier settings). This plugin
then owns the Tracking column in My Account and admin order history,
and old Ty `track_id` rows keep displaying. Nothing is deleted.
Demo mode advances mock tracking (label created → in transit → out for
delivery → delivered) with no API call and no customer email.

External services: ShipStation API v2 (`api.shipstation.com`) for
rates, label purchase/void, balance/Add Funds, freight quotes/booking
and tracking; carrier tracking links (UPS/FedEx/USPS/DHL) are plain
links shown to customers. Demo mode makes no external call.

## Upgrade

Copy the new `ZenxPrintLabels` folder over `zc_plugins/ZenxPrintLabels/`,
then Plugin Manager > Upgrade when prompted. The schema step is
idempotent: the five `<prefix>zenx_labels*` /
`<prefix>zenx_freight_shipments` tables and any missing tracking
columns are created only if missing, so labels, freight bookings,
audit/funds history, settings and your saved ShipStation API key are
preserved.

## Upgrading from v1.0.1 or earlier (plugin renamed in v1.0.2)

v1.0.2 ships under the new plugin folder `ZenxPrintLabels` (earlier releases used a different folder name). Upload `zc_plugins/ZenxPrintLabels/v1.0.18/`, then install it in Admin > Modules > Plugin Manager. The installer migrates the old registration automatically: the old plugin entry and admin page are removed, admin-profile access moves to the new zenX Shipping Labels page, and stored setting helpers are rewritten to the new names. Configuration keys, tables, settings and data are unchanged, so no setup is lost. The tracking endpoint is now `index.php?main_page=zenx_shipping_tracking`; webhooks/pollers registered under the old page name keep working through a legacy alias page shipped in this package, and re-registering webhooks from the admin page moves them to the new URL. After the new version shows as installed and enabled, delete the old plugin folder from `zc_plugins/`.

## Uninstall

Admin > Modules > Plugin Manager > uninstall **zenX Shipping Labels**.
This removes the Tools menu entry and its admin-profile registration.
The `track_orders.php` layout entry is retained (it may be Ty Package
Tracker's) - disable it in Layout Boxes Controller if unwanted.
Label, freight, audit, funds and settings tables are **retained** so tracking
and purchase history are not destroyed; reinstalling picks them back up.

Complete purge (optional, irreversible — back up first). Replace
`PREFIX_` with your store's `DB_PREFIX` (often empty):

```sql
DROP TABLE IF EXISTS PREFIX_zenx_labels;
DROP TABLE IF EXISTS PREFIX_zenx_labels_audit;
DROP TABLE IF EXISTS PREFIX_zenx_labels_funds;
DROP TABLE IF EXISTS PREFIX_zenx_labels_settings;
DROP TABLE IF EXISTS PREFIX_zenx_freight_shipments;
```

Then delete the `zc_plugins/ZenxPrintLabels` folder. Note: install also
adds `track_id1`-`track_id5` columns to `orders_status_history` if
missing (the same slots Ty Package Tracker uses); the purge above
deliberately leaves those columns and any tracking values in them, so
order history is never destroyed - drop them manually only if you are
sure nothing else uses them.

GPL-2.0. Not affiliated with ShipStation.

**Payment hold:** zenX Check Payment orders in **Awaiting Check Payment** status cannot quote, buy or book parcel/freight labels. The panel shows a DO NOT SHIP banner and hides the creator until staff move the order out of hold after the signed form is received and payment clears.

**Admin layout (v1.0.11):** Tools > zenX Shipping Labels is tabbed — General & API, Ship-From, Label & Print, Balance, Freight, Tracking and Recent Activity, one section at a time, with search, expand-all/collapse, a sticky Save Settings bar and an unsaved-changes warning. The Shipping queue keeps its Ready to Ship / On Hold / Pickup / Shipped / All Orders tabs and search, with expandable order details. Layout only; settings, labels, freight and queue behavior are unchanged.


**Multiple ship-from locations (v1.0.12):** Step 1 of the label panel has a
**Ship from** picker — the store (default), your saved locations
(Tools > zenX Shipping Labels > Ship-From: add/edit/delete, plus the
default ship-from), and vendor locations from your vendor origins.
Rates and the bought label use the chosen address; changing ship-from
after quoting means getting rates again. An incomplete ship-from
(missing street/city/state/postcode, bad US state/ZIP) is refused with
the problem named instead of quoting from a wrong address. The freight
BOL pickup picker offers the same locations.

## Compatibility and changelog

- **v1.0.14 (2026-12-23):** Customer-account label/booking integration with zenX Ship With Customer Account. Parcel orders default to billing the customer's carrier account through ShipStation third-party or recipient/collect billing, show only that carrier's services, skip the store-balance guard, and record masked billing details. A manual record form covers labels bought directly with the carrier. Customer freight accounts get a booking worksheet and BOL/PRO record form; ShipStation/WWEX provider booking is blocked by default because that endpoint bills the store provider account and has no customer-account billing field. Store-billing overrides remain available deliberately.
- **v1.0.13 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer verified against the Zen Cart 2.0.0/2.0.1 plugin API. No settings, data or feature changes. Note: tracking columns on the account order-history page use a notifier added in Zen Cart 2.1.0, so that one display does not appear on 2.0.x; labels, queue and tracking page work.


## Customer carrier accounts (v1.0.14)

If zenX Ship With Customer Account saved a parcel account on the order, the
Shipping panel defaults **Bill label to** that account. Choose third-party
billing normally, or recipient/collect when the carrier account belongs to
the recipient (for example FedEx Ground Collect). Get Rates shows only that
carrier's services; Buy & Print sends ShipStation `bill_to_party`,
`bill_to_account`, `bill_to_postal_code`, and `bill_to_country_code`. The
account must accept third-party/collect billing. If the label was bought on
the carrier website instead, use **Record the label** to save tracking.

For a customer freight account, ShipStation/WWEX provider booking bills the
store provider account, so the panel blocks it by default. Print the booking
worksheet, book third-party/collect with the carrier (or ask the provider to
bill the customer account), then record BOL/PRO/pickup confirmation. Choose
store provider billing only when the customer agreed to that change.


## v1.0.15 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.

## v1.0.16 (2026-12-30)

Branded shipped/delivered/exception tracking email: store name/address/phone header with navy title banner, order product table, track/order buttons; plain-text part unchanged. Tracking email now also respects the store SEND_EMAILS switch explicitly. No settings or data changes.

## v1.0.17 (2026-12-30)

Hardcoded-settings audit: shipped/delivered/exception tracking email subjects and opening lines, shipped/hold/check-hold status name lists, in-house method/status prefixes, and pickup method words are now settings (defaults shown beside each field, blank = default). Existing values/behavior unchanged.

## v1.0.18 (2026-12-30)

Shipping queue: count tiles are the clickable filter tabs (active tile highlighted); duplicate pill row removed. Search unchanged.
