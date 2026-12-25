<?php

namespace App\Slack;

use RuntimeException;

/** Slack said no, with its reason turned into something a person can act on. */
class SlackBotException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            'no_answer' => 'Slack did not answer.',
            'invalid_auth', 'not_authed', 'account_inactive', 'token_revoked', 'token_expired' => 'Slack refused the bot token. Copy it again from the Slack app\'s "OAuth & Permissions" page.',
            'missing_scope' => 'The Slack app is missing a permission. Press "Check connection" to see which.',
            'file_not_readable' => 'Slack did not hand over the file. The Slack app may be missing the files:read permission.',
            'file_too_large' => 'The file is too large.',
            'not_in_channel' => 'The Slack bot is not in the channel. In Slack, type /invite and pick the bot there.',
            'channel_not_found' => 'Slack does not know that channel id, or the bot cannot see it.',
            default => "Slack answered \"{$reason}\".",
        });
    }
}
