<?php

namespace Database\Seeders;

use App\Models\DocumentTemplate;
use Illuminate\Database\Seeder;

/**
 * The document templates shipped with the app.
 *
 * The employment agreement is not written here, it is lifted from the seventeen
 * signed agreements Kumari Express already issues — same clauses, same bilingual
 * pairs, same wording. Fifty-nine of its seventy-two paragraphs were identical
 * across all seventeen; those are the template. The thirteen that varied are the
 * placeholders, and the duties block is the one region that varies by post,
 * which is what the role presets are.
 *
 * Nothing in the legal text is invented. Where a figure was left as a rule to
 * write on — the salary, which every one of the seventeen left blank — the
 * placeholder prints the same rule when no value is given, so a template filled
 * in halfway is the document they already use.
 *
 * Re-running is safe: templates are matched on their key and updated, so
 * improving the wording here reaches every company. An already-issued document
 * keeps its own rendered copy and is untouched.
 */
class DocumentTemplateSeeder extends Seeder
{
    public function run(): void
    {
        DocumentTemplate::updateOrCreate(
            ['company_id' => null, 'key' => 'employment_agreement'],
            [
                'name' => 'Employment Agreement',
                'category' => 'HR',
                'description' => 'Bilingual (English/Nepali) employment agreement under the Labour Act, 2074. '
                    .'Pick the post to fill the duties clause.',
                'is_draft' => false,
                'fields' => self::employmentFields(),
                'presets' => ['duties' => self::dutiesByRole()],
                'body_html' => self::employmentBody(),
            ],
        );

        DocumentTemplate::updateOrCreate(
            ['company_id' => null, 'key' => 'ncell_sim_reissue'],
            [
                'name' => 'Ncell SIM Reissue Request',
                'category' => 'Admin',
                'description' => 'Request to Ncell to reissue a company SIM. DRAFT — the wording has not been '
                    .'checked against what Ncell accepts; correct it before relying on it.',
                // Flagged, and the flag is shown on the screen. This one was
                // written from scratch rather than taken from a real letter,
                // and a legal-ish document nobody has checked should not look
                // as settled as one lifted from seventeen signed originals.
                'is_draft' => true,
                'fields' => self::ncellFields(),
                'presets' => ['reason' => self::ncellReasons()],
                'body_html' => self::ncellBody(),
            ],
        );
    }

    /** @return array<int, array<string, mixed>> */
    private static function employmentFields(): array
    {
        return [
            ['key' => 'employee_name', 'label' => 'Employee name', 'group' => 'Employee', 'required' => true],
            ['key' => 'parent_relation', 'label' => 'Relation to parent', 'group' => 'Employee', 'type' => 'select', 'options' => ['son', 'daughter'], 'required' => true],
            ['key' => 'parent_name', 'label' => "Parent's name", 'group' => 'Employee', 'required' => true],
            ['key' => 'citizenship_no', 'label' => 'Citizenship no.', 'group' => 'Employee'],
            ['key' => 'current_address', 'label' => 'Current address', 'group' => 'Employee'],
            ['key' => 'permanent_address', 'label' => 'Permanent address', 'group' => 'Employee'],
            ['key' => 'mobile', 'label' => 'Mobile', 'group' => 'Employee'],
            ['key' => 'email', 'label' => 'Email', 'group' => 'Employee'],

            ['key' => 'designation', 'label' => 'Post / designation', 'group' => 'Appointment', 'required' => true,
                'help' => 'Printed in both the English and Nepali clauses.'],
            ['key' => 'commencement_date', 'label' => 'Date of commencement', 'group' => 'Appointment',
                'help' => 'Left as a blank rule on the printed page if empty.'],

            ['key' => 'salary_gross', 'label' => 'Gross monthly (NPR)', 'group' => 'Salary', 'type' => 'number',
                'help' => 'Must not be below the NPR 19,550 minimum wage quoted in the clause.'],
            ['key' => 'salary_basic', 'label' => 'Basic (NPR)', 'group' => 'Salary', 'type' => 'number'],
            ['key' => 'salary_allowance', 'label' => 'Allowances (NPR)', 'group' => 'Salary', 'type' => 'number'],

            ['key' => 'guarantor_name', 'label' => 'Guarantor name', 'group' => 'Guarantor'],
            ['key' => 'guarantor_relation', 'label' => 'Guarantor relation', 'group' => 'Guarantor',
                'help' => 'As printed in brackets, e.g. Father.'],
            ['key' => 'guarantor_mobile', 'label' => 'Guarantor mobile', 'group' => 'Guarantor'],

            ['key' => 'agreement_date_en', 'label' => 'Agreement date (AD)', 'group' => 'Dates', 'type' => 'text',
                'help' => 'As it should read, e.g. 10 July 2026.'],
            ['key' => 'agreement_date_bs_en', 'label' => 'Agreement date (BS)', 'group' => 'Dates',
                'help' => 'e.g. 26 Ashadh 2083. Typed rather than converted: a wrong calendar conversion on a '
                    .'signed contract is worse than a field somebody fills in.'],
            ['key' => 'agreement_date_bs_np', 'label' => 'Agreement date (BS, Nepali)', 'group' => 'Dates',
                'help' => 'e.g. 2083 साल असार 26 गते — digits are converted to Devanagari automatically.'],
            ['key' => 'agreement_date_en_np', 'label' => 'Agreement date (AD, Nepali)', 'group' => 'Dates',
                'help' => 'The AD date as the Nepali clause prints it, e.g. 2026 जुलाई 10. The month name is '
                    .'typed because translating it is not arithmetic; the digits convert themselves.'],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function ncellFields(): array
    {
        return [
            ['key' => 'letter_date', 'label' => 'Letter date', 'group' => 'Letter'],
            ['key' => 'ref_no', 'label' => 'Reference no.', 'group' => 'Letter'],
            ['key' => 'mobile_number', 'label' => 'Mobile number', 'group' => 'SIM', 'required' => true],
            ['key' => 'holder_name', 'label' => 'Registered holder', 'group' => 'SIM', 'required' => true],
            ['key' => 'holder_citizenship', 'label' => 'Holder citizenship no.', 'group' => 'SIM'],
            ['key' => 'staff_name', 'label' => 'Staff using the SIM', 'group' => 'SIM'],
            ['key' => 'staff_designation', 'label' => 'Designation', 'group' => 'SIM'],
            ['key' => 'signatory_name', 'label' => 'Signed by', 'group' => 'Letter'],
            ['key' => 'signatory_title', 'label' => 'Signatory title', 'group' => 'Letter'],
        ];
    }

    /** @return array<string, string> */
    private static function ncellReasons(): array
    {
        return [
            'Lost' => '<p>The SIM card was <strong>lost</strong> and cannot be recovered. '
                .'We request its replacement on the same number.</p>'
                .'<p class="np">सिम कार्ड हराएको हुनाले सोही नम्बरमा नयाँ सिम उपलब्ध गराइदिनुहुन अनुरोध छ।</p>',
            'Damaged' => '<p>The SIM card is <strong>damaged</strong> and no longer registers on the network. '
                .'We request its replacement on the same number.</p>'
                .'<p class="np">सिम कार्ड बिग्रेको हुनाले सोही नम्बरमा नयाँ सिम उपलब्ध गराइदिनुहुन अनुरोध छ।</p>',
            'Stolen' => '<p>The handset containing the SIM card was <strong>stolen</strong>. '
                .'We request that the SIM be blocked and reissued on the same number.</p>'
                .'<p class="np">सिम रहेको मोबाइल चोरी भएको हुनाले सिम बन्द गरी सोही नम्बरमा नयाँ सिम उपलब्ध गराइदिनुहुन अनुरोध छ।</p>',
            'Staff handover' => '<p>The staff member who held this SIM has left the Company and the SIM was not '
                .'returned. We request its replacement on the same number so the number stays with the Company.</p>'
                .'<p class="np">यो सिम प्रयोग गर्ने कर्मचारीले कम्पनी छोडेको र सिम फिर्ता नगरेको हुनाले सोही नम्बरमा नयाँ सिम उपलब्ध गराइदिनुहुन अनुरोध छ।</p>',
        ];
    }

    /**
     * The duties clause for each post, as the signed agreements word it.
     *
     * Each list item is one English duty and its own Nepali translation. That
     * pairing was wrong once and worth a note: the extraction took the clause's
     * lead-in sentence ("The Employee shall diligently perform...") as its first
     * line, which shifted every pair by one — so each bullet carried the
     * translation of the previous bullet, English sat in the Nepali slot, and
     * the last Nepali line fell off the end. The lead-in is fixed text in the
     * body and does not belong here.
     *
     * It survived because the tests asserted that phrases were present rather
     * than that pairs matched. DocumentBuilderTest now renders the whole
     * document and compares it line for line against the real agreements, which
     * is the only check that could have caught it.
     *
     * @return array<string, string>
     */
    private static function dutiesByRole(): array
    {
        return [
            "Accountant" => <<<'BLOCK'
            <ul class="doc-duties">
              <li><span class="en">Maintain day-to-day books of account, COD settlements, and bank/Fonepay reconciliations.</span><br><span class="np">दैनिक लेखा, COD भुक्तानी र बैंक/Fonepay हिसाब मिलान गर्ने।</span></li>
              <li><span class="en">Prepare VAT records and support IRD filings; assist in payroll and SSF contribution processing.</span><br><span class="np">मू.अ.कर (VAT) अभिलेख तयार गरी आन्तरिक राजस्व विभागमा दाखिलामा सहयोग गर्ने; तलब र सामाजिक सुरक्षा कोष योगदान प्रशोधनमा सहयोग गर्ने।</span></li>
              <li><span class="en">Handle cash responsibly and report discrepancies immediately to management.</span><br><span class="np">नगद जिम्मेवारीपूर्वक सम्हाल्ने र फरक देखिए तुरुन्त व्यवस्थापनलाई जानकारी दिने।</span></li>
            </ul>
            BLOCK,
            "CS Admin" => <<<'BLOCK'
            <ul class="doc-duties">
              <li><span class="en">Handle customer and vendor inquiries via phone, WhatsApp, and other channels; enter and update orders.</span><br><span class="np">फोन, WhatsApp लगायतका माध्यमबाट ग्राहक र भेन्डरका जिज्ञासा सम्बोधन गर्ने; अर्डर प्रविष्टि र अद्यावधिक गर्ने।</span></li>
              <li><span class="en">Schedule pickups, track deliveries, and provide status updates to customers and vendors.</span><br><span class="np">पिकअप तालिका मिलाउने, डेलिभरी ट्र्याक गर्ने र स्टाटस जानकारी दिने।</span></li>
              <li><span class="en">Support COD reconciliation and maintain accurate records in company systems.</span><br><span class="np">COD हिसाब मिलानमा सहयोग गर्ने र कम्पनी प्रणालीमा अभिलेख दुरुस्त राख्ने।</span></li>
            </ul>
            BLOCK,
            "Delivery Rider" => <<<'BLOCK'
            <ul class="doc-duties">
              <li><span class="en">Collect and deliver parcels safely and on time within assigned routes; obtain proof of delivery.</span><br><span class="np">तोकिएको रुटभित्र पार्सल सुरक्षित र समयमै संकलन/डेलिभरी गर्ने; डेलिभरीको प्रमाण लिने।</span></li>
              <li><span class="en">Collect COD amounts accurately and deposit/hand over the full amount to the Company the same day; any shortfall is recoverable from the Employee and the Guarantor.</span><br><span class="np">COD रकम सही रूपमा संकलन गरी सोही दिन पूर्ण रकम कम्पनीलाई बुझाउने; नपुग रकम कर्मचारी र जमानतकर्ताबाट असुलउपर हुनेछ।</span></li>
              <li><span class="en">Maintain a valid driving licence, vehicle registration (bluebook), vehicle tax, and third-party insurance at all times, and wear a helmet and follow traffic rules.</span><br><span class="np">सधैं मान्य सवारी चालक अनुमतिपत्र, ब्लुबुक, सवारी कर र तेस्रो पक्ष बीमा कायम राख्ने; हेल्मेट लगाई ट्राफिक नियम पालना गर्ने।</span></li>
              <li><span class="en">Handle parcels with care; loss or damage caused by negligence may be recovered as per Company policy and law.</span><br><span class="np">पार्सल होसियारीपूर्वक सम्हाल्ने; लापरवाहीबाट भएको हानि-नोक्सानी कम्पनी नीति र कानुनबमोजिम असुलउपर हुन सक्नेछ।</span></li>
              <li><span class="en">Treat customers respectfully and maintain the Company's professional image.</span><br><span class="np">ग्राहकप्रति सम्मानजनक व्यवहार गरी कम्पनीको व्यावसायिक छवि कायम राख्ने।</span></li>
            </ul>
            BLOCK,
            "Business Development Manager" => <<<'BLOCK'
            <ul class="doc-duties">
              <li><span class="en">Identify, negotiate with, and onboard vendors and corporate clients for courier services.</span><br><span class="np">कुरियर सेवाका लागि भेन्डर तथा कर्पोरेट ग्राहकहरू पहिचान, वार्ता र आबद्ध गर्ने।</span></li>
              <li><span class="en">Grow parcel volume and revenue; prepare partnership proposals and pricing offers within approved limits.</span><br><span class="np">पार्सल संख्या र आम्दानी वृद्धि गर्ने; स्वीकृत सीमाभित्र साझेदारी प्रस्ताव र मूल्य प्रस्ताव तयार गर्ने।</span></li>
              <li><span class="en">Represent the Company professionally in meetings and maintain client relationships and reporting.</span><br><span class="np">बैठकहरूमा कम्पनीको प्रतिनिधित्व गर्ने र ग्राहक सम्बन्ध तथा प्रतिवेदन कायम राख्ने।</span></li>
            </ul>
            BLOCK,
            "Pickup Rider" => <<<'BLOCK'
            <ul class="doc-duties">
              <li><span class="en">Collect and deliver parcels safely and on time within assigned routes; obtain proof of delivery.</span><br><span class="np">तोकिएको रुटभित्र पार्सल सुरक्षित र समयमै संकलन/डेलिभरी गर्ने; डेलिभरीको प्रमाण लिने।</span></li>
              <li><span class="en">Collect COD amounts accurately and deposit/hand over the full amount to the Company the same day; any shortfall is recoverable from the Employee and the Guarantor.</span><br><span class="np">COD रकम सही रूपमा संकलन गरी सोही दिन पूर्ण रकम कम्पनीलाई बुझाउने; नपुग रकम कर्मचारी र जमानतकर्ताबाट असुलउपर हुनेछ।</span></li>
              <li><span class="en">Maintain a valid driving licence, vehicle registration (bluebook), vehicle tax, and third-party insurance at all times, and wear a helmet and follow traffic rules.</span><br><span class="np">सधैं मान्य सवारी चालक अनुमतिपत्र, ब्लुबुक, सवारी कर र तेस्रो पक्ष बीमा कायम राख्ने; हेल्मेट लगाई ट्राफिक नियम पालना गर्ने।</span></li>
              <li><span class="en">Handle parcels with care; loss or damage caused by negligence may be recovered as per Company policy and law.</span><br><span class="np">पार्सल होसियारीपूर्वक सम्हाल्ने; लापरवाहीबाट भएको हानि-नोक्सानी कम्पनी नीति र कानुनबमोजिम असुलउपर हुन सक्नेछ।</span></li>
              <li><span class="en">Treat customers respectfully and maintain the Company's professional image.</span><br><span class="np">ग्राहकप्रति सम्मानजनक व्यवहार गरी कम्पनीको व्यावसायिक छवि कायम राख्ने।</span></li>
            </ul>
            BLOCK,
            "Marketing Manager" => <<<'BLOCK'
            <ul class="doc-duties">
              <li><span class="en">Plan and execute digital and offline marketing campaigns for the Packrs Courier brand.</span><br><span class="np">Packrs Courier ब्रान्डका लागि डिजिटल तथा अफलाइन मार्केटिङ अभियान योजना र कार्यान्वयन गर्ने।</span></li>
              <li><span class="en">Manage social media content, lead generation, and brand communications.</span><br><span class="np">सामाजिक सञ्जाल सामग्री, लिड उत्पादन र ब्रान्ड सञ्चार व्यवस्थापन गर्ने।</span></li>
              <li><span class="en">Track campaign performance and report results to management.</span><br><span class="np">अभियानको प्रगति अनुगमन गरी व्यवस्थापनलाई प्रतिवेदन गर्ने।</span></li>
            </ul>
            BLOCK,
            "Customer Support Manager" => <<<'BLOCK'
            <ul class="doc-duties">
              <li><span class="en">Lead and supervise the customer service team; manage rosters and service quality.</span><br><span class="np">ग्राहक सेवा टोलीको नेतृत्व र सुपरिवेक्षण गर्ने; ड्यूटी तालिका र सेवा गुणस्तर व्यवस्थापन गर्ने।</span></li>
              <li><span class="en">Handle escalated complaints and coordinate between customers, CS admins, and rider dispatch.</span><br><span class="np">जटिल गुनासो समाधान गर्ने र ग्राहक, सीष्स एडमिन र राइडर डिस्प्याचबीच समन्वय गर्ने।</span></li>
              <li><span class="en">Monitor service KPIs and report performance to management.</span><br><span class="np">सेवा सूचकहरू अनुगमन गरी व्यवस्थापनलाई प्रतिवेदन गर्ने।</span></li>
            </ul>
            BLOCK,
        ];
    }

    private static function employmentBody(): string
    {
        return <<<'HTML'
            <h1 class="doc-company">KUMARI EXPRESS PVT. LTD.</h1>
            <p class="doc-letterhead">(Packrs Courier) | Regd. No. 351402/081/082 | PAN/VAT: 621205455</p>
            <p class="doc-letterhead">Hadigaun-5, Kathmandu, Nepal | packrscourier.com.np</p>
            <h2 class="doc-title">EMPLOYMENT AGREEMENT (रोजगार सम्झौता)</h2>
            <p>This Employment Agreement ("Agreement") is made on {{ agreement_date_en }} ({{ agreement_date_bs_en }}) at Kathmandu, Nepal, in accordance with the Labour Act, 2074 (2017) and Labour Rules, 2075 (2018), between:</p>
            <p class="np">यो रोजगार सम्झौता मिति {{ agreement_date_bs_np|np }} ({{ agreement_date_en_np|np }}) का दिन श्रम ऐन, २०७४ र श्रम नियमावली, २०७५ बमोजिम देहायका पक्षहरूबीच सम्पन्न भएको छ:</p>
            <h4 class="doc-section">EMPLOYER</h4>
            <p>Kumari Express Pvt. Ltd., Hadigaun-5, Kathmandu (represented by Mr. Amit Maharjan, Managing Director) – hereinafter the “Company”</p>
            <h4 class="doc-section">EMPLOYEE</h4>
            <p>{{ employee_name }}, {{ parent_relation }} of {{ parent_name }}, Citizenship No. {{ citizenship_no }}, Current Address: {{ current_address }}; Permanent Address: {{ permanent_address }}; Mobile: {{ mobile }}; Email: {{ email }} – hereinafter the “Employee”</p>
            <h4 class="doc-section">GUARANTOR</h4>
            <p>{{ guarantor_name }} ({{ guarantor_relation }}), Mobile: {{ guarantor_mobile }} – hereinafter the “Guarantor”</p>
            <h3 class="doc-section">1. Appointment &amp; Designation  (नियुक्ति र पद)</h3>
            <p>The Company appoints the Employee to the post of {{ designation }} on a regular employment basis. The Employee shall report to the management or such supervisor as the Company designates, and shall be based at the Company's Kathmandu office/service area. Date of commencement: {{ commencement_date }}.</p>
            <p class="np">कम्पनीले कर्मचारीलाई नियमित रोजगारका आधारमा “{{ designation }}” पदमा नियुक्त गरेको छ। कर्मचारी व्यवस्थापन वा तोकिएको सुपरिवाइजरप्रति जवाफदेह हुनेछन्। काम सुरु गर्ने मिति: {{ commencement_date }}।</p>
            <h3 class="doc-section">2. Probation Period  (परीक्षणकाल)</h3>
            <p>The first six (6) months of service shall be a probation period as per Section 12 of the Labour Act, 2074. Upon satisfactory completion, the Employee shall be deemed confirmed in regular service.</p>
            <p class="np">श्रम ऐन, २०७४ को दफा १२ बमोजिम सेवाको पहिलो ६ महिना परीक्षणकाल हुनेछ। सन्तोषजनक रूपमा पूरा भएपछि कर्मचारी नियमित सेवामा स्थायी भएको मानिनेछ।</p>
            <h3 class="doc-section">3. Remuneration &amp; Payment  (पारिश्रमिक र भुक्तानी)</h3>
            <p>The Employee shall receive a gross monthly remuneration of NPR {{ salary_gross|amount }} (basic remuneration NPR {{ salary_basic|amount }} + allowances NPR {{ salary_allowance|amount }}), which shall in no case be less than the Government of Nepal minimum wage of NPR 19,550 per month (effective 1 Shrawan 2082). Salary shall be paid monthly through the banking channel to the Employee's bank account, after statutory deductions (SSF contribution and applicable tax).</p>
            <p class="np">कर्मचारीले मासिक कुल पारिश्रमिक रु. {{ salary_gross|npamount }} (आधारभूत पारिश्रमिक रु. {{ salary_basic|npamount }} + भत्ता रु. {{ salary_allowance|npamount }}) पाउनेछन्, जुन नेपाल सरकारले तोकेको न्यूनतम पारिश्रमिक रु. १९,५५० भन्दा कम हुने छैन। तलब कानुनी कट्टी (सामाजिक सुरक्षा कोष र कर) पछि मासिक रूपमा बैंक खातामार्फत भुक्तानी गरिनेछ।</p>
            <h3 class="doc-section">4. Social Security Fund (SSF)  (सामाजिक सुरक्षा कोष)</h3>
            <p>The Employee shall be enrolled in the Social Security Fund as per the Contribution-Based Social Security Act, 2074. 11% of basic remuneration shall be deducted from the Employee's salary and the Company shall add 20%, and the total 31% shall be deposited in the SSF each month. This covers provident fund, gratuity, medical/maternity, accident, dependent, and old-age schemes.</p>
            <p class="np">योगदानमा आधारित सामाजिक सुरक्षा ऐन, २०७४ बमोजिम कर्मचारीलाई सामाजिक सुरक्षा कोषमा सूचीकृत गरिनेछ। आधारभूत पारिश्रमिकको ११% कर्मचारीको तलबबाट कट्टा गरी कम्पनीले २०% थप गरी जम्मा ३१% मासिक रूपमा कोषमा जम्मा गरिनेछ।</p>
            <h3 class="doc-section">5. Working Hours &amp; Overtime  (कामको समय र अतिरिक्त समय)</h3>
            <p>Working hours shall not exceed 8 hours per day and 48 hours per week, with a 30-minute rest after every 5 hours of work and one paid weekly rest day. Work beyond regular hours shall be voluntary and paid at 1.5 times the regular rate, not exceeding 4 hours a day and 24 hours a week.</p>
            <p class="np">कामको समय दैनिक ८ घण्टा र साप्ताहिक ४८ घण्टाभन्दा बढी हुने छैन; ५ घण्टा कामपछि ३० मिनेट विश्राम र साप्ताहिक एक दिन सवेतन बिदा हुनेछ। अतिरिक्त समयको काम स्वेच्छिक हुनेछ र नियमित दरको डेढ गुणा भुक्तानी गरिनेछ (अधिकतम दैनिक ४ घण्टा, साप्ताहिक २४ घण्टा)।</p>
            <h3 class="doc-section">6. Leave &amp; Holidays  (बिदा र सार्वजनिक बिदा)</h3>
            <p>The Employee is entitled to leave as per the Labour Act, 2074 and Labour Rules, 2075: 13 days of public holidays per year (14 for female employees), annual/home leave of 1 day per 20 days worked, 12 days of fully paid sick leave, 60 days fully paid maternity leave (within 14 weeks), 15 days paternity leave, and 13 days mourning leave.</p>
            <p class="np">कर्मचारीले श्रम ऐन, २०७४ र श्रम नियमावली, २०७५ बमोजिम बिदा पाउनेछन्: वार्षिक १३ दिन सार्वजनिक बिदा (महिला कर्मचारीलाई १४ दिन), काम गरेको २० दिनबराबर १ दिन घर बिदा, १२ दिन सवेतन बिरामी बिदा, ६० दिन सवेतन प्रसूति बिदा (१४ हप्ताभित्र), १५ दिन प्रसूति स्याहार बिदा र १३ दिन किरिया बिदा।</p>
            <h3 class="doc-section">7. Festival Allowance  (चाडपर्व खर्च)</h3>
            <p>The Employee shall receive a festival allowance equal to one month's basic remuneration once a year (pro-rata for service of less than one year), as per Section 37 of the Labour Act, 2074.</p>
            <p class="np">श्रम ऐन, २०७४ को दफा ३७ बमोजिम कर्मचारीले वर्षको एक पटक एक महिनाको आधारभूत पारिश्रमिक बराबरको चाडपर्व खर्च पाउनेछन् (एक वर्षभन्दा कम सेवा भए दामासाहीले)।</p>
            <h3 class="doc-section">8. Duties &amp; Responsibilities  (कर्तव्य र जिम्मेवारी)</h3>
            <p>The Employee shall diligently perform the following duties and any other lawful duties assigned by the Company:</p>
            {{# duties }}
            <h3 class="doc-section">9. Code of Conduct, Confidentiality &amp; Company Property  (आचरण, गोपनीयता र कम्पनीको सम्पत्ति)</h3>
            <p>The Employee shall follow Company policies and lawful instructions, shall not disclose customer data, vendor information, pricing, or other confidential business information during or after employment, and shall return all Company property (devices, ID card, uniform, documents, cash) upon separation. Misuse of Company funds or property shall be recoverable from the Employee and the Guarantor and may result in disciplinary and legal action.</p>
            <p class="np">कर्मचारीले कम्पनीका नीति र कानुनी निर्देशन पालना गर्नुपर्नेछ; ग्राहकको तथ्याङ्क, भेन्डर जानकारी, मूल्य लगायतका गोप्य सूचना सेवाकालमा वा त्यसपछि पनि बाहिर गर्ने छैन; र सेवाबाट अलग हुँदा कम्पनीको सम्पूर्ण सम्पत्ति फिर्ता गर्नुपर्नेछ। कम्पनीको रकम वा सम्पत्तिको दुरुपयोग कर्मचारी र जमानतकर्ताबाट असुलउपर हुनेछ।</p>
            <h3 class="doc-section">10. Guarantee  (जमानत)</h3>
            <p>The Guarantor named above guarantees the Employee's honest conduct and undertakes to make good any verified loss of Company cash, parcels, or property caused by the Employee's dishonesty or gross negligence, to the extent permitted by law.</p>
            <p class="np">माथि उल्लेखित जमानतकर्ताले कर्मचारीको इमान्दार आचरणको जमानत लिन्छन् र कर्मचारीको बेइमानी वा गम्भीर लापरवाहीबाट कम्पनीको नगद, पार्सल वा सम्पत्तिमा पुगेको प्रमाणित हानि कानुनले तोकेको हदसम्म बेहोर्न मञ्जुर गर्छन्।</p>
            <h3 class="doc-section">11. Termination &amp; Notice  (सेवा अन्त्य र सूचना)</h3>
            <p>Either party may end this Agreement by giving written notice as per the Labour Act, 2074: up to 4 weeks/30 days depending on the length of service, or payment in lieu of notice. During probation, employment may be ended without assigning reason. Dismissal for misconduct shall follow due inquiry as per law. On separation, the Company shall settle all dues, including encashment of accumulated annual leave, within the statutory period.</p>
            <p class="np">श्रम ऐन, २०७४ बमोजिम सेवा अवधिका आधारमा बढीमा ४ हप्ता/३० दिनसम्मको लिखित सूचना वा सोही बराबरको रकम दिई कुनै पनि पक्षले यो सम्झौता अन्त्य गर्न सक्नेछन्। परीक्षणकालमा कारण नखुलाई सेवा अन्त्य गर्न सकिनेछ। अनुशासनसम्बन्धी कारबाही कानुनबमोजिम छानबिन गरेर मात्र हुनेछ। सेवा अन्त्य हुँदा सञ्चित घर बिदाको रकमसहित सबै हिसाब कानुनी म्यादभित्र फर्छ्योट गरिनेछ।</p>
            <h3 class="doc-section">12. Governing Law &amp; Disputes  (लागू हुने कानुन र विवाद)</h3>
            <p>This Agreement is governed by the laws of Nepal, including the Labour Act, 2074, Labour Rules, 2075, and the Contribution-Based Social Security Act, 2074. Matters not covered here shall be as per prevailing law. Disputes shall first be resolved through mutual discussion, failing which they shall be handled as per the Labour Act.</p>
            <p class="np">यो सम्झौता श्रम ऐन, २०७४, श्रम नियमावली, २०७५ र योगदानमा आधारित सामाजिक सुरक्षा ऐन, २०७४ लगायत नेपालको प्रचलित कानुनबमोजिम हुनेछ। यसमा उल्लेख नभएका विषय प्रचलित कानुनबमोजिम हुनेछ। विवाद पहिले आपसी छलफलबाट र नमिले श्रम ऐनबमोजिम समाधान गरिनेछ।</p>
            <p>IN WITNESS WHEREOF, the parties have signed this Agreement in two original copies, one retained by each party.</p>
            <p class="np">साक्षीको रोहवरमा पक्षहरूले यो सम्झौताका दुई प्रतिमा सहीछाप गरेका छौं।</p>
            <h4 class="doc-section">FOR THE COMPANY</h4>
            <p>Signature: ______________________</p>
            <p>Name: Amit Maharjan</p>
            <p>Managing Director</p>
            <p>Date: ____________  [Company Seal]</p>
            <h4 class="doc-section">EMPLOYEE</h4>
            <p>Signature: ______________________</p>
            <p>Name: {{ employee_name }}</p>
            <p>Citizenship No.: {{ citizenship_no }}</p>
            <p>Date: ____________</p>
            <h4 class="doc-section">GUARANTOR</h4>
            <p>Signature: ______________________</p>
            <p>Name: {{ guarantor_name }}</p>
            <p>Citizenship No.: ____________</p>
            <p>Date: ____________</p>
            HTML;
    }

    private static function ncellBody(): string
    {
        return <<<'HTML'
            <h1 class="doc-company">KUMARI EXPRESS PVT. LTD.</h1>
            <p class="doc-letterhead">(Packrs Courier) | Regd. No. 351402/081/082 | PAN/VAT: 621205455</p>
            <p class="doc-letterhead">Hadigaun-5, Kathmandu, Nepal | packrscourier.com.np</p>
            <p class="doc-meta">Ref: {{ ref_no }}<br>Date: {{ letter_date }}</p>
            <h2 class="doc-title">SUBJECT: REQUEST FOR SIM REPLACEMENT &mdash; {{ mobile_number }}</h2>
            <p>To,<br>Ncell Axiata Limited<br>Customer Service<br>Kathmandu, Nepal</p>
            <p>Dear Sir/Madam,</p>
            <p>The mobile number <strong>{{ mobile_number }}</strong> is registered in the name of
            {{ holder_name }} (Citizenship No. {{ holder_citizenship }}) and is used by this Company for its
            business operations.</p>
            {{# reason }}
            <p>The number is used by {{ staff_name }}, {{ staff_designation }}, in the course of Company work.
            We confirm that the Company bears responsibility for this number and request that the replacement
            SIM be issued against the registered details above.</p>
            <p>A copy of the holder's citizenship certificate and this Company's registration documents are
            enclosed. Please contact the undersigned if anything further is required.</p>
            <p class="np">माथि उल्लेखित नम्बरको सिम प्रतिस्थापन गरी पाउन अनुरोध गर्दछु। आवश्यक कागजात संलग्न छन्।</p>
            <p>Sincerely,</p>
            <p class="doc-sign">Signature: ______________________<br>
            Name: {{ signatory_name }}<br>
            {{ signatory_title }}<br>
            Kumari Express Pvt. Ltd.<br>
            Date: ____________ &nbsp; [Company Seal]</p>
            <p class="doc-enclosure">Enclosed: citizenship copy &middot; company registration &middot; PAN certificate</p>
            HTML;
    }
}
