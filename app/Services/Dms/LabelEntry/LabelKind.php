<?php

namespace App\Services\Dms\LabelEntry;

/**
 * What a label's photo was about: a new parcel, or a question about an old one.
 *
 * A photo in a client's group isn't always a parcel to enter. The client asks
 * what became of an earlier one, and our own staff post photos as well. So this
 * goes by who sent it, whether it was a reply, whether the picture was there
 * before, the DMS's own date, and what the client wrote beside it.
 *
 * Only a new parcel that isn't in the DMS is missing. When something speaks
 * against new, a person looks. Pure.
 */
final class LabelKind
{
    public const ENTERED = 'entered';

    public const MISSING = 'missing';

    public const OLDER = 'older';

    public const UNSURE = 'unsure';

    private function __construct(public readonly string $kind, public readonly string $why = '') {}

    /**
     * @param  array<string, bool>  $sent  what the reader saw around the photo
     * @param  bool  $saidNew  the client's own words say it is a new parcel
     * @param  string|null  $made  the day its parcel was made in the DMS, null when it isn't there
     */
    public static function of(array $sent, bool $clear, bool $inDms, ?string $made, string $postedOn, bool $saidNew = false): self
    {
        $before = (bool) ($sent['seen_before'] ?? false);
        if ($inDms) {
            return new self($before || ($made !== null && $made < $postedOn) ? self::OLDER : self::ENTERED);
        }

        $why = match (true) {
            ! $clear => 'the label can\'t be read for certain',
            (bool) ($sent['by_staff'] ?? false) => 'our staff sent the photo',
            $before => 'the same picture was posted before',
            $saidNew => '',
            (bool) ($sent['reply'] ?? false) => 'the photo answers another message',
            (bool) ($sent['words_near'] ?? false) => 'there are messages beside the photo',
            default => '',
        };

        return new self($why === '' ? self::MISSING : self::UNSURE, $why);
    }
}
