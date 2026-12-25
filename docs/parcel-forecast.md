# Busy Days: parcels to expect, and the riders for them

DMS > Busy Days. Off until an admin presses **Start reading the DMS**. It only
reads. Nothing is sent, assigned or changed.

| Part | From |
|---|---|
| Parcels a day | the DMS dashboard's own count of any past day (`dms_day_counts`) |
| Festivals | `config/nepali_festivals.php`, on the Nepali calendar |
| Riders usually in | who handed in or delivered five parcels or more, or checked in, on that weekday in the last eight weeks, less approved leave, their own day off and anyone HR has marked away |
| Riders needed | parcels set ready for valley riders, at the limit on Parcel Sorting |
| Hours | the status logs of about 80 valley parcels a night, picked by chance |
| Where riders are | locations the rider app sent in the last seven days, by square kilometre. Riders are named only to those who may open Live Locations |
| WhatsApp photos | when vendors post parcel photos, once WhatsApp Labels is reading them |

## How a day is predicted

The level of the last weeks, times what that weekday usually is, times what the
festival did in earlier years, counted in days from the festival and not by
date. `ParcelForecaster` is plain averages, with no AI and no cost.

The page shows a range that about three days in four end up in. It comes from
`ForecastTest`, which asks for every week of the last year with only the days
before it known and lays the answers beside what came. The same table shows how
a plain average of the last four same weekdays would have done.

## Reading

Three years are about 1,200 small answers, two seconds each, read between 9 PM
and 6 AM by `dms:count-places`, one after the other with the other night
reading. By day only today is read, once an hour. Counts are kept, never a
parcel, a vendor, a receiver or an address.

## The morning message

`GET parcel-forecast/daily` is the day in short, counts only: today, tomorrow,
the next busy day, yesterday beside what came, and the busiest hours. A
connector reads it as `busy_days` in `dms_and_ncm`. It is worked out when asked,
from counts read up to then: yesterday is read once more after midnight, before
6 AM, and `yesterday_read_whole` says that it was.

## Every spring

Add the new Nepali year to `config/nepali_festivals.php` and move `known_until`.
The page says up to which day festivals are known.

## Later

Vendors' Instagram and TikTok pages could tell of a sale before the parcels
come. That would be one more thing a day is multiplied by, in
`ParcelForecaster::from`, tried in `ForecastTest` first and kept only if the
misses get smaller.

## Tried on the real past

Asked on 25 December 2026 about the year before it, with counts back to August
2023 (off by, as a share of the parcels):

| Asked | Busy Days | Average of the last four same weekdays |
|---|---|---|
| Up to a week ahead | 13% | 21% |
| One to four weeks ahead | 13% | 22% |
| Four to eight weeks ahead | 14% | 23% |
| Around Dashain and Tihar | 21% | 59% |

The page works this out again from its own counts every day.
