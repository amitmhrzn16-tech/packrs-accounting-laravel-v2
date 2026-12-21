<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One thing somebody asked of the books through Slack, and what came of it.
 * Written for refusals too: "who tried to approve this from Slack" is as much
 * the question as "who did".
 */
class SlackAction extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'company_id', 'user_id', 'slack_team_id', 'slack_user_id', 'slack_user_name',
        'kind', 'name', 'arguments', 'outcome', 'message', 'target_type', 'target_id',
    ];

    protected $casts = ['arguments' => 'array'];
}
