<?php
/*
 * Browse's Latest hero. Rendered hidden: modmenu.js measures every screenshot of
 * each slide (data-shots), keeps the largest, drops slides whose best one is under
 * data-min-width pixels wide (it would be upscaled into blur), keeps data-max
 * slides, then reveals the carousel. Without JS it never shows.
 */
?>
<section class="modmenu-hero" hidden aria-roledescription="carousel" aria-label="<?= t('Latest releases') ?>" data-min-width="960" data-max="6">
    <div class="modmenu-hero__track">
        <?php foreach ($latest as $p): ?>
            <?php $title = (string) ($p['title'] ?? $p['name']); ?>
            <div class="modmenu-hero__slide" role="group" aria-roledescription="slide" data-shots="<?= $this->text->e(json_encode(array_values($p['screenshots']), JSON_UNESCAPED_SLASHES)) ?>">
                <div class="modmenu-hero__shot">
                    <img alt="<?= t('Screenshot of %s', $this->text->e($title)) ?>" decoding="async">
                </div>
                <div class="modmenu-hero__info">
                    <span class="modmenu-hero__kicker"><?= t('Latest') ?> · <?= $this->text->e((string) $p['last_updated']) ?></span>
                    <h3 class="modmenu-hero__title"><?= $this->text->e($title) ?></h3>
                    <div class="modmenu-hero__badges">
                        <?php if (($p['category'] ?? '') !== ''): ?><span class="modmenu-category"><?= $this->text->e((string) $p['category']) ?></span><?php endif ?>
                        <?php if (($p['status'] ?? '') === 'update'): ?><span class="modmenu-badge modmenu-badge--update"><?= t('Update to %s', $this->text->e($p['version'])) ?></span><?php endif ?>
                        <?php if (in_array($p['status'] ?? '', ['installed', 'disabled'], true)): ?><span class="modmenu-badge modmenu-badge--installed"><?= t('Installed') ?></span><?php endif ?>
                    </div>
                    <?php if (! empty($p['description'])): ?><p class="modmenu-hero__desc"><?= $this->text->e($p['description']) ?></p><?php endif ?>
                    <div class="modmenu-actions"><?= $this->render('ModMenu:settings/plugin_action', ['p' => $p]) ?></div>
                </div>
            </div>
        <?php endforeach ?>
    </div>
    <div class="modmenu-hero__chrome">
        <span class="modmenu-hero__dots" role="group" aria-label="<?= t('Choose a slide') ?>"></span>
        <button type="button" class="modmenu-hero__pause" aria-pressed="false" data-play="<?= t('Play') ?>" data-pause="<?= t('Pause') ?>"><?= t('Pause') ?></button>
    </div>
</section>
