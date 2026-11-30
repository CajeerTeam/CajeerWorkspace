<?php namespace Workspace;
$utc=static fn($at)=>$at?gmdate('d.m.Y H:i',(int)$at).' UTC':'Ещё не проверялось';
?>
<?php if(in_array($user['role'],['owner','manager','developer'],true)): ?><p><a href="<?= h(url('opportunities')) ?>">Возможности и согласованные брифы</a> · для работы требуется свежий MFA.</p><?php endif ?>
<section class="panel inset"><h2>Площадки</h2>
<?php foreach($marketSources as $key=>$site): $s=$subscriptions[$key]??null; ?>
<form method="post" class="market-source"><?php formFields('market.source') ?>
<input type="hidden" name="source" value="<?= h($key) ?>"><input type="hidden" name="enable" value="<?= $s?'0':'1' ?>">
<div><strong><a href="<?= h('https://'.$site['host'].$site['path']) ?>" rel="noreferrer"><?= h($site['name']) ?></a></strong>
<?php if($s): ?><small>Последняя проверка · <?= h($utc($s['last_ok'])) ?></small>
<?php if($s['last_error']): ?><small role="status"><?= h($s['last_error']) ?>. Следующая попытка · <?= h($utc($s['next_at'])) ?></small><?php endif; endif ?></div>
<button class="secondary compact"><?= $s?'Отключить площадку':'Подключить площадку' ?></button></form>
<?php endforeach ?><p class="muted">При отключении площадки снимаются ваши подписки на её темы в этой организации.</p></section>
<?php require __DIR__.'/market_notifications.php'; ?>
<?php if($subscriptions): ?>
<form class="panel inset" method="get"><input type="hidden" name="p" value="market">
<label>Заголовок темы<input name="q" maxlength="100" value="<?= h($marketFilter['q']) ?>"></label>
<label>Площадка<select name="source"><?php selectOptions([''=>'Все']+array_map(static fn($source)=>$source['name'],$marketSources),$marketFilter['source']) ?></select></label>
<label class="profile-choice"><input type="checkbox" name="followed" value="1" <?= $marketFilter['followed']==='1'?'checked':'' ?>> Только отслеживаемые темы</label>
<label class="profile-choice"><input type="checkbox" name="unread" value="1" <?= $marketFilter['unread']==='1'?'checked':'' ?>> Только новые события</label>
<button class="secondary compact">Применить</button></form>
<section class="panel inset"><h2>Изменения в заказах</h2>
<?php if(!$events): ?><p>Событий по выбранным условиям пока нет.</p><?php endif ?>
<?php $shown=[]; foreach($events as $event): $key=$event['source_key']; if((int)$event['id']>(int)$event['read_event'])$shown[$key]??=(int)$event['id']; ?>
<article class="market-event"><strong><?= h(MARKET_KINDS[$event['kind']]) ?></strong> · <a href="<?= h(marketEventUrl($event)) ?>" rel="noreferrer"><?= h($event['title']) ?></a>
<small><?= h($marketSources[$key]['name']) ?> · <?= h($utc($event['observed_at'])) ?> · <?= h($event['detail']) ?><?= $event['id']>$event['read_event']?' · не прочитано':'' ?></small></article>
<?php endforeach; foreach($shown as $key=>$id): ?><form method="post"><?php formFields('market.read') ?><input type="hidden" name="event" value="<?= $id ?>"><button class="secondary compact">Прочитано до этого события · <?= h($marketSources[$key]['name']) ?></button></form><?php endforeach ?>
<?php if($nextEvent): ?><a href="<?= h(url('market',$marketFilter+['before'=>$nextEvent])) ?>">Предыдущие события</a><?php endif ?></section>
<section class="panel inset"><h2>Темы заказов</h2>
<?php if(!$topics): ?><p>Тем пока нет. После подключения монитор получит их при следующем опросе.</p><?php endif ?>
<?php foreach($topics as $t): ?><article class="market-event">
<a class="itemtitle" href="<?= h($t['url']) ?>" rel="noreferrer"><?= h($t['display_title']) ?></a>
<a href="<?= h(url('market',['topic'=>$t['id']])) ?>">История темы</a>
<small><?= h($marketSources[$t['source_key']]['name']) ?> · опубликовано <?= h($utc($t['published_at'])) ?> · ответов по RSS <?= (int)$t['replies'] ?></small>
<?php if($t['followed']): ?><small>Проверка сообщений · <?= h($utc($t['thread_ok'])) ?><?= $t['thread_error']?' · '.h($t['thread_error']):'' ?></small><?php endif ?>
<form method="post"><?php formFields('market.follow') ?><input type="hidden" name="topic" value="<?= (int)$t['id'] ?>"><input type="hidden" name="enable" value="<?= $t['followed']?'0':'1' ?>">
<button class="secondary compact"><?= $t['followed']?'Снять отслеживание':'Следить за изменениями в теме' ?></button></form>
<?php if(!empty($aiMarketProjects)): ?><details><summary>AI · Разбор объявления и черновик отклика</summary><form method="get"><input type="hidden" name="p" value="context_ai"><input type="hidden" name="kind" value="market"><input type="hidden" name="id" value="<?= h($t['id']) ?>"><label>Проект<select name="project" required><?php selectOptions($aiMarketProjects,$excerptPermissions[$t['id']]??null) ?></select></label><button>Открыть AI-контекст</button></form></details><?php endif ?>
<?php if(isset($excerptPermissions[$t['id']])): ?><form method="post"><?php formFields('ai.market.revoke') ?><input type="hidden" name="id" value="<?= h($t['id']) ?>"><button class="secondary">Отозвать хранение и удалить выдержки</button></form><?php endif ?>
<?php if(in_array($user['role'],['owner','manager','developer'],true)): ?><details><summary>Оценить возможность</summary><?php if(mfaFresh()): ?><form method="post"><?php formFields('opportunity.create') ?><input type="hidden" name="topic" value="<?= h($t['id']) ?>"><label>Ответить до (UTC)<input type="date" name="reply_due_on" required value="<?= h(gmdate('Y-m-d')) ?>"></label><button class="primary">Открыть или создать карточку</button></form><?php else: ?><a href="<?= h(url('security')) ?>">Подтвердить второй фактор</a><?php endif ?></details><?php endif ?>
<?php if($marketProjects): ?><details><summary>Взять заказ в работу</summary><form method="post"><?php formFields('market.task') ?>
<input type="hidden" name="topic" value="<?= (int)$t['id'] ?>"><label>Проект<select required name="project_id"><?php selectOptions(array_column($marketProjects,'title','id')) ?></select></label>
<button class="secondary compact">Открыть или создать задачу</button></form></details><?php endif ?></article><?php endforeach ?>
<?php if($nextTopic): ?><a href="<?= h(url('market',$marketFilter+['topics_before'=>$nextTopic])) ?>">Более ранние темы</a><?php endif ?></section>
<?php endif ?>
