<li <?= $this->app->checkMenuSelection('ModMenuController', '', 'ModMenu') ?: $this->app->checkMenuSelection('UploadController', '', 'ModMenu') ?>>
    <?= $this->url->link(t('ModMenu'), 'ModMenuController', 'show', ['plugin' => 'ModMenu']) ?>
</li>
