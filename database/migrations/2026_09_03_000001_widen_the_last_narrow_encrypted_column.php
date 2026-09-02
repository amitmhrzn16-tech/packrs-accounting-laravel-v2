<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `dms_password` was the only encrypted column still varchar(255).
 *
 * Every other secret in the app is `text` — `dms_api_key`, the vendor account's
 * `api_key` and `password`, `signing_secret`, `shop_token`, `api_token`,
 * `portal_password` — because encrypting a short string does not produce a short
 * one. This column predates the encryption (it was added in 2024 holding
 * plaintext) and the cast was layered on later without widening it.
 *
 * Laravel's encryptString wraps the ciphertext in base64-of-JSON carrying iv,
 * value and mac, which costs a fixed ~200 characters and then grows in blocks:
 *
 *     plaintext  1..12 chars -> 200 stored
 *     plaintext 16..24 chars -> 228 stored
 *     plaintext 32..40 chars -> 256 stored   <- one over the limit
 *
 * So a DMS password of 32 characters or more could not be saved at all. The
 * connection runs with `strict` mode on, so MySQL refuses the write rather than
 * truncating it — the save fails with "Data too long for column 'dms_password'"
 * instead of quietly storing something that will never decrypt. Loud, but still
 * a password length nobody should have to discover by hitting it.
 *
 * text, to match every other column holding a secret.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->text('dms_password')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Only reversible while every stored password is short enough to fit.
        // Narrowing a column under a value that overflows it is how this
        // started, so anything too long is left for a human rather than
        // truncated into something that cannot be decrypted.
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('dms_password')->nullable()->change();
        });
    }
};
