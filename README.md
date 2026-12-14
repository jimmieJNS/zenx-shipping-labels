# zenX Shipping Labels

Buy and print ShipStation API v2 parcel labels from the Zen Cart admin
order-edit page — no need to open ShipStation.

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

## Uninstall

Admin > Modules > Plugin Manager > uninstall **zenX Shipping Labels**.
This removes the Tools menu entry and its admin-profile registration.
Label, audit, funds and settings tables are **retained** so tracking
and purchase history are not destroyed; reinstalling picks them back up.

Complete purge (optional, irreversible — back up first). Replace
`PREFIX_` with your store's `DB_PREFIX` (often empty):

```sql
DROP TABLE IF EXISTS PREFIX_zenx_labels;
DROP TABLE IF EXISTS PREFIX_zenx_labels_audit;
DROP TABLE IF EXISTS PREFIX_zenx_labels_funds;
DROP TABLE IF EXISTS PREFIX_zenx_labels_settings;
```

Then delete the `zc_plugins/JnsPrintLabels` folder.

GPL-2.0. Not affiliated with ShipStation.
