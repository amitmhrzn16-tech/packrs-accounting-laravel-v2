# Packrs Accounting ↔ Slack (both ways)

**Out** (already existed): the company's Slack webhook posts when money moves —
Settings → Integrations → Slack Webhook URL, with a switch per module.

**In** (new): a `/packrs` slash command and buttons. A linked person can run
any report the Claude connector (MCP) offers, raise an expense voucher, and
verify / approve / reject one — each through their own permissions in the app.

## What it can and cannot do

| From Slack | What happens | Who may |
| --- | --- | --- |
| `/packrs pl month`, `vouchers`, `cod`, `cash`, `report TOOL …` | Runs the same ToolRegistry tool the Claude connector runs, as the linked person; reply only to them unless they add `share` | Anyone with that report's access in the app |
| `/packrs voucher 450 Petrol on 2026-12-21` | Raises a **pending** voucher. No money moves. | Expense vouchers "add" grant |
| `/packrs review EV-0042` → **Verify** | Marks it verified | "verify" grant |
| → **Approve** (asks "are you sure") | Same controller as the screen: needs verification by someone else, a category, a payment method and funds, and an admin when it is above what the rider usually claims. Posts the expense. | "approve" grant |
| → **Reject** (asks "are you sure") | Closes it, nothing posted | "approve" grant |

Not possible from Slack: posting journals, paying salaries, COD payouts,
changing settings, deleting anything.

Every command and button press — allowed or refused — is in `slack_actions`
and shown under Settings → Integrations → Recent Slack activity. Entry logs
for voucher changes say `via: slack` with the Slack username.

## Safety

- Requests must carry a valid Slack signature (Signing Secret) less than 5
  minutes old. Without `SLACK_SIGNING_SECRET` set, everything is refused.
- A Slack user is an app user only after typing a one-time code made in the
  app (10 minutes, single use). A Slack name never links anyone.
- Two company switches, both **off** by default; only a company admin can
  change them: *Allow reports from Slack* and *Allow voucher actions from Slack*.
- Every button re-checks the person's access when pressed.
- Replies go only to `https://hooks.slack.com/…` response URLs.
- 60 requests per minute per Slack user.

## Setting it up (once)

1. Deploy this branch and run `php artisan migrate`.
2. At https://api.slack.com/apps → **Create New App → From a manifest**, pick
   the workspace and paste the manifest below (replace YOUR-ACCOUNTING-DOMAIN with the accounting app's domain).
3. **Install to Workspace**.
4. Copy **Basic Information → App Credentials → Signing Secret** into the
   server's `.env` as `SLACK_SIGNING_SECRET=…`, then `php artisan config:cache`.
5. In the app: Settings → Integrations → tick *Allow reports from Slack*
   (and *voucher actions* if wanted) → Save.
6. Each person: Settings → Integrations → **Get a Slack link code**, then type
   `/packrs link CODE` in Slack.

No bot token is needed: replies use the response URL Slack sends with each
command or click.

```yaml
display_information:
  name: Packrs Accounting
features:
  bot_user:
    display_name: Packrs Accounting
  slash_commands:
    - command: /packrs
      url: https://YOUR-ACCOUNTING-DOMAIN/api/slack/commands
      description: Ask Packrs Accounting, raise or review vouchers
      usage_hint: help | pl month | vouchers | voucher 450 Petrol | review EV-0042
      should_escape: false
oauth_config:
  scopes:
    bot:
      - commands
settings:
  interactivity:
    is_enabled: true
    request_url: https://YOUR-ACCOUNTING-DOMAIN/api/slack/interactions
  org_deploy_enabled: false
  socket_mode_enabled: false
  token_rotation_enabled: false
```
