<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A one-time link for pairing another system to this one.
 *
 * Connecting a vendor's shop currently means an operator reading a 64-character
 * token off a screen and typing it into another app's settings. That is where
 * credentials get pasted into chat threads, emailed, and left in a ticket
 * forever.
 *
 * Instead: generate a short-lived, single-use setup token, hand over the link,
 * and let the other system exchange it once for the real credential. The
 * long-lived secret never travels in a URL, the link is worthless after it is
 * claimed, and a link that leaks expires on its own.
 *
 *   setup_token             the pairing code (not the credential)
 *   setup_token_expires_at  after which it is refused
 *   setup_claimed_at        stamped on first exchange; a second is refused
 *   setup_claimed_ip        who took it, for when someone asks
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->string('setup_token', 64)->nullable()->unique()->after('signing_secret');
            $table->timestamp('setup_token_expires_at')->nullable()->after('setup_token');
            $table->timestamp('setup_claimed_at')->nullable()->after('setup_token_expires_at');
            $table->string('setup_claimed_ip', 45)->nullable()->after('setup_claimed_at');
        });
    }

    public function down(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropColumn([
                'setup_token',
                'setup_token_expires_at',
                'setup_claimed_at',
                'setup_claimed_ip',
            ]);
        });
    }
};
