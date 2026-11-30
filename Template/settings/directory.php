<div class="page-header"><h2><?= t('ModMenu') ?></h2></div>
<?= $this->render('ModMenu:settings/nav', ['tab' => $tab]) ?>

<div class="modmenu-settings" data-slot="settings-page" data-layout="split">
    <?php if (! empty($frozen) || (isset($private_ok) && ! $private_ok) || $errors): ?>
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
        </div>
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
                <?php $total = isset($category_counts) ? array_sum($category_counts) : count($plugins) ?>
                <div class="modmenu-toolbar" hidden>
                    <div class="modmenu-toolbar__field modmenu-toolbar__field--search" data-slot="setting" data-width="lg" data-stack>
                        <label for="modmenu-search" class="modmenu-sr-only"><?= t('Search plugins') ?></label>
                        <p class="form-help" data-part="desc" id="modmenu-search-desc"><?= t('Search by name, description, author or category.') ?></p>
                        <div data-part="control">
                            <input type="search" id="modmenu-search" class="modmenu-toolbar__search" placeholder="<?= t('Search plugins') ?>" autocomplete="off" aria-describedby="modmenu-search-desc">
                        </div>
                    </div>
                    <div class="modmenu-toolbar__field" data-slot="setting" data-width="md" data-stack>
                        <label for="modmenu-category"><?= t('Category') ?></label>
                        <p class="form-help" data-part="desc" id="modmenu-category-desc"><?= t('Filter the directory by category.') ?></p>
                        <div data-part="control">
                            <select id="modmenu-category" aria-describedby="modmenu-category-desc" class="modmenu-toolbar__category">
                                <option value="all"><?= t('All categories (%d)', $total) ?></option>
                                <?php foreach ($category_counts ?? [] as $category => $n): ?>
                                    <option value="<?= $this->text->e((string) $category) ?>"><?= $this->text->e((string) $category) ?> (<?= (int) $n ?>)</option>
                                <?php endforeach ?>
                            </select>
                        </div>
                    </div>
                    <div class="modmenu-toolbar__field" data-slot="setting" data-width="sm" data-stack>
                        <label for="modmenu-sort"><?= t('Sort by') ?></label>
                        <p class="form-help" data-part="desc" id="modmenu-sort-desc"><?= t('Choose the order of the results.') ?></p>
                        <div data-part="control">
                            <select id="modmenu-sort" aria-describedby="modmenu-sort-desc" class="modmenu-toolbar__sort">
                                <option value="updated" selected><?= t('Last updated') ?></option>
                                <option value="added"><?= t('First submitted') ?></option>
                                <option value="author"><?= t('Author') ?></option>
                            </select>
                        </div>
                    </div>
                    <p class="modmenu-toolbar__count" aria-live="polite" data-format="<?= $this->text->e(t('Showing %s of %s', '{shown}', '{total}')) ?>"><?= t('Showing %s of %s', $total, $total) ?></p>
                </div><!-- /modmenu-toolbar -->
                <p class="modmenu-empty" hidden><?= t('No plugins match.') ?></p>

                <div class="modmenu-cards" data-slot="record-list">
                    <?php foreach ($plugins as $p): ?>
                        <?php
                            $cardTitle = (string) ($p['title'] ?? $p['name']);
                            $cardSearch = mb_strtolower(implode(' ', array_filter(array_map('strval', [
                                $cardTitle, $p['name'] ?? '', $p['description'] ?? '', $p['author'] ?? '', $p['category'] ?? '',
                            ]), 'strlen')));
                        ?>
                        <div class="modmenu-card" data-part="record" data-title="<?= $this->text->e($cardTitle) ?>" data-name="<?= $this->text->e((string) ($p['name'] ?? '')) ?>" data-search="<?= $this->text->e($cardSearch) ?>" data-category="<?= $this->text->e((string) ($p['category'] ?? '')) ?>" data-author="<?= $this->text->e((string) ($p['author'] ?? '')) ?>" data-added="<?= $this->text->e((string) ($p['added'] ?? '')) ?>" data-updated="<?= $this->text->e((string) ($p['last_updated'] ?? '')) ?>"<?= ! empty($p['deprecated']) ? ' hidden data-deprecated="1"' : '' ?>>
                            <div>
                                <div data-part="title">
                                    <strong><?= $this->text->e($cardTitle) ?></strong>
                                    <?php if (($p['category'] ?? '') !== ''): ?>
                                        <span class="modmenu-category"><?= $this->text->e((string) $p['category']) ?></span>
                                    <?php endif ?>
                                    <?php if (! empty($p['private'])): ?>
                                        <span class="modmenu-badge modmenu-badge--private"><?= t('Private') ?></span>
                                    <?php endif ?>
                                    <?php if ($p['status'] === 'update'): ?>
                                        <span class="modmenu-badge modmenu-badge--update"><?= t('Update to %s', $this->text->e($p['version'])) ?></span>
                                    <?php elseif ($p['status'] === 'installed'): ?>
                                        <span class="modmenu-badge modmenu-badge--installed"><?= t('Installed') ?></span>
                                    <?php elseif ($p['status'] === 'disabled'): ?>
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

                            <?php if (! empty($p['download']) && in_array($p['status'], ['available', 'update'], true)): ?>
                                <?php $updating = $p['status'] === 'update'; ?>
                                <div class="modmenu-actions" data-part="actions">
                                    <form method="post" class="modmenu-action"
                                          action="<?= $this->url->href('ModMenuController', $updating ? 'update' : 'install', ['plugin' => 'ModMenu']) ?>">
                                        <?= $this->form->csrf() ?>
                                        <input type="hidden" name="name" value="<?= $this->text->e($p['name']) ?>">
                                        <input type="hidden" name="archive_url" value="<?= $this->text->e($p['download']) ?>">
                                        <button type="submit" class="btn btn-blue"><?= $updating ? t('Update') : t('Install') ?></button>
                                    </form>
                                </div>
                            <?php endif ?>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
        </div>
    </section>
</div>
