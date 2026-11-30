<div class="page-header"><h2><?= t('ModMenu') ?></h2></div>
<?= $this->render('ModMenu:settings/nav', ['tab' => $tab]) ?>

<div class="modmenu-settings" data-slot="settings-page" data-layout="split">
    <?php if (! $is_configured): ?>
        <div data-slot="settings-intro">
            <div class="modmenu-banner"><?= t('Uploads are disabled because ModMenu cannot write to the plugins directory here.') ?></div>
        </div>
    <?php endif ?>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Upload a plugin') ?></h3></header>
        <div data-part="body">
            <form method="post" enctype="multipart/form-data" class="modmenu-action"
                  action="<?= $this->url->href('UploadController', 'upload', ['plugin' => 'ModMenu']) ?>">
                <?= $this->form->csrf() ?>
                <div data-slot="setting" data-kind="action" data-width="lg">
                    <?= $this->form->label(t('Plugin archive (.zip)'), 'plugin') ?>
                    <p class="form-help" data-part="desc" id="modmenu-upload-desc"><?= t('A .zip with one top-level folder holding Plugin.php.') ?></p>
                    <div data-part="control">
                        <input type="file" name="plugin" id="form-plugin" accept=".zip" aria-describedby="modmenu-upload-desc" required>
                        <button type="submit" class="btn btn-blue"<?= $is_configured ? '' : ' disabled' ?>><?= t('Upload and install') ?></button>
                    </div>
                </div>
            </form>
        </div>
    </section>
</div>
