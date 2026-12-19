<?php
    $state = $request['state'];
    $pending = $state === 'pending';
    $states = [
        'pending' => t('Waiting for approval'), 'expired' => t('Expired'), 'withdrawn' => t('Withdrawn'), 'declined' => t('Declined'),
        'running' => t('Running'), 'done' => t('Finished'), 'failed' => t('Failed'), 'unknown' => t('Outcome unknown'),
    ];
    $outcomes = ['installed' => t('Installed'), 'updated' => t('Updated'), 'skipped' => t('Skipped'), 'failed' => t('Failed')];
    $results = array_column($request['results'] ?? [], null, 'plugin');
    $selected = array_column($rows, 'plugin');
    $canApprove = $pending && $plan !== null && $problem === '';
?>
<div class="page-header"><h2><?= t('ModMenu') ?></h2></div>
<?= $this->render('ModMenu:settings/nav', ['tab' => $tab]) ?>

<div class="modmenu-settings" data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <?php if ($pending): ?>
            <p><?= t('Approving installs this code on your server with full access to Kanboard. Check that you expect this request and trust each source.') ?></p>
        <?php endif ?>
        <?php if ($problem !== ''): ?>
            <p class="alert alert-error"><?= $problem ?></p>
        <?php elseif ($changed): ?>
            <p class="alert alert-warning"><?= t('The directory or your plugins changed since it was requested. This is the plan as of now. Review it again before you approve.') ?></p>
        <?php endif ?>
        <?php if ($state === 'unknown'): ?>
            <p class="alert alert-warning"><?= t('This run never reported its outcome. Open Installed to see which versions are there now.') ?></p>
        <?php endif ?>
        <?php if (! empty($request['message'])): ?>
            <p class="alert alert-error"><?= $this->text->e($request['message']) ?></p>
        <?php endif ?>
    </div>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Change request') ?></h3></header>
        <div data-part="body">
            <dl class="modmenu-facts">
                <div><dt><?= t('State') ?></dt><dd><span class="modmenu-badge modmenu-badge--<?= $pending ? 'update' : 'installed' ?>"><?= $states[$state] ?? $this->text->e($state) ?></span></dd></div>
                <div><dt><?= t('Requested by') ?></dt><dd><?= $this->text->e($request['requested_by']) ?>, <?= $this->dt->datetime($request['requested_at']) ?></dd></div>
                <?php if ($pending): ?>
                    <div><dt><?= t('Expires') ?></dt><dd><?= $this->dt->datetime($request['expires_at']) ?></dd></div>
                <?php elseif (isset($request['decided_by'])): ?>
                    <div><dt><?= $state === 'declined' ? t('Declined by') : t('Approved by') ?></dt><dd><?= $this->text->e($request['decided_by']) ?>, <?= $this->dt->datetime($request['decided_at']) ?></dd></div>
                <?php endif ?>
            </dl>

            <div class="modmenu-cards modmenu-request" data-slot="record-list">
                <?php foreach ($rows as $row): ?>
                    <?php
                        $name = $row['plugin'];
                        $result = $results[$name] ?? null;
                        $blocked = $plan['blocked'][$name] ?? '';
                        $conflicts = $plan['conflicts'][$name] ?? [];
                        $needs = array_column($plan['needs'][$name] ?? [], 'plugin');
                    ?>
                    <div class="modmenu-card" data-part="record">
                        <div class="modmenu-card__main">
                            <div data-part="title">
                                <strong><?= $this->text->e($name) ?></strong>
                                <?= $row['action'] === 'install' ? t('Install %s', $row['to']) : t('Update %s to %s', $row['from'], $row['to']) ?>
                                <?php if ($result !== null): ?><span class="modmenu-badge modmenu-badge--installed"><?= $outcomes[$result['outcome']] ?? $this->text->e($result['outcome']) ?></span><?php endif ?>
                            </div>
                            <div class="modmenu-card__status" data-part="meta">
                                <?= t('From %s', $row['source']) ?> · <span title="<?= $this->text->e($row['sha256']) ?>"><?= t('SHA-256 %s…', substr($row['sha256'], 0, 12)) ?></span>
                                <?php if (isset($hosts[$name])): ?> · <?= t('Downloads from %s', $hosts[$name]) ?><?php endif ?>
                            </div>
                            <?php if ($result !== null && $result['message'] !== ''): ?><p><?= $this->text->e($result['message']) ?></p><?php endif ?>
                            <?php if ($blocked !== '' || $conflicts !== [] || $needs !== [] || ($pending && in_array($name, ['McpServer', $self_name], true))): ?>
                                <div class="modmenu-card__alerts">
                                    <?php foreach (array_filter([
                                        $blocked,
                                        $conflicts === [] ? '' : t('%s conflicts with %s. Disable them first.', $name, implode(', ', $conflicts)),
                                        $needs === [] ? '' : ($row['action'] === 'install'
                                            ? t('%s needs %s, which this request does not include.', $name, implode(', ', $needs))
                                            : t('The new version of %s needs %s. It may not work until you install or enable that.', $name, implode(', ', $needs))),
                                        $pending && $name === 'McpServer' ? t('While McpServer is replaced, agents lose their connection and must list tools again. If the new version fails to load, ModMenu keeps no copy to restore: you would reinstall McpServer by hand.') : '',
                                        $pending && $name === $self_name ? t('ModMenu updates itself last and keeps its previous copy until the new version has loaded.') : '',
                                    ]) as $note): ?>
                                        <div class="modmenu-dep modmenu-callout modmenu-dep--outdated">
                                            <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
                                            <span><?= $note ?></span>
                                        </div>
                                    <?php endforeach ?>
                                </div>
                            <?php endif ?>
                        </div>
                    </div>
                <?php endforeach ?>
                <?php foreach (array_diff($request['names'], $selected) as $name): ?>
                    <div class="modmenu-card" data-part="record">
                        <div class="modmenu-card__main">
                            <div data-part="title"><strong><?= $this->text->e($name) ?></strong> <?= isset($results[$name]) ? ($outcomes[$results[$name]['outcome']] ?? '') : t('Will be skipped') ?></div>
                            <div class="modmenu-card__status" data-part="meta"><?= isset($results[$name]) ? $this->text->e($results[$name]['message']) : ($plan['skipped'][$name] ?? $plan['blocked'][$name] ?? '') ?></div>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>

            <div class="modmenu-request__actions">
                <?php if ($pending): ?>
                    <?php if ($canApprove): ?>
                        <form method="post" action="<?= $this->url->href('ChangeRequestController', 'approve', ['plugin' => 'ModMenu']) ?>">
                            <?= $this->form->csrf() ?>
                            <input type="hidden" name="request_id" value="<?= $this->text->e($request['id']) ?>">
                            <input type="hidden" name="plan_digest" value="<?= $this->text->e($plan['digest']) ?>">
                            <button type="submit" class="btn btn-blue"><?= t('Approve and run') ?></button>
                        </form>
                    <?php endif ?>
                    <form method="post" action="<?= $this->url->href('ChangeRequestController', 'decline', ['plugin' => 'ModMenu']) ?>">
                        <?= $this->form->csrf() ?>
                        <input type="hidden" name="request_id" value="<?= $this->text->e($request['id']) ?>">
                        <button type="submit" class="btn"><?= t('Decline') ?></button>
                    </form>
                <?php endif ?>
                <?= $this->url->link(t('Back to Installed'), 'ModMenuController', 'show', ['plugin' => 'ModMenu']) ?>
            </div>
        </div>
    </section>
</div>
