<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which app user a Slack user is, in which company.
 *
 * Only ever made by redeeming a SlackLinkCode — see SlackCommandController.
 */
class SlackIdentity extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'user_id', 'slack_team_id', 'slack_user_id', 'slack_user_name', 'linked_at',
    ];

    protected $casts = ['linked_at' => 'datetime'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
