<?php

namespace App\Models\Concerns;

use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

trait LogsAuditActivity
{
    use LogsActivity;

    /**
     * Fields that must never reach the audit log, whatever a model lists as
     * fillable. Credentials and secrets do not belong in a change history: a
     * copy there outlives the live value and widens where a leak could reach.
     * A model may add its own with a $auditLogExcept property.
     *
     * @var list<string>
     */
    protected static array $auditLogNeverLog = [
        'password', 'password_hash', 'remember_token',
        'totp_secret', 'two_factor_secret', 'two_factor_recovery_codes',
        'api_token', 'token', 'token_hash', 'secret',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        $except = array_values(array_unique(array_merge(
            self::$auditLogNeverLog,
            property_exists($this, 'auditLogExcept') ? (array) $this->auditLogExcept : [],
        )));

        return LogOptions::defaults()
            ->logFillable()
            ->logExcept($except)
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName(class_basename($this));
    }
}
