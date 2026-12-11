<?php

use PHPUnit\Framework\TestCase;

class StylesheetTest extends TestCase
{
    // A rule that paints a background must also set its text colour, or a dark theme's light body text lands on it.
    public function testEveryBadgeBackgroundSetsItsOwnColour()
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/modmenu.css');
        preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);

        $checked = 0;
        foreach ($rules as [, $selector, $body]) {
            if (str_contains($selector, 'modmenu-badge') && preg_match('/(^|;)\s*background(-color)?\s*:/', $body)) {
                $checked++;
                $this->assertMatchesRegularExpression('/(^|;)\s*color\s*:/', $body, trim($selector).' sets a background without a text colour');
            }
        }
        $this->assertGreaterThan(0, $checked);
    }

    // Lists nested in a Sources-page card (bound / unbound plugins) keep their bullets inside the card's border.
    public function testListsInsideACardAreIndentedPastItsBorder()
    {
        foreach ($this->rules() as [, $selector, $body]) {
            if (in_array('.modmenu-sources .modmenu-card ul', array_map('trim', explode(',', $selector)), true)) {
                $this->assertMatchesRegularExpression('/(^|;)\s*padding-left\s*:\s*[1-9]/', $body);
                return;
            }
        }
        $this->fail('no .modmenu-sources .modmenu-card ul rule');
    }

    private function rules(): array
    {
        preg_match_all('/([^{}]+)\{([^}]*)\}/', file_get_contents(__DIR__.'/../Assets/css/modmenu.css'), $rules, PREG_SET_ORDER);
        return $rules;
    }

    // A callout that paints a tinted background needs an edge and a readable text colour in both themes.
    public function testEveryCalloutBackgroundSetsABorderAndAColour()
    {
        $checked = 0;
        foreach ($this->rules() as [, $selector, $body]) {
            if (preg_match('/modmenu-(callout|dep)/', $selector) && preg_match('/(^|;)\s*background(-color)?\s*:/', $body)) {
                $checked++;
                $this->assertMatchesRegularExpression('/(^|;)\s*border(-left)?\s*:/', $body, trim($selector).' sets a background without a border');
                $this->assertMatchesRegularExpression('/(^|;)\s*color\s*:/', $body, trim($selector).' sets a background without a text colour');
            }
        }
        $this->assertGreaterThanOrEqual(4, $checked, 'required, conflict, met and outdated callouts all paint a background');
    }

    /** Body of the background rule for a callout modifier. */
    private function calloutRule(string $modifier): string
    {
        foreach ($this->rules() as [, $selector, $body]) {
            if (trim($selector) === '.' . $modifier && str_contains($body, 'background')) {
                return $body;
            }
        }
        $this->fail("no background rule for .$modifier");
    }

    /** Body of the rule colouring a callout modifier's icon. */
    private function iconRule(string $modifier): string
    {
        foreach ($this->rules() as [, $selector, $body]) {
            if (preg_match('/^\.' . preg_quote($modifier, '/') . '\s*>\s*\.fa$/', trim($selector))) {
                return $body;
            }
        }
        $this->fail("no icon rule for .$modifier > .fa");
    }

    public function testEveryRequirementCalloutHasALeftAccentAndInheritsText()
    {
        foreach (['modmenu-dep--required', 'modmenu-dep--conflict', 'modmenu-dep--met', 'modmenu-dep--outdated'] as $modifier) {
            $body = $this->calloutRule($modifier);
            $this->assertMatchesRegularExpression('/border-left\s*:\s*3px/', $body, $modifier);
            $this->assertMatchesRegularExpression('/(^|;)\s*color\s*:\s*inherit/', $body, $modifier . ' keeps the theme foreground');
        }
    }

    public function testMetCalloutIsGreen()
    {
        $body = $this->calloutRule('modmenu-dep--met');
        $this->assertMatchesRegularExpression('/background\s*:\s*color-mix\(in srgb, var\(--success,[^)]+\) 10%, transparent\)/', $body);
        $this->assertMatchesRegularExpression('/border\s*:\s*1px solid color-mix\(in srgb, var\(--success,[^)]+\) 35%, transparent\)/', $body);
        $this->assertMatchesRegularExpression('/border-left\s*:\s*3px solid var\(--success,/', $body);
        $this->assertMatchesRegularExpression('/color\s*:\s*var\(--success,/', $this->iconRule('modmenu-dep--met'));
    }

    public function testOutdatedCalloutReusesTheConflictAmber()
    {
        $strip = static fn (string $b) => preg_replace('/\s+/', '', $b);
        $this->assertSame($strip($this->calloutRule('modmenu-dep--conflict')), $strip($this->calloutRule('modmenu-dep--outdated')));
        $this->assertSame($strip($this->iconRule('modmenu-dep--conflict')), $strip($this->iconRule('modmenu-dep--outdated')));
    }

    public function testScreenshotThumbnailsAre16By10Covers()
    {
        foreach ($this->rules() as [, $selector, $body]) {
            if (trim($selector) === '.modmenu-shot') {
                $this->assertMatchesRegularExpression('/aspect-ratio\s*:\s*16\s*\/\s*10/', $body);
                $this->assertMatchesRegularExpression('/object-fit\s*:\s*cover/', $body);
                return;
            }
        }
        $this->fail('no .modmenu-shot rule');
    }

    // Long callout text grows beside its icon instead of wrapping onto its own row and stranding the icon.
    public function testCalloutTextGrowsBesideItsIcon()
    {
        $span = $this->rule('.modmenu-callout > span');
        $this->assertMatchesRegularExpression('/flex\s*:\s*1 1 \d/', $span);
        $this->assertMatchesRegularExpression('/min-width\s*:\s*0/', $span);
        $this->assertMatchesRegularExpression('/align-items\s*:\s*flex-start/', $this->rule('.modmenu-callout'));
    }

    /** Body of the first rule whose selector is exactly $selector, outside any media query. */
    private function rule(string $selector): string
    {
        foreach ($this->rules() as [, $sel, $body]) {
            if (trim(preg_replace('#/\*.*?\*/#s', '', $sel)) === $selector) {
                return $body;
            }
        }
        $this->fail("no $selector rule");
    }

    public function testToolbarWrapsItsControls()
    {
        $body = $this->rule('.modmenu-toolbar');
        $this->assertMatchesRegularExpression('/display\s*:\s*flex/', $body);
        $this->assertMatchesRegularExpression('/flex-wrap\s*:\s*wrap/', $body);
    }

    public function testHiddenToolbarStaysHiddenDespiteDisplayFlex()
    {
        $this->assertMatchesRegularExpression('/display\s*:\s*none/', $this->rule('.modmenu-toolbar[hidden]'));
    }

    public function testHiddenCardsStayHiddenDespiteHarborRecordLayout(): void
    {
        $this->assertMatchesRegularExpression('/display\s*:\s*none/', $this->rule('.modmenu-card[hidden]'));
    }

    public function testToolbarControlsStackFullWidthOnPhones()
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/modmenu.css');
        $media = '/@media\s*\(\s*max-width\s*:\s*600px\s*\)\s*\{((?:[^{}]*\{[^{}]*\})+)\s*\}/';
        $this->assertSame(1, preg_match($media, $css, $match));
        $this->assertMatchesRegularExpression(
            '/\.modmenu-toolbar__field\s*\{[^}]*flex\s*:\s*1 1 100%/',
            $match[1]
        );
        $this->assertMatchesRegularExpression(
            '/:where\(\.modmenu-toolbar input,\s*\.modmenu-toolbar select\)\s*\{\s*width\s*:\s*100%\s*;?\s*\}/',
            $match[1]
        );
    }

    public function testToolbarSearchHasAFullWidthFallbackTheKitCanOverride(): void
    {
        $this->assertMatchesRegularExpression(
            '/(^|;)\s*width\s*:\s*100%\s*(;|$)/',
            $this->rule(':where(.modmenu-toolbar__search)')
        );
    }

    public function testToolbarInputsCannotOverflowThePage()
    {
        $this->assertMatchesRegularExpression('/min-width\s*:\s*0/', $this->rule('.modmenu-toolbar__field'));
        // The toolbar is a grid item in Harbor's section body: without this, a one-line chip row on phones widens the page.
        $this->assertMatchesRegularExpression('/min-width\s*:\s*0/', $this->rule('.modmenu-toolbar'));
        $this->assertMatchesRegularExpression('/max-width\s*:\s*100%/', $this->rule('.modmenu-toolbar input, .modmenu-toolbar select'));
    }

    public function testCategoryBadgeUsesThemeTokens()
    {
        $body = $this->rule('.modmenu-category');
        // A neutral chip surface: --muted is a tinted colour in the default preset.
        $this->assertMatchesRegularExpression('/background\s*:\s*var\(--secondary/', $body);
        $this->assertMatchesRegularExpression('/(^|;)\s*color\s*:\s*var\(--muted-foreground/', $body);
    }

    public function testPrivateBadgeUsesBlueInBothHarborThemes(): void
    {
        $body = $this->rule('.modmenu-badge--private');
        $this->assertMatchesRegularExpression('/background\s*:\s*var\(--chart-1,\s*#2a78d6\)/', $body);
        $this->assertMatchesRegularExpression('/(^|;)\s*color\s*:\s*black\s*;/', $body);
    }

    public function testVisuallyHiddenLabelsStayReadable()
    {
        $body = $this->rule('.modmenu-sr-only');
        $this->assertMatchesRegularExpression('/position\s*:\s*absolute/', $body);
        $this->assertMatchesRegularExpression('/clip\s*:\s*rect\(0/', $body);
    }

    // Item 5 of 1.9: no card-in-card. A record inside a list is a row; the section is the one card.
    public function testCardsInsideARecordListAreFlatRows(): void
    {
        $body = $this->rule('[data-slot="record-list"] > .modmenu-card');
        $this->assertMatchesRegularExpression('/(^|;)\s*border\s*:\s*0\s*;/', $body);
        $this->assertMatchesRegularExpression('/(^|;)\s*margin\s*:\s*0\s*;/', $body);
        $this->assertMatchesRegularExpression('/(^|;)\s*border-radius\s*:\s*0\s*;/', $body);
    }

    public function testHeroHasAFixedHeight(): void
    {
        $this->assertMatchesRegularExpression('/(^|;)\s*height\s*:\s*var\(--modmenu-hero-h,\s*340px\)/', $this->rule('.modmenu-hero'));
    }

    public function testHiddenBadgesStayHiddenDespiteInlineBlock(): void
    {
        $this->assertMatchesRegularExpression('/display\s*:\s*none/', $this->rule('.modmenu-badge[hidden]'));
    }

    // Harbor's record grid is two columns at the same specificity; the row with a checkbox needs three.
    public function testRowsWithACheckboxOutrankHarborsTwoColumnGrid(): void
    {
        $this->assertMatchesRegularExpression('/grid-template-columns\s*:\s*auto minmax\(0, 1fr\) auto/', $this->rule('[data-slot="record-list"].modmenu-cards > .modmenu-card'));
    }
}
