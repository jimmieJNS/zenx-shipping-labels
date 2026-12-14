# zenX Shipping Labels

Buy and print ShipStation API v2 parcel labels and book LTL freight
from the Zen Cart admin order-edit page — no need to open ShipStation.

- Package count, weight and dimensions (prefilled from the order when
  package/product dimension data exists; editable either way)
- Live rate quote, pick a service, confirm the exact cost, then buy
- PDF label opens for printing; stored for reprint
- Tracking number, carrier, service and cost saved on the order panel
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

- Zen Cart 2.2.0–2.2.2, encapsulated plugin, no core edits
- A ShipStation account with carriers connected and a **v2 API key**.
  Enter the key in **Tools > Shipping Labels**, or, if zenX Shipping
  is installed, its key is used automatically. No other plugin is
  required; it works standalone on a stock store.
- Optional product dimension columns (`products_length/width/height`)
  and saved order-package data are used only when present.

## Install

1. Copy the `JnsPrintLabels` folder from the zip into `zc_plugins/`
   (so the files sit at `zc_plugins/JnsPrintLabels/v1.0.0/…`).
2. Admin > Modules > Plugin Manager > install **zenX Shipping Labels**.
3. Tools > Shipping Labels: enter your ShipStation v2 API key and
   ship-from address, check allowed admin profiles.
4. Optional: turn on Demo mode first to see the flow with mock rates.

## Use

Customers > Orders > Edit: in the **zenX Shipping Labels** panel,
check packages/weight/dimensions, **Get Rates**, pick a service,
confirm the exact cost, tick “Yes, buy this label”, then
**Buy & Print Label**. Tracking is saved; **Reprint**/**Void** anytime.

## Freight (LTL) booking

The same order panel books pallet freight through the freight provider
connected in ShipStation (Worldwide Express/Unishippers):

1. Freight Step 1: pallets, total weight, pallet L/W/H, pieces/cartons,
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
address). Settings (Tools > Shipping Labels): enable/disable freight,
Freight Provider Account ID (blank = auto-discover), default class,
pickup ready/close times. Demo mode mocks freight quotes/bookings/BOL
with no API call and no real booking. A quote is not a locked rate;
offers expire server-side, so book promptly or re-quote.

## Uninstall

Admin > Modules > Plugin Manager > uninstall **zenX Shipping Labels**.
This removes the Tools menu entry and its admin-profile registration.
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

Then delete the `zc_plugins/JnsPrintLabels` folder.

GPL-2.0. Not affiliated with ShipStation.
