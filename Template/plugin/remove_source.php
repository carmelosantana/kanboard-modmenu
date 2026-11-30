<div class="page-header"><h2><?= t('Remove source') ?></h2></div>
<div class="confirm">
    <p class="alert alert-info"><?= t('Do you really want to remove "%s"?', $this->text->e($url)) ?></p>
    <?php if ($id !== ''): ?>
        <p><?= t('Plugins bound to this source cannot update until you add it again or unbind them.') ?></p>
    <?php endif ?>
    <form method="post" class="modmenu-action"
          action="<?= $this->url->href('ModMenuController', $id === '' ? 'removeSource' : 'removePrivateSource', ['plugin' => 'ModMenu']) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="confirmed" value="1">
        <?php if ($id === ''): ?>
            <input type="hidden" name="url" value="<?= $this->text->e($url) ?>">
        <?php else: ?>
            <input type="hidden" name="id" value="<?= $this->text->e($id) ?>">
        <?php endif ?>
        <div class="form-actions">
            <button type="submit" class="btn btn-red"><?= t('Yes, remove it') ?></button>
            <?= t('or') ?> <?= $this->url->link(t('cancel'), 'ModMenuController', 'sources', ['plugin' => 'ModMenu'], false, 'close-popover') ?>
        </div>
    </form>
</div>
