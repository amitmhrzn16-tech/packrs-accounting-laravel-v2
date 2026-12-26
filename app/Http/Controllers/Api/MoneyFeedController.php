<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\MoneyFeed;
use App\Models\PaymentMail;
use App\Models\StatementFile;
use App\Services\Banking\AccountHeading;
use App\Services\MoneyCheck\MailStatements;
use App\Services\MoneyCheck\PaymentMails;
use App\Services\MoneyCheck\SlackStatements;
use App\Slack\SlackBot;
use App\Slack\SlackBotException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Where the money check gets Fonepay, CorporatePAY and the bank statement from. All off until an admin starts one. */
class MoneyFeedController extends Controller
{
    /** What each mailbox script looks for. One-time codes and sign-in mails have other subjects, and are never read. */
    private const SCRIPTS = [
        MoneyFeed::FONEPAY => [
            'title' => "Fonepay's payment mails", 'sender' => 'noreply@fonepay.com',
            'search' => 'from:noreply@fonepay.com subject:PAYMENT', 'subjects' => ['payment'],
        ],
        MoneyFeed::CORPORATEPAY => [
            'title' => "CorporatePAY's transaction mails and bank statements", 'sender' => 'no-reply@nchl.com.np',
            'search' => 'from:no-reply@nchl.com.np subject:"Transaction Alert"',
            'subjects' => ['corporatepay transaction alert', 'corporatepay failed transaction alert'],
            'statements' => 'from:no-reply@nchl.com.np subject:"Account Statement" has:attachment',
        ],
    ];

    /** How far back a new script starts, so the first nights have something to compare. */
    private const FIRST_DAYS = 45;

    /**
     * POST /payment-mails, from a script in a mailbox. The key says whose it
     * is and which mails; there is no session.
     */
    public function receive(Request $request, PaymentMails $mails): JsonResponse
    {
        $feed = MoneyFeed::withKey((string) $request->bearerToken());
        if ($feed === null) {
            return response()->json(['message' => 'This key is not in use.'], 401);
        }
        $sent = $request->validate([
            'mails' => ['present', 'array', 'max:200'],
            'mails.*.id' => ['required', 'string', 'max:100'],
            'mails.*.at' => ['required', 'date', 'before:+1 hour'],
            'mails.*.text' => ['required', 'string', 'max:5000'],
            'read_to' => ['nullable', 'date', 'before:+1 hour'],
        ]);

        $did = $mails->store($feed, $sent['mails']);
        $feed->fill(['heard_at' => now()]);
        if (filled($sent['read_to'] ?? null)) {
            $feed->read_to = max($feed->read_to?->toIso8601ZuluString() ?? '', \Carbon\Carbon::parse($sent['read_to'])->utc()->toIso8601ZuluString());
        }
        if ($did['unreadable'] > 0) {
            $feed->note = "{$did['unreadable']} of the last mails could not be read. Their wording may have changed.";
        } elseif ($did['new'] > 0) {
            $feed->note = null;
        }
        $feed->save();

        return response()->json($did);
    }

    /**
     * POST /payment-mails/statements, from CorporatePAY's script. It first names
     * the statements it sees in the mailbox, and is told which ones to send.
     */
    public function statements(Request $request, MailStatements $statements): JsonResponse
    {
        $feed = MoneyFeed::withKey((string) $request->bearerToken());
        if ($feed === null || $feed->kind !== MoneyFeed::CORPORATEPAY) {
            return response()->json(['message' => 'This key is not in use.'], 401);
        }
        $sent = $request->validate([
            'ids' => ['required_without:file', 'array', 'max:200'],
            'ids.*' => ['string', 'max:30', 'regex:/^[\w:-]+$/'],
            'file' => ['required_without:ids', 'array'],
            'file.id' => ['required_with:file', 'string', 'max:30', 'regex:/^[\w:-]+$/'],
            'file.at' => ['required_with:file', 'date', 'before:+1 hour'],
            'file.name' => ['required_with:file', 'string', 'max:255'],
            'file.subject' => ['nullable', 'string', 'max:255'],
            'file.data' => ['required_with:file', 'string', 'max:14000000'],
        ]);
        $feed->update(['heard_at' => now()]);

        if (! isset($sent['file'])) {
            $statements->headings($feed);
        }

        return response()->json(isset($sent['file'])
            ? ['status' => $statements->take($feed, $sent['file'])->status]
            : ['want' => $statements->wanted($feed, $sent['ids'])]);
    }

    /** POST …/money-check/feeds/{kind}/script: the script with a new key in it. Shown once; an older one stops working. */
    public function script(Request $request, string $companyId, string $kind): JsonResponse
    {
        $company = $this->admin($request, $companyId);
        $about = self::SCRIPTS[$kind] ?? abort(404);
        $key = MoneyFeed::for($companyId, $kind)->newKey($request->user());

        return response()->json([
            'script' => strtr(file_get_contents(resource_path('apps-script/payment-mails.js')), [
                '__TITLE__' => $about['title'], '__ADDRESS__' => url('/api/payment-mails'), '__KEY__' => $key,
                '__SENDER__' => $about['sender'], '__SEARCH__' => $about['search'],
                '__SUBJECTS__' => json_encode($about['subjects']),
                '__STATEMENTS__' => json_encode(isset($about['statements']) ? $about['statements'].' newer_than:'.self::FIRST_DAYS.'d' : null, JSON_UNESCAPED_SLASHES),
                '__FIRST_DAY__' => $company->today()->subDays(self::FIRST_DAYS)->toDateString(),
            ]),
            'feeds' => self::present($companyId),
        ]);
    }

    /** DELETE …/money-check/feeds/{kind}: the key stops working. What was read stays. */
    public function stop(Request $request, string $companyId, string $kind): JsonResponse
    {
        $this->admin($request, $companyId);
        abort_unless(in_array($kind, MoneyFeed::MAIL, true), 404);
        MoneyFeed::where('company_id', $companyId)->where('kind', $kind)->update(['key_hash' => null, 'enabled' => false, 'note' => null]);

        return response()->json(['feeds' => self::present($companyId)]);
    }

    /** PUT …/money-check/feeds/slack. A token that is left out stays as it is. */
    public function slack(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'slack_channel_id' => [Rule::requiredIf($request->boolean('enabled')), 'nullable', 'string', 'regex:/^[CG][A-Z0-9]{7,30}$/'],
            'slack_bot_token' => ['nullable', 'string', 'max:255', 'regex:/^xoxb-[A-Za-z0-9-]+$/'],
        ], [
            'slack_channel_id.required' => 'Paste the channel id first.',
            'slack_channel_id.regex' => 'That is not a channel id. It starts with C, and is at the bottom of the channel\'s details in Slack.',
            'slack_bot_token.regex' => 'That is not a bot token. It starts with xoxb-.',
        ]);

        $feed = MoneyFeed::for($companyId, MoneyFeed::SLACK);
        // Saved first, whatever comes of the switch, so nothing has to be pasted twice.
        $feed->fill(array_filter(['slack_channel_id' => $data['slack_channel_id'] ?? null, 'slack_bot_token' => $data['slack_bot_token'] ?? null]));
        $feed->fill(['enabled' => false, 'note' => null])->save();

        if ($data['enabled']) {
            if (($problems = $this->problems($feed)) !== []) {
                return response()->json(['message' => $problems[0], 'problems' => $problems, 'feeds' => self::present($companyId)], 422);
            }
            $feed->update(['enabled' => true, 'enabled_by' => $request->user()->id]);
        }

        return response()->json(['feeds' => self::present($companyId)]);
    }

    /** @return list<string> what stops it working, each in words somebody can act on */
    private function problems(MoneyFeed $feed): array
    {
        if (($token = $feed->token()) === null) {
            return ['Paste the Slack bot token first.'];
        }
        try {
            $bot = new SlackBot($token, (string) $feed->slack_channel_id);
            $has = $bot->whoAmI()['scopes'];
            if ($has !== null && in_array('groups:history', $has, true)) {
                // What a private channel needs in place of it.
                $has[] = 'channels:history';
            }
            $missing = $has === null ? [] : array_diff_key(SlackStatements::SCOPES, array_flip($has));
            if ($missing !== []) {
                return array_map(fn ($scope, $why) => "The Slack app needs the {$scope} permission to {$why}. Add it on the app's "
                    .'"OAuth & Permissions" page, then press "Reinstall to Workspace".', array_keys($missing), $missing);
            }
            $bot->historySince(now()->subHour());
        } catch (SlackBotException $e) {
            return [$e->getMessage()];
        }

        return [];
    }

    private function admin(Request $request, string $companyId): Company
    {
        $company = Company::findOrFail($companyId);
        abort_unless($request->user()->administers($companyId), 403, 'Only an admin can change this.');

        return $company;
    }

    /** @return array<string, mixed> what each source last gave, for the page and the connector */
    public static function present(string $companyId): array
    {
        $feeds = MoneyFeed::where('company_id', $companyId)->get()->keyBy('kind');
        $kinds = [MoneyFeed::FONEPAY => [PaymentMail::FONEPAY], MoneyFeed::CORPORATEPAY => [PaymentMail::STARTED, PaymentMail::FAILED]];
        $iso = fn ($time) => $time?->toIso8601String();
        $out = [];
        foreach ($kinds as $kind => $mails) {
            $feed = $feeds[$kind] ?? null;
            $said = PaymentMail::where('company_id', $companyId)->whereIn('kind', $mails);
            $out[$kind] = [
                'on' => (bool) $feed?->enabled, 'heard_at' => $iso($feed?->heard_at), 'read_to' => $iso($feed?->read_to),
                'last_payment_at' => $iso((clone $said)->orderByDesc('at')->first()?->at), 'payments' => $said->count(), 'note' => $feed?->note,
            ];
        }
        $out[MoneyFeed::CORPORATEPAY]['files'] = self::files($companyId, true);
        $slack = $feeds[MoneyFeed::SLACK] ?? null;
        $out[MoneyFeed::SLACK] = [
            'on' => (bool) $slack?->enabled, 'has_token' => ($slack ?? new MoneyFeed(['company_id' => $companyId]))->token() !== null,
            'channel_id' => $slack?->slack_channel_id, 'heard_at' => $iso($slack?->heard_at), 'note' => $slack?->note,
            'files' => self::files($companyId, false),
        ];

        // Up to which day each account's statement is here, however it came.
        $last = BankTransaction::where('company_id', $companyId)->selectRaw('bank_account_id, max(date) as day')->groupBy('bank_account_id')->pluck('day', 'bank_account_id');
        $headings = app(AccountHeading::class);
        $choices = $headings->choices($companyId)->map(fn ($m) => ['id' => $m->id, 'label' => $m->label])->all();
        $out['statements'] = BankAccount::where('company_id', $companyId)->orderBy('account_name')->get()->map(fn (BankAccount $a) => [
            'id' => $a->id, 'account' => $a->bank_name ?: $a->account_name, 'ends' => substr((string) preg_replace('/\D/', '', (string) $a->account_number), -4),
            'to' => isset($last[$a->id]) ? substr((string) $last[$a->id], 0, 10) : null,
            'heading' => $heading = $headings->of($a)?->label,
            // Not plain which one it is, so a person says.
            'choices' => $heading === null ? $choices : [],
        ]);

        return $out;
    }

    /** @return list<array<string, mixed>> the newest statement files, from the mailbox or from Slack */
    private static function files(string $companyId, bool $mailed): array
    {
        $iso = fn ($time) => $time?->toIso8601String();

        return StatementFile::where('company_id', $companyId)->where('slack_file_id', $mailed ? 'like' : 'not like', StatementFile::MAILED.'%')
            ->orderByDesc('posted_at')->limit(8)->get()->map(fn (StatementFile $f) => [
                'id' => $f->id, 'name' => $f->name, 'posted_at' => $iso($f->posted_at), 'status' => $f->status, 'note' => $f->note,
                'added' => $f->added, 'already_there' => $f->already_there, 'matched' => $f->matched, 'from' => $f->from_day?->toDateString(), 'to' => $f->to_day?->toDateString(),
                'import_id' => $f->import_batch_id,
            ])->all();
    }
}
