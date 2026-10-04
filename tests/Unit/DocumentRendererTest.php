<?php

namespace Tests\Unit;

use App\Services\Documents\DocumentRenderer;
use PHPUnit\Framework\TestCase;

/**
 * The template language, which is deliberately tiny.
 *
 * These are documents somebody signs, so the useful property of a template is
 * that a person can read it and see what it will say. That stops being true the
 * moment it grows conditionals and loops, so there are none — and what is here
 * had better be exactly right.
 */
class DocumentRendererTest extends TestCase
{
    private DocumentRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->renderer = new DocumentRenderer;
    }

    public function test_it_fills_a_placeholder(): void
    {
        $this->assertSame(
            '<p>Name: Aashra Dangol</p>',
            $this->renderer->render('<p>Name: {{ employee_name }}</p>', ['employee_name' => 'Aashra Dangol']),
        );
    }

    public function test_spacing_inside_the_braces_does_not_matter(): void
    {
        $out = $this->renderer->render('{{name}} {{ name }} {{  name  }}', ['name' => 'X']);

        $this->assertSame('X X X', $out);
    }

    /**
     * An empty field prints a rule, not an empty space.
     *
     * Every one of the seventeen source agreements left the salary as
     * "NPR ______________" to be written in by hand. A template filled in
     * halfway should produce the document they already use.
     */
    public function test_an_empty_value_prints_a_blank_rule(): void
    {
        $out = $this->renderer->render('NPR {{ salary_gross }}', ['salary_gross' => '']);

        $this->assertSame('NPR '.DocumentRenderer::BLANK, $out);
    }

    /**
     * And so does an unknown one — never the raw placeholder.
     *
     * A printed contract reading "{{ salary_gross }}" is worse than one with a
     * space to write in, and both are visible, which is the point.
     */
    public function test_an_unknown_field_prints_a_blank_rule_not_the_placeholder(): void
    {
        $out = $this->renderer->render('NPR {{ nobody_defined_this }}', []);

        $this->assertStringNotContainsString('{{', $out);
        $this->assertSame('NPR '.DocumentRenderer::BLANK, $out);
    }

    /** Values are escaped: a name with an ampersand must not break the page. */
    public function test_values_are_escaped(): void
    {
        $out = $this->renderer->render('{{ n }}', ['n' => 'Ram & Sita <script>alert(1)</script>']);

        $this->assertStringNotContainsString('<script>', $out);
        $this->assertStringContainsString('&amp;', $out);
    }

    // ===================== The Nepali half =====================

    /**
     * Devanagari digits for the Nepali clauses.
     *
     * The source agreements write every figure twice — NPR 25,000 in the
     * English clause and रु. २५,००० in the Nepali one. Western digits in a
     * Nepali sentence are not wrong so much as obviously unfinished, which on
     * something somebody signs matters.
     */
    public function test_np_converts_digits_to_devanagari(): void
    {
        $out = $this->renderer->render('{{ d|np }}', ['d' => '2083 असार 26']);

        $this->assertSame('२०८३ असार २६', $out);
    }

    public function test_npamount_groups_thousands_then_converts(): void
    {
        $this->assertSame('२५,०००', $this->renderer->render('{{ a|npamount }}', ['a' => '25000']));
    }

    public function test_amount_groups_thousands_in_western_digits(): void
    {
        $this->assertSame('25,000', $this->renderer->render('{{ a|amount }}', ['a' => '25000']));
    }

    /** A figure typed with separators already is not mangled. */
    public function test_an_amount_typed_with_separators_still_works(): void
    {
        $this->assertSame('25,000', $this->renderer->render('{{ a|amount }}', ['a' => '25,000']));
        $this->assertSame('२५,०००', $this->renderer->render('{{ a|npamount }}', ['a' => 'NPR 25,000']));
    }

    public function test_paise_are_kept_when_there_are_any(): void
    {
        $this->assertSame('25,000.50', $this->renderer->render('{{ a|amount }}', ['a' => '25000.50']));
        $this->assertSame('25,000', $this->renderer->render('{{ a|amount }}', ['a' => '25000.00']));
    }

    /** Only digits convert — separators and words are left exactly alone. */
    public function test_np_leaves_everything_that_is_not_a_digit(): void
    {
        $out = $this->renderer->render('{{ a|np }}', ['a' => 'रु. 19,550 (NPR)']);

        $this->assertSame('रु. १९,५५० (NPR)', $out);
    }

    // ===================== Preset blocks =====================

    public function test_a_block_is_inserted_as_html(): void
    {
        $out = $this->renderer->render('<div>{{# duties }}</div>', [], ['duties' => '<ul><li>Ride</li></ul>']);

        $this->assertSame('<div><ul><li>Ride</li></ul></div>', $out);
    }

    /**
     * A block with no chosen preset leaves its region empty.
     *
     * Duties from the wrong post are worse than a gap somebody can see.
     */
    public function test_an_unchosen_block_leaves_a_gap_rather_than_guessing(): void
    {
        $out = $this->renderer->render('<div>{{# duties }}</div>', [], []);

        $this->assertSame('<div></div>', $out);
    }

    /** A preset's own text may carry placeholders, and they get filled. */
    public function test_placeholders_inside_a_block_are_filled(): void
    {
        $out = $this->renderer->render(
            '{{# duties }}',
            ['designation' => 'Delivery Rider'],
            ['duties' => '<li>Work as {{ designation }}</li>'],
        );

        $this->assertSame('<li>Work as Delivery Rider</li>', $out);
    }

    // ===================== Introspection =====================

    public function test_it_lists_the_placeholders_a_template_uses(): void
    {
        $found = $this->renderer->placeholders('{{ a }} {{ b|np }} {{ a }} {{# block }}');

        $this->assertSame(['a', 'b'], $found);
    }

    public function test_it_lists_the_blocks_a_template_uses(): void
    {
        $this->assertSame(['duties'], $this->renderer->blockNames('x {{# duties }} {{ a }}'));
    }
}
