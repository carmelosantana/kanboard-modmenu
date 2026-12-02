<?php
/*
 * The filter and sort toolbar for Installed and Browse. Rendered hidden; modmenu.js
 * reveals it and filters/sorts the .modmenu-card rows by their data-* attributes.
 * $sorts: value => label, first is the default. $directions: value => default direction.
 * $statuses: value => label for the Status filter. $category_counts: Browse only.
 * $sources: labels; the Source filter shows only when there are two or more.
 * $source_dynamic: render it hidden anyway, for the script to fill (Installed).
 */
$categoryCounts = $category_counts ?? null;
$sourceLabels = $sources ?? [];
?>
<div class="modmenu-toolbar" hidden>
    <div class="modmenu-toolbar__field modmenu-toolbar__field--search" data-slot="setting" data-width="lg" data-stack>
        <label for="modmenu-search" class="modmenu-sr-only"><?= t('Search plugins') ?></label>
        <p class="form-help modmenu-sr-only" data-part="desc" id="modmenu-search-desc"><?= t('Search by name, description, author or category.') ?></p>
        <div data-part="control">
            <input type="search" id="modmenu-search" class="modmenu-toolbar__search" placeholder="<?= t('Search plugins') ?>" autocomplete="off" aria-describedby="modmenu-search-desc">
        </div>
    </div>
    <div class="modmenu-toolbar__field" data-slot="setting" data-width="sm" data-stack>
        <label for="modmenu-status" class="modmenu-sr-only"><?= t('Status') ?></label>
        <p class="form-help modmenu-sr-only" data-part="desc" id="modmenu-status-desc"><?= t('Filter by install status.') ?></p>
        <div data-part="control">
            <select id="modmenu-status" aria-describedby="modmenu-status-desc" class="modmenu-toolbar__filter" data-filter="status">
                <option value="all"><?= t('Any status') ?></option>
                <?php foreach ($statuses as $value => $label): ?>
                    <option value="<?= $this->text->e($value) ?>"><?= $this->text->e($label) ?></option>
                <?php endforeach ?>
            </select>
        </div>
    </div>
    <div class="modmenu-toolbar__field" data-slot="setting" data-width="sm" data-stack>
        <label for="modmenu-state" class="modmenu-sr-only"><?= t('State') ?></label>
        <p class="form-help modmenu-sr-only" data-part="desc" id="modmenu-state-desc"><?= t('Filter by enabled, disabled or conflicting plugins.') ?></p>
        <div data-part="control">
            <select id="modmenu-state" aria-describedby="modmenu-state-desc" class="modmenu-toolbar__filter" data-filter="state">
                <option value="all"><?= t('Any state') ?></option>
                <option value="enabled"><?= t('Enabled') ?></option>
                <option value="disabled"><?= t('Disabled') ?></option>
                <option value="conflict"><?= t('Conflict') ?></option>
            </select>
        </div>
    </div>
    <?php if (count($sourceLabels) >= 2 || ! empty($source_dynamic)): ?>
        <div class="modmenu-toolbar__field modmenu-toolbar__field--source" data-slot="setting" data-width="sm" data-stack<?= count($sourceLabels) >= 2 ? '' : ' hidden' ?>>
            <label for="modmenu-source" class="modmenu-sr-only"><?= t('Source') ?></label>
            <p class="form-help modmenu-sr-only" data-part="desc" id="modmenu-source-desc"><?= t('Filter by the source that lists the plugin.') ?></p>
            <div data-part="control">
                <select id="modmenu-source" aria-describedby="modmenu-source-desc" class="modmenu-toolbar__filter" data-filter="source">
                    <option value="all"><?= t('Any source') ?></option>
                    <?php foreach ($sourceLabels as $label): ?>
                        <option value="<?= $this->text->e($label) ?>"><?= $this->text->e($label) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
        </div>
    <?php endif ?>
    <div class="modmenu-toolbar__field" data-slot="setting" data-width="sm" data-stack>
        <label for="modmenu-sort" class="modmenu-sr-only"><?= t('Sort by') ?></label>
        <p class="form-help modmenu-sr-only" data-part="desc" id="modmenu-sort-desc"><?= t('Choose the order of the results.') ?></p>
        <div data-part="control" class="modmenu-sortgrp">
            <select id="modmenu-sort" aria-describedby="modmenu-sort-desc" class="modmenu-toolbar__sort">
                <?php $first = true; foreach ($sorts as $value => $label): ?>
                    <option value="<?= $this->text->e($value) ?>" data-dir="<?= $this->text->e($directions[$value]) ?>"<?= $first ? ' selected' : '' ?>><?= $this->text->e($label) ?></option>
                <?php $first = false; endforeach ?>
            </select>
            <?php $dir = $directions[array_key_first($sorts)]; $dirLabel = $dir === 'asc' ? t('Ascending') : t('Descending'); ?>
            <button type="button" id="modmenu-dir" class="btn modmenu-dir" data-dir="<?= $dir ?>" aria-label="<?= $dirLabel ?>" title="<?= $dirLabel ?>" data-asc="<?= t('Ascending') ?>" data-desc="<?= t('Descending') ?>"><span aria-hidden="true"><?= $dir === 'asc' ? '↑' : '↓' ?></span></button>
        </div>
    </div>
    <?php if ($categoryCounts !== null): ?>
        <div class="modmenu-toolbar__chips">
            <span id="modmenu-category-label" class="modmenu-sr-only"><?= t('Category') ?></span>
            <div id="modmenu-category" class="modmenu-chips" role="group" aria-labelledby="modmenu-category-label">
                <button type="button" class="modmenu-chip" data-category="" aria-pressed="true"><?= t('All') ?> <span class="modmenu-chip__n"><?= (int) array_sum($categoryCounts) ?></span></button>
                <?php foreach ($categoryCounts as $category => $n): ?>
                    <button type="button" class="modmenu-chip" data-category="<?= $this->text->e((string) $category) ?>" aria-pressed="false"><?= $this->text->e((string) $category) ?> <span class="modmenu-chip__n"><?= (int) $n ?></span></button>
                <?php endforeach ?>
            </div>
        </div>
    <?php endif ?>
    <p class="modmenu-toolbar__count">
        <span aria-live="polite" data-format="<?= $this->text->e(t('Showing %s of %s', '{shown}', '{total}')) ?>"><?= t('Showing %s of %s', $total, $total) ?></span>
        <button type="button" class="modmenu-linkbtn modmenu-select-shown" hidden><?= t('Select all shown') ?></button>
        <button type="button" class="modmenu-linkbtn modmenu-clear-filters" hidden><?= t('Clear filters') ?></button>
    </p>
</div><!-- /modmenu-toolbar -->
<p class="modmenu-empty" hidden><?= t('No plugins match.') ?></p>
