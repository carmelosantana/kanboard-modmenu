<?php

namespace Kanboard\Plugin\ModMenu\Test;

use Kanboard\Plugin\ModMenu\Model\LegacyJournal;
use Kanboard\Plugin\ModMenu\Model\OperationJournal;
use Kanboard\Plugin\ModMenu\Test\Fixtures\OperationJournal as OperationJournalV3;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/fixtures/OperationJournalV3.php';

class LegacyJournalTest extends TestCase
{
    private string $root;
    private string $legacyDir;
    private string $keyFile;
    private string $journalDir;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/modmenu-legacy-'.bin2hex(random_bytes(8));
        $this->legacyDir = $this->root.'/legacy';
        $this->keyFile = $this->root.'/.modmenu-journal-key.php';
        $this->journalDir = OperationJournal::journalDir($this->keyFile);
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testV3WithoutMarkerIsQuarantinedNotRun(): void
    {
        $id = $this->beginLegacyMove();
        unlink($this->markerPath($id));

        $this->assertQuarantined($id);
    }

    public function testV3BadMacIsQuarantinedNotRun(): void
    {
        $id = $this->beginLegacyMove();
        $path = $this->legacyDir.'/'.$id.'.json';
        $document = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $document['mac'] = str_repeat('0', 64);
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));

        $this->assertQuarantined($id);
    }

    public function testV3WithWrongMarkerNonceIsQuarantinedNotRun(): void
    {
        $id = $this->beginLegacyMove();
        $other = $this->beginLegacyMove();
        copy($this->markerPath($other), $this->markerPath($id));
        OperationJournalV3::quarantine($this->legacyDir, $other, $this->keyFile);

        $this->assertQuarantined($id);
    }

    public function testStaleV3MarkerWithoutJournalIsRetired(): void
    {
        $stale = $this->beginLegacyMove();
        $fresh = $this->beginLegacyMove();
        unlink($this->legacyDir.'/'.$stale.'.json');
        unlink($this->legacyDir.'/'.$fresh.'.json');
        rmdir($this->legacyDir);
        touch($this->markerPath($stale), time() - 3601);

        $this->assertSame([], LegacyJournal::importAll($this->legacyDir, $this->keyFile, $this->journalDir));

        $this->assertFileDoesNotExist($this->markerPath($stale));
        $this->assertFileExists($this->markerPath($fresh));
        $this->assertSame([], OperationJournal::pending($this->journalDir));
    }

    private function beginLegacyMove(): string
    {
        $previous = OperationJournalV3::pending($this->legacyDir);
        OperationJournalV3::begin($this->legacyDir, ['Alpha'], $this->keyFile)
            ->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);
        return array_values(array_diff(OperationJournalV3::pending($this->legacyDir), $previous))[0];
    }

    private function markerPath(string $id): string
    {
        return $this->root.'/.modmenu-journal-open-'.$id.'.php';
    }

    private function assertQuarantined(string $id): void
    {
        LegacyJournal::importAll($this->legacyDir, $this->keyFile, $this->journalDir);

        $this->assertFileExists($this->legacyDir.'/'.$id.'.invalid');
        $this->assertFileDoesNotExist($this->legacyDir.'/'.$id.'.json');
        $this->assertFileDoesNotExist($this->markerPath($id));
        $this->assertSame([], OperationJournal::pending($this->journalDir));
    }
}
