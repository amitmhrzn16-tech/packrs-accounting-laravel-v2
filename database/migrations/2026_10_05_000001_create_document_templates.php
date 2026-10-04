<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preset documents, and the ones issued from them.
 *
 * Two tables rather than one, because a template and an issued document are
 * different kinds of thing. A template is edited as wording improves; an issued
 * employment agreement is a signed record of what two people agreed on a date,
 * and it must not change because somebody later fixed a typo in the preset.
 *
 * So a generated document keeps its own rendered body. It costs a few kilobytes
 * per document and it is the difference between a record and a reconstruction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Null for the templates shipped with the app, which every company
            // can use; set when a company writes or edits its own.
            $table->foreignUuid('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->string('key');
            $table->string('name');
            $table->string('category')->nullable();
            $table->text('description')->nullable();
            // HTML with {{ placeholders }}. HTML rather than a Word file: these
            // print through the browser, which renders Devanagari without a
            // font to install, and the print CSS lives beside the three screens
            // that already print this way.
            $table->longText('body_html');
            // What the form asks for: [{key,label,type,group,required,help}].
            $table->json('fields')->nullable();
            // Named blocks that fill a region — the role presets whose duties
            // differ per post, which is the whole point of "preset changes".
            $table->json('presets')->nullable();
            $table->boolean('is_draft')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->unique(['company_id', 'key'], 'document_templates_company_key_uniq');
            $table->index(['company_id', 'category'], 'document_templates_company_category_idx');
        });

        Schema::create('generated_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('document_templates')->nullOnDelete();
            // Kept beside the id: a template deleted later should not make an
            // issued document unattributable.
            $table->string('template_key');
            $table->string('template_name');
            $table->string('title');
            $table->string('document_no')->nullable();
            // Who it is about, when it is about somebody on the payroll.
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->string('subject_name')->nullable();
            $table->json('values')->nullable();
            // The body as issued. See the note above.
            $table->longText('body_html');
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'created_at'], 'generated_documents_company_created_idx');
            $table->index(['company_id', 'template_key'], 'generated_documents_company_key_idx');
            $table->index(['company_id', 'staff_id'], 'generated_documents_company_staff_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generated_documents');
        Schema::dropIfExists('document_templates');
    }
};
