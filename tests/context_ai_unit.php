<?php
declare(strict_types=1);
namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';require ROOT.'/app/Web.php';
$n=0;
function ctxCheck(bool $ok,string $label): void {global $n;if(!$ok)throw new \RuntimeException($label);$n++;}
function ctxDeny(callable $fn,int $status): void {try{$fn();}catch(Problem $e){ctxCheck($e->status===$status,'expected '.$status.' got '.$e->status);return;}throw new \RuntimeException('Expected rejection');}
function ctxFixture(string $answer,array $refs): array {return ['status'=>'completed','usage'=>['input_tokens'=>20,'output_tokens'=>8],'output'=>[['type'=>'message','role'=>'assistant','status'=>'completed','content'=>[['type'=>'output_text','text'=>json_encode(['answer'=>$answer,'sources'=>$refs],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]]]]];}
$input=contextAiInput(['kind'=>'task','project'=>'2','id'=>'9']);ctxCheck($input===['kind'=>'task','project'=>2,'id'=>9],'exact selection');
ctxDeny(fn()=>contextAiInput(['kind'=>'unknown','project'=>2,'id'=>9]),422);ctxDeny(fn()=>contextAiInput(['kind'=>'task','project'=>2,'id'=>0]),422);
$scenario=['projects'=>['2','1','2'],'team'=>'','start'=>'2026-11-02','end'=>'2026-11-09'];$x=contextAiInput(['kind'=>'portfolio','a'=>$scenario,'b'=>$scenario]);ctxCheck($x['a']['projects']===[1,2]&&$x['a']['team']===null,'canonical comparison');
$source=['ref'=>'F1','kind'=>'context','title'=>'Private title','summary'=>'Есть задолженность.','href'=>'./?p=clients&id=9','fields'=>['Остаток к оплате'=>money(12550).' EUR'],'provider'=>['currency'=>'EUR']];
$source2=['ref'=>'F2','kind'=>'context','title'=>'Order action','summary'=>'Ожидается приёмка.','href'=>'./?p=clients&id=9','fields'=>['Срок'=>'2026-12-01'],'provider'=>[]];
$c=['input'=>['kind'=>'order','project'=>2,'id'=>9],'project'=>2,'role'=>'owner','policy'=>['model'=>'test'],'sources'=>[$source,$source2],'truncated'=>false,'evidence'=>str_repeat('a',64)];
$p=contextAiPayload($c,'status');ctxCheck($p['store']===false&&!isset($p['tools'],$p['previous_response_id']),'no side effects');ctxCheck($p['text']['format']['strict']&&$p['text']['format']['schema']['properties']['answer']['enum']===['Факты'],'constrained financial response');ctxCheck(!str_contains($p['input'],'125')&&!str_contains($p['input'],'Private title')&&!str_contains($p['input'],'./?')&&!str_contains($p['input'],'2026-12-01'),'money, personal titles, dates, urls remain local');
$r=contextAiResult(ctxFixture('Факты',['F2','F1']),$c);ctxCheck($r['links']===[$source2,$source]&&str_starts_with($r['answer'],'[F2]'),'prioritized facts');ctxCheck(str_contains($r['draft'],money(12550).' EUR')&&strpos($r['draft'],'приёмка')<strpos($r['draft'],'задолженность'),'server status ordered by AI');
ctxDeny(fn()=>contextAiResult(ctxFixture('999999 EUR',['F1']),$c),503);ctxDeny(fn()=>contextAiResult(ctxFixture('Факты',['F99']),$c),503);ctxDeny(fn()=>contextAiResult(ctxFixture('Факты',[]),$c),503);ctxDeny(fn()=>contextAiResult(ctxFixture('Факты',['F1','F1']),$c),503);
$c['input']['kind']='task';$source['summary']='Есть зависимость.';$c['sources']=[$source];$c['sources'][0]['fields']=['Исполнитель'=>'PERSON_NEVER_SENT'];$p=contextAiPayload($c,'handoff');ctxCheck(!str_contains($p['input'],'PERSON_NEVER_SENT')&&!str_contains($p['input'],'./?'),'no personal names or source URL');ctxCheck(contextAiResult(ctxFixture('Проверьте зависимость [F1]',['F1']),$c)['answer']==='Проверьте зависимость [F1]','grounded handoff');
ctxDeny(fn()=>contextAiResult(ctxFixture('Неизвестный факт [F9]',['F1']),$c),503);ctxDeny(fn()=>contextAiResult(ctxFixture('Нет ссылки',['F1']),$c),503);ctxDeny(fn()=>contextAiResult(ctxFixture('https://evil.test [F1]',['F1']),$c),503);
ctxCheck(contextAiDirection(100,50)==='ниже'&&contextAiDirection(50,100)==='выше'&&contextAiDirection(100,100)==='без изменений','exact comparison direction');
ctxCheck(contextAiMoney(['outstanding'=>50],'EUR',['outstanding'=>'Остаток'])===['Остаток'=>money(50).' EUR'],'server money');
ctxCheck(!in_array('shift_context',AI_DEFAULT_DATA,true)&&!in_array('review_context',AI_DEFAULT_DATA,true),'opt-in sensitive modes');
$_SESSION=['csrf'=>'test'];$u=['id'=>1,'role'=>'owner','name'=>'Fixture','organization_id'=>1];$r=contextAiResult(ctxFixture('<script>evil</script> [F1]',['F1']),$c);ob_start();pageView('context_ai','Test',$u,['context'=>$c,'result'=>$r,'observed'=>time(),'intent'=>'delay']);$html=ob_get_clean();ctxCheck(!str_contains($html,'<script>')&&str_contains($html,'&lt;script&gt;')&&str_contains($html,'href="./?p=clients&amp;id=9"'),'escaped rendering');
echo "OK · $n contextual AI unit checks\n";
