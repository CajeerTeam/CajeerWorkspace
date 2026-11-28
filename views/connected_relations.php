<?php namespace Workspace; ?>
<section class="panel inset"><h2>Связанные объекты</h2>
<?php if(!$related['rows']): ?><p>Нет доступных связей в этой выборке.</p><?php endif ?>
<?php foreach($related['rows'] as $r): ?><div class="splitrow"><div><a href="<?= h($r['href']) ?>"><?= h(CONNECTED_TYPES[$r['kind']].' · '.$r['title']) ?></a><small><?= h(implode(' · ',$r['relations'])) ?></small></div><a href="<?= h($r['source']) ?>">Источник</a></div><?php endforeach ?>
<?php if($related['more']): ?><p class="notice">Проверены первые 100 связей каждого направления. Выборка неполная; откройте исходный объект для полного списка.</p><?php endif ?></section>
