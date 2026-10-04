<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DocumentTemplate;
use App\Models\GeneratedDocument;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Documents\DocumentRenderer;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\DocumentTemplateSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The document builder: preset templates, the fields that vary, and the role
 * presets that fill the one clause which differs by post.
 *
 * The employment agreement is not wording I wrote. It is lifted from the
 * seventeen agreements Kumari Express already issues — fifty-nine of seventy-two
 * paragraphs were identical across all of them, and the thirteen that varied are
 * the placeholders. So the test that matters most is that filling it in
 * reproduces what one of those real agreements says.
 */
class DocumentBuilderTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class, DocumentTemplateSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'docs-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Kumari Express Pvt. Ltd.',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'staff', 'payroll'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        foreach (['documents', 'staff', 'salary'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }
    }

    private function templateId(string $key): string
    {
        return DocumentTemplate::where('key', $key)->firstOrFail()->id;
    }

    /** The real values from one of the seventeen signed agreements. */
    private function aashra(): array
    {
        return [
            'employee_name' => 'Aashra Dangol',
            'parent_relation' => 'daughter',
            'parent_name' => 'Ashok Dangol',
            'citizenship_no' => '27-01-77-00986',
            'current_address' => 'Handigaun, Kathmandu',
            'permanent_address' => 'Naxal, Kathmandu',
            'mobile' => '9849560551',
            'email' => 'aashra456@gmail.com',
            'guarantor_name' => 'Ashok Dangol',
            'guarantor_relation' => 'Father',
            'designation' => 'Accountant',
            'agreement_date_en' => '10 July 2026',
            'agreement_date_bs_en' => '26 Ashadh 2083',
            'agreement_date_bs_np' => '2083 साल असार 26 गते',
            'agreement_date_en_np' => '2026 जुलाई 10',
        ];
    }

    // ===================== The templates =====================

    public function test_the_shipped_templates_are_offered(): void
    {
        $data = $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents/templates")
            ->assertOk()
            ->json('data');

        $keys = array_column($data, 'key');
        $this->assertContains('employment_agreement', $keys);
        $this->assertContains('ncell_sim_reissue', $keys);
    }

    /** All seven posts the real agreements cover are offered as presets. */
    public function test_every_role_in_the_real_agreements_is_a_preset(): void
    {
        $data = $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents/templates")
            ->assertOk()
            ->json('data');

        $agreement = collect($data)->firstWhere('key', 'employment_agreement');

        $this->assertEqualsCanonicalizing([
            'Accountant',
            'CS Admin',
            'Delivery Rider',
            'Business Development Manager',
            'Pickup Rider',
            'Marketing Manager',
            'Customer Support Manager',
        ], $agreement['presets']['duties']);
    }

    /**
     * The Ncell letter is marked a draft, and the screen is told so.
     *
     * It was written from scratch rather than taken from a real letter, and a
     * legal-ish document nobody has checked must not look as settled as one
     * lifted from seventeen signed originals.
     */
    public function test_the_ncell_letter_is_flagged_as_a_draft(): void
    {
        $data = $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents/templates")
            ->assertOk()
            ->json('data');

        $this->assertTrue(collect($data)->firstWhere('key', 'ncell_sim_reissue')['is_draft']);
        $this->assertFalse(collect($data)->firstWhere('key', 'employment_agreement')['is_draft']);
    }

    /** Every placeholder the body uses is a field the form asks for. */
    public function test_no_placeholder_is_missing_from_the_form(): void
    {
        $renderer = new DocumentRenderer;

        foreach (DocumentTemplate::all() as $template) {
            $asked = array_column($template->fields ?? [], 'key');
            $used = $renderer->placeholders($template->body_html);

            // A placeholder with no field is a blank rule nobody can fill in,
            // and it would print as one with no way to notice.
            $this->assertSame(
                [],
                array_values(array_diff($used, $asked)),
                "{$template->key} uses placeholders the form never asks for",
            );
        }
    }

    /** And every preset block the body uses has presets defined. */
    public function test_every_block_has_presets(): void
    {
        $renderer = new DocumentRenderer;

        foreach (DocumentTemplate::all() as $template) {
            foreach ($renderer->blockNames($template->body_html) as $block) {
                $this->assertArrayHasKey(
                    $block,
                    $template->presets ?? [],
                    "{$template->key} uses block {$block} with nothing to put in it",
                );
            }
        }
    }

    // ===================== Rendering =====================

    /**
     * The one that matters: filling the template reproduces the real agreement.
     */
    public function test_it_reproduces_a_real_agreement(): void
    {
        $html = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents/preview", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])
            ->assertOk()
            ->json('body_html');

        // The parties, exactly as the signed copy words them.
        $this->assertStringContainsString(
            'Aashra Dangol, daughter of Ashok Dangol, Citizenship No. 27-01-77-00986',
            $html,
        );
        $this->assertStringContainsString('Current Address: Handigaun, Kathmandu', $html);
        $this->assertStringContainsString('Permanent Address: Naxal, Kathmandu', $html);
        $this->assertStringContainsString('Ashok Dangol (Father)', $html);

        // The post, in both the English and the Nepali clause.
        $this->assertStringContainsString('to the post of Accountant on a regular employment basis', $html);
        $this->assertStringContainsString('“Accountant” पदमा नियुक्त गरेको छ', $html);

        // The accountant's duties and not a rider's.
        $this->assertStringContainsString('Maintain day-to-day books of account, COD settlements', $html);
        $this->assertStringNotContainsString('obtain proof of delivery', $html);

        // The fixed legal boilerplate is all still there.
        $this->assertStringContainsString('Labour Act, 2074', $html);
        $this->assertStringContainsString('11% of basic remuneration shall be deducted', $html);
        $this->assertStringContainsString('NPR 19,550 per month', $html);
    }

    /** Choosing a different post swaps the duties clause and nothing else. */
    public function test_the_post_chooses_the_duties_clause(): void
    {
        $rider = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents/preview", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => ['designation' => 'Delivery Rider'] + $this->aashra(),
                'presets' => ['duties' => 'Delivery Rider'],
            ])
            ->assertOk()
            ->json('body_html');

        $this->assertStringContainsString('obtain proof of delivery', $rider);
        $this->assertStringContainsString('Maintain a valid driving licence', $rider);
        $this->assertStringNotContainsString('Prepare VAT records', $rider);
        // Still the same agreement underneath.
        $this->assertStringContainsString('Labour Act, 2074', $rider);
    }

    /**
     * Salary reaches both clauses, Western in one and Devanagari in the other.
     *
     * Every one of the seventeen left this blank to be written in by hand.
     * Filling it is the point of the exercise.
     */
    public function test_salary_prints_in_both_scripts(): void
    {
        $html = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents/preview", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => [
                    'salary_gross' => '25000',
                    'salary_basic' => '20000',
                    'salary_allowance' => '5000',
                ] + $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])
            ->assertOk()
            ->json('body_html');

        $this->assertStringContainsString('gross monthly remuneration of NPR 25,000', $html);
        $this->assertStringContainsString('basic remuneration NPR 20,000 + allowances NPR 5,000', $html);
        $this->assertStringContainsString('कुल पारिश्रमिक रु. २५,०००', $html);
        $this->assertStringContainsString('आधारभूत पारिश्रमिक रु. २०,००० + भत्ता रु. ५,०००', $html);
    }

    /** Left empty, the salary prints the rule the real agreements print. */
    public function test_an_unfilled_salary_prints_the_same_blank_rule(): void
    {
        $html = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents/preview", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])
            ->assertOk()
            ->json('body_html');

        $this->assertStringContainsString('NPR '.DocumentRenderer::BLANK, $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    /** Nothing ever prints a raw placeholder, however little is filled in. */
    public function test_a_nearly_empty_form_still_prints_no_placeholders(): void
    {
        foreach (DocumentTemplate::all() as $template) {
            $html = $this->actingAs($this->admin)
                ->postJson("{$this->base}/documents/preview", [
                    'template_id' => $template->id,
                    'values' => [],
                    'presets' => [],
                ])
                ->assertOk()
                ->json('body_html');

            $this->assertStringNotContainsString('{{', $html, "{$template->key} leaked a placeholder");
        }
    }

    /**
     * The Nepali clause prints Devanagari digits.
     *
     * The field help says the digits convert themselves, and the template was
     * missing the filter that does it — a promise the document did not keep,
     * and the sort of thing that only shows up by reading the rendered page.
     */
    public function test_the_nepali_date_clause_uses_devanagari_digits(): void
    {
        $html = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents/preview", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])
            ->assertOk()
            ->json('body_html');

        $this->assertStringContainsString('मिति २०८३ साल असार २६ गते (२०२६ जुलाई १०)', $html);
        // The English clause keeps Western digits, as the signed copies do.
        $this->assertStringContainsString('made on 10 July 2026 (26 Ashadh 2083)', $html);
    }

    // ===================== Line for line =====================

    /**
     * The whole rendered document, compared line for line against the signed
     * original.
     *
     * This is the check that was missing, and the reason it matters: the duties
     * extraction had taken the clause's lead-in sentence as its first line,
     * which shifted every English/Nepali pair by one — each bullet carried the
     * translation of the previous bullet, English sat in the Nepali slot, and
     * the last Nepali line fell off the end.
     *
     * Every test here passed anyway, because they all asserted that phrases
     * were present rather than that the document was right. A document builder
     * for contracts needs one test that reads the whole thing.
     *
     * @return list<string>
     */
    private function fixtureLines(string $name): array
    {
        $path = dirname(__DIR__).'/Fixtures/agreements/'.$name.'.txt';
        $this->assertFileExists($path);

        return array_values(array_filter(
            array_map('trim', explode("\n", file_get_contents($path))),
            fn ($l) => $l !== '',
        ));
    }

    /** The rendered body as paragraphs, the way Word counts them. */
    private function renderedLines(array $values, array $presets): array
    {
        $html = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents/preview", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => $values,
                'presets' => $presets,
            ])
            ->assertOk()
            ->json('body_html');

        $text = preg_replace('#</(p|h1|h2|h3|h4|li)>#', "\n", $html);
        $text = preg_replace('#<br\s*/?>#', "\n", $text);
        $text = strip_tags($text);

        return array_values(array_filter(
            array_map(fn ($l) => trim(html_entity_decode($l, ENT_QUOTES | ENT_HTML5)), explode("\n", $text)),
            fn ($l) => $l !== '',
        ));
    }

    /** The Accountant's, with three duty pairs. */
    public function test_it_renders_aashras_agreement_line_for_line(): void
    {
        $this->assertSame(
            $this->fixtureLines('aashra_dangol'),
            $this->renderedLines($this->aashra(), ['duties' => 'Accountant']),
        );
    }

    /**
     * And the Delivery Rider's, with five pairs — a different duties block, so
     * one fixture could not have caught a mistake in the pairing alone.
     */
    public function test_it_renders_anishs_agreement_line_for_line(): void
    {
        $this->assertSame(
            $this->fixtureLines('anish_dhungana'),
            $this->renderedLines([
                'employee_name' => 'Anish Dhungana',
                'parent_relation' => 'son',
                'parent_name' => 'Shiva Dhungana',
                'citizenship_no' => '23017700171',
                'current_address' => 'Jarankhu, Kathmandu',
                'permanent_address' => 'Rasuwa',
                'mobile' => '9848849006',
                'email' => 'anishdhungana58@gmail.com',
                'guarantor_name' => 'Shiva Dhungana',
                'guarantor_relation' => 'Father',
                'guarantor_mobile' => '9848959116',
                'designation' => 'Delivery Rider',
                'agreement_date_en' => '10 July 2026',
                'agreement_date_bs_en' => '26 Ashadh 2083',
                'agreement_date_bs_np' => '2083 साल असार 26 गते',
                'agreement_date_en_np' => '2026 जुलाई 10',
            ], ['duties' => 'Delivery Rider']),
        );
    }

    /**
     * Every role's duties alternate English, Nepali, English, Nepali.
     *
     * The shift that broke the pairing would fail this for all seven at once,
     * without needing a signed original for each.
     */
    public function test_every_roles_duties_pair_english_with_its_own_nepali(): void
    {
        $presets = DocumentTemplate::where('key', 'employment_agreement')
            ->firstOrFail()
            ->presets['duties'];

        foreach ($presets as $role => $block) {
            preg_match_all('#<span class="en">(.*?)</span><br><span class="np">(.*?)</span>#s', $block, $m, PREG_SET_ORDER);

            $this->assertNotEmpty($m, "{$role} has no duty pairs");

            foreach ($m as $i => $pair) {
                [, $en, $np] = $pair;
                // Devanagari in the Nepali half and none in the English half.
                $this->assertDoesNotMatchRegularExpression(
                    '/[\x{0900}-\x{097F}]/u', $en,
                    "{$role} pair {$i}: Nepali text in the English slot",
                );
                $this->assertMatchesRegularExpression(
                    '/[\x{0900}-\x{097F}]/u', $np,
                    "{$role} pair {$i}: no Nepali translation",
                );
            }
        }
    }

    /** The lead-in sentence appears once, not once per duties block. */
    public function test_the_duties_lead_in_appears_exactly_once(): void
    {
        $html = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents/preview", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])
            ->assertOk()
            ->json('body_html');

        $this->assertSame(
            1,
            substr_count($html, 'shall diligently perform the following duties'),
        );
    }

    // ===================== Issuing =====================

    public function test_saving_keeps_the_body_as_issued(): void
    {
        $id = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => ['salary_gross' => '25000'] + $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])
            ->assertCreated()
            ->json('id');

        $doc = GeneratedDocument::findOrFail($id);
        $this->assertStringContainsString('Aashra Dangol', $doc->body_html);
        $this->assertSame('Employment Agreement — Aashra Dangol', $doc->title);
        $this->assertSame('Aashra Dangol', $doc->subject_name);
    }

    /**
     * Editing the template afterwards does not rewrite an issued agreement.
     *
     * A signed contract is a record of what two people agreed on a date. If
     * improving the preset's wording changed it, the record would be a
     * reconstruction, and nobody would know which version was signed.
     */
    public function test_improving_the_template_does_not_change_an_issued_document(): void
    {
        $id = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])
            ->assertCreated()
            ->json('id');

        DocumentTemplate::where('key', 'employment_agreement')
            ->update(['body_html' => '<p>Completely different wording.</p>']);

        $body = $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents/{$id}")
            ->assertOk()
            ->json('body_html');

        $this->assertStringContainsString('Aashra Dangol', $body);
        $this->assertStringNotContainsString('Completely different wording', $body);
    }

    /** A required field left empty is refused on save, though a preview is fine. */
    public function test_saving_without_a_required_field_is_refused(): void
    {
        $payload = [
            'template_id' => $this->templateId('employment_agreement'),
            'values' => ['employee_name' => 'Someone'],
            'presets' => ['duties' => 'Accountant'],
        ];

        // A half-filled preview is what a preview is for.
        $this->actingAs($this->admin)->postJson("{$this->base}/documents/preview", $payload)->assertOk();

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents", $payload)
            ->assertStatus(422);

        $this->assertNotEmpty($res->json('missing'));
        $this->assertStringContainsString('Post / designation', (string) $res->json('message'));
    }

    public function test_the_list_shows_issued_documents_without_their_bodies(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/documents", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])->assertCreated();

        $row = $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents")
            ->assertOk()
            ->json('data.0');

        $this->assertSame('Aashra Dangol', $row['subject_name']);
        // A few kilobytes each and the list never shows it.
        $this->assertArrayNotHasKey('body_html', $row);
    }

    public function test_another_companys_documents_stay_invisible(): void
    {
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        GeneratedDocument::create([
            'company_id' => $other->id,
            'template_key' => 'employment_agreement',
            'template_name' => 'Employment Agreement',
            'title' => 'Theirs',
            'body_html' => '<p>theirs</p>',
        ]);

        $this->assertSame(
            0,
            $this->actingAs($this->admin)->getJson("{$this->base}/documents")->assertOk()->json('total'),
        );
    }

    // ===================== Prefill =====================

    /**
     * What the payroll already knows is not typed again.
     *
     * And only what it knows: Staff has no citizenship number or permanent
     * address, so those stay blank rather than being invented from a column
     * that does not exist.
     */
    public function test_prefill_uses_the_payroll_record(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Anish Dhungana',
            'position' => 'Delivery Rider',
            'phone' => '9848849006',
            'email' => 'anishdhungana58@gmail.com',
            'address' => 'Jarankhu, Kathmandu',
            'salary' => 20000,
            'join_date' => '2026-07-01',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents/prefill/{$staff->id}")
            ->assertOk();

        $this->assertSame('Anish Dhungana', $res->json('values.employee_name'));
        $this->assertSame('Delivery Rider', $res->json('values.designation'));
        $this->assertSame('20000', $res->json('values.salary_gross'));
        $this->assertSame('Jarankhu, Kathmandu', $res->json('values.current_address'));
        // The post picks the duties preset without a second choice.
        $this->assertSame('Delivery Rider', $res->json('suggested_presets.duties'));
    }

    /**
     * The citizenship number and permanent address now come from the record.
     *
     * The agreement names the citizenship number twice — the parties clause and
     * again above the signature — and tells a current address from a permanent
     * one. The payroll held neither, so they were typed in afresh for every
     * contract and looked up on paper each time.
     */
    public function test_prefill_carries_the_citizenship_number_and_both_addresses(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Aashra Dangol',
            'position' => 'Accountant',
            'citizenship_no' => '27-01-77-00986',
            'address' => 'Handigaun, Kathmandu',
            'permanent_address' => 'Naxal, Kathmandu',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents/prefill/{$staff->id}")
            ->assertOk();

        $this->assertSame('27-01-77-00986', $res->json('values.citizenship_no'));
        $this->assertSame('Handigaun, Kathmandu', $res->json('values.current_address'));
        $this->assertSame('Naxal, Kathmandu', $res->json('values.permanent_address'));
        // The Ncell letter names a holder rather than an employee.
        $this->assertSame('Aashra Dangol', $res->json('values.holder_name'));
        $this->assertSame('27-01-77-00986', $res->json('values.holder_citizenship'));
    }

    /** A record with neither still leaves them blank rather than guessing. */
    public function test_prefill_leaves_unknown_details_blank(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'No Details',
            'position' => 'Accountant',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents/prefill/{$staff->id}")
            ->assertOk();

        $this->assertNull($res->json('values.citizenship_no'));
        $this->assertNull($res->json('values.permanent_address'));
    }

    // ===================== Access =====================

    public function test_issuing_needs_more_than_a_view_grant(): void
    {
        $viewer = User::create([
            'name' => 'Viewer', 'email' => 'docs-viewer@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $viewer->id,
            'role' => 'staff',
        ]);
        CompanyUserModule::create([
            'company_id' => $this->company->id,
            'user_id' => $viewer->id,
            'module_key' => 'documents',
            'action' => 'view',
        ]);

        $this->actingAs($viewer)->getJson("{$this->base}/documents/templates")->assertOk();

        $this->actingAs($viewer)
            ->postJson("{$this->base}/documents", [
                'template_id' => $this->templateId('employment_agreement'),
                'values' => $this->aashra(),
                'presets' => ['duties' => 'Accountant'],
            ])
            ->assertForbidden();
    }

    public function test_the_module_gates_the_screen(): void
    {
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'documents'],
            ['enabled' => false],
        );

        $this->actingAs($this->admin)->getJson("{$this->base}/documents/templates")->assertNotFound();
    }

    /** `templates` is not swallowed by the /documents/{id} route. */
    public function test_templates_is_not_read_as_a_document_id(): void
    {
        $this->actingAs($this->admin)
            ->getJson("{$this->base}/documents/templates")
            ->assertOk()
            ->assertJsonStructure(['data']);
    }
}
