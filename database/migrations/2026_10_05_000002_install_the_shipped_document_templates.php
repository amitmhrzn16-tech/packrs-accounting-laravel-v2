<?php

use Database\Seeders\DocumentTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Put the shipped templates in, on deploy.
 *
 * Through a migration rather than left to `db:seed`, because the deploy runs
 * `migrate --force` and does not run seeders — so a template registered only in
 * DatabaseSeeder would never reach production, and the feature would ship with
 * an empty template list and look broken rather than unseeded.
 *
 * The seeder is the single definition and this only calls it. It matches on key
 * and updates, so running twice is a no-op and a later migration can call it
 * again to roll out improved wording. Documents already issued keep their own
 * rendered copy and are untouched by either.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new DocumentTemplateSeeder)->run();
    }

    public function down(): void
    {
        // The templates are data, and dropping them would take a company's own
        // edits with them. The tables going away is the only thing that should
        // remove them, which the create migration already handles.
    }
};
