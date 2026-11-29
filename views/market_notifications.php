<?php namespace Workspace;
$sourceOptions=[''=>'Все подключённые площадки'];foreach($subscriptions as $k=>$s)$sourceOptions[$k]=$marketSources[$k]['name'];
$ruleFields=static function(array $rule)use($sourceOptions){ ?>
<label>Название<input name="name" required maxlength="80" value="<?= h($rule['name']??'') ?>"></label>
<label>Ключевые слова<input name="keywords" maxlength="240" value="<?= h($rule['keywords']??'') ?>" placeholder="PHP, Minecraft"></label>
<label>Тип работы<select name="work_type"><?php selectOptions(MARKET_WORK_TYPES,$rule['work_type']??'') ?></select></label>
<label>Площадка<select name="source_key"><?php $options=$sourceOptions;if(!empty($rule['source_key'])&&!isset($options[$rule['source_key']]))$options[$rule['source_key']]='Отключена · '.$rule['source_key'];selectOptions($options,$rule['source_key']??'') ?></select></label>
<?php }; ?>
<section class="panel inset" id="market-digests"><h2>Личные дайджесты</h2>
<p>Непрочитанных: <strong><?= $digestUnread ?></strong> · в очереди: <?= $digestPending ?><?php if($digestPending&&$digestSettings['next_at']): ?> · следующий запуск не ранее <?= h($utc($digestSettings['next_at'])) ?><?php endif ?></p>
<details><summary>Настроить доставку</summary>
<form method="post"><?php formFields('market.digest.save') ?>
<label>Интервал накопления<select name="interval_minutes"><?php selectOptions(MARKET_INTERVALS,$digestSettings['interval_minutes']) ?></select></label>
<label>Часовой пояс (IANA)<input name="timezone" required maxlength="80" value="<?= h($digestSettings['timezone']) ?>" placeholder="Europe/Moscow"></label>
<label>Тихие часы с<input type="time" name="quiet_start" value="<?= h($digestSettings['quiet_start']) ?>"></label>
<label>Тихие часы до<input type="time" name="quiet_end" value="<?= h($digestSettings['quiet_end']) ?>"></label>
<label class="profile-choice"><input type="checkbox" name="include_followed" value="1" <?= $digestSettings['include_followed']?'checked':'' ?>> Включать изменения отслеживаемых тем независимо от запросов</label>
<button class="secondary compact">Сохранить настройки</button></form>
<p class="muted">Доставка внутри Workspace, без электронной почты. В тихие часы события накапливаются и доставляются после окончания интервала тишины. Пустые границы отключают тихие часы.</p></details>
<?php if(!$digestEvents): ?><p>Доставленных совпадений пока нет.</p><?php endif ?>
<?php $batch=null;foreach($digestEvents as $n): if($batch!==$n['delivered_at']):$batch=$n['delivered_at']; ?>
<h3>Дайджест · <?= h($utc($batch)) ?></h3><?php endif ?>
<article class="market-event"><strong><?= h(MARKET_KINDS[$n['kind']]) ?></strong> · <a href="<?= h(marketEventUrl($n)) ?>" rel="noreferrer"><?= h($n['title']) ?></a>
<small><?= h($marketSources[$n['source_key']]['name']) ?> · <?= h($utc($n['observed_at'])) ?> · <?= h($n['detail']) ?></small>
<small>Совпадения: <?= h(implode(', ',json_decode($n['matches'],true,8,JSON_THROW_ON_ERROR))) ?> · <?= h(implode(', ',array_map(static fn($v)=>MARKET_WORK_TYPES[$v]??$v,explode(',',$n['work_type'])))) ?><?= $n['post_id']?' · ссылка на сообщение':'' ?></small>
<?php if(!$n['read_at']): ?><form method="post"><?php formFields('market.digest.read') ?><input type="hidden" name="event" value="<?= (int)$n['event_id'] ?>"><button class="secondary compact">Прочитано</button></form><?php endif ?></article>
<?php endforeach ?>
<?php if($digestNext): ?><a href="<?= h(url('market',['digest_before'=>$digestNext])) ?>#market-digests">Предыдущие уведомления</a><?php endif ?></section>
<section class="panel inset"><h2>Сохранённые запросы</h2>
<p class="muted">Все слова должны встретиться в заголовке или первых 500 символах наблюдаемого текста. Тип работы определяется автоматически по ключевым признакам; возможны несколько типов. Запросы действуют на новые наблюдения после сохранения.</p>
<?php foreach($marketQueries as $rule): ?><details><summary><?= h($rule['name']) ?> · <?= h($rule['keywords']?:'Все слова') ?> · <?= h(MARKET_WORK_TYPES[$rule['work_type']]) ?> · <?= h($sourceOptions[$rule['source_key']]??'Отключённая площадка') ?></summary>
<form method="post"><?php formFields('market.query.save') ?><input type="hidden" name="id" value="<?= (int)$rule['id'] ?>"><?php $ruleFields($rule) ?><button class="secondary compact">Сохранить изменения</button></form>
<form method="post"><?php formFields('market.query.delete') ?><input type="hidden" name="id" value="<?= (int)$rule['id'] ?>"><button class="secondary compact">Удалить запрос</button></form></details><?php endforeach ?>
<?php if(count($marketQueries)<30): ?><details open><summary>Добавить запрос</summary><form method="post"><?php formFields('market.query.save');$ruleFields([]) ?><button class="secondary compact">Сохранить запрос</button></form></details><?php endif ?></section>
