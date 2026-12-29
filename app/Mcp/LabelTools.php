<?php

namespace App\Mcp;

use App\Models\Company;
use App\Models\LabelEntrySetting;
use App\Services\Dms\LabelEntry\LabelIntake;
use App\Services\Vendors\GroupProblems;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * All that the label reader's connector can do: ask which photos are still to
 * read, hand in what they say, say what a client wrote about one of them, and
 * hand in which kinds of problem the groups raise.
 *
 * It cannot see the DMS or the books. Of the labels handed in before it gets
 * only those to look up in the chats: name, phone and time. It cannot enter a
 * parcel or switch entering on: the server decides, every half hour.
 */
final class LabelTools extends ScopedTools
{
    private const PHOTOS = 20;

    private const LABELS = 60;

    private const NOTES = 40;

    public function __construct(private readonly LabelIntake $intake, private readonly GroupProblems $problems) {}

    /** @return list<McpTool> */
    public function all(): array
    {
        return [
            new McpTool(
                name: 'labels_to_read',
                title: 'Which photos to read',
                description: 'Call this first. "on" is false when reading labels is switched off: read no photos then. "from" is the time, in'
                    .' seconds, to look for WhatsApp photos from. "read_already" holds the ids of photos since then that were'
                    .' handed in before, and "skip_groups" the groups not to read: skip those.'
                    .' "ask_the_chats" is filled shortly before a check: labels to find in the clients\' messages, for add_chat_notes.'
                    .' "read_problems" is filled a few times a day, also when "on" is false: from when to read the groups, for add_group_problems.',
                inputSchema: ['type' => 'object', 'properties' => new \stdClass, 'additionalProperties' => false],
                module: 'whatsapp_labels',
                action: 'view',
                permission: null,
                handler: fn () => $this->intake->next($s = $this->setting(), $now = CarbonImmutable::now()) + ['read_problems' => $this->problems->due($s, $now)],
            ),
            new McpTool(
                name: 'add_labels',
                title: 'Hand in what labels say',
                description: 'Hands in photos with every label on them, up to '.self::PHOTOS.' photos a call. A photo with no'
                    .' shop label goes in with "labels" empty, so it isn\'t read again. Copy what the label says and guess'
                    .' nothing: a digit you are not sure of makes "unclear" true. Read each label twice: alone, and then its'
                    .' phone and amount lines alone, as large as they go. Put the second reading in "second_look" as you read'
                    .' it, even where it differs. Handing in the same photo twice does no harm.',
                inputSchema: $this->schema(),
                module: 'whatsapp_labels',
                action: 'edit',
                permission: null,
                handler: function (array $args) {
                    $photos = array_values(array_filter((array) ($args['photos'] ?? []), 'is_array'));
                    if ($photos === [] || count($photos) > self::PHOTOS) {
                        throw new \InvalidArgumentException('Give between 1 and '.self::PHOTOS.' photos.');
                    }
                    foreach ($photos as $photo) {
                        if (count((array) ($photo['labels'] ?? [])) > self::LABELS) {
                            throw new \InvalidArgumentException('More than '.self::LABELS.' labels in one photo. Hand it in with "unclear".');
                        }
                    }
                    $setting = $this->setting();
                    if ($setting->mode === LabelEntrySetting::OFF) {
                        throw new \InvalidArgumentException('Reading labels is switched off. Nothing was kept.');
                    }
                    try {
                        return Cache::lock("labels:{$setting->company_id}", 60)
                            ->block(15, fn () => $this->intake->take($setting, $photos, CarbonImmutable::now()));
                    } catch (LockTimeoutException) {
                        throw new \InvalidArgumentException('Another call is still being handled. Try again in a minute.');
                    }
                },
                writes: true,
            ),
            new McpTool(
                name: 'add_chat_notes',
                title: 'Say what clients wrote about a label',
                description: 'For the labels in "ask_the_chats", up to '.self::NOTES.' a call. Only what the client wrote about that'
                    .' very parcel, by its name, its phone or as an answer to its photo. What the courier\'s own staff wrote'
                    .' doesn\'t count. Hand in every label you looked for, also when nobody wrote about it.',
                inputSchema: ['type' => 'object', 'properties' => ['notes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::NOTES, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string', 'description' => 'As "ask_the_chats" gave it.'],
                        'cod' => ['type' => ['number', 'null'], 'description' => 'The COD the client asked for or gave. 0 when they wrote it is paid. Null when they wrote nothing about it.'],
                        'phone' => ['type' => ['string', 'null'], 'description' => 'Another number the client gave for this customer. Null when none.'],
                        'new_parcel' => ['type' => 'boolean', 'description' => 'The client\'s words beside the photo say it is a parcel to pick up.'],
                    ],
                    'required' => ['label', 'cod', 'phone', 'new_parcel'],
                ]]], 'required' => ['notes'], 'additionalProperties' => false],
                module: 'whatsapp_labels',
                action: 'edit',
                permission: null,
                handler: function (array $args) {
                    $notes = array_values(array_filter((array) ($args['notes'] ?? []), 'is_array'));
                    if ($notes === [] || count($notes) > self::NOTES) {
                        throw new \InvalidArgumentException('Give between 1 and '.self::NOTES.' notes.');
                    }
                    $setting = $this->setting();
                    if ($setting->mode === LabelEntrySetting::OFF) {
                        throw new \InvalidArgumentException('Reading labels is switched off. Nothing was kept.');
                    }

                    return ['kept' => $this->intake->takeNotes($setting, $notes, CarbonImmutable::now())];
                },
                writes: true,
            ),
            new McpTool(
                name: 'add_group_problems',
                title: 'Hand in what the groups raise',
                description: 'Only the lines that the script problems.js wrote, one call for each of its pages, copied letter by letter with'
                    .' the "check" of that page. Give "read_to" with the last page only. No lines at all is one call with "lines" empty.',
                inputSchema: ['type' => 'object', 'properties' => [
                    'lines' => ['type' => 'array', 'maxItems' => GroupProblems::LINES, 'items' => ['type' => 'string']],
                    'check' => ['type' => 'integer'],
                    'read_to' => ['type' => ['integer', 'null'], 'description' => 'As the script gave it, with the last page. Otherwise null.'],
                ], 'required' => ['lines', 'check', 'read_to'], 'additionalProperties' => false],
                module: 'whatsapp_labels',
                action: 'edit',
                permission: null,
                handler: function (array $args) {
                    $lines = array_values((array) ($args['lines'] ?? []));
                    if (count($lines) > GroupProblems::LINES) {
                        throw new \InvalidArgumentException('Give at most '.GroupProblems::LINES.' lines.');
                    }

                    return ['kept' => $this->problems->take(app('currentCompany'), $lines, (int) ($args['check'] ?? 0),
                        isset($args['read_to']) ? (int) $args['read_to'] : null, CarbonImmutable::now())];
                },
                writes: true,
            ),
        ];
    }

    private function setting(): LabelEntrySetting
    {
        /** @var Company $company */
        $company = app('currentCompany');

        return LabelEntrySetting::for($company->id);
    }

    private function schema(): array
    {
        $text = fn (string $about) => ['type' => 'string', 'description' => $about];
        $yes = fn (string $about) => ['type' => 'boolean', 'description' => $about];
        $phones = ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Every phone of the receiver, digits as written. Not the shop\'s own.'];
        $cod = ['type' => ['number', 'null'], 'description' => 'The amount to collect, as written. Null when none is written.'];

        $label = [
            'type' => 'object',
            'properties' => [
                'name' => $text('The receiver.'),
                'phones' => $phones,
                'address' => $text('The whole address as written, in English letters.'),
                'cod' => $cod,
                'paid' => $yes('It says paid or prepaid.'),
                'plus_charge' => $yes('It says the delivery charge is added: "+ charge", "+ DC".'),
                'delivery' => ['type' => 'string', 'enum' => ['home', 'branch', 'normal_branch', 'none'], 'description' => 'Only what the label says. "none" when it doesn\'t.'],
                'other_courier' => $text('Another courier or way of sending the label names. Empty when none.'),
                'exchange' => $yes('An exchange or a return.'),
                'note' => $text('Anything else written for the rider, or why it is unclear.'),
                'unclear' => $yes('Any digit, the address or the name could not be read for certain.'),
                'second_look' => [
                    'type' => 'object',
                    'properties' => ['phones' => $phones, 'cod' => $cod, 'paid' => $yes('It says paid or prepaid.')],
                    'required' => ['phones', 'cod', 'paid'],
                ],
            ],
            'required' => ['name', 'phones', 'address', 'cod', 'paid', 'delivery', 'unclear', 'second_look'],
        ];

        return [
            'type' => 'object',
            'properties' => ['photos' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::PHOTOS, 'items' => [
                'type' => 'object',
                'properties' => [
                    'photo' => $text('The photo\'s message id.'),
                    'group' => $text('The id of the WhatsApp group.'),
                    'group_name' => $text('The group\'s name.'),
                    'posted_at' => ['type' => 'integer', 'description' => 'When it was posted, in seconds.'],
                    'file_hash' => $text('The picture\'s own hash, as WhatsApp keeps it.'),
                    'labels' => ['type' => 'array', 'items' => $label],
                    'sent' => ['type' => 'object', 'description' => 'As the reader\'s own script tells it. Leave it out when it doesn\'t.', 'properties' => [
                        'by_staff' => $yes('Sent by somebody who posts in many groups: the courier\'s staff.'),
                        'reply' => $yes('The photo answers another message.'),
                        'seen_before' => $yes('The same picture was posted earlier.'),
                        'words_near' => $yes('Its sender wrote messages beside it, and sent no other photo with it.'),
                    ]],
                ],
                'required' => ['photo', 'group', 'group_name', 'posted_at', 'labels'],
            ]]],
            'required' => ['photos'],
            'additionalProperties' => false,
        ];
    }
}
