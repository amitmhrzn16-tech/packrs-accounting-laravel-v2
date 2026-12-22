<?php

namespace App\Slack;

use App\Http\Controllers\Api\ExpenseVoucherController;
use App\Http\Middleware\EnsureFeatureAccess;
use App\Mcp\McpTool;
use App\Mcp\ToolRegistry;
use App\Models\Company;
use App\Models\ExpenseVoucher;
use App\Models\SlackAction;
use App\Models\SlackIdentity;
use App\Models\SlackLinkCode;
use App\Models\User;
use App\Services\RiderUsualExpense;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Slack in, Slack out.
 *
 *   /packrs help                       what you can do
 *   /packrs link CODE                  tie this Slack user to your app login
 *   /packrs unlink | whoami
 *   /packrs pl [period] [share]        any read the Claude connector offers,
 *   /packrs report TOOL [period]       through the same ToolRegistry and the
 *   /packrs vouchers [period]          same per-person gates
 *   /packrs voucher AMOUNT WHAT [on YYYY-MM-DD]   raise a pending voucher
 *   /packrs review VOUCHER_NO          verify / approve / reject, by button
 *
 * The reads ARE the MCP. There is no second set of report queries here: a
 * Slack read resolves to a ToolRegistry tool and runs its handler as the
 * linked person, refused by exactly the gates that would refuse the same
 * person in Claude or in the browser.
 *
 * The writes are narrow on purpose, and each one is a thing the person could
 * already do on the voucher screen, done by the same controller method:
 *
 *   - raising a voucher makes a PENDING request, which moves no money;
 *   - verify / approve / reject go through ExpenseVoucherController, so the
 *     two-person rule, the verification chain and the funds check all still
 *     apply — Slack is a different screen, not a different set of rules;
 *   - approve and reject each ask "are you sure" in Slack before they fire.
 *
 * Every command and button is written to slack_actions, allowed or not.
 */
class SlackBridge
{
    /** Short names for the reads people ask most. Anything else: `report TOOL`. */
    public const READ_ALIASES = [
        'pl' => 'profit_and_loss',
        'profit' => 'profit_and_loss',
        'vouchers' => 'pending_expense_vouchers',
        'pending' => 'pending_expense_vouchers',
        'cod' => 'cod_position',
        'cashouts' => 'cod_cashouts',
        'cash' => 'daily_cash',
        'expenses' => 'expense_entries',
        'income' => 'income_entries',
        'balance' => 'balance_sheet',
        'trial' => 'trial_balance',
        'vat' => 'vat_return',
        'advances' => 'advances_outstanding',
        'staff' => 'staff_directory',
        'attendance' => 'attendance_summary',
    ];

    public function __construct(private ToolRegistry $tools) {}

    // ── Slash command ───────────────────────────────────────────────────────

    /**
     * @param  array<string,mixed>  $p  Slack's form fields
     * @return array{response: array<string,mixed>, later: ?\Closure}
     */
    public function command(array $p): array
    {
        $text = trim((string) ($p['text'] ?? ''));
        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $verb = strtolower($words[0] ?? 'help');
        $args = array_slice($words, 1);

        if (in_array($verb, ['help', '?'], true)) {
            return $this->now($this->help());
        }

        if ($verb === 'link') {
            return $this->now($this->link($p, $args[0] ?? ''));
        }

        $identity = $this->identity($p);

        if (! $identity) {
            $this->log($p, null, 'command', $verb, $args, 'refused', 'not linked');

            return $this->now('Your Slack account is not linked to Packrs Accounting yet. In the app, open'
                .' *Settings → Integrations → Slack*, press *Get a Slack link code*, then type'
                .' `/packrs link CODE` here.');
        }

        if ($refusal = $this->personRefusal($identity)) {
            $this->log($p, $identity, 'command', $verb, $args, 'refused', $refusal);

            return $this->now($refusal);
        }

        if (! $identity->company->slack_commands_enabled) {
            $this->log($p, $identity, 'command', $verb, $args, 'refused', 'commands off');

            return $this->now("Slack commands are switched off for {$identity->company->name}."
                .' An admin can turn them on in Settings → Integrations → Slack.');
        }

        $user = SlackActor::become($identity);

        return match ($verb) {
            'whoami' => $this->now($this->whoami($identity)),
            'unlink' => $this->now($this->unlink($p, $identity)),
            'tools' => $this->now($this->listTools($user, $identity)),
            'voucher' => $this->now($this->raiseVoucher($p, $identity, $user, $args)),
            'review' => $this->now($this->review($p, $identity, $user, $args[0] ?? '')),
            'report' => $this->read($p, $identity, $user, $args[0] ?? '', array_slice($args, 1)),
            default => isset(self::READ_ALIASES[$verb])
                ? $this->read($p, $identity, $user, self::READ_ALIASES[$verb], $args)
                : $this->now("I don't know `{$this->clip($verb)}`. Try `/packrs help`."),
        };
    }

    private function help(): string
    {
        $aliases = implode(', ', array_map(fn ($a) => "`{$a}`", array_keys(self::READ_ALIASES)));

        return implode("\n", [
            '*Packrs Accounting in Slack*',
            '`/packrs link CODE` — connect your Slack to your app login (code from Settings → Integrations → Slack)',
            '`/packrs pl month` — profit and loss. Periods: `today`, `yesterday`, `week`, `month`, or two dates `2026-11-16 2026-12-15`',
            "Quick reads: {$aliases}",
            '`/packrs report TOOL period` — any report the Claude connector offers; `/packrs tools` lists them',
            'Add `share` to post a report to the channel instead of only to you',
            '`/packrs voucher 450 Petrol for bike on 2026-12-21` — raise a pending expense voucher',
            '`/packrs review EV-0042` — verify, approve or reject a voucher with buttons',
            '`/packrs whoami` · `/packrs unlink`',
            '_Everything here goes through your own permissions in the app, and is logged._',
        ]);
    }

    // ── Linking ─────────────────────────────────────────────────────────────

    private function link(array $p, string $code): string
    {
        if ($code === '') {
            return 'Type the code from the app: `/packrs link CODE`.';
        }

        $row = SlackLinkCode::findUsable($code);

        if (! $row || ! $row->user || ! $row->company) {
            $this->log($p, null, 'command', 'link', [], 'refused', 'bad or expired code');

            return 'That code is wrong or has expired. Codes last '.SlackLinkCode::TTL_MINUTES
                .' minutes and work once; get a new one in Settings → Integrations → Slack.';
        }

        $row->forceFill(['used_at' => now()])->save();

        $identity = SlackIdentity::updateOrCreate(
            ['slack_team_id' => (string) $p['team_id'], 'slack_user_id' => (string) $p['user_id']],
            [
                'company_id' => $row->company_id,
                'user_id' => $row->user_id,
                'slack_user_name' => $p['user_name'] ?? null,
                'linked_at' => now(),
            ],
        );
        $identity->load(['user', 'company']);

        $this->log($p, $identity, 'command', 'link', [], 'ok', null);

        $name = $row->user->name ?: $row->user->email;

        return "Linked. In {$row->company->name} you are *{$name}* here, with the same access you have in the app.";
    }

    private function unlink(array $p, SlackIdentity $identity): string
    {
        $this->log($p, $identity, 'command', 'unlink', [], 'ok', null);
        $identity->delete();

        return 'Unlinked. Slack can no longer act as you in Packrs Accounting.';
    }

    private function whoami(SlackIdentity $identity): string
    {
        $u = $identity->user;
        $c = $identity->company;

        return 'You are *'.($u->name ?: $u->email)."* in *{$c->name}*."
            .' Reads: '.($c->slack_commands_enabled ? 'on' : 'off')
            .'. Voucher actions: '.($c->slack_actions_enabled ? 'on' : 'off').'.';
    }

    // ── Reads: the MCP tools ────────────────────────────────────────────────

    private function listTools(User $user, SlackIdentity $identity): string
    {
        $names = array_map(
            fn (McpTool $t) => "`{$t->name}` — {$t->title}",
            $this->tools->forUser($user, $identity->company_id),
        );

        return $names === []
            ? 'You have no reports open to you in this company.'
            : "*Reports you can run*\n".implode("\n", $names);
    }

    /**
     * Run one tool. Answered straight away with "working on it", and the
     * report follows through Slack's response_url once it is ready — Slack
     * gives a slash command three seconds, and a balance sheet over a year
     * can take longer than that.
     */
    private function read(array $p, SlackIdentity $identity, User $user, string $toolName, array $args): array
    {
        $share = in_array('share', array_map('strtolower', $args), true);
        $args = array_values(array_filter($args, fn ($a) => strtolower($a) !== 'share'));

        $tool = $this->tools->find($toolName);

        if (! $tool) {
            return $this->now("There is no report called `{$this->clip($toolName)}`. `/packrs tools` lists them.");
        }

        // Asked here, not left to the handler: a tool's handler assumes its
        // gate was already asked, exactly as McpController asks it.
        if (! $tool->allows($user, $identity->company_id)) {
            $this->log($p, $identity, 'command', $toolName, $args, 'refused', 'no access');

            return $this->now("You don't have access to `{$toolName}` in {$identity->company->name}."
                .' Slack can only reach what you can open in the app.');
        }

        try {
            $toolArgs = $this->toolArguments($tool, $args, $identity->company);
        } catch (\InvalidArgumentException $e) {
            return $this->now($e->getMessage());
        }

        $responseUrl = (string) ($p['response_url'] ?? '');

        $later = function () use ($p, $identity, $tool, $toolArgs, $share, $responseUrl) {
            SlackActor::become($identity);
            [$text, $outcome] = $this->runTool($tool, $toolArgs);
            $this->log($p, $identity, 'command', $tool->name, $toolArgs, $outcome, $outcome === 'ok' ? null : $text);
            $this->respond($responseUrl, [
                'response_type' => $share && $outcome === 'ok' ? 'in_channel' : 'ephemeral',
                'replace_original' => true,
                'text' => $text,
            ]);
        };

        return [
            'response' => [
                'response_type' => 'ephemeral',
                'text' => "Running `{$tool->name}` for ".$this->describePeriod($toolArgs).'…',
            ],
            'later' => $later,
        ];
    }

    /** @return array{0: string, 1: string} text, outcome */
    public function runTool(McpTool $tool, array $toolArgs): array
    {
        try {
            $payload = ($tool->handler)($toolArgs);
        } catch (\InvalidArgumentException $e) {
            return [$e->getMessage(), 'refused'];
        } catch (ValidationException $e) {
            return [collect($e->errors())->flatten()->implode(' '), 'refused'];
        } catch (HttpExceptionInterface $e) {
            return [$e->getMessage() ?: "Refused (HTTP {$e->getStatusCode()}).", 'refused'];
        } catch (\Throwable $e) {
            Log::error('Slack read failed', ['tool' => $tool->name, 'exception' => $e]);

            return ["`{$tool->name}` failed. The error has been logged.", 'error'];
        }

        return [SlackFormatter::render($tool->title, $payload), 'ok'];
    }

    /**
     * Fill a tool's date arguments from what was typed.
     *
     * Read off the tool's own schema, so a new tool that takes `from`/`to`,
     * `as_of` or `date` works from Slack without anyone touching this file.
     */
    public function toolArguments(McpTool $tool, array $words, Company $company): array
    {
        [$from, $to] = $this->period($words, $company);
        $props = $tool->inputSchema['properties'] ?? [];
        $out = [];

        if (isset($props['from'])) {
            $out['from'] = $from;
        }
        if (isset($props['to'])) {
            $out['to'] = $to;
        }
        if (isset($props['as_of'])) {
            $out['as_of'] = $to;
        }
        if (isset($props['date']) && ! isset($props['from'])) {
            $out['date'] = $to;
        }

        return $out;
    }

    /** @return array{0: string, 1: string} from, to as Y-m-d */
    public function period(array $words, Company $company): array
    {
        $today = CarbonImmutable::now($company->timezone ?: 'Asia/Kathmandu')->startOfDay();
        $dates = array_values(array_filter($words, fn ($w) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $w)));

        if (count($dates) >= 1) {
            foreach ($dates as $d) {
                $parsed = \DateTime::createFromFormat('!Y-m-d', $d);
                if (! $parsed || $parsed->format('Y-m-d') !== $d) {
                    throw new \InvalidArgumentException("`{$d}` is not a real date.");
                }
            }
            $from = $dates[0];
            $to = $dates[1] ?? $dates[0];
            if ($to < $from) {
                throw new \InvalidArgumentException('The second date is before the first.');
            }

            return [$from, $to];
        }

        $word = strtolower($words[0] ?? 'today');

        return match ($word) {
            'today' => [$today->toDateString(), $today->toDateString()],
            'yesterday' => [$today->subDay()->toDateString(), $today->subDay()->toDateString()],
            'week' => [$today->subDays(6)->toDateString(), $today->toDateString()],
            'month' => [$today->subDays(29)->toDateString(), $today->toDateString()],
            default => throw new \InvalidArgumentException(
                "I don't know the period `{$this->clip($word)}`. Use today, yesterday, week, month, or YYYY-MM-DD YYYY-MM-DD."
            ),
        };
    }

    private function describePeriod(array $toolArgs): string
    {
        if (isset($toolArgs['from'], $toolArgs['to'])) {
            return $toolArgs['from'] === $toolArgs['to'] ? $toolArgs['from'] : "{$toolArgs['from']} to {$toolArgs['to']}";
        }

        return $toolArgs['as_of'] ?? $toolArgs['date'] ?? 'now';
    }

    // ── Writes: vouchers ────────────────────────────────────────────────────

    private function raiseVoucher(array $p, SlackIdentity $identity, User $user, array $args): string
    {
        if ($refusal = $this->writeRefusal($identity, $user, 'add')) {
            $this->log($p, $identity, 'command', 'voucher', $args, 'refused', $refusal);

            return $refusal;
        }

        // "450 Petrol for bike on 2026-12-21" — amount first, an optional
        // trailing "on DATE", everything between is what it was for.
        $date = null;
        if (count($args) >= 2 && strtolower($args[count($args) - 2]) === 'on') {
            $date = array_pop($args);
            array_pop($args);
        }
        $amount = str_replace(',', '', (string) array_shift($args));
        $label = trim(implode(' ', $args));

        if (! is_numeric($amount) || (float) $amount <= 0 || $label === '') {
            return 'Write it as `/packrs voucher AMOUNT WHAT IT WAS FOR`, for example `/packrs voucher 450 Petrol for bike`.'
                .' Add `on 2026-12-21` for a different day.';
        }

        $date ??= CarbonImmutable::now($identity->company->timezone ?: 'Asia/Kathmandu')->toDateString();

        $response = $this->callVoucherController('store', [
            'date' => $date,
            'particulars' => [['label' => mb_substr($label, 0, 255), 'amount' => (float) $amount]],
            'notes' => 'Raised from Slack',
        ]);

        [$ok, $message, $data] = $response;
        $this->log($p, $identity, 'command', 'voucher', ['amount' => $amount, 'label' => $label, 'date' => $date],
            $ok ? 'ok' : 'refused', $ok ? null : $message, 'expense_voucher', $data['id'] ?? null);

        if (! $ok) {
            return "The voucher wasn't raised: {$message}";
        }

        return sprintf(
            'Raised voucher *%s* for Rs %s (%s, %s). It is pending: nothing is posted until it is verified and approved.',
            $data['voucher_no'] ?? '—',
            number_format((float) $amount, 2),
            SlackFormatter::escape($label),
            $date,
        );
    }

    /** A voucher with the buttons this person may press on it. */
    private function review(array $p, SlackIdentity $identity, User $user, string $voucherNo): array|string
    {
        if ($voucherNo === '') {
            return 'Which voucher? `/packrs review EV-0042`. `/packrs vouchers month` lists the pending ones.';
        }

        if ($refusal = $this->writeRefusal($identity, $user, 'view')) {
            return $refusal;
        }

        $voucher = ExpenseVoucher::with('staff:id,name', 'verifier:id,name')
            ->where('company_id', $identity->company_id)
            ->where('voucher_no', $voucherNo)
            ->first();

        if (! $voucher) {
            return "No voucher `{$this->clip($voucherNo)}` in {$identity->company->name}.";
        }

        $this->log($p, $identity, 'command', 'review', [$voucherNo], 'ok', null, 'expense_voucher', $voucher->id);

        return ['blocks' => $this->voucherBlocks($voucher, $identity, $user), 'text' => "Voucher {$voucher->voucher_no}"];
    }

    private function voucherBlocks(ExpenseVoucher $v, SlackIdentity $identity, User $user, ?string $note = null): array
    {
        $amount = 'Rs '.number_format((float) $v->amount, 2);
        $lines = [
            "*{$v->voucher_no}* · {$amount} · ".optional($v->date)->toDateString(),
            'For: '.SlackFormatter::escape($v->particularsLine() ?: '—'),
            'Staff: '.SlackFormatter::escape($v->staff?->name ?: '—'),
            'Status: '.$v->status.' · verification: '.($v->verification_status ?: 'pending')
                .($v->verifier ? ' (by '.SlackFormatter::escape($v->verifier->name).')' : ''),
        ];

        $aboveUsual = $v->isPending()
            ? RiderUsualExpense::describe(app(RiderUsualExpense::class)->checkOne($v))
            : null;
        if ($aboveUsual) {
            $lines[] = 'Above usual: '.SlackFormatter::escape($aboveUsual).'. An admin has to approve it.';
        }

        $blocks = [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $lines)]]];

        if ($note) {
            $blocks[] = ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => $note]]];
        }

        if (! $v->isPending() || ! $identity->company->slack_actions_enabled) {
            return $blocks;
        }

        $buttons = [];
        $company = $identity->company_id;

        if (! $v->isVerified() && ! $v->verificationFailed() && $user->hasFeatureAccess($company, 'expense_vouchers', 'verify')) {
            $buttons[] = $this->button('Verify', 'voucher_verify', $v->id, null);
        }

        if ($user->hasFeatureAccess($company, 'expense_vouchers', 'approve')) {
            if ($v->isVerified() && (string) $v->verified_by !== (string) $user->id
                && (! $aboveUsual || $user->administers($company))) {
                $buttons[] = $this->button('Approve', 'voucher_approve', $v->id, 'primary', [
                    'title' => 'Approve and post?',
                    'text' => "This posts {$amount} as an expense in the books.",
                    'confirm' => 'Approve', 'deny' => 'Cancel',
                ]);
            }
            $buttons[] = $this->button('Reject', 'voucher_reject', $v->id, 'danger', [
                'title' => 'Reject this voucher?',
                'text' => 'Nothing is posted and the voucher is closed.',
                'confirm' => 'Reject', 'deny' => 'Cancel',
            ]);
        }

        if ($buttons !== []) {
            $blocks[] = ['type' => 'actions', 'elements' => $buttons];
        }

        return $blocks;
    }

    private function button(string $label, string $actionId, string $value, ?string $style, ?array $confirm = null): array
    {
        $b = [
            'type' => 'button',
            'text' => ['type' => 'plain_text', 'text' => $label],
            'action_id' => $actionId,
            'value' => $value,
        ];
        if ($style) {
            $b['style'] = $style;
        }
        if ($confirm) {
            $b['confirm'] = [
                'title' => ['type' => 'plain_text', 'text' => $confirm['title']],
                'text' => ['type' => 'plain_text', 'text' => $confirm['text']],
                'confirm' => ['type' => 'plain_text', 'text' => $confirm['confirm']],
                'deny' => ['type' => 'plain_text', 'text' => $confirm['deny']],
            ];
        }

        return $b;
    }

    // ── Buttons ─────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $payload Slack's decoded interaction payload */
    public function interaction(array $payload): void
    {
        $p = [
            'team_id' => $payload['team']['id'] ?? ($payload['user']['team_id'] ?? null),
            'user_id' => $payload['user']['id'] ?? null,
            'user_name' => $payload['user']['username'] ?? ($payload['user']['name'] ?? null),
            'response_url' => $payload['response_url'] ?? null,
        ];

        $action = $payload['actions'][0] ?? null;
        $actionId = (string) ($action['action_id'] ?? '');
        $voucherId = (string) ($action['value'] ?? '');

        $map = ['voucher_verify' => ['verify', 'verify'], 'voucher_approve' => ['approve', 'approve'], 'voucher_reject' => ['reject', 'approve']];

        if (($payload['type'] ?? '') !== 'block_actions' || ! isset($map[$actionId])) {
            return;
        }

        [$method, $grant] = $map[$actionId];
        $identity = $this->identity($p);

        $refuse = function (string $why, ?SlackIdentity $who = null) use ($p, $actionId, $voucherId) {
            $this->log($p, $who, 'button', $actionId, [], 'refused', $why, 'expense_voucher', $voucherId);
            $this->respond((string) $p['response_url'], ['response_type' => 'ephemeral', 'replace_original' => false, 'text' => $why]);
        };

        if (! $identity) {
            $refuse('Your Slack account is not linked to Packrs Accounting.');

            return;
        }

        // Every gate asked again on the press. The card may be an hour old;
        // a grant withdrawn since has to bite now.
        if ($r = $this->personRefusal($identity)) {
            $refuse($r, $identity);

            return;
        }

        $user = SlackActor::become($identity);

        if ($r = $this->writeRefusal($identity, $user, $grant)) {
            $refuse($r, $identity);

            return;
        }

        $voucher = ExpenseVoucher::where('company_id', $identity->company_id)->find($voucherId);
        if (! $voucher) {
            $refuse('That voucher is not in your company.', $identity);

            return;
        }

        [$ok, $message] = $this->callVoucherController($method, [], $voucher->id);

        $this->log($p, $identity, 'button', $actionId, [], $ok ? 'ok' : 'refused', $ok ? null : $message, 'expense_voucher', $voucher->id);

        $voucher->refresh()->load('staff:id,name', 'verifier:id,name');
        $who = SlackFormatter::escape($user->name ?: $user->email);
        $note = $ok
            ? ['verify' => "Verified by {$who} from Slack.", 'approve' => "Approved by {$who} from Slack — expense posted.", 'reject' => "Rejected by {$who} from Slack."][$method]
            : 'Not done: '.SlackFormatter::escape($message);

        $this->respond((string) $p['response_url'], [
            'replace_original' => true,
            'text' => "Voucher {$voucher->voucher_no}",
            'blocks' => $this->voucherBlocks($voucher, $identity, $user, $note),
        ]);
    }

    // ── Shared ──────────────────────────────────────────────────────────────

    private function identity(array $p): ?SlackIdentity
    {
        if (empty($p['team_id']) || empty($p['user_id'])) {
            return null;
        }

        return SlackIdentity::with(['user', 'company'])
            ->where('slack_team_id', (string) $p['team_id'])
            ->where('slack_user_id', (string) $p['user_id'])
            ->first();
    }

    /** Is the linked person still somebody who may act in this company? */
    private function personRefusal(SlackIdentity $identity): ?string
    {
        $user = $identity->user;

        if (! $user || ! $identity->company) {
            return 'The app account this Slack user was linked to is gone. Link again.';
        }
        if (method_exists($user, 'isLocked') && $user->isLocked()) {
            return 'Your app account is locked.';
        }
        if (isset($user->is_active) && ! $user->is_active) {
            return 'Your app account is switched off.';
        }
        if (! $user->isSuperAdmin() && ! $user->hasCompanyAccess($identity->company_id)) {
            return "You no longer have access to {$identity->company->name}.";
        }

        return null;
    }

    /** The voucher screen's own gates, asked of this person. */
    private function writeRefusal(SlackIdentity $identity, User $user, string $action): ?string
    {
        if ($action !== 'view' && ! $identity->company->slack_actions_enabled) {
            return "Voucher actions from Slack are switched off for {$identity->company->name}."
                .' An admin can turn them on in Settings → Integrations → Slack.';
        }
        if (! EnsureFeatureAccess::moduleEnabledForCompany('expense_vouchers')) {
            return 'Expense vouchers are switched off for this company.';
        }
        if (! $user->hasFeatureAccess($identity->company_id, 'expense_vouchers', $action)) {
            return "You don't have the expense voucher \"{$action}\" permission in the app.";
        }

        return null;
    }

    /**
     * Call the voucher screen's own controller method.
     *
     * @return array{0: bool, 1: string, 2: array<string,mixed>}
     */
    private function callVoucherController(string $method, array $data, ?string $id = null): array
    {
        $controller = app(ExpenseVoucherController::class);
        $companyId = app('currentCompany')->id;
        $request = SlackActor::subRequest('POST', $data);

        try {
            $response = $id === null
                ? $controller->{$method}($request, $companyId)
                : $controller->{$method}($request, $companyId, $id);
        } catch (ValidationException $e) {
            return [false, collect($e->errors())->flatten()->implode(' '), []];
        } catch (HttpExceptionInterface $e) {
            return [false, $e->getMessage() ?: "Refused (HTTP {$e->getStatusCode()}).", []];
        } catch (\Throwable $e) {
            Log::error('Slack voucher action failed', ['method' => $method, 'exception' => $e]);

            return [false, 'Something went wrong. The error has been logged.', []];
        }

        $body = $response instanceof JsonResponse ? $response->getData(true) : [];
        $ok = $response->getStatusCode() < 300;

        return [$ok, (string) ($body['message'] ?? ($ok ? 'Done.' : 'Refused.')), is_array($body) ? $body : []];
    }

    /**
     * Post to Slack's response_url — only ever a hooks.slack.com URL, so a
     * forged payload cannot turn this server into a way of POSTing elsewhere.
     */
    public function respond(string $url, array $message): void
    {
        if (! self::isSlackResponseUrl($url)) {
            return;
        }

        try {
            Http::timeout(5)->post($url, $message);
        } catch (\Throwable $e) {
            Log::warning('Slack response_url post failed', ['error' => $e->getMessage()]);
        }
    }

    public static function isSlackResponseUrl(string $url): bool
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') === 'hooks.slack.com';
    }

    private function log(array $p, ?SlackIdentity $identity, string $kind, string $name, array $args, string $outcome,
        ?string $message, ?string $targetType = null, ?string $targetId = null): void
    {
        try {
            SlackAction::create([
                'company_id' => $identity?->company_id,
                'user_id' => $identity?->user_id,
                'slack_team_id' => $p['team_id'] ?? null,
                'slack_user_id' => $p['user_id'] ?? null,
                'slack_user_name' => $p['user_name'] ?? null,
                'kind' => $kind,
                'name' => mb_substr($name, 0, 60),
                'arguments' => $args ?: null,
                'outcome' => $outcome,
                'message' => $message !== null ? mb_substr($message, 0, 2000) : null,
                'target_type' => $targetType,
                'target_id' => $targetId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Slack action log failed', ['error' => $e->getMessage()]);
        }
    }

    /** @return array{response: array<string,mixed>, later: null} */
    private function now(string|array $reply): array
    {
        $response = is_string($reply)
            ? ['response_type' => 'ephemeral', 'text' => $reply]
            : ['response_type' => 'ephemeral'] + $reply;

        return ['response' => $response, 'later' => null];
    }

    private function clip(string $s): string
    {
        return SlackFormatter::escape(mb_substr($s, 0, 40));
    }
}
