# DMS status report to Slack

Posts the package check to Slack at 10:00 and 18:00 on the company's clock:

1. inside valley, created a day ago or more, not at Warehouse yet
2. In Transit or Ready to Deliver for 12 hours or more, by user
3. follow-ups (Call Not Received, Postponed, Cancelled): **3a** what changed
   since the last report, **3b** what is still open, by user

and the same as a PDF. It replaces the notifier on the office Mac mini, which
missed reports whenever the Mac was off or its network could not reach Slack.

## Setting it up (once)

1. At https://api.slack.com/apps open the bot's app → **OAuth & Permissions**.
   Under *Bot Token Scopes* it needs `chat:write`, `files:write` and
   `channels:history`. After adding one, press **Reinstall to Workspace**.
2. Copy the **Bot User OAuth Token** (`xoxb-…`) from the same page.
3. In the app: Settings → Integrations → *DMS status report to Slack*. Paste
   the token, press **Save and check connection**, then **Switch on**.

The bot has to be in the channel (`/invite @bot-name`). The DMS login is the
one saved under DMS Sync. The token is stored encrypted and never shown again.

## How it behaves

- `dms:status-report` runs every minute and does nothing unless a report is due.
- While *The Mac mini may still post* is ticked it starts at 12 past, looks in
  the channel first, and posts only if the Mac has not. Untick it once the Mac's
  job is gone and it starts on the hour.
- It asks the DMS for one page at a time, so a report takes some minutes to read.
- A failure is tried again after 3, 5, 10 and 20 minutes. After that the run is
  marked failed on the settings card and, if Slack is up, said in the channel.
- What was built is kept until Slack has taken all of it, so a retry carries on
  where it stopped.
- "Changed" means changed since the last report in the channel, whoever posted
  it. Before each report it reads that one back if it is newer than its own.

## Where things are

- `app/Services/Dms/StatusReport/`: reader, checks, messages, PDF, runner
- `app/Slack/SlackBot.php`: posting, reading back, uploading
- `dms_status_reports`, `_runs`, `_followups`: settings, history, what is open
