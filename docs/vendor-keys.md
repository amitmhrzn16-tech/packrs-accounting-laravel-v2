# Vendor companies and their keys

A company outside Packrs can have its own key. An admin makes it under **Settings > Vendor companies**.

- The company is a vendor record. It gets no login, no books and no modules.
- A new key opens nothing. An admin ticks its tools (`VendorTools`), and only those exist for it.
- The key is tied to one vendor by ID. The vendor can't change that.
- It is shown once and kept as a hash. It can be paused, replaced or ended, and each works on the next use.
- Every use is written down for 90 days: the tool, how it ended, when and from where. Never what was asked or answered.
- It has a limit of uses a day, 1,000 to start with. The day starts at midnight in Nepal.

## For the vendor's system

Send the key as `Authorization: Bearer ...`. Never put it in an address.

| Call | What it does |
| --- | --- |
| `GET /api/vendor/me` | Who the key is for, its tools, and what is left of today |
| `GET /api/vendor/tools/{tool}` | `my_parcels`, `find_parcel`, `my_cod`, `my_payments`, `my_charges`, `my_exchanges` |
| `POST /api/vendor/tools/send_orders` | The vendor's own order list, up to 500 at a time. It books and posts nothing |
| `POST /api/vendor/claude` | The same tools as a connector for the vendor's own Claude. Its AI cost is the vendor's |

## Whose record is it

A parcel is matched by the vendor's DMS account. Payments and bills only carry a name. When two vendors go by one name, those tools answer 409 until one is renamed, because a guess would show one vendor another's money.

## The older shop link

`/api/vendor-shop` keeps working as before. One thing changed there: `get_order_reconciliation` now reads only the vendor's own parcels. A shop could send another vendor's parcel number and read back its status and COD.
