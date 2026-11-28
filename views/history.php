<?php namespace Workspace; ?>
<p><a href="<?= h(url('project',['id'=>$project['id']])) ?>">← <?= h($project['title']) ?></a></p>
<section class="panel inset"><h2>История проекта</h2><p class="muted">Сохранённые события из журнала операций. Показаны только события доступных сейчас объектов, без закрытых подробностей аудита. UTC.</p>
<?php if(!$historyRows): ?><p>Нет доступных событий на этой странице.</p><?php endif ?>
<?php foreach($historyRows as $r): ?><div class="splitrow"><div><a href="<?= h($r['object']['href']) ?>"><?= h($r['object']['title']) ?></a><small><?= h($r['event'].' · '.$r['actor'].' · '.$r['created_at']) ?></small></div><a href="<?= h($r['object']['source']) ?>">Источник</a></div><?php endforeach ?>
<?php if($historyNext!==null): ?><p><a href="<?= h(url('history',['project'=>$project['id'],'before'=>$historyNext])) ?>">Ранее</a></p><?php endif ?></section>
