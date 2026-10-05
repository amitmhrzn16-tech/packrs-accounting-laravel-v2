<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\User;
use App\Services\Dms\ScrapingDmsClient;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * A rejected sign-in names the credential to go and fix.
 *
 * The panel's answer arrived as reported: "Incorrect e-mail, mobile number, or
 * password", on a vendor login. That is the panel saying the pair was not
 * accepted, and it is as far as the panel can help — it cannot know which of
 * the several credentials on a connection was tried, nor which of them is
 * wrong.
 *
 * This code can. Under `vendor_key` the sync borrows whichever active vendor
 * account has a username, ordered by name, so "a vendor account's sign-in was
 * rejected" left somebody opening rows one at a time looking for the wrong one.
 * And two of the ordinary causes are visible from here with certainty rather
 * than guesswork: an identifier that could never be what the form asks for,
 * and whitespace carried in on a paste.
 *
 * None of this makes a wrong password right. It makes the next step one step.
 */
class DmsRejectedLoginNamesTheCredentialTest extends TestCase
{
    use RefreshDatabase;

    private DmsSyncConfig $config;

    private string $date = '2026-09-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'dms-reject@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $admin->id,
        ]);

        $this->config = DmsSyncConfig::create([
            'company_id' => $company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'ops@packrscourier.com.np',
            'dms_password' => 's3cret',
            'branch_id' => '1',
            'branch_name' => 'Head Office',
            'sync_enabled' => true,
        ]);
    }

    /**
     * The live form, including the label it puts on the identifier field and
     * the alert it renders on a rejection.
     */
    private function loginPage(string $placeholder = 'E-mail / Mobile Number'): string
    {
        return '<html><body><form action="/dmsadmin/account/userLogin" method="post">'
            .'<input class="form-control" placeholder="'.$placeholder.'" name="username" type="text">'
            .'<input type="password" name="password">'
            .'<input type="hidden" name="csrf_test_name" value="abc123token">'
            .'</form></body></html>';
    }

    /** What the panel sends back when it says no: the form again, plus an alert. */
    private function rejectedPage(string $placeholder = 'E-mail / Mobile Number'): string
    {
        return '<html><body>'
            .'<div class="alert alert-danger" role="alert">Incorrect e-mail, mobile number, or password.</div>'
            .'<form action="/dmsadmin/account/userLogin" method="post">'
            .'<input class="form-control" placeholder="'.$placeholder.'" name="username" type="text">'
            .'<input type="password" name="password">'
            .'</form></body></html>';
    }

    private function fakeRejection(string $placeholder = 'E-mail / Mobile Number'): void
    {
        $login = $this->loginPage($placeholder);
        $rejected = $this->rejectedPage($placeholder);

        Http::fake(function ($request) use ($login, $rejected) {
            return str_contains($request->url(), 'userLogin')
                ? Http::response($rejected, 200)
                : Http::response($login, 200);
        });
    }

    /** @return string the message of the rejection the fetch threw */
    private function rejectionFrom(?DmsVendorAccount $vendor = null): string
    {
        try {
            app(ScrapingDmsClient::class)->fetchPackages(
                $this->config->fresh(), $this->date, $this->date, $vendor,
            );
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('The rejected sign-in did not throw.');
    }

    private function vendorAccount(array $attributes = []): DmsVendorAccount
    {
        return DmsVendorAccount::create(array_merge([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'naari',
            'vendor_name' => 'Naari Nepal',
            'username' => 'naari@example.test',
            'password' => 'naari-pass',
            'is_active' => true,
        ], $attributes));
    }

    // ── Whose login ─────────────────────────────────────────────────────────

    public function test_a_rejected_vendor_login_names_the_vendor_account(): void
    {
        $this->fakeRejection();
        $this->config->update(['auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY]);

        $why = $this->rejectionFrom($this->vendorAccount());

        $this->assertStringContainsString('Naari Nepal', $why);
        $this->assertStringContainsString('naari@example.test', $why);
        // And that it is not the connection's own, so nobody re-types that one.
        $this->assertStringContainsString("not the connection's own", $why);
    }

    /**
     * The borrowed login is named too.
     *
     * With no username on the connection, `vendor_key` signs in with whichever
     * active vendor account has one — a row the operator never chose for this
     * and has no reason to suspect.
     */
    public function test_a_borrowed_vendor_login_names_the_row_it_was_borrowed_from(): void
    {
        $this->fakeRejection();
        $this->config->update([
            'dms_username' => null,
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);
        $this->vendorAccount(['vendor_name' => 'Zebra Shop', 'dms_vendor_ref' => 'zebra']);
        $this->vendorAccount(['vendor_name' => 'Amorelle', 'dms_vendor_ref' => 'amorelle',
            'username' => 'amorelle@example.test']);

        $why = $this->rejectionFrom();

        // Ordered by vendor_name, so Amorelle is the one that signed.
        $this->assertStringContainsString('Amorelle', $why);
        $this->assertStringNotContainsString('Zebra Shop', $why);
    }

    /** The connection's own sign-in still reads as the connection's own. */
    public function test_a_rejected_connection_login_does_not_blame_a_vendor(): void
    {
        $this->fakeRejection();

        $why = $this->rejectionFrom();

        $this->assertStringContainsString("the connection's own sign-in", $why);
        $this->assertStringNotContainsString('vendor account', $why);
    }

    /** The panel's own words survive, because they are the only first-hand ones. */
    public function test_the_panels_own_wording_is_quoted(): void
    {
        $this->fakeRejection();

        $why = $this->rejectionFrom();

        $this->assertStringContainsString('Incorrect e-mail, mobile number, or password.', $why);
        $this->assertStringContainsString('E-mail / Mobile Number', $why);
    }

    // ── What cannot possibly work ───────────────────────────────────────────

    /**
     * A user id in a field the form says must be an e-mail or a number.
     *
     * This is certain, not suspected: no password makes `packrs` acceptable to
     * a form that asks for an e-mail address or a mobile number. Saying so is
     * the difference between one thing to change and a password re-typed twice.
     */
    public function test_an_identifier_that_cannot_be_what_the_form_asks_is_called_out(): void
    {
        $this->fakeRejection();
        $this->config->update(['dms_username' => 'packrs']);

        $why = $this->rejectionFrom();

        $this->assertStringContainsString('neither an e-mail address nor a mobile number', $why);
        $this->assertStringContainsString('user id or a shop code', $why);
    }

    /** An e-mail address is the shape asked for, so nothing is alleged. */
    public function test_an_email_identifier_draws_no_complaint(): void
    {
        $this->fakeRejection();

        $why = $this->rejectionFrom();

        $this->assertStringNotContainsString('neither an e-mail address', $why);
    }

    /** So is a mobile number, which has no @ in it. */
    public function test_a_mobile_number_draws_no_complaint(): void
    {
        $this->fakeRejection();
        $this->config->update(['dms_username' => '+977 9801234567']);

        $why = $this->rejectionFrom();

        $this->assertStringNotContainsString('neither an e-mail address', $why);
    }

    /**
     * A panel asking for something else gets no opinion.
     *
     * Accusing a correct credential is the failure this message exists to
     * prevent, so the check only speaks where the form's own label lets it.
     */
    public function test_a_form_asking_for_a_username_is_not_second_guessed(): void
    {
        $this->fakeRejection('Username');
        $this->config->update(['dms_username' => 'packrs']);

        $why = $this->rejectionFrom();

        $this->assertStringNotContainsString('neither an e-mail address', $why);
    }

    // ── What a paste brings with it ─────────────────────────────────────────

    public function test_whitespace_around_the_password_is_reported(): void
    {
        $this->fakeRejection();
        $this->config->update(['dms_password' => "s3cret\n"]);

        $why = $this->rejectionFrom();

        $this->assertStringContainsString('begins or ends with a space or a line break', $why);
    }

    /**
     * And the password is still sent exactly as saved.
     *
     * Trimming it would be guessing at somebody's secret: a password that
     * really does end in a space would become unenterable, with nothing to say
     * why. So that one is reported, never altered.
     */
    public function test_the_password_is_sent_byte_for_byte(): void
    {
        $this->fakeRejection();
        $this->config->update(['dms_password' => "s3cret\n"]);

        $this->rejectionFrom();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'userLogin')
            && $r['password'] === "s3cret\n");
    }

    /** A clean password is not accused of anything. */
    public function test_a_clean_password_draws_no_complaint(): void
    {
        $this->fakeRejection();

        $why = $this->rejectionFrom();

        $this->assertStringNotContainsString('begins or ends with a space', $why);
    }

    /**
     * The identifier, unlike the password, is trimmed before it is sent.
     *
     * Nobody's sign-in begins or ends with a space, so sending one is only ever
     * a paste artefact — and the panel answers it exactly as it answers a wrong
     * password, which sends somebody to re-type a credential that was right.
     */
    public function test_the_identifier_is_trimmed_before_it_is_sent(): void
    {
        $this->fakeRejection();
        $this->config->update(['dms_username' => "  ops@packrscourier.com.np \n"]);

        $this->rejectionFrom();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'userLogin')
            && $r['username'] === 'ops@packrscourier.com.np');
    }

    // ── One rule for whose credential signs ─────────────────────────────────

    /**
     * The COD report signs in the way the packages sync does.
     *
     * It asked the config for a username and nothing else, so on a `vendor_key`
     * connection — one whose login lives on a vendor row, which is what the
     * mode means — the report refused before sending anything, with "No DMS
     * username is configured", while the packages sync against the very same
     * connection signed in perfectly well.
     */
    public function test_the_cod_report_borrows_a_vendor_login_like_the_sync_does(): void
    {
        $this->fakeRejection();
        $this->config->update([
            'dms_username' => null,
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);
        $this->vendorAccount(['username' => 'naari@example.test']);

        try {
            app(ScrapingDmsClient::class)->fetchCodReport(
                $this->config->fresh(), $this->date, $this->date,
            );
            $this->fail('The rejected sign-in did not throw.');
        } catch (RuntimeException $e) {
            // It got as far as being rejected, which is the point: before this
            // it never sent anything at all.
            $this->assertStringContainsString('rejected', $e->getMessage());
            $this->assertStringNotContainsString('No DMS username is configured', $e->getMessage());
        }

        Http::assertSent(fn ($r) => str_contains($r->url(), 'userLogin')
            && $r['username'] === 'naari@example.test');
    }

    // ── The column that could not hold the credential ───────────────────────

    /**
     * The password column stays able to hold an encrypted credential.
     *
     * Not a fix in this change — I went looking for one and found it already
     * made. dms_sync_configs.dms_password was the last encrypted column still
     * varchar(255), and 2026_09_03_000001 widened it to text, with the same
     * arithmetic I had just re-derived: a 31-character password encrypts to 228
     * bytes and a 32-character one to 256, one over the limit.
     *
     * Kept as a guard, because nothing pinned it. The column had been narrow
     * for a year with a cast layered on top, which is how it got missed the
     * first time, and `->change()` in some later migration could narrow it
     * again just as quietly.
     *
     * Asserted against the schema rather than by saving a long value: SQLite
     * ignores a VARCHAR's length, so a round-trip test would pass just as
     * happily on the broken column and guard nothing.
     */
    public function test_the_password_column_can_hold_a_ciphertext(): void
    {
        $types = [];
        foreach (Schema::getColumns('dms_sync_configs') as $column) {
            $types[$column['name']] = $column['type_name'] ?? $column['type'];
        }

        $this->assertSame('text', $types['dms_password']);
        // Its siblings, so the next secret added has somewhere to look.
        $this->assertSame('text', $types['dms_api_key']);
    }

    /**
     * And a long password round-trips through the cast.
     *
     * Weaker than the schema check above, kept for what it does cover: that
     * encrypting, storing and decrypting a long credential is sound in itself.
     */
    public function test_a_long_password_survives_the_round_trip(): void
    {
        foreach ([32, 48, 64, 120] as $length) {
            $password = str_repeat('p', $length);

            $this->config->update(['dms_password' => $password]);

            $this->assertSame(
                $password,
                $this->config->fresh()->dms_password,
                "a {$length}-character password did not survive the round trip",
            );
        }
    }
}
