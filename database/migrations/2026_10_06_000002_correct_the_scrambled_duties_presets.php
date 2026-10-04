<?php

use Database\Seeders\DocumentTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Re-install the templates, to carry the corrected duties clause.
 *
 * A second migration rather than editing the first, because the first has
 * already run: Laravel records it and will not run it again, so the fixed
 * presets would sit in the seeder and never reach the database. A migration
 * that has shipped is history; rolling out a data change needs a new one.
 *
 * What it corrects: the duties extraction had taken the clause's lead-in
 * sentence as its first line, which shifted every English/Nepali pair by one.
 * Each bullet carried the translation of the previous bullet, English text sat
 * in the Nepali slot, and the last Nepali line fell off the end — on a document
 * people sign.
 *
 * The seeder matches on key and updates, so this corrects the shipped template
 * for every company. Documents already issued keep their own rendered body and
 * are deliberately untouched: a signed agreement is a record of what was
 * signed, scrambled duties and all. Anything issued before this needs
 * re-issuing by hand, which is the right way round — the alternative is
 * silently rewriting what somebody put their name to.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new DocumentTemplateSeeder)->run();
    }

    public function down(): void
    {
        // Data, and a company's own edits would go with it. See the create
        // migration, which owns these tables' lifetime.
    }
};
