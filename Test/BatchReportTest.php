<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\ModMenu\Model\BatchReport;

class BatchReportTest extends Base
{
    private const RESULT = [
        'installed' => ['Beta'], 'updated' => ['Alpha'],
        'skipped' => ['Child' => 'Needs Base.'],
        'failed' => ['Gamma' => 'listed as &quot;gamma&quot;'],
    ];

    public function testTextNamesEveryOutcome(): void
    {
        $this->assertSame(
            'Installed 1: Beta. Updated 1: Alpha. Skipped Child (Needs Base.). Could not change Gamma (listed as &quot;gamma&quot;).',
            (new BatchReport())->text(self::RESULT)
        );
    }

    public function testRowsHoldPlainTextPerPlugin(): void
    {
        $this->assertSame([
            ['plugin' => 'Beta', 'outcome' => 'installed', 'message' => ''],
            ['plugin' => 'Alpha', 'outcome' => 'updated', 'message' => ''],
            ['plugin' => 'Child', 'outcome' => 'skipped', 'message' => 'Needs Base.'],
            ['plugin' => 'Gamma', 'outcome' => 'failed', 'message' => 'listed as "gamma"'],
        ], (new BatchReport())->rows(self::RESULT));
    }

    public function testPlainTextCarriesNoPathUrlOrControlCharacter(): void
    {
        $text = BatchReport::plain('Kept in ' . PLUGINS_DIR . '/.old and ' . DATA_DIR . "/x\nfrom https://host/path?token=abc. &lt;b&gt;" . str_repeat('é', 400));

        $this->assertStringStartsWith('Kept in plugins/.old and data/x from [link] <b>', $text);
        $this->assertLessThanOrEqual(300, mb_strlen($text));
        $this->assertSame('a b', BatchReport::plain("a\x00\x1b\u{202E}b"));
    }
}
