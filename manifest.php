<?php
/** @license GNU General Public License v2.0 */
return [
    'pluginVersion' => 'v1.0.1',
    'pluginName' => 'zenX Shipping Labels',
    'pluginDescription' => 'Buy and print ShipStation API v2 parcel labels and book LTL freight from the admin order-edit page: package weight/dimensions, live rate quote, confirm cost before buying, PDF label print/download, tracking saved, optional mark-shipped, reprint and void, ShipStation balance/Add Funds, LTL freight booking (pallet/class/NMFC/accessorials, carrier offers, BOL/pallet documents, PRO, cancel), audit log, profile permissions and demo mode. ShipStation tracking replaces Ty Package Tracker: My Account tracking column/sidebox, shipped/delivered customer email, poll + track_event_v2 webhook status updates, delivered order status, import of labels bought in ShipStation, old Ty track_id history preserved. Requires a ShipStation account and v2 API key (enter it in Tools > Shipping Labels, or shared with zenX Shipping if installed).',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v2.2.0', 'v2.2.1', 'v2.2.2'],
    'changelog' => 'v1.0.0 2026-12-14: initial release; freight (LTL) booking added 2026-12-14; ShipStation tracking added 2026-12-14; v1.0.1 2026-12-16: freight class/NMFC/freeze-protection prefill reads the zenX-owned product fields (zenx_freight_class, zenx_freight_nmfc, zenx_protect_from_freezing) first, legacy FreightQuote columns as read-only fallback,
    'pluginGroups' => [],
];
