<?php

namespace App\Mcp;

use App\Models\User;
use App\Support\CompanyProfile;
use Closure;

/**
 * One tool Claude can call, and the permission it costs to call it.
 *
 * The gates are the point. A connector is not a new kind of principal with its
 * own rights — it acts as a person, and every tool re-asks the same two or
 * three questions the HTTP route would have asked about that person:
 *
 *   $module/$action  the company's module switch and their CompanyUserModule
 *                    grant, exactly as EnsureFeatureAccess asks it
 *   $permission      the Spatie permission the matching controller checks,
 *                    where it checks one — e.g. reports.financial.view
 *
 * A tool declares them next to its handler rather than somewhere central, so
 * adding a tool without saying what it costs is not something you can forget
 * to do: the constructor will not let you.
 */
class McpTool
{
    /**
     * @param  Closure(array<string,mixed>): mixed  $handler  arguments → result
     * @param  array<string,mixed>  $inputSchema  JSON Schema for the arguments
     * @param  bool  $writes  it changes something in the books
     * @param  bool  $final  and the change cannot be undone from here
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $inputSchema,
        public readonly string $module,
        public readonly string $action,
        public readonly ?string $permission,
        public readonly Closure $handler,
        // Whether calling it changes anything, and whether what it changes can
        // be taken back. Both go to the client, which asks before a write.
        public readonly bool $writes = false,
        public readonly bool $final = false,
        // The one kind of company it is for (CompanyProfile), or any.
        public readonly ?string $onlyFor = null,
    ) {}

    /**
     * Whether this person may call it, by the app's own rules.
     *
     * Asked twice over: once here, to decide whether Claude is even told the
     * tool exists, and again when it is called. The second is the one that
     * matters — a list is a convenience, and a client that calls a tool it was
     * never offered must still be refused.
     */
    public function allows(User $user, string $companyId): bool
    {
        return $this->deniedReason($user, $companyId) === null;
    }

    /**
     * Why this person cannot call it, or null when they can.
     *
     * The same three gates as `allows()` — it is written once here and that
     * method is the yes/no view of it, rather than the two being kept in step
     * by hand.
     *
     * The reason exists because "no tools appeared" is the least useful thing
     * a connector can tell somebody. Which gate closed is the difference
     * between switching a module on, granting a module action, and granting a
     * permission the screens never used, and those are three different people's
     * jobs. `mcp:connection issue` prints it at the one moment somebody is in a
     * position to act on it.
     *
     * Not served over the wire: the connector tells Claude what it may call,
     * never what it may not and why. That would be handing a model a map of
     * the permissions it does not have.
     */
    public function deniedReason(User $user, string $companyId): ?string
    {
        if ($this->onlyFor !== null && app('currentCompany')->profile !== $this->onlyFor) {
            return 'this is not a "'.CompanyProfile::LABELS[$this->onlyFor].'" company (Settings, Company Info)';
        }

        if (! ToolRegistry::moduleEnabledForCompany($this->module)) {
            return "the \"{$this->module}\" module is switched off for this company";
        }

        if (! $user->hasFeatureAccess($companyId, $this->module, $this->action)) {
            return "no \"{$this->action}\" grant for \"{$this->module}\" (Settings, Users)";
        }

        if ($this->permission !== null && ! $user->can($this->permission)) {
            return "missing the \"{$this->permission}\" permission (carried by the Owner,"
                .' Accountant, Bookkeeper and Viewer roles)';
        }

        return null;
    }

    /** As this person sees it. Most tools are the same for everybody. */
    public function describeFor(User $user, string $companyId): array
    {
        return $this->describe();
    }

    /** The shape `tools/list` wants. */
    public function describe(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
            // MCP's own hints. Claude sorts tools by `readOnlyHint` and asks
            // the person before one that is not.
            'annotations' => [
                'title' => $this->title,
                'readOnlyHint' => ! $this->writes,
                'destructiveHint' => $this->final,
                'idempotentHint' => ! $this->writes,
                'openWorldHint' => false,
            ],
        ];
    }
}
