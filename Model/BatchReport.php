<?php

namespace Kanboard\Plugin\ModMenu\Model;

/**
 * Words for what PluginManager::applySelected() did. Create it before the run:
 * once ModMenu has replaced itself, this class would load from the new version.
 */
final class BatchReport
{
    private const MAX_MESSAGE = 300;

    /** The flash message, HTML-safe like the reasons it repeats. */
    public function text(array $result): string
    {
        $parts = [];
        if ($result['installed'] !== []) {
            $parts[] = t('Installed %d: %s.', count($result['installed']), implode(', ', $result['installed']));
        }
        if ($result['updated'] !== []) {
            $parts[] = t('Updated %d: %s.', count($result['updated']), implode(', ', $result['updated']));
        }
        if (in_array(PluginManager::SELF, $result['updated'], true)) {
            $version = (string) PluginSwap::readVersion(PLUGINS_DIR . '/' . PluginManager::SELF);
            $parts[] = t('ModMenu updated to %s. The previous copy is removed once the new version has loaded.', $version);
        }
        foreach (['skipped' => 'Skipped %s.', 'failed' => 'Could not change %s.'] as $kind => $format) {
            if ($result[$kind] !== []) {
                $lines = [];
                foreach ($result[$kind] as $plugin => $message) {
                    $lines[] = $plugin . ' (' . $message . ')';
                }
                $parts[] = t($format, implode('; ', $lines));
            }
        }
        return implode(' ', $parts);
    }

    /**
     * One plain-text row per plugin, for a stored change request.
     *
     * @return array<int, array{plugin: string, outcome: string, message: string}>
     */
    public function rows(array $result): array
    {
        $rows = [];
        foreach (['installed', 'updated'] as $outcome) {
            foreach ($result[$outcome] as $plugin) {
                $rows[] = ['plugin' => (string) $plugin, 'outcome' => $outcome, 'message' => ''];
            }
        }
        foreach (['skipped', 'failed'] as $outcome) {
            foreach ($result[$outcome] as $plugin => $message) {
                $rows[] = ['plugin' => (string) $plugin, 'outcome' => $outcome, 'message' => self::plain($message)];
            }
        }
        return $rows;
    }

    /** An HTML-safe message or directory text as one bounded line without markup, server paths or URLs. */
    public static function plain(string $text, int $max = self::MAX_MESSAGE): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace([PLUGINS_DIR, DATA_DIR], ['plugins', 'data'], mb_scrub($text, 'UTF-8'));
        $text = (string) preg_replace('#https?://[^\s"\'<>)]+#i', '[link]', $text);
        $text = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $text));
        return mb_substr($text, 0, $max);
    }
}
