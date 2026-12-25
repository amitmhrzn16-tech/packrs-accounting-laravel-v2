<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parcels entered in the DMS from the label photos clients post in WhatsApp.
 *
 *   label_entry_settings   one row per company: off, practice or live
 *   label_clients          a WhatsApp group, the DMS client it is, and how
 *                          that client's parcels go
 *   label_photos           every photo that was looked at, so none is read twice
 *   label_parcels          each label: what it says, what was decided and why,
 *                          and the DMS number once it is in
 *
 * Off until an admin switches it on. Labels are deleted after 45 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('label_entry_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            // off, practice (nothing is entered) or live
            $table->string('mode', 10)->default('off');
            $table->foreignUuid('mode_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('mode_changed_at')->nullable();
            // The branch and weight every parcel is entered with.
            $table->string('branch_id', 20)->nullable();
            $table->string('from_location_id', 20)->nullable();
            $table->unsignedSmallInteger('max_per_run')->default(40);
            // The DMS form's own lists, as last read: clients, branches and towns.
            $table->json('form_lists')->nullable();
            $table->dateTime('run_requested_at')->nullable();
            $table->dateTime('last_run_at')->nullable();
            $table->string('last_run_note', 500)->nullable();
            $table->dateTime('last_photo_at')->nullable();
            $table->timestamps();
        });

        Schema::create('label_clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('chat_key', 80);
            $table->string('chat_name', 200)->nullable();
            $table->string('dms_vendor_id', 20)->nullable();
            $table->string('dms_vendor_name')->nullable();
            // The two ways nearly every client has. Off: they send it another way.
            $table->boolean('inside_by_packrs')->default(true);
            $table->boolean('outside_by_ncm')->default(true);
            // home, branch or normal_branch, for a label that doesn't say.
            $table->string('outside_delivery', 20)->nullable();
            $table->unsignedInteger('charge')->nullable();
            $table->boolean('by_hand')->default(false);
            $table->foreignUuid('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'chat_key'], 'label_clients_company_chat_uniq');
        });

        Schema::create('label_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('label_client_id')->constrained('label_clients')->cascadeOnDelete();
            $table->string('photo_key', 120);
            // The same picture posted again has the same one.
            $table->string('file_hash', 100)->nullable();
            $table->dateTime('posted_at');
            $table->unsignedSmallInteger('labels')->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'photo_key'], 'label_photos_company_key_uniq');
            $table->index(['company_id', 'posted_at'], 'label_photos_posted_idx');
            $table->index(['company_id', 'file_hash'], 'label_photos_hash_idx');
        });

        Schema::create('label_parcels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('label_client_id')->constrained('label_clients')->cascadeOnDelete();
            $table->foreignUuid('label_photo_id')->constrained('label_photos')->cascadeOnDelete();
            $table->unsignedSmallInteger('bag');
            $table->dateTime('posted_at');
            // What the label says, both looks, as the reader sent it.
            $table->json('label');
            $table->string('customer_name', 120)->nullable();
            $table->string('phone', 15)->nullable();
            $table->string('second_phone', 15)->nullable();
            $table->string('address', 300)->nullable();
            // See LabelParcel for the states.
            $table->string('state', 12)->default('new');
            $table->string('reason', 500)->nullable();
            // What was decided.
            $table->string('side', 10)->nullable();
            $table->string('town_id', 20)->nullable();
            $table->string('town', 80)->nullable();
            $table->string('delivery_type', 40)->nullable();
            $table->unsignedInteger('amount')->nullable();
            $table->string('package_number', 40)->nullable();
            $table->dateTime('entered_at')->nullable();
            // Practice: how it compares with what the office typed.
            $table->json('compared')->nullable();
            $table->foreignUuid('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['label_photo_id', 'bag'], 'label_parcels_photo_bag_uniq');
            $table->index(['company_id', 'state', 'posted_at'], 'label_parcels_state_idx');
            $table->index(['company_id', 'phone'], 'label_parcels_phone_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('label_parcels');
        Schema::dropIfExists('label_photos');
        Schema::dropIfExists('label_clients');
        Schema::dropIfExists('label_entry_settings');
    }
};
