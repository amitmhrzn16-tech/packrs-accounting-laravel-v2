# Real parcel status inside the Valley Rush game

A player can look at their own real parcel from the game's phone. It is kept apart
from the game: nothing in the game's story reads it, and the game saves none of it.

`POST /api/game/parcel` with `parcel` and `phone` (a plain form, no sign-in).

- **Proof:** the parcel number and the full mobile number on it. Anything else gets
  the same "not found", so the two can't be guessed one at a time. Eight wrong tries
  from one address close it for an hour.
- **Answer:** the step, the DMS's word for it, the dates, and when the DMS was last
  read. Never the shop, a name, an address, a phone or money.
- **Off by default:** set `GAME_PARCEL_COMPANY_ID` and `GAME_PARCEL_ORIGIN` (the one
  web address the game runs at). The company's tracking link under DMS Sync has to be
  on too, since that is what keeps the parcels read.
- **How fresh:** the DMS is read at 45 minutes past each hour from 7 AM to 11 PM
  (`dms:track-parcels` in `routes/console.php`), so a change can take up to an hour
  to show. What Nepal Can Move reports arrives sooner.

In the game the address goes in `<meta name="packrs-parcel" content="…/api/game/parcel">`
in `index.html`. Without it the page shows practice parcels only.
