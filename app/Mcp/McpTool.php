<?php

namespace App\Mcp;

use App\Models\User;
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
final class McpTool
{
    /**
     * @param  Closure(array<string,mixed>): mixed  $handler  arguments → result
     * @param  array<string,mixed>  $inputSchema  JSON Schema for the arguments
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
        if (! ToolRegistry::moduleEnabledForCompany($this->module)) {
            return false;
        }

        if (! $user->hasFeatureAccess($companyId, $this->module, $this->action)) {
            return false;
        }

        return $this->permission === null || $user->can($this->permission);
    }

    /** The shape `tools/list` wants. */
    public function describe(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
        ];
    }
}
