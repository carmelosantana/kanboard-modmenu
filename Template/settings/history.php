<h2><?= $this->text->e($name) ?></h2>
<p>Downloading an archive leaves your installed version unchanged.</p>
<ul>
<?php foreach ($rows as $row): ?>
<li><?= $this->text->e(implode(' · ',[$row['version']??'', $row['channel']??'', $row['blocked']??$row['description']??''])) ?><?php if (!isset($row['blocked']) && !empty($row['sha256']) && !empty($row['download'])): ?>
<form method="post" action="<?= $this->url->href('ModMenuController','registry',['plugin'=>'ModMenu']) ?>">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="source_id" value="<?= $this->text->e($sourceId) ?>">
    <input type="hidden" name="name" value="<?= $this->text->e($name) ?>">
    <button name="digest" value="<?= $this->text->e($row['sha256']) ?>"><?= t('Download ZIP') ?></button>
</form>
<?php endif ?>
</li>
<?php endforeach ?>
</ul>
