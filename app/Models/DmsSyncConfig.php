<?php

namespace App\Models;

use App\Casts\EncryptedLegacyString;
use App\Services\Dms\DmsProviders;
use App\Services\Dms\VendorName;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DmsSyncConfig extends Model
{
    use HasUuids;

    /** One credential, response covers every vendor. */
    /** Read over the DMS's JSON API. */
    public const DRIVER_API = 'api';

    /** Log into the DMS's web admin and parse its pages. */
    public const DRIVER_SCRAPE = 'scrape';

    public const DRIVERS = [self::DRIVER_API, self::DRIVER_SCRAPE];

    public const AUTH_MASTER = 'master';

    /** Each vendor carries its own key or login. */
    public const AUTH_VENDOR_KEY = 'vendor_key';

    /** One login, but each request must name a vendor. */
    public const AUTH_MASTER_PER_VENDOR = 'master_per_vendor';

    public const AUTH_MODES = [self::AUTH_MASTER, self::AUTH_VENDOR_KEY, self::AUTH_MASTER_PER_VENDOR];

    /** We run the deliveries: COD held is a liability, commission is income. */
    public const PERSPECTIVE_COURIER = 'courier';

    /** We ship through a courier: COD held is a receivable, commission a cost. */
    public const PERSPECTIVE_VENDOR = 'vendor';

    public const PERSPECTIVES = [self::PERSPECTIVE_COURIER, self::PERSPECTIVE_VENDOR];

    /** Which delivery system this config points at. See DmsProviders. */
    public function provider(): string
    {
        return DmsProviders::isKnown($this->provider)
            ? $this->provider
            : DmsProviders::CUSTOM;
    }

    protected $fillable = [
        'company_id',
        'provider',
        'dms_base_url',
        'dms_login_path',
        'dms_fetch_path',
        'dms_packages_path',
        'dms_cod_report_path',
        'dms_vendors_path',
        'dms_username',
        'dms_password',
        'dms_api_key',
        'auth_mode',
        'perspective',
        'branch_id',
        'branch_name',
        'sync_enabled',
        'post_transactions',
        'post_rider_settlements',
        'records_own_sales',
        'driver',
        'sync_cod_cashouts',
        'cashout_sync_mode',
        'cod_category_id',
        'charge_category_id',
        'cod_payment_method',
        'sync_frequency',
        'last_sync_at',
        'riders_requested_from',
        'riders_requested_to',
        'riders_requested_at',
        'riders_history_next',
        'riders_history_to',
        'riders_counted_from',
        'collection_match_from',
    ];

    protected $casts = [
        'sync_enabled' => 'boolean',
        'post_transactions' => 'boolean',
        'post_rider_settlements' => 'boolean',
        'records_own_sales' => 'boolean',
        'sync_cod_cashouts' => 'boolean',
        'last_sync_at' => 'datetime',
        'riders_requested_from' => 'date:Y-m-d',
        'riders_requested_to' => 'date:Y-m-d',
        'riders_requested_at' => 'datetime',
        'riders_history_next' => 'date:Y-m-d',
        'riders_history_to' => 'date:Y-m-d',
        'riders_counted_from' => 'date:Y-m-d',
        'collection_match_from' => 'date:Y-m-d',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        // Was stored — and returned to the client — in plain text. Encrypted at
        // rest now; HttpDmsClient is the only thing that should read it back.
        // The legacy-tolerant cast keeps a pre-backfill row readable instead of
        // throwing, so code landing ahead of the migration can't break the page.
        'dms_password' => EncryptedLegacyString::class,
        'dms_api_key' => EncryptedLegacyString::class,
    ];

    /** Never serialise a credential, whatever route returns a config. */
    protected $hidden = ['dms_password', 'dms_api_key'];

    /**
     * Mirrors the database default so a model built in memory reports the same
     * side as one read back from the database.
     */
    protected $attributes = [
        'perspective' => self::PERSPECTIVE_COURIER,
    ];

    /**
     * Where a connection points when nobody has filled the path in.
     *
     * Driver-aware, because the two transports have nothing in common: the
     * scraper wants a login form on a CodeIgniter panel, the API client wants
     * an endpoint that returns a token. A single default is wrong for one of
     * them, and wrong quietly — it surfaces as a 404 on whichever the install
     * isn't.
     *
     * The panel routes are the fallback because scraping is the default driver;
     * a connection that has said it speaks JSON gets the API shape instead.
     *
     * @param  'login'|'fetch'  $which
     */
    private function defaultPath(string $which): string
    {
        $api = $this->driver === self::DRIVER_API;

        return match ($which) {
            'login' => $api ? '/api/login' : '/dmsadmin/login',
            'fetch' => $api ? '/api/deliveries' : '/dmsadmin/package/deliveries',
        };
    }

    public function loginPath(): string
    {
        return '/'.ltrim($this->dms_login_path ?: $this->defaultPath('login'), '/');
    }

    public function fetchPath(): string
    {
        return '/'.ltrim($this->dms_fetch_path ?: $this->defaultPath('fetch'), '/');
    }

    /**
     * Package-level endpoint.
     *
     * This fell back to the deliveries path, from when the two were the same
     * report and anything was better than a guessed route. They are not the
     * same report any more: All Packages carries the filters the sync sends and
     * the parcels still in flight, Deliveries carries neither.
     *
     * The fallback outlived its reason and became a lie the diagnostics
     * repeated. With the column empty this still answered
     * `/dmsadmin/package/deliveries`, so the connection test reported a
     * packages path nobody had set and the fetch was reading somewhere else —
     * which is a day of chasing the wrong thing.
     *
     * A stored deliveries path is declined for the same reason the client
     * declines it: the query cannot be answered by that report, so naming it
     * would only describe a request that is not being made.
     */
    public function packagesPath(): string
    {
        $panelDefault = '/dmsadmin/package';
        $deliveries = '/dmsadmin/package/deliveries';

        $configured = $this->dms_packages_path
            ? '/'.ltrim($this->dms_packages_path, '/')
            : null;

        if ($configured !== null && rtrim($configured, '/') !== $deliveries) {
            return $configured;
        }

        // A JSON connection keeps the old fallback: its provider fills the path
        // in at save, and there is no second report to confuse it with.
        return $this->driver === self::DRIVER_API
            ? '/'.ltrim($this->fetchPath(), '/')
            : $panelDefault;
    }

    /**
     * The DMS's machine-readable vendor list, or null when it has none.
     *
     * This defaulted to `/dmsadmin/vendor/lists`, a guess in the same family as
     * the `/api/login` default that 2026_09_01_000003 removed — a route nobody
     * ever observed. Probed against the live panel: `/dmsadmin/vendor/lists`,
     * `/dmsadmin/vendor`, `/dmsadmin/vendors` and `/dmsadmin/merchant/lists`
     * are all hard 404s, while `/dmsadmin/dashboard` and
     * `/dmsadmin/package/deliveries` answer 302 to the login form. The guess
     * did not point somewhere wrong; it pointed at nothing.
     *
     * There is no better default to reach for, because the panel publishes no
     * vendor list at all — which is exactly why ScrapingDmsClient derives its
     * vendors from the packages it can already see. Null says that plainly, and
     * a provider that does publish a vendor feed writes its path in at save.
     */
    public function vendorsPath(): ?string
    {
        return $this->dms_vendors_path
            ? '/'.ltrim($this->dms_vendors_path, '/')
            : null;
    }

    /**
     * Whether this connection lands on the CodeIgniter admin panel.
     *
     * The panel answers with HTML forms, so a connection pointed at it can only
     * be scraped — the JSON client asks for a token and gets a page.
     *
     * Read off the stored columns and the base URL, never off loginPath() and
     * friends. Those fall back to the panel when nothing is set, which is the
     * right default for a fresh connection and the wrong evidence here: a
     * token-based provider legitimately stores no login path at all, and asking
     * the accessor would report every one of them as a panel.
     */
    public function usesAdminPanel(): bool
    {
        $parts = [
            rtrim((string) $this->dms_base_url, '/').'/',
            $this->dms_login_path,
            $this->dms_fetch_path,
            $this->dms_packages_path,
            $this->dms_vendors_path,
        ];

        foreach ($parts as $part) {
            if (str_contains(strtolower('/'.ltrim((string) $part, '/')), '/dmsadmin/')) {
                return true;
            }
        }

        return false;
    }

    public function authMode(): string
    {
        return in_array($this->auth_mode, self::AUTH_MODES, true)
            ? $this->auth_mode
            : self::AUTH_MASTER;
    }

    /** Whether the fetch has to be repeated once per vendor. */
    public function fetchesPerVendor(): bool
    {
        return $this->authMode() !== self::AUTH_MASTER;
    }

    /**
     * The vendor this connection *is*, when it is a shop rather than a courier.
     *
     * `master` says one credential covers the whole response — and for a shop
     * that credential is the courier's shared login, so the response is every
     * vendor's parcels. The identity is separate from the auth mode: a
     * vendor-side connection knows which shop it belongs to whether or not the
     * fetch happens to loop per vendor.
     *
     * Handing that account to the fetch lets the panel filter by its own vendor
     * id, which is the difference between asking for 40 rows and asking for
     * 6,000 and discarding all but 40 — and, when the names do not line up,
     * between 40 rows and none.
     *
     * Only when there is exactly one, because more than one is a courier's
     * shape and there would be no single answer.
     */
    public function scopingVendor(): ?DmsVendorAccount
    {
        if (! $this->isVendorSide()) {
            return null;
        }

        $accounts = $this->vendorAccounts()->where('is_active', true)->take(2)->get();

        return $accounts->count() === 1 ? $accounts->first() : null;
    }

    /**
     * The vendor names this connection may book, or null for no restriction.
     *
     * `master` is a statement about the credential — one login, and the
     * response covers every vendor — and it was being read as a statement about
     * ownership as well. On the courier's side the two coincide: every row on
     * the Deliveries report is the courier's business. On a vendor's side they
     * do not. The panel puts no vendor filter on that report, so a shop's own
     * login opens the whole thing, and the only scoping either client applies
     * is the `if ($vendor)` filter that `master` never reaches. A shop switched
     * to `master` therefore took delivery of every other vendor's parcels and
     * booked them as its own.
     *
     * A vendor-side connection always knows who it is: provisioning writes
     * exactly one DmsVendorAccount naming the shop as the DMS knows it. So the
     * scope exists whether or not the auth mode happens to loop over it, and
     * both names are accepted because `cashout_vendor_name` is precisely the
     * field for "what the courier calls us when it differs".
     *
     * @return list<string>|null lowercased names, or null for no restriction
     */
    public function ownVendorNames(): ?array
    {
        if (! $this->isVendorSide()) {
            return null;
        }

        // Active only, and for the same reason scopingVendor() is: a mapping
        // switched off is not a claim on anybody's parcels.
        $names = $this->vendorAccounts()
            ->where('is_active', true)
            ->get(['vendor_name', 'cashout_vendor_name'])
            ->flatMap(fn ($a) => [$a->vendor_name, $a->cashout_vendor_name])
            ->filter(fn ($n) => filled($n))
            ->map(fn ($n) => VendorName::key($n))
            ->unique()
            ->values()
            ->all();

        // Nothing to scope by is not the same as entitled to everything, but
        // there is no name to filter on and inventing one would be worse. The
        // sync says so out loud instead — see DmsPackageSyncService::scoped.
        return $names === [] ? null : $names;
    }

    /**
     * Which side of the delivery this company sits on.
     *
     * Named `side()` rather than `perspective()` deliberately: a method whose
     * name matches a column makes Eloquent treat the attribute as a relation
     * when it isn't loaded, which throws instead of falling back to the default.
     *
     * Read straight off `$attributes` for the same reason — a model built by
     * `create()` without the column set has no value in memory even though the
     * database default filled it in.
     */
    public function side(): string
    {
        $value = $this->attributes['perspective'] ?? null;

        return in_array($value, self::PERSPECTIVES, true)
            ? $value
            : self::PERSPECTIVE_COURIER;
    }

    /** True when this company ships through the courier rather than being it. */
    public function isVendorSide(): bool
    {
        return $this->side() === self::PERSPECTIVE_VENDOR;
    }

    /**
     * Commission is revenue to the courier and a cost to the vendor, so the
     * same ledger row posts as a different kind of transaction on each side.
     */
    public function commissionTransactionType(): string
    {
        return $this->isVendorSide() ? 'expense' : 'income';
    }

    /**
     * Riders belong to the courier. A vendor-side company has none, so running
     * the reconciliation there would mark every row `unmatched` and report a
     * problem that doesn't exist.
     */
    public function reconcilesRiders(): bool
    {
        return ! $this->isVendorSide();
    }

    /**
     * The payment-method bucket vendor-side COD postings land in.
     *
     * Falls back to cash only so a config saved before this setting existed
     * still posts somewhere real rather than to an empty string.
     */
    public function codPaymentMethod(): string
    {
        return $this->cod_payment_method ?: 'cash';
    }

    /** What the outstanding ledger balance means for this company. */
    public function balanceLabel(): string
    {
        return $this->isVendorSide() ? 'receivable' : 'payable';
    }

    public function vendorAccounts(): HasMany
    {
        return $this->hasMany(DmsVendorAccount::class, 'config_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function dmsSyncLogs(): HasMany
    {
        return $this->hasMany(DmsSyncLog::class, 'config_id');
    }
}
