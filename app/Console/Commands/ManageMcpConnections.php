<?php

namespace App\Console\Commands;

use App\Mcp\ToolRegistry;
use App\Models\Company;
use App\Models\McpConnection;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Issue, list and revoke Claude connectors.
 *
 * A console command rather than a screen, for now. Issuing one hands somebody a
 * credential that reads a company's books, and that is a thing to do
 * deliberately on the server rather than from a browser tab — the same way the
 * dashboard and marketing tokens are set. A screen can come once it is known
 * who should be allowed to mint one.
 */
class ManageMcpConnections extends Command
{
    protected $signature = 'mcp:connection
        {action : issue | list | revoke}
        {--company= : Company id (issue)}
        {--user= : The e-mail of the person it acts as (issue)}
        {--name= : What this connector is for, e.g. "Amit\'s laptop" (issue)}
        {--id= : Connection id (revoke)}';

    protected $description = 'Issue, list or revoke a Claude MCP connector token';

    /*
     | The private helpers below are named away from Illuminate\Console\Command's
     | own API on purpose. `fail()` is a public method on it, and a private
     | override is not a smaller mistake than a wrong one — PHP refuses to load
     | the class at all, which took down `artisan package:discover`, which
     | composer runs after dumping the autoloader, which failed `composer
     | install` and skipped the test suite entirely. `php -l` cannot see it;
     | only loading the class can.
     */

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'issue' => $this->issueConnection(),
            'list' => $this->listConnections(),
            'revoke' => $this->revokeConnection(),
            default => $this->refuse('Action must be issue, list or revoke.'),
        };
    }

    private function issueConnection(): int
    {
        $company = Company::find((string) $this->option('company'));
        if (! $company) {
            return $this->refuse('--company must be an existing company id.');
        }

        $user = User::where('email', (string) $this->option('user'))->first();
        if (! $user) {
            return $this->refuse('--user must be the e-mail of an existing user.');
        }

        /*
         | The person has to already belong to the company.
         |
         | Issuing a connector is not a way to grant access: it carries whatever
         | access they have, so somebody with none would get a connector that
         | lists no tools and answers nothing — a thing that looks configured
         | and does nothing, which is worse than being refused here.
         */
        if (! $user->hasCompanyAccess($company->id)) {
            return $this->refuse("{$user->email} has no access to {$company->name}. Give them access first.");
        }

        $name = trim((string) $this->option('name'));
        if ($name === '') {
            return $this->refuse('--name is required, so this can be told apart when revoking.');
        }

        ['connection' => $connection, 'token' => $token] = McpConnection::issue(
            $company->id, $user->id, $name,
        );

        $this->info("Connector issued for {$user->email} on {$company->name}.");
        $this->line('');
        $this->line('  '.$token);
        $this->line('');
        $this->warn('This is the only time the token is shown. Only its hash is stored.');

        // After the token, not before it: the token is the thing that cannot be
        // recovered if somebody closes the terminal, and burying it under a
        // list is how that happens.
        $this->reportTools($user, $company);

        $this->line('');
        $this->line('Claude Code:');
        $this->line('  claude mcp add --transport http packrs '.url('/api/mcp')
            .' --header "Authorization: Bearer '.$token.'"');
        $this->line('');
        $this->line('claude.ai: Settings, Connectors, Add custom connector, with the URL '
            .url('/api/mcp').' and that token as the credential.');
        $this->line('');
        $this->line("Revoke with: php artisan mcp:connection revoke --id={$connection->id}");

        return self::SUCCESS;
    }

    /**
     * What this connector will actually answer, and why not where it will not.
     *
     * A connector carries its owner's access and nothing more, so one issued to
     * somebody without the grants is not broken — it is empty, and empty looks
     * exactly like broken from the other end. Saying so here puts the answer in
     * front of the one person who can do something about it, at the one moment
     * they are already thinking about it.
     *
     * The gates have to be asked the way a request asks them, so the company is
     * bound and the permission team set first. In a console there is neither:
     * without this every Spatie permission reads as absent and the report would
     * be a confident list of false refusals.
     */
    private function reportTools(User $user, Company $company): void
    {
        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);

        $tools = app(ToolRegistry::class)->all();
        $allowed = [];
        $refused = [];

        foreach ($tools as $tool) {
            $reason = $tool->deniedReason($user, $company->id);
            $reason === null
                ? $allowed[] = $tool->name
                : $refused[$tool->name] = $reason;
        }

        $this->line('');
        $this->line('Tools this connector will offer ('.count($allowed).' of '.count($tools).'):');

        if ($allowed === []) {
            $this->line('  (none)');
        }

        foreach ($allowed as $name) {
            $this->line("  <fg=green>yes</> {$name}");
        }

        foreach ($refused as $name => $reason) {
            $this->line("  <fg=yellow>no </> {$name} — {$reason}");
        }

        if ($allowed === []) {
            $this->line('');
            $this->warn('This connector will answer nothing until those are granted. It is not'
                .' broken — it carries this person\'s access, and they have none of it yet.');
        }
    }

    private function listConnections(): int
    {
        $rows = McpConnection::with(['user:id,email', 'company:id,name'])
            ->orderByDesc('created_at')
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No connectors issued.');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'name', 'company', 'acts as', 'active', 'last used'],
            $rows->map(fn (McpConnection $c) => [
                $c->id,
                $c->name,
                $c->company?->name ?? '(deleted)',
                $c->user?->email ?? '(deleted)',
                $c->is_active ? 'yes' : 'revoked',
                $c->last_used_at?->toDateTimeString() ?? 'never',
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function revokeConnection(): int
    {
        $connection = McpConnection::find((string) $this->option('id'));

        if (! $connection) {
            return $this->refuse('--id must be an existing connection id. See: mcp:connection list');
        }

        $connection->update(['is_active' => false]);

        $this->info("Revoked \"{$connection->name}\". It stops working on its next request.");

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
