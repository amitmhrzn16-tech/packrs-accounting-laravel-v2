<?php

namespace App\Mcp;

use App\Models\Company;
use App\Models\LabelEntrySetting;
use App\Services\Dms\LabelEntry\LabelIntake;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * All that the label reader's connector can do: ask which photos are still to
 * read, and hand in what they say.
 *
 * It cannot see the DMS, the books or a label handed in before, and it cannot
 * enter a parcel or switch entering on: the server decides, every half hour.
 */
final class LabelTools extends ScopedTools
{
    private const PHOTOS = 20;

    private const LABELS = 60;

    public function __construct(private readonly LabelIntake $intake) {}

    /** @return list<McpTool> */
    public function all(): array
    {
        return [
            new McpTool(
                name: 'labels_to_read',
                title: 'Which photos to read',
                description: 'Call this first. "on" is false when reading is switched off: stop there. "from" is the time, in'
                    .' seconds, to look for WhatsApp photos from. "read_already" holds the ids of photos since then that were'
                    .' handed in before, and "skip_groups" the groups not to read: skip those.',
                inputSchema: ['type' => 'object', 'properties' => new \stdClass, 'additionalProperties' => false],
                module: 'dms_sync',
                action: 'view',
                permission: null,
                handler: fn () => $this->intake->next($this->setting(), CarbonImmutable::now()),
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
                module: 'dms_sync',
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
                ],
                'required' => ['photo', 'group', 'group_name', 'posted_at', 'labels'],
            ]]],
            'required' => ['photos'],
            'additionalProperties' => false,
        ];
    }
}
