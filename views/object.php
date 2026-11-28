<?php namespace Workspace; ?>
<p><a href="<?= h(url('project',['id'=>$object['project_id']])) ?>"><?= h($object['project_title']) ?></a> · <a href="<?= h(url('history',['project'=>$object['project_id']])) ?>">История проекта</a></p>
<section class="panel inset"><h2><?= h(CONNECTED_TYPES[$object['kind']]) ?> #<?= h($object['id']) ?></h2>
<p><a href="<?= h($object['source']) ?>">Открыть исходную карточку</a><?php if(isset($object['trace'])): ?> · <a href="<?= h($object['trace']) ?>">След выпуска</a><?php endif ?><?php if(isset($object['remote'])): ?> · <a href="<?= h($object['remote']) ?>" rel="noreferrer">Открыть PR на GitHub</a><?php endif ?></p>
<p>Постоянная ссылка: <a href="<?= h($object['href']) ?>">открыть / скопировать адрес</a>. Доступ проверяется при каждом открытии.</p>
<form method="get" class="inline"><input type="hidden" name="p" value="search"><input type="hidden" name="project" value="<?= h($object['project_id']) ?>"><input type="hidden" name="anchor" value="<?= h($object['kind']) ?>"><input type="hidden" name="anchor_id" value="<?= h($object['id']) ?>"><input type="hidden" name="repo" value="<?= h($object['repo']) ?>"><label>Поиск по связям<input name="q" type="search" maxlength="120"></label><button>Найти связанные объекты</button></form></section>
<?php require ROOT.'/views/connected_relations.php'; ?>
