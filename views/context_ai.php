<?php namespace Workspace;
$input=$context['input'];$kind=$input['kind'];$financial=in_array($kind,['order','portfolio'],true);
$back=match($kind){'task'=>url('task',['id'=>$input['id']]),'review'=>url('lead',['project'=>$input['project']]),'order'=>url('clients',['id'=>$input['id']]),'shift'=>url('catalog',['project'=>$input['project'],'service'=>$input['id']]),'portfolio'=>url('company',['a'=>$input['a'],'b'=>$input['b']])};
?>
<p><a href="<?= h($back) ?>">← Вернуться к исходному разделу</a></p>
<section class="panel inset"><h2><?= h(CONTEXT_AI_KINDS[$kind]) ?> · AI-ассистент</h2>
<p>Контекст выбранного объекта. Ответ не изменяет данные и не отправляется клиенту. Сверяйте черновик перед использованием. <?= $financial?'Точные суммы и клиентский текст рассчитываются сервером; модель получает только качественные признаки и выбирает источники.':'Модель получает ограниченные сведения задачи или review / смены; не храните секреты в названиях и причинах ожидания.' ?></p>
<?php if($context['truncated']): ?><p class="notice">Выборка ограничена. Некоторые связанные записи не показаны.</p><?php endif ?>
<?php if($result!==null): ?><h3>Ответ / черновик AI</h3><p><?= h(gmdate('Y-m-d H:i:s',$observed)) ?> UTC · актуально на момент проверки, при изменениях сформируйте заново.</p><pre class="release-text"><?= h($result['answer']) ?></pre>
<?php if(isset($result['draft'])): ?><h3>Клиентский статус — серверный черновик</h3><label>Скопируйте после проверки<textarea readonly rows="12"><?= h($result['draft']) ?></textarea></label><?php endif ?>
<h3>Выбранные источники</h3><ul><?php foreach($result['links'] as $s): ?><li><a href="<?= h($s['href']) ?>">[<?= h($s['ref']) ?>] <?= h($s['title']) ?></a></li><?php endforeach ?></ul>
<p><a href="<?= h(url('assistant',['project'=>$context['project']])) ?>">История вызовов, стоимость и оценка полезности</a></p>
<?php else: ?>
<form method="post" action="<?= h(url('context_ai')) ?>"><?php formFields('ai.context') ?><input type="hidden" name="kind" value="<?= h($kind) ?>"><input type="hidden" name="fingerprint" value="<?= h(aiFingerprint($context)) ?>">
<?php if($kind==='portfolio'): foreach(['a','b'] as $k): foreach($input[$k]['projects'] as $id): ?><input type="hidden" name="<?= h($k) ?>[projects][]" value="<?= h($id) ?>"><?php endforeach;foreach(['team','start','end'] as $f): ?><input type="hidden" name="<?= h($k) ?>[<?= h($f) ?>]" value="<?= h($input[$k][$f]??'') ?>"><?php endforeach;endforeach;else: ?><input type="hidden" name="project" value="<?= h($input['project']) ?>"><input type="hidden" name="id" value="<?= h($input['id']) ?>"><?php endif ?>
<label>Что подготовить<select name="intent"><?php selectOptions(CONTEXT_AI_INTENTS[$kind],$intent) ?></select></label>
<details><summary>Предпросмотр данных, передаваемых в OpenAI</summary><pre class="release-text"><?= h(json_encode(json_decode(contextAiPayload($context,$intent)['input'],true,32,JSON_THROW_ON_ERROR),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)) ?></pre></details>
<label><input type="checkbox" name="consent" value="yes" required> Разрешаю передать указанный контекст в OpenAI API.</label><button>Подготовить ответ</button></form>
<?php endif ?>
<h3>Фактические данные приложения</h3><?php foreach($context['sources'] as $s): ?><article class="panel inset"><h4><a href="<?= h($s['href']) ?>">[<?= h($s['ref']) ?>] <?= h($s['title']) ?></a></h4><p><?= h($s['summary']) ?></p><?php foreach($s['fields'] as $label=>$value): ?><div class="splitrow"><span><?= h($label) ?></span><b><?= h($value) ?></b></div><?php endforeach ?></article><?php endforeach ?>
</section>
