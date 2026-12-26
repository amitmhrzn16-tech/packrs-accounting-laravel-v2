<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A Claude connector's credential: which person it speaks as, and where.
 *
 * @see database/migrations/2026_12_16_000001_create_mcp_connections_table.php
 */
class McpConnection extends Model
{
    use HasUuids;

    /**
     * So a stray token in a log or a browser history is recognisable for what
     * it is, and can be searched for.
     */
    public const PREFIX = 'packrs_mcp_';

    /**
     * A connector that is only an HR agent's: the tools in HrAgentTools and
     * nothing else. With no scope it is a connector to the books, as before.
     */
    public const HR_AGENT = 'hr_agent';

    /** Only what reads labels in WhatsApp needs: the two tools in LabelTools. */
    public const LABEL_READER = 'label_reader';

    /**
     * Not Claude's at all: the key of the support system, which reads each
     * vendor's parcels, COD and WhatsApp problems (SupportSiteController).
     * It has no tools, and never writes.
     */
    public const SUPPORT_SITE = 'support_site';

    public const SCOPES = [self::HR_AGENT, self::LABEL_READER, self::SUPPORT_SITE];

    protected $fillable = [
        'company_id', 'user_id', 'name', 'scope', 'token_hash',
        'is_active', 'last_used_at', 'created_by',
        'can_write', 'write_changed_by', 'write_changed_at',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'is_active' => 'boolean',
        'last_used_at' => 'datetime',
        'can_write' => 'boolean',
        'write_changed_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Issue a connector, returning it with the one and only sight of its token.
     *
     * @return array{connection: self, token: string}
     */
    public static function issue(
        string $companyId,
        string $userId,
        string $name,
        ?string $createdBy = null,
        ?string $scope = null,
    ): array {
        $token = self::PREFIX.Str::random(48);

        $connection = self::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'name' => $name,
            'scope' => $scope,
            'token_hash' => self::hash($token),
            'is_active' => true,
            'created_by' => $createdBy,
        ]);

        return ['connection' => $connection, 'token' => $token];
    }

    /**
     * sha256, not bcrypt.
     *
     * A password hash is deliberately slow, which is right for something a
     * person types and wrong for something sent on every request: the lookup
     * would have to try each row in turn. This is a 48-character random token
     * with no guessable structure, so there is nothing for a fast hash to
     * leak — and it stays a single indexed read.
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Where Claude reaches this company's books. Claude takes an address once,
     * so somebody with two companies needs one for each.
     */
    public static function addressFor(Company $company): string
    {
        return url('/api/mcp/'.(Str::slug($company->name) ?: substr($company->id, 0, 8)));
    }
}
