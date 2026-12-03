<div class="page-header"><h2><?= t('ModMenu') ?></h2></div>
<?= $this->render('ModMenu:settings/nav', ['tab' => $tab]) ?>

<div class="modmenu-settings" data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <?php if (! empty($frozen)): ?>
            <?= $this->render('ModMenu:settings/frozen') ?>
        <?php elseif (isset($private_ok) && ! $private_ok): ?>
            <div class="modmenu-banner" role="alert"><?= e('Private sources must be reachable to change plugins') ?>. <?= t('Installs and updates are refused until every private source loads; see the errors below.') ?></div>
        <?php endif ?>

        <?php foreach ($errors as $err): ?>
            <?php if (($err['url'] ?? '') === ''): ?>
                <div class="modmenu-banner"><?= $this->text->e($err['message']) ?></div>
            <?php else: ?>
                <div class="modmenu-banner"><?= t('Could not load source: %s', $this->text->e($err['url'])) ?> — <?= $this->text->e($err['message']) ?></div>
            <?php endif ?>
        <?php endforeach ?>

        <?php if (! empty($plugin_installer_enabled)): ?>
            <p class="alert alert-warning"><?= $this->text->e(t('Kanboard\'s built-in plugin installer is also on (PLUGIN_INSTALLER = true). It doesn\'t share ModMenu\'s locks, so don\'t use both at the same time.')) ?></p>
        <?php else: ?>
            <p class="alert alert-info"><?= $this->text->e(t('Kanboard\'s built-in plugin installer is off (PLUGIN_INSTALLER = false, the default). ModMenu is a separate installer for administrators: it keeps working while the plugins folder is writable and the PHP zip extension is loaded.')) ?></p>
        <?php endif ?>
    </div>

    <?php if (! empty($latest)): ?>
        <?= $this->render('ModMenu:settings/latest', ['latest' => $latest]) ?>
    <?php endif ?>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Browse plugins') ?></h3></header>
        <div data-part="body">
            <?php if (! empty($updates) && $is_configured): ?>
                <div class="modmenu-updates">
                    <div class="modmenu-updates__head">
                        <strong><?= count($updates) === 1 ? t('1 update available') : t('%d updates available', count($updates)) ?></strong>
                        <div data-part="actions">
                            <form method="post" action="<?= $this->url->href('ModMenuController', 'updateAll', ['plugin' => 'ModMenu']) ?>">
                                <?= $this->form->csrf() ?>
                                <button type="submit" class="btn btn-blue"><i class="fa fa-refresh" aria-hidden="true"></i> <?= t('Update all') ?></button>
                            </form>
                        </div>
                    </div>
                    <ul class="modmenu-updates__list">
                        <?php foreach ($updates as $u): ?>
                            <li>
                                <span class="modmenu-updates__name"><?= $this->text->e($u['plugin']) ?></span>
                                <span class="modmenu-updates__version"><?= $this->text->e($u['from']) ?> &rarr; <strong><?= $this->text->e($u['to']) ?></strong></span>
                            </li>
                        <?php endforeach ?>
                    </ul>
                </div>
            <?php endif ?>

            <?php if (empty($plugins)): ?>
                <p class="alert"><?= t('No plugins available from the configured sources.') ?></p>
            <?php else: ?>
                <?= $this->render('ModMenu:settings/toolbar', [
                    'total' => isset($category_counts) ? array_sum($category_counts) : count($plugins),
                    'category_counts' => $category_counts ?? [],
                    'sources' => $sources ?? [],
                    'statuses' => ['installed' => t('Installed'), 'available' => t('Not installed'), 'update' => t('Update available')],
                    'sorts' => ['updated' => t('Last updated'), 'added' => t('Newly added'), 'name' => t('Name'), 'author' => t('Author'), 'category' => t('Category')],
                    'directions' => ['updated' => 'desc', 'added' => 'desc', 'name' => 'asc', 'author' => 'asc', 'category' => 'asc'],
                ]) ?>

                <div class="modmenu-cards" data-slot="record-list">
                    <?php foreach ($plugins as $p): ?>
                        <?php
                            $cardTitle = (string) ($p['title'] ?? $p['name']);
                            $cardSearch = mb_strtolower(implode(' ', array_filter(array_map('strval', [
                                $cardTitle, $p['name'] ?? '', $p['description'] ?? '', $p['author'] ?? '', $p['category'] ?? '',
                            ]), 'strlen')));
                            $status = (string) ($p['status'] ?? 'available');
                            $state = $status === 'disabled' ? 'disabled' : ($status === 'available' ? '' : 'enabled');
                            $selectable = ! empty($p['download']) && in_array($status, ['available', 'update'], true);
                            $sourceLabel = \Kanboard\Plugin\ModMenu\Model\DirectoryClient::sourceLabel((string) ($p['source_url'] ?? ''));
                        ?>
                        <div class="modmenu-card" data-part="record" data-title="<?= $this->text->e($cardTitle) ?>" data-name="<?= $this->text->e((string) ($p['name'] ?? '')) ?>" data-search="<?= $this->text->e($cardSearch) ?>" data-category="<?= $this->text->e((string) ($p['category'] ?? '')) ?>" data-author="<?= $this->text->e((string) ($p['author'] ?? '')) ?>" data-added="<?= $this->text->e((string) ($p['added'] ?? '')) ?>" data-updated="<?= $this->text->e((string) ($p['last_updated'] ?? '')) ?>" data-status="<?= $this->text->e($status) ?>" data-state="<?= $state ?>" data-conflict="<?= empty($p['conflicts']) ? '0' : '1' ?>" data-source="<?= $this->text->e($sourceLabel) ?>"<?= ! empty($p['deprecated']) ? ' hidden data-deprecated="1"' : '' ?>>
                            <div class="modmenu-card__check">
                                <?php if ($selectable): ?>
                                    <input type="checkbox" class="modmenu-select" name="names[]" value="<?= $this->text->e($p['name']) ?>" form="modmenu-bulk" aria-label="<?= t('Select %s', $this->text->e($cardTitle)) ?>">
                                <?php endif ?>
                            </div>
                            <div class="modmenu-card__main">
                                <div data-part="title">
                                    <strong><?= $this->text->e($cardTitle) ?></strong>
                                    <?php if (($p['category'] ?? '') !== ''): ?>
                                        <span class="modmenu-category"><?= $this->text->e((string) $p['category']) ?></span>
                                    <?php endif ?>
                                    <?php if (! empty($p['private'])): ?>
                                        <span class="modmenu-badge modmenu-badge--private"><?= t('Private') ?></span>
                                    <?php endif ?>
                                    <?php if ($status === 'update'): ?>
                                        <span class="modmenu-badge modmenu-badge--update"><?= t('Update to %s', $this->text->e($p['version'])) ?></span>
                                    <?php elseif ($status === 'installed'): ?>
                                        <span class="modmenu-badge modmenu-badge--installed"><?= t('Installed') ?></span>
                                    <?php elseif ($status === 'disabled'): ?>
                                        <span class="modmenu-badge modmenu-badge--disabled"><?= t('Disabled') ?></span>
                                    <?php endif ?>
                                </div>

                                <?php if (! empty($p['requires_state']) || ! empty($p['conflicts'])): ?>
                                <div class="modmenu-card__alerts">
                                <?php foreach ($p['requires_state'] ?? [] as $dep): ?>
                                    <?= $this->render('ModMenu:settings/requirement', ['dep' => $dep, 'actions' => false, 'missing_label' => t('Requires:')]) ?>
                                <?php endforeach ?>
                                <?php if (! empty($p['conflicts'])): ?>
                                    <div class="modmenu-dep modmenu-callout modmenu-dep--conflict">
                                        <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
                                        <span><strong class="modmenu-callout__label"><?= t('Conflict.') ?></strong>
                                        <?= t('Conflicts with %s: enable only one.', $this->text->e(implode(', ', $p['conflicts']))) ?></span>
                                    </div>
                                <?php endif ?>
                                </div>
                                <?php endif ?>

                                <div class="modmenu-card__status" data-part="meta">v<?= $this->text->e($p['version']) ?><?php if (! empty($p['author'])): ?> · <?= $this->text->e($p['author']) ?><?php endif ?><?php if (! empty($p['last_updated'])): ?> · <?= t('Updated %s', $this->text->e($p['last_updated'])) ?><?php endif ?></div>
                                <?php if (! empty($p['description'])): ?><p><?= $this->text->e($p['description']) ?></p><?php endif ?>

                                <?php if (! empty($p['recommends'])): ?>
                                    <div class="modmenu-dep modmenu-dep--recommended">
                                        <?= t('Recommends:') ?>
                                        <?php foreach ($p['recommends'] as $i => $r): ?><?= $i ? ', ' : ' ' ?><?= $this->text->e($r['plugin']) ?><?php endforeach ?>
                                    </div>
                                <?php endif ?>

                                <?php if (! empty($p['screenshots'])): ?>
                                    <div class="modmenu-shots">
                                        <?php foreach ($p['screenshots'] as $shot): ?>
                                            <a class="modmenu-shot-link" href="<?= $this->text->e($shot) ?>" target="_blank" rel="noopener">
                                                <img class="modmenu-shot" src="<?= $this->text->e($shot) ?>" alt="<?= t('Screenshot of %s', $this->text->e($p['title'] ?? $p['name'])) ?>" loading="lazy">
                                            </a>
                                        <?php endforeach ?>
                                    </div>
                                <?php endif ?>
                            </div>

                            <?php if ($selectable): ?>
                                <div class="modmenu-actions" data-part="actions"><?= $this->render('ModMenu:settings/plugin_action', ['p' => $p]) ?></div>
                            <?php endif ?>
                        </div>
                    <?php endforeach ?>
                </div>
                <?php if ($is_configured): ?>
                    <?= $this->render('ModMenu:settings/bulk', ['back' => 'browse', 'label' => t('Install or update selected')]) ?>
                <?php endif ?>
            <?php endif ?>
        </div>
    </section>
</div>
