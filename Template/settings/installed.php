<div class="page-header"><h2><?= t('ModMenu') ?></h2></div>
<?= $this->render('ModMenu:settings/nav', ['tab' => $tab]) ?>

<div class="modmenu-settings" data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <?= $this->render('ModMenu:settings/pending_requests', ['requests' => $pending_requests ?? []]) ?>
        <?php if (! $is_configured): ?>
            <?= $this->render('ModMenu:settings/not_configured', ['reason' => $not_configured_reason]) ?>
        <?php endif ?>

        <?php if ($plugin_installer_enabled): ?>
            <p class="alert alert-warning"><?= $this->text->e(t('Kanboard\'s built-in plugin installer is also on (PLUGIN_INSTALLER = true). It doesn\'t share ModMenu\'s locks, so don\'t use both at the same time.')) ?></p>
        <?php else: ?>
            <p class="alert alert-info"><?= $this->text->e(t('Kanboard\'s built-in plugin installer is off (PLUGIN_INSTALLER = false, the default). ModMenu is a separate installer for administrators: it keeps working while the plugins folder is writable and the PHP zip extension is loaded.')) ?></p>
        <?php endif ?>
    </div>

    <section data-slot="settings-section" data-own-actions>
        <header>
            <h3><?= t('Installed plugins') ?></h3>
            <?php if ($is_configured): ?>
                <form class="modmenu-update-all" method="post" action="<?= $this->url->href('ModMenuController', 'updateAll', ['plugin' => 'ModMenu']) ?>" hidden>
                    <?= $this->form->csrf() ?>
                    <button type="submit" class="btn btn-blue"><i class="fa fa-refresh" aria-hidden="true"></i> <?= t('Update all') ?> <span class="modmenu-update-all__n"></span></button>
                </form>
            <?php endif ?>
        </header>
        <div data-part="body">
            <?php if (empty($plugins)): ?>
                <p class="alert"><?= t('No plugins found.') ?></p>
            <?php else: ?>
                <?= $this->render('ModMenu:settings/toolbar', [
                    'total' => count($plugins),
                    'source_dynamic' => true,
                    'statuses' => ['update' => t('Update available'), 'current' => t('Up to date')],
                    'sorts' => ['name' => t('Name'), 'updated' => t('Last updated'), 'status' => t('Status')],
                    'directions' => ['name' => 'asc', 'updated' => 'desc', 'status' => 'asc'],
                ]) ?>
                <?php
                    $statusByName = array_column($plugins, 'status', 'name');
                    $fingerprintRows = array_map(static fn ($p) => $p['name'] . '@' . $p['version'] . '@' . $p['status'], $plugins);
                    sort($fingerprintRows, SORT_STRING);
                    $fingerprint = hash('sha256', implode("\n", $fingerprintRows));
                ?>
                <div class="modmenu-cards" data-slot="record-list" data-catalog="<?= $this->url->href('ModMenuController', 'installedCatalog', ['plugin' => 'ModMenu']) ?>" data-fingerprint="<?= $this->text->e($fingerprint) ?>">
                    <?php foreach ($plugins as $p): ?>
                        <?php
                            $rowTitle = (string) ($p['title'] ?? $p['name']);
                            $rowSearch = mb_strtolower(implode(' ', array_filter(array_map('strval', [
                                $rowTitle, $p['name'] ?? '', $p['description'] ?? '', $p['author'] ?? '',
                            ]), 'strlen')));
                            $active = $p['status'] === 'active';
                            $updatable = $active && $p['name'] !== $self_name && $is_configured;
                        ?>
                        <div class="modmenu-card" data-part="record" data-title="<?= $this->text->e($rowTitle) ?>" data-name="<?= $this->text->e($p['name']) ?>" data-search="<?= $this->text->e($rowSearch) ?>" data-category="" data-author="<?= $this->text->e((string) ($p['author'] ?? '')) ?>" data-added="" data-updated="" data-status="<?= $active ? 'installed' : 'disabled' ?>" data-state="<?= $active ? 'enabled' : 'disabled' ?>" data-conflict="<?= empty($p['active_conflicts']) ? '0' : '1' ?>" data-source="">
                            <div class="modmenu-card__check">
                                <?php if ($updatable): ?>
                                    <input type="checkbox" class="modmenu-select" name="names[]" value="<?= $this->text->e($p['name']) ?>" form="modmenu-bulk" aria-label="<?= t('Select %s', $this->text->e($rowTitle)) ?>" hidden>
                                <?php endif ?>
                            </div>
                            <div class="modmenu-card__main">
                                <div data-part="title">
                                    <strong><?= $this->text->e($p['title']) ?></strong>
                                    <span class="modmenu-badge modmenu-badge--<?= $p['status'] === 'disabled' ? 'disabled' : 'installed' ?>">
                                        <?= $p['status'] === 'disabled' ? t('Disabled') : t('Active') ?>
                                    </span>
                                    <?php if ($updatable): ?><span class="modmenu-badge modmenu-badge--update" data-update-badge data-format="<?= $this->text->e(t('Update to %s', '{v}')) ?>" hidden></span><?php endif ?>
                                </div>

                                <?php
                                    $requiresState = $p['requires_state'] ?? [];
                                    $unmetRecommends = array_values(array_filter($p['unmet_deps'] ?? [], static fn ($d) => ($d['kind'] ?? '') === 'recommends'));
                                    $successor = $p['deprecated']['superseded_by'] ?? null;
                                    $canMigrate = $successor !== null && ($p['status'] === 'active' || ($statusByName[$successor] ?? null) !== 'active');
                                ?>
                                <?php if ($requiresState || $unmetRecommends || ! empty($p['active_conflicts']) || $successor !== null): ?>
                                    <div class="modmenu-card__alerts">
                                        <?php if ($successor !== null): ?>
                                            <div class="modmenu-dep modmenu-callout modmenu-dep--deprecated">
                                                <i class="fa fa-info-circle" aria-hidden="true"></i>
                                                <span><strong class="modmenu-callout__label"><?= t('Replaced by %s.', $this->text->e($successor)) ?></strong></span>
                                            </div>
                                        <?php endif ?>
                                        <?php if ($requiresState || $unmetRecommends): ?>
                                            <div class="modmenu-deps">
                                                <?php foreach ($requiresState as $dep): ?>
                                                    <?= $this->render('ModMenu:settings/requirement', ['dep' => $dep, 'actions' => true, 'missing_label' => t('Missing requirement:')]) ?>
                                                <?php endforeach ?>
                                                <?php foreach ($unmetRecommends as $dep): ?>
                                                    <div class="modmenu-dep modmenu-dep--recommended">
                                                        <span class="modmenu-dep__label">
                                                            <?= t('Works better with %s', $this->text->e($dep['plugin'])) ?>
                                                            <?php if (! empty($dep['min_version'])): ?> (&ge; <?= $this->text->e($dep['min_version']) ?>)<?php endif ?>
                                                            <?php if (! empty($dep['reason'])): ?> — <?= $this->text->e($dep['reason']) ?><?php endif ?>
                                                        </span>
                                                        <?= $this->render('ModMenu:settings/requirement_actions', ['dep' => $dep]) ?>
                                                    </div>
                                                <?php endforeach ?>
                                            </div>
                                        <?php endif ?>
                                        <?php if (! empty($p['active_conflicts'])): ?>
                                            <div class="modmenu-dep modmenu-callout modmenu-dep--conflict">
                                                <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
                                                <span><strong class="modmenu-callout__label"><?= t('Conflict.') ?></strong>
                                                <?= t('Conflicts with %s: disable one.', $this->text->e(implode(', ', $p['active_conflicts']))) ?></span>
                                            </div>
                                        <?php endif ?>
                                    </div>
                                <?php endif ?>
                                <div class="modmenu-card__status" data-part="meta">
                                    <?= $this->text->e($p['name']) ?> · v<?= $this->text->e($p['version']) ?>
                                    <?php if (! empty($p['author'])): ?> · <?= $this->text->e($p['author']) ?><?php endif ?>
                                </div>
                                <?php if (! empty($p['description'])): ?>
                                    <p><?= $this->text->e($p['description']) ?></p>
                                <?php endif ?>

                                <?php if ($p['name'] === $self_name): ?>
                                    <div class="modmenu-card__status"><em><?= t('This is ModMenu itself. It cannot be disabled or removed here. Update it from Browse.') ?></em></div>
                                    <?php if ($self_update_pending): ?>
                                        <div class="modmenu-card__status"><?= t('An update was just installed; the previous copy is removed on the next page load.') ?></div>
                                    <?php endif ?>
                                <?php endif ?>
                            </div>
                            <?php if ($p['name'] !== $self_name || $canMigrate): ?>
                                <div class="modmenu-actions" data-part="actions">
                                    <?php if ($p['name'] !== $self_name): ?>
                                        <?php $isActive = $p['status'] === 'active'; ?>
                                        <form method="post" class="modmenu-action"
                                              action="<?= $this->url->href('ModMenuController', $isActive ? 'disable' : 'enable', ['plugin' => 'ModMenu']) ?>">
                                            <?= $this->form->csrf() ?>
                                            <input type="hidden" name="name" value="<?= $this->text->e($p['name']) ?>">
                                            <button type="submit" class="btn"><?= $isActive ? t('Disable') : t('Enable') ?></button>
                                        </form>
                                    <?php endif ?>

                                    <?php if ($canMigrate): ?>
                                        <?php
                                            $migrateUrl = $this->url->to('ModMenuController', 'migrate', ['plugin' => 'ModMenu']);
                                            $migrateUrl .= (str_contains($migrateUrl, '?') ? '&' : '?') . 'name=' . rawurlencode($p['name']);
                                        ?>
                                        <a href="<?= $this->text->e($migrateUrl) ?>" class="btn"><?= t('Migrate') ?></a>
                                    <?php endif ?>
                                </div>
                            <?php endif ?>
                        </div>
                    <?php endforeach ?>
                </div>
                <?php if ($is_configured): ?>
                    <?= $this->render('ModMenu:settings/bulk', ['back' => 'installed', 'label' => t('Update selected')]) ?>
                <?php endif ?>
            <?php endif ?>
        </div>
    </section>

    <?php $removable = array_filter($plugins, static fn ($plugin) => $plugin['name'] !== $self_name); ?>
    <?php if ($removable): ?>
        <section data-slot="settings-section" data-tone="danger" data-own-actions>
            <header><h3><?= t('Remove plugins') ?></h3></header>
            <div data-part="body">
                <?php foreach ($removable as $plugin): ?>
                    <div data-slot="setting" data-kind="action" data-width="lg">
                        <span data-part="label"><?= $this->text->e($plugin['title']) ?></span>
                        <p data-part="desc" class="form-help"><?= t('Delete this plugin’s files from the server.') ?></p>
                        <div data-part="control">
                            <?= $this->modal->confirm('trash-o', t('Remove'), 'ModMenuController', 'confirm',
                                ['plugin' => 'ModMenu', 'name' => $plugin['name']]) ?>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>
    <?php endif ?>
</div>
