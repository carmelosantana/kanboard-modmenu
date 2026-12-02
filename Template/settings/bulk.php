<?php
/*
 * The bulk bar: checkboxes elsewhere on the page join it through form="modmenu-bulk".
 * Without JS it is a plain form at the end of the list; modmenu.js turns it into a
 * sticky bar that shows only while something is ticked.
 */
?>
<form id="modmenu-bulk" class="modmenu-bulk" method="post" action="<?= $this->url->href('ModMenuController', 'applySelected', ['plugin' => 'ModMenu']) ?>" aria-label="<?= t('Selected plugins') ?>">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="back" value="<?= $this->text->e($back) ?>">
    <strong class="modmenu-bulk__count" aria-live="polite" data-format="<?= $this->text->e(t('%s selected', '{n}')) ?>"></strong>
    <button type="button" class="modmenu-bulk__clear" hidden><?= t('Clear') ?></button>
    <span class="modmenu-bulk__grow"></span>
    <button type="submit" class="btn btn-blue modmenu-bulk__go"><?= $this->text->e($label) ?></button>
</form>
