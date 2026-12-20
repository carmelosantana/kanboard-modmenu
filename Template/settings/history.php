<h2><?= $this->text->e($name) ?></h2>
<p>Previous versions are shown for reference. This page does not install or downgrade plugins.</p>
<ul>
<?php foreach ($rows as $row): ?>
<li><?= $this->text->e(implode(' · ',[$row['version']??'', $row['channel']??'', $row['blocked']??$row['description']??''])) ?></li>
<?php endforeach ?>
</ul>
