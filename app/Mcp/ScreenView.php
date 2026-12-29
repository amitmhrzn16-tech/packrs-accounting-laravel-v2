<?php

namespace App\Mcp;

use App\Models\User;
use Closure;

/**
 * One list or report from one of the app's screens, as a connector may ask it.
 *
 * What it costs to open is read off the route, not repeated here: the same
 * `feature:` and `module:` gates the screen is behind. A few routes are open to
 * anybody in the company, because the app serves them to many screens at once;
 * those name in `$needs` the grants whose screens actually show them, so that a
 * connector issued to somebody with no grants still answers nothing.
 */
final class ScreenView
{
    /**
     * @param  string  $uri  the route, after the company
     * @param  array<string, string>  $filters  our argument → the route's, or "{placeholder}" for its path
     * @param  list<string>  $required  arguments it cannot answer without
     * @param  list<string>  $needs  modules, any one of which opens a route with no gate of its own
     * @param  string|null  $permission  the Spatie permission its controller checks
     * @param  string|null  $adminModule  an admin-only screen, and the module that switches it
     * @param  list<string>  $drop  keys to leave out: bulk nested under every row, or not ours to pass on
     * @param  Closure(array<string,mixed>): array<string,mixed>|null  $prepare  the route's query, before it is sent
     */
    public function __construct(
        public readonly string $name,
        public readonly string $about,
        public readonly string $uri,
        public readonly array $filters = [],
        public readonly array $required = [],
        public readonly array $needs = [],
        public readonly ?string $permission = null,
        public readonly ?string $adminModule = null,
        public readonly array $drop = [],
        public readonly bool $maskNumbers = false,
        public readonly bool $paged = true,
        public readonly ?Closure $prepare = null,
    ) {}

    /** Why this person cannot open it, or null when they can. */
    public function deniedReason(User $user, string $companyId): ?string
    {
        if ($this->adminModule !== null) {
            if (! ToolRegistry::moduleEnabledForCompany($this->adminModule)) {
                return "the \"{$this->adminModule}\" module is switched off for this company";
            }

            return $user->isAdmin() ? null : 'it is an admin screen';
        }

        $gates = AppRoute::gates('GET', $this->uri);

        foreach ($gates['modules'] as $module) {
            if (! app('currentCompany')->hasModule($module)) {
                return "the \"{$module}\" module is switched off for this company";
            }
        }

        foreach ($gates['features'] as [$module, $action]) {
            if ($reason = self::featureDenied($user, $companyId, $module, $action)) {
                return $reason;
            }
        }

        if ($this->needs !== []) {
            $reasons = array_map(
                fn (string $module) => self::featureDenied($user, $companyId, $module, 'view'),
                $this->needs,
            );
            if (! in_array(null, $reasons, true)) {
                return $reasons[0];
            }
        }

        if ($this->permission !== null && ! $user->can($this->permission)) {
            return "missing the \"{$this->permission}\" permission";
        }

        return null;
    }

    /**
     * Remembered for the length of one request: listing the tools asks about
     * some sixty views, and most of them share a dozen grants.
     */
    private static function featureDenied(User $user, string $companyId, string $module, string $action): ?string
    {
        $memo = request()->attributes->get('mcp_grants', []);
        $key = "{$user->id}|{$companyId}|{$module}|{$action}";

        if (! array_key_exists($key, $memo)) {
            $memo[$key] = self::askFeature($user, $companyId, $module, $action);
            request()->attributes->set('mcp_grants', $memo);
        }

        return $memo[$key];
    }

    private static function askFeature(User $user, string $companyId, string $module, string $action): ?string
    {
        // A route two pages share, "staff|delivery_areas": either one opens it.
        if (str_contains($module, '|')) {
            $reasons = array_map(
                fn (string $one) => self::featureDenied($user, $companyId, $one, $action),
                explode('|', $module),
            );

            return in_array(null, $reasons, true) ? null : $reasons[0];
        }

        if (! ToolRegistry::moduleEnabledForCompany($module)) {
            return "the \"{$module}\" module is switched off for this company";
        }

        return $user->hasFeatureAccess($companyId, $module, $action)
            ? null
            : "no \"{$action}\" grant for \"{$module}\" (Settings, Users)";
    }
}
