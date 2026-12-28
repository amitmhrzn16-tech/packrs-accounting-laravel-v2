# Parcels from WhatsApp labels into the DMS

Clients post photos of their parcel labels in WhatsApp groups. A reader on a
Mac looks for new photos every 10 minutes and hands in what the labels say. Every
half hour this app decides which are certain, enters those in the DMS, and leaves
the rest on the **WhatsApp Labels** page (under DMS) with the reason.

It is **off** until a company admin switches it on, and has three positions:

| | |
|---|---|
| Off | nothing is read, kept or entered |
| Practice | labels are read and decided. Nothing is entered. Each is compared with what the office typed |
| Live | the certain ones are entered |

**Stop** on that page takes effect before the next parcel, not the next run.

## The rule

Every client starts with two ways: inside the valley with Packrs, outside it with
NCM. Untick one for a client that sends those another way, and staff get them.
Where a label doesn't say home or branch delivery, the client's own setting is
used, and without one staff are asked.

Inside or outside is told from the address: the valley's places are in
`config/delivery_areas.php`, the towns are the DMS form's own list, and the rest
is in `config/label_places.php`. An address naming two places, a district alone,
or no place we know is never guessed.

## Which client a group is

A new group finds its DMS client by itself. The office typed some of its labels
in, so each half hour the labels' phones are looked up among everybody's parcels
of the last days, and the client they were booked under gets a vote. It is
matched when one client is well ahead: one label is enough when the names are
alike and nobody else has a vote, and three when the group is called something
else. Anything closer, a client another group has already, or a name alone is
only offered on the page, and a person presses it. What a person chose or
cleared is never changed (`GroupMatch`).

## Is it in the DMS?

Every label says so, also the ones left for staff: in the DMS with its number, in
it with another phone or COD, in it more than once, or not in it yet. A phone a
digit or two off counts as found when the client, and the name or amount, are the
same, and is shown as differing. Labels left for staff are looked for again each
half hour for three days, so what staff type or correct shows. This only reads.

## The check, three times a day

At 12, 3 and 6 PM, and with **Run now**, the labels since yesterday's last check
are summed up by client: how many are in the DMS, which aren't, and which were
entered since the check before. It shows on the page as the Slack message it
would be. **Nothing posts it, writes to a client or changes the DMS yet.**

A photo counts as a new parcel unless something speaks against it (`LabelKind`):
our staff sent it, it answers another message, the picture was there before, the
client wrote beside it, or the DMS made the parcel on an earlier day. Then it is
listed as about an older parcel, or as not sure.

What the check would do about differences is in `LabelRules`:

- **Phone:** put right in the DMS from the label, when both readings agree, no
  digit is unclear, it is a digit or two off, the parcel isn't delivered, and the
  client gave no other number in the chat. Otherwise it is for staff.
- **Wrong number of digits on the label:** the client would be asked for the right one,
  in their own chat with Packrs. WhatsApp allows no automatic messages in groups.
- **COD:** never changed. It is shown, unless the client asked for the change and
  the DMS has it. Asked for and not made yet is listed on its own.

What clients wrote comes from the reader, shortly before each check and only for
labels that don't agree with the DMS: an amount, a phone, or that it is new. The
words themselves are not kept.

Slack would show the last four digits of a phone and the area. The full details
of a label still to type in are on the page.

## What goes to staff

A label marked unclear, a phone or amount read differently the second time, no
phone or a phone that isn't a 10-digit mobile number, no amount, more than Rs
25,000, an exchange or return, another courier named, a "+ charge" with no charge
set for that client, and a WhatsApp group nobody has matched to a DMS client.

## Never twice

- A photo is known by its WhatsApp id, and by the picture's own hash when it is
  posted again. The same phone from the same client within 7 days is a repeat, or
  a question for staff.
- The client's list in the DMS is read right before entering. A parcel with that
  phone and amount is there already. With another amount, staff are told.
- A row is marked `sending` before the form goes out, and is never sent again.
  When no answer comes, the list is read: found there it counts as entered, and
  otherwise staff look. The run stops at that point.
- After entering, phone, amount, side, town and delivery type are read back from
  the DMS. Anything that differs goes to staff with the parcel's number.

Once it is live, staff type only what the page leaves them. Somebody typing the
same label in the same minutes is the one way to get it twice, and the page says
so when it happens.

Three parcels in a row turned down by the DMS stop the run, and so does a form
that no longer has the fields this was written for.

## Setting it up

1. Settings > Claude: issue a connector for **Label reader** and press **Allow
   changes** on it. It can ask which photos to read, hand in labels and
   what clients wrote about them, and nothing else.
2. Set up the reader on the Mac with that connector.
3. WhatsApp Labels: press **Practice**. The first run fills the lists of clients
   and branches. Choose the branch and where parcels leave from, and answer for the
   groups that could be two clients.
4. Tick **By hand, don't read** for groups
   that aren't clients: every photo read uses some of the Claude plan. After some days look at the practice score. Then press **Live**.

## Where things are

`app/Services/Dms/LabelEntry/`: `LabelJudge`, `PlaceRule` and `SameParcel` decide
and need no database. `LabelKind`, `LabelRules` and
`LabelReportText` make the check, also without one. `DmsForm` is the only class that writes a parcel to the DMS.
`LabelEntryRunner` puts them together (`dms:enter-labels`, every five minutes,
working each half hour from 8 AM to 8 PM). `LabelIntake` takes what the reader
hands in, through `app/Mcp/LabelTools.php`.

Labels are deleted after 45 days. The photos are never stored here.
