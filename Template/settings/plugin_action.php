<?php
/* Install or Update for one directory entry ($p), or nothing when neither applies. */
if (empty($p['download']) || ! in_array($p['status'] ?? '', ['available', 'update'], true)) {
    return;
}
$updating = $p['status'] === 'update';
?>
<form method="post" class="modmenu-action"
      action="<?= $this->url->href('ModMenuController', $updating ? 'update' : 'install', ['plugin' => 'ModMenu']) ?>">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="name" value="<?= $this->text->e($p['name']) ?>">
    <input type="hidden" name="archive_url" value="<?= $this->text->e($p['download']) ?>">
    <button type="submit" class="btn btn-blue"><?= $updating ? t('Update') : t('Install') ?></button>
</form>
