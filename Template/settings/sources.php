<div class="page-header"><h2><?= t('ModMenu') ?></h2></div>
<?= $this->render('ModMenu:settings/nav', ['tab' => $tab]) ?>

<div class="modmenu-settings" data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <?php if (! empty($frozen)): ?>
            <?= $this->render('ModMenu:settings/frozen') ?>
        <?php endif ?>
        <p><?= t('ModMenu fetches plugin listings from these directory sources. Add your own to install from another repository.') ?></p>
    </div>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Public sources') ?></h3></header>
        <div data-part="body">
            <div class="modmenu-sources" data-slot="record-list">
                <?php foreach ($sources as $src): ?>
                    <div class="modmenu-card" data-part="record">
                        <div data-part="title">
                            <code><?= $this->text->e($src) ?></code>
                            <?php if ($src === $default_source): ?> <em>(<?= t('default') ?>)</em><?php endif ?>
                        </div>
                    </div>
                <?php endforeach ?>

                <?php if (empty($frozen)): ?>
                    <div data-part="editor">
                        <form method="post" class="modmenu-action"
                              action="<?= $this->url->href('ModMenuController', 'addSource', ['plugin' => 'ModMenu']) ?>">
                            <?= $this->form->csrf() ?>
                            <div data-slot="setting" data-width="lg">
                                <?= $this->form->label(t('Directory URL'), 'url') ?>
                                <p class="form-help" data-part="desc" id="modmenu-url-desc"><?= t('Enter the HTTPS URL of a public plugins.json file.') ?></p>
                                <div data-part="control">
                                    <?= $this->form->text('url', [], [], ['placeholder="https://example.com/plugins.json"', 'aria-describedby="modmenu-url-desc"']) ?>
                                </div>
                            </div>
                            <div class="form-actions">
                                <button type="submit" class="btn btn-blue"><?= t('Add source') ?></button>
                            </div>
                        </form>
                    </div>
                <?php endif ?>
            </div>
        </div>
    </section>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Private sources') ?></h3></header>
        <div data-part="body">
            <p><?= t('Add a site feed from your registry or a private GitHub directory. Use the site token for a registry. For GitHub, use a separate token. ModMenu reads its GitHub token from Vault for each request; the token is never stored by ModMenu. Any plugin running on this server could ask Vault for the same token, so use a read-only fine-grained token limited to the directory and plugin repositories.') ?></p>

            <?php $vaultWording = ['shared' => t('shared with Server'), 'not_shared' => t('not shared with Server'), 'vault_off' => t('Vault off')] ?>
            <div class="modmenu-sources" data-slot="record-list">
                <?php foreach ($private_sources as $src): ?>
                    <div class="modmenu-card" data-part="record">
                        <div>
                            <div data-part="title">
                                <span class="modmenu-badge modmenu-badge--private"><?= t('Private') ?></span>
                                <code><?= $this->text->e($src['url']) ?></code>
                            </div>
                            <div class="modmenu-card__status" data-part="meta">
                                <?= t('Token:') ?> <code><?= $this->text->e($src['token_ref']) ?></code> ·
                                <span class="modmenu-vault modmenu-vault--<?= $this->text->e($src['vault']) ?>"><?= $vaultWording[$src['vault']] ?? t('Vault off') ?></span>
                            </div>

                            <?php if (empty($frozen) && \Kanboard\Plugin\ModMenu\Model\RegistryUrl::source($src['url'])): ?>
                                <form method="post" action="<?= $this->url->href('ModMenuController','registry',['plugin'=>'ModMenu']) ?>">
                                    <?= $this->form->csrf() ?>
                                    <input type="hidden" name="source_id" value="<?= $this->text->e($src['id']) ?>">
                                    <label>Plugin name <input name="name" required></label>
                                    <button name="channel" value="stable">Stable only</button>
                                    <button name="channel" value="dev">Include dev</button>
                                    <button name="channel" value="">Release history</button>
                                </form>
                            <?php endif ?>
                            <?php if (! empty($src['bound'])): ?>
                                <p><?= t('Bound plugins (they update only from this source):') ?></p>
                                <ul>
                                    <?php foreach ($src['bound'] as $name): ?>
                                        <li>
                                            <?= $this->text->e($name) ?>
                                            <div class="modmenu-inline-actions" data-part="actions">
                                                <?= $this->render('ModMenu:settings/private_action', ['action' => 'unbind', 'name' => $name, 'label' => t('Unbind'), 'class' => 'btn']) ?>
                                            </div>
                                        </li>
                                    <?php endforeach ?>
                                </ul>
                            <?php endif ?>

                            <?php if (! empty($src['unbound'])): ?>
                                <p><?= t('Installed plugins this source lists. Adopt one to update it only from this source; dismiss it to keep updating it from public sources.') ?></p>
                                <ul>
                                    <?php foreach ($src['unbound'] as $plugin): ?>
                                        <li>
                                            <?= $this->text->e($plugin['name']) ?>
                                            <?php if (! empty($plugin['also_listed_by'])): ?>
                                                <em><?= t('also listed by %s', $this->text->e(implode(', ', $plugin['also_listed_by']))) ?></em>
                                            <?php endif ?>
                                            <?php if ($plugin['dismissed']): ?><em>(<?= t('dismissed') ?>)</em><?php endif ?>
                                            <div class="modmenu-inline-actions" data-part="actions">
                                                <?= $this->render('ModMenu:settings/private_action', ['action' => 'adopt', 'name' => $plugin['name'], 'source_id' => $src['id'], 'label' => t('Adopt'), 'class' => 'btn btn-blue']) ?>
                                                <?php if (! $plugin['dismissed']): ?>
                                                    <?= $this->render('ModMenu:settings/private_action', ['action' => 'dismiss', 'name' => $plugin['name'], 'source_id' => $src['id'], 'label' => t('Dismiss'), 'class' => 'btn']) ?>
                                                <?php endif ?>
                                            </div>
                                        </li>
                                    <?php endforeach ?>
                                </ul>
                            <?php endif ?>
                        </div>
                    </div>
                <?php endforeach ?>

                <?php foreach ($removed_sources as $src): ?>
                    <div class="modmenu-card" data-part="record">
                        <div>
                            <div data-part="title">
                                <code><?= $this->text->e($src['url']) ?></code> — <?= e('Private source unavailable') ?>
                            </div>
                            <p><?= t('This source was removed. Its plugins do not update until you add it again or unbind them.') ?></p>
                            <ul>
                                <?php foreach ($src['bound'] as $name): ?>
                                    <li>
                                        <?= $this->text->e($name) ?>
                                        <div class="modmenu-inline-actions" data-part="actions">
                                            <?= $this->render('ModMenu:settings/private_action', ['action' => 'unbind', 'name' => $name, 'label' => t('Unbind'), 'class' => 'btn']) ?>
                                        </div>
                                    </li>
                                <?php endforeach ?>
                            </ul>
                        </div>
                    </div>
                <?php endforeach ?>

                <?php if (empty($frozen)): ?>
                    <div data-part="editor">
                        <form method="post" class="modmenu-action"
                              action="<?= $this->url->href('ModMenuController', 'addPrivateSource', ['plugin' => 'ModMenu']) ?>">
                            <?= $this->form->csrf() ?>
                            <div data-slot="setting" data-width="lg">
                                <?= $this->form->label(t('Private directory URL'), 'private_url') ?>
                                <p class="form-help" data-part="desc" id="modmenu-private-url-desc"><?= t('Enter the registry site feed or raw.githubusercontent.com URL ending in plugins.json.') ?></p>
                                <div data-part="control">
                                    <input type="text" name="url" id="form-private_url" placeholder="https://raw.githubusercontent.com/owner/repo/main/plugins.json" aria-describedby="modmenu-private-url-desc">
                                </div>
                            </div>
                            <div data-slot="setting" data-width="lg">
                                <?= $this->form->label(t('Vault reference'), 'token_ref') ?>
                                <p class="form-help" data-part="desc" id="modmenu-token-ref-desc"><?= t('Use the vault:// reference to the site or GitHub token shared with Server.') ?></p>
                                <div data-part="control">
                                    <?= $this->form->text('token_ref', [], [], ['placeholder="vault://…"', 'aria-describedby="modmenu-token-ref-desc"']) ?>
                                </div>
                            </div>
                            <div class="form-actions">
                                <button type="submit" class="btn btn-blue"><?= t('Add private source') ?></button>
                            </div>
                        </form>
                    </div>
                <?php endif ?>
            </div>
        </div>
    </section>

    <section data-slot="settings-section" data-tone="danger" data-own-actions>
        <header><h3><?= t('Remove sources and reset private state') ?></h3></header>
        <div data-part="body">
            <?php if (empty($frozen)): ?>
                <?php foreach ($sources as $src): ?>
                    <div data-slot="setting" data-kind="action" data-width="lg">
                        <span data-part="label"><code><?= $this->text->e($src) ?></code></span>
                        <p class="form-help" data-part="desc"><?= t('Stop browsing and updating from this public directory.') ?></p>
                        <div data-part="control">
                            <?= $this->modal->confirm('trash-o', t('Remove'), 'ModMenuController', 'confirmRemoveSource', ['plugin' => 'ModMenu', 'url' => $src]) ?>
                        </div>
                    </div>
                <?php endforeach ?>
                <?php foreach ($private_sources as $src): ?>
                    <div data-slot="setting" data-kind="action" data-width="lg">
                        <span data-part="label"><code><?= $this->text->e($src['url']) ?></code></span>
                        <p class="form-help" data-part="desc"><?= t('Plugins bound to this private source cannot update until you add it again or unbind them.') ?></p>
                        <div data-part="control">
                            <?= $this->modal->confirm('trash-o', t('Remove'), 'ModMenuController', 'confirmRemoveSource', ['plugin' => 'ModMenu', 'id' => $src['id']]) ?>
                        </div>
                    </div>
                <?php endforeach ?>
            <?php endif ?>
            <div data-slot="setting" data-kind="action" data-width="lg">
                <span data-part="label"><?= t('Private source state') ?></span>
                <p class="form-help" data-part="desc"><?= t('Clear private sources, bindings and dismissals.') ?></p>
                <div data-part="control">
                    <?= $this->url->link(t('Reset private state'), 'ModMenuController', 'resetPrivateState', ['plugin' => 'ModMenu']) ?>
                </div>
            </div>
        </div>
    </section>
</div>
