<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What one payment mail said. Evidence for the money check, and never an entry. */
class PaymentMail extends Model
{
    use HasUuids;

    /** Somebody paid the company's QR. */
    public const FONEPAY = 'fonepay';

    /** A CorporatePAY transfer was started. It does not say that it went out. */
    public const STARTED = 'started';

    /** One that did not go out. */
    public const FAILED = 'failed';

    protected $fillable = ['company_id', 'kind', 'reference', 'at', 'amount', 'party', 'remark', 'channel', 'payments'];

    protected $casts = ['at' => 'datetime', 'amount' => 'float', 'payments' => 'integer'];
}
