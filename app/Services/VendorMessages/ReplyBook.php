<?php

namespace App\Services\VendorMessages;

use App\Models\CodCashout;
use App\Models\DmsVendorAccount;
use App\Models\VendorMessageSettings;
use App\Models\VendorParcel;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\VendorName;
use Illuminate\Support\Collection;

/**
 * What to answer a vendor. Fixed words and rules, no AI and no cost per
 * message: a question it isn't sure of goes to a person.
 *
 * Every text exists twice, in the romanised Nepali the team writes and in
 * English, and says that it is automatic.
 */
class ReplyBook
{
    public const SIGN = "\n- Packrs auto reply";

    /** Words that mean each thing, tried in this order: the serious ones come first. */
    private const WORDS = [
        'stop' => '/^\W*(?:stop|unsubscribe|band gara?(?:nus|nu|a)?|banda gara?(?:nus|nu|a)?|message na ?patha\w*|napathau\w*|बन्द गर्\S*)\W*$/u',
        'bot' => '/\b(?:are you|r u|is this|timi|tapai|tapaai|yo)\b.{0,20}\b(?:bot|robot|ai|human|real person|automatic|manche|manxe)\b|\b(?:bot|robot|manche|manxe) (?:ho|hoki|ho ki)\b|रोबोट|मान्छे हो/u',
        'account' => '/\b(?:change|naya|new|different|arko|pherna|ferna|update)\b.{0,30}\b(?:bank|account|khata|esewa|khalti|qr)\b|\b(?:bank|account|khata|esewa|khalti|qr)\b.{0,30}\b(?:change|pherna|ferna|update)\b/u',
        'trouble' => '/\b(?:complain\w*|refund|lost|harayo|haraayo|missing|broken|damaged?|tutyo|tuteko|futyo|futeko|bigr\w+|wrong|galat|cheat\w*|fraud|thag\w*|police|worst|bekar|dhilo|not (?:received|come|delivered)|haven.?t received|late|delay\w*|urgent|rude)\b|हरायो|बिग्रि/u',
        'person' => '/\b(?:human|agent|staff|real person|someone|manche sanga|manxe sanga|kura garna|call (?:me|garnu\w*|gara)|phone garnu\w*|talk to)\b/u',
        'pickup' => '/\b(?:pick ?up|parcel lina|lina aau\w*|lina aunu\w*|lina pathau\w*|uthau\w*)\b/u',
        'cod' => '/\b(?:cod|settlement|payout|cash ?out|payment|paisa|bhuktani)\b|भुक्तानी|पैसा/u',
        'day' => '/^\W*(?:hisab|hisaab|report|summary|list|today|aaja|aja|aaja ko (?:hisab|report|parcel\w*)|aja ko (?:hisab|report|parcel\w*)|details?|हिसाब|आज)\W*$/u',
        'track' => '/\b(?:track\w*|where is|where.?s|kaha (?:pugyo|cha|chha|xa|pugeko)|kahile (?:aau\w*|aaucha|deliver|pug\w*)|parcel (?:status|kaha\w*)|status|deliver\w* bhayo)\b|कहाँ/u',
        'hello' => '/^\W*(?:hi+|hello+|hey|hlo|helo|namaste|namaskar|good (?:morning|afternoon|evening|day)|k cha|नमस्ते)\W*(?:sir|mam|maam|dai|didi|packrs)?\W*$/u',
        'thanks' => '/^\W*(?:ok(?:ay|k)?|thanks?(?: you)?|thank u|dhanyabad|dhanyabaad|huncha|hunxa|hajur|la|thik cha|👍|🙏|धन्यवाद)\W*(?:sir|mam|dai|didi)?\W*$/u',
    ];

    public function __construct(private readonly VendorDay $day) {}

    /** @return array{intent: string, text: ?string, person: ?string} person: why a person has to take over */
    public function answer(VendorMessageSettings $s, string $message, DmsVendorAccount $vendor): array
    {
        $words = mb_strtolower(trim($message));
        $en = $this->isEnglish($words);
        $say = fn (string $nepali, string $english) => ($en ? $english : $nepali).self::SIGN;
        $to = fn (string $intent, string $why, ?string $text = null) => [
            'intent' => $intent, 'person' => $why, 'text' => $text ?? $say(
                "Hajur, hamro team le herera yahi reply garcha. Urgent bhaye call garnus: {$s->fact('phone')}",
                "Our team will check and reply here. If it is urgent, please call {$s->fact('phone')}",
            ),
        ];
        $just = fn (string $intent, ?string $text) => ['intent' => $intent, 'text' => $text, 'person' => null];

        if ($words === '') {
            return $to('other', 'Sent a photo, voice note or file.');
        }

        $intent = $this->intent($words);
        $numbers = $this->parcelNumbers($message);
        if ($numbers !== [] && in_array($intent, [null, 'track', 'trouble', 'day', 'hello', 'thanks'], true)) {
            return $this->parcels($s, $vendor, $numbers, $words, $intent, $say, $to, $just);
        }

        switch ($intent) {
            case 'stop':
                return $just('stop', $say(
                    'Huncha, aba dekhi daily hisab ra payment ko message aaudaina. Feri chahiyema START lekhnus.',
                    'Done, you will get no more daily or payment messages. Write START to get them again.',
                ));

            case 'bot':
                return $just('bot', $say(
                    'Yo Packrs ko automatic reply ho, manche haina. Manche sanga kura garna MANCHE lekhnus.',
                    'This is an automatic reply from Packrs, not a person. Write HUMAN to talk to our team.',
                ));

            case 'account':
                return $to('account', 'Asks to change a bank account or wallet. Phone them on a number you already have before changing anything.', $say(
                    'Payment account change chat bata mildaina. Hamro team le tapai lai call garera confirm garcha.',
                    'We cannot change a payment account by chat. Our team will call you to confirm.',
                ));

            case 'person':
                return $to('person', 'Asks for a person.');

            case 'trouble':
                return $to('trouble', 'Complaint or problem.', $say(
                    "Maaf garnus. Parcel number pathaunus na hai, hamro team le herera yahi reply garcha. Call: {$s->fact('phone')}",
                    "Sorry about this. Please send the parcel number. Our team will look into it and reply here. Call: {$s->fact('phone')}",
                ));

            case 'pickup':
                return $to('pickup', 'Wants a pickup.', $say(
                    'Huncha. Kati ota parcel cha ra kati baje samma lina aauda huncha, lekhnus na hai. Hamro team le confirm garcha.',
                    'Sure. Please write how many parcels there are and by what time we can come. Our team will confirm.',
                ));

            case 'cod':
                return $this->cod($s, $vendor, $say, $to);

            case 'day':
                $yesterday = EveningCount::daysBefore($s->company->now()->toDateString(), 1);

                return $s->counted_on?->toDateString() >= $yesterday && EveningCount::ready($s, $s->counted_on->toDateString())
                    ? $just('day', $this->today($s, $vendor, $say))
                    : $to('day', 'Asks for the report, and there is no count to answer from.');

            case 'track':
                return $just('track', $say(
                    'Parcel number pathaunus na hai (jastai AB12CD34), ani status bhanchau. Aaja ko sabai herna HISAB lekhnus.',
                    'Please send the parcel number (like AB12CD34) and we will tell you its status. Write REPORT to see all of today.',
                ));

            case 'hello':
                return $just('hello', $say(
                    'Namaste, Packrs Courier. Aaja ko hisab: HISAB lekhnus. Euta parcel: parcel number pathaunus. Payment: COD lekhnus.',
                    'Hello from Packrs Courier. For today, write REPORT. For one parcel, send its number. For payments, write COD.',
                ));

            case 'thanks':
                return $just('thanks', null);
        }

        return $to('other', 'The automatic reply was not sure what they want.');
    }

    /** "START" undoes "STOP". */
    public static function isStart(string $message): bool
    {
        return (bool) preg_match('/^\W*start\W*$/i', $message);
    }

    private function intent(string $words): ?string
    {
        // One word on its own is how the bot's own answer says to ask for a person.
        if (preg_match('/^\W*(?:human|manche|manxe|मान्छे)\W*$/u', $words)) {
            return 'person';
        }
        foreach (self::WORDS as $intent => $pattern) {
            if (preg_match($pattern, $words)) {
                return $intent;
            }
        }

        return null;
    }

    /** @param list<string> $numbers */
    private function parcels(VendorMessageSettings $s, DmsVendorAccount $vendor, array $numbers, string $words, ?string $intent, \Closure $say, \Closure $to, \Closure $just): array
    {
        $lines = [];
        $found = collect();
        foreach (array_slice($numbers, 0, 10) as $number) {
            $p = $this->day->parcel($vendor, $number);
            if ($p === null) {
                // The same words whether the number is wrong or another shop's.
                $lines[] = ["{$number}: tapai ko account ma bhetiyena", "{$number}: not found in your account"];

                continue;
            }
            $found->push($p);
            $lines[] = array_map(fn ($status) => "{$p['number']}: {$status}", self::status($p['status']));
        }

        // More than the number itself: "AB12CD34 bholi pathaunus" is a decision,
        // and a person has to pass it to the rider.
        $extra = trim((string) preg_replace('/\W+/u', ' ', str_ireplace($numbers, '', $words)));
        $waits = $found->whereIn('group', VendorDay::DECIDE)->isNotEmpty();
        $why = match (true) {
            $intent === 'trouble' => 'Complaint about '.implode(', ', $numbers).'.',
            $found->isEmpty() => 'Asks about a parcel that is not in their account.',
            $extra !== '' && $intent !== 'track' => ($waits ? 'Decision on ' : 'Note about ').implode(', ', $numbers).'.',
            default => null,
        };
        $done = $why === null ? ['', ''] : ["\nTapai ko message hamro team le hercha.", "\nOur team will look at your message."];
        $text = $say(implode("\n", array_column($lines, 0)).$done[0], implode("\n", array_column($lines, 1)).$done[1]);

        return $why === null ? $just('track', $text) : $to('track', $why, $text);
    }

    private function cod(VendorMessageSettings $s, DmsVendorAccount $vendor, \Closure $say, \Closure $to): array
    {
        $paid = CodCashout::where('company_id', $vendor->company_id)->where('status', 'completed')
            ->whereDateFrom('date', now()->subDays(30)->toDateString())->orderByDesc('date')->orderByDesc('created_at')->get()
            ->filter(fn (CodCashout $c) => VendorName::same($c->vendor_name, $vendor->settlementName()))->take(3);
        $list = $paid->map(fn (CodCashout $c) => "{$c->date->format('j M')}: Rs ".number_format($c->net_payable).($c->invoice_no ? " ({$c->invoice_no})" : ''))->implode("\n");
        $when = $s->fact('cod_payout');

        return $to('cod', 'COD payment question.', $say(
            ($list === '' ? '' : "Pachillo payment:\n{$list}\n").($when === '' ? '' : "Payment: {$when}\n").'Baki hisab hamro team le herera yahi reply garcha.',
            ($list === '' ? '' : "Last payments:\n{$list}\n").($when === '' ? '' : "Payments: {$when}\n").'Our team will check the rest and reply here.',
        ));
    }

    /** The last evening count, with the evening it was made: nothing here is counted live. */
    private function today(VendorMessageSettings $s, DmsVendorAccount $vendor, \Closure $say): string
    {
        $d = $this->day->summary($s, $vendor);
        $cod = number_format($d['cod']);
        $list = fn (Collection $parcels, int $i) => $parcels->take(15)->map(fn (VendorParcel $p) => "\n{$p->package_number}: ".self::status($p->status)[$i])->implode('');
        // The ones waiting for an answer are not listed twice.
        $late = ($d['late'] ?? collect())->whereNotIn('package_number', $d['decide']->pluck('package_number'));
        $slow = fn (string $title, int $i) => $late->isEmpty() ? '' : "\n{$title}: {$late->count()}".$list($late, $i);
        $to = $s->counted_on->format('j M').' '.$s->counted_at->setTimezone($s->company->timezoneName())->format('g:i A');
        $from = $s->count_before_on->format('j M');

        return $say(
            "{$vendor->vendor_name}, {$from} beluka dekhi {$to} samma\nNaya parcel: {$d['entered']}\nDeliver bhayo: {$d['delivered']}, COD Rs {$cod}\nTapai ko jawaf chahine: {$d['decide']->count()}{$list($d['decide'], 0)}{$slow('2 din dekhi ustai', 0)}",
            "{$vendor->vendor_name}, from the evening of {$from} to {$to}\nNew parcels: {$d['entered']}\nDelivered: {$d['delivered']}, COD Rs {$cod}\nWaiting for your answer: {$d['decide']->count()}{$list($d['decide'], 1)}{$slow('No change for 2 days', 1)}",
        );
    }

    /** @return array{string, string} a status of the DMS or NCM, in nepali and english */
    public static function status(string $dms): array
    {
        // NCM writes the date behind some of its words.
        $dms = trim((string) preg_replace('~\s\d{1,2}/\d{1,2}/\d{4}$~', '', trim(explode('#', $dms)[0])));
        $status = mb_strtolower($dms);

        return match (true) {
            RiderCodGroup::forStatus($dms) === RiderCodGroup::CASH, str_starts_with($status, 'online pay') => ['deliver bhayo', 'delivered'],
            in_array($status, ['ready to pick', 'pick up', 'pickup'], true) => ['pickup huna baki', 'waiting to be picked up'],
            in_array($status, ['picked', 'receive', 'received', 'warehouse', 'ready to dispatch'], true) => ['hamro office ma', 'at our office'],
            in_array($status, ['pickup order created', 'drop off order created', 'sent for pickup'], true) => ['pathauna baki', 'waiting to be sent on'],
            in_array($status, ['in transit', 'dispatched', 'pickup complete', 'drop off order collected'], true) => ['baato ma', 'on the way'],
            $status === 'arrived' => ['delivery branch ma pugyo', 'at the delivery branch'],
            $status === 'coming back' => ['firta aaudai cha', 'on its way back'],
            in_array($status, ['ready to deliver', 'sent for delivery'], true) => ['delivery ma niskyo', 'out for delivery'],
            $status === 'call not received' => ['receiver le phone uthaena', 'the receiver did not pick up the phone'],
            $status === 'postponed' => ['arko din ma sareko', 'moved to another day'],
            $status === 'location change' => ['receiver le thau pherna bhaneko', 'the receiver asked for another place'],
            $status === 'cancelled', $status === 'canceled' => ['cancel bhayo', 'cancelled'],
            default => $status === '' ? ['status chaina', 'no status yet'] : [$dms, $dms],
        };
    }

    /** @return list<string> a DMS number is eight capitals and digits, with some of each */
    private function parcelNumbers(string $message): array
    {
        preg_match_all('/(?<![A-Z0-9])(?=[A-Z]*\d)(?=\d*[A-Z])[A-Z0-9]{8}(?![A-Z0-9])/', mb_strtoupper($message), $m);

        return array_values(array_unique($m[0]));
    }

    private function isEnglish(string $words): bool
    {
        if (preg_match('/\p{Devanagari}/u', $words) || preg_match('/\b(?:cha|chha|xa|ho|kaha|kati|kahile|mero|garna|garnus|hajur|namaste|bata|samma|ko|ma|huncha|parcha|dai|didi|lai|aayena|hisab|aaja|aja|bholi|pathau\w*)\b/u', $words)) {
            return false;
        }

        return (bool) preg_match('/\b(?:the|is|are|my|where|what|when|how|please|can|you|do|to|have|not|want|need|for|this|it|report|hello|hi|today|human)\b/u', $words);
    }
}
