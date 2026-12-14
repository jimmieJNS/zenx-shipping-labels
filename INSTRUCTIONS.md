# zenX Shipping Labels — Instructions

## Install
1. Copy `JnsPrintLabels` into `zc_plugins/` (files at
   `zc_plugins/JnsPrintLabels/v1.0.0/…`).
2. Admin > Modules > Plugin Manager > install **zenX Shipping Labels**.
3. Tools > Shipping Labels: enter your ShipStation v2 API key (or it
   uses the zenX Shipping key if that plugin is installed), enter the
   ship-from address, and check allowed admin profiles. The Superuser
   profile can never be locked out.
4. Optional: enable Demo mode first to test with mock rates/labels.

Works standalone on a stock Zen Cart 2.2.0–2.2.2 store. Optional
product dimension columns and saved order-package data are used only
when present; package fields are always editable.

## Use
1. Customers > Orders > Edit an order.
2. In the **zenX Shipping Labels** panel, check packages / weight /
   dimensions.
3. **Get Rates**, pick a service.
4. Confirm the exact cost, tick "Yes, buy this label".
5. **Buy & Print Label** — the PDF opens in a new tab; print it.
6. Tracking is saved on the panel. **Reprint** or **Void** anytime.
   "Mark order shipped" uses the shipped status ID from settings, or
   auto-detects a Shipped/Delivered status when left blank.

## ShipStation Balance / Add Funds
The panel shows your ShipStation Balance (funded carriers). If it is
below the selected label cost, buying is blocked with a warning. Use
**Add Funds** in the panel: enter $10–$500, tick "Charge payment
method on file", confirm. ShipStation must enable the add-funds API
endpoint for your account (support request); if it is not enabled, the
panel links to ShipStation Payments & Subscription to add funds there.
Record added funds in your books as a postage withdrawal; do not
record each label again.

PO Box addresses show a warning and UPS rates are hidden (UPS does not
deliver to PO Boxes); pick FedEx or USPS.

## Demo mode
Tools > Shipping Labels > Demo mode gives mock rates and a demo PDF
with no ShipStation call and no charge. Turn it off for real labels.

## Uninstall
Admin > Modules > Plugin Manager > uninstall **zenX Shipping Labels**.
The Tools menu entry and admin-profile registration are removed.
Label/audit/funds/settings tables are retained so tracking and
purchase history survive; reinstalling reuses them.

Complete purge (optional, irreversible — back up first). Replace
`PREFIX_` with your store's `DB_PREFIX` (often empty):

```sql
DROP TABLE IF EXISTS PREFIX_zenx_labels;
DROP TABLE IF EXISTS PREFIX_zenx_labels_audit;
DROP TABLE IF EXISTS PREFIX_zenx_labels_funds;
DROP TABLE IF EXISTS PREFIX_zenx_labels_settings;
```

Then delete the `zc_plugins/JnsPrintLabels` folder.
