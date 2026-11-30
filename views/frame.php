<?php namespace Workspace;
$notice = $_SESSION['notice'] ?? null;
unset($_SESSION['notice']);
$nav=workspaceNavigation($user,($_SESSION['auth_kind']??null)==='emergency'&&!($_SESSION['emergency_verified']??false));
$frameGroups=workspaceNavGroups($nav);
$current = match ($view) {'access_lifecycle'=>'team','project','project_management','task','workload','oss','oss_maintenance','oss_triage','github','releases','infrastructure','deployments'=>'projects','document'=>'documents','lead','delivery','service_ops','release_trace'=>'projects',default=>$view};
?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light">
<title><?= h($title) ?> · CajeerWorkspace</title><link rel="stylesheet" href="./style.css"></head>
<body class="<?= $user ? 'signed-in' : 'guest' ?>"><a class="skip" href="#content">К содержимому</a>
<?php if ($user): ?><div class="shell">
<aside class="sidebar"><a class="brand" href="<?= h(url('overview')) ?>"><span class="brandmark" aria-hidden="true"><i></i><i></i><i></i><i></i></span><span>Cajeer<span class="brandlight">Workspace</span></span></a>
<nav class="workspace-nav" aria-label="Основная навигация"><?php foreach($frameGroups as $frameGroup): $frameLinks=$frameGroup['links']; ?>
<?php if(count($frameLinks)===1): $framePage=array_key_first($frameLinks); ?><a href="<?= h(url($framePage)) ?>" <?= $current===$framePage?'aria-current="page"':'' ?>><?= h($frameLinks[$framePage]) ?></a>
<?php else: ?><details class="nav-group" <?= isset($frameLinks[$current])?'open':'' ?>><summary><?= h($frameGroup['label']) ?></summary><div class="nav-links"><?php foreach($frameLinks as $framePage=>$frameLabel): ?><a href="<?= h(url($framePage)) ?>" <?= $current===$framePage?'aria-current="page"':'' ?>><?= h($frameLabel) ?></a><?php endforeach ?></div></details><?php endif ?>
<?php endforeach ?></nav>
<details class="profile"><summary><?= h($user['name']) ?> · <?= h(ROLES[$user['role']]) ?></summary><?php if (!empty($user['organizations'])): ?><form method="post"><?php formFields('org.switch') ?><label>Организация<select name="org"><?php selectOptions(array_column($user['organizations'],'name','id'),$user['organization_id']) ?></select></label><button class="secondary compact">Переключить</button></form><?php endif ?><form method="post"><?php formFields('logout') ?><button class="logout">Выйти</button></form></details></aside>
<main id="content" tabindex="-1" class="main"><div class="heading"><div class="crumb"><a href="<?= h(url('overview')) ?>">Workspace</a><span>/</span><?= h($nav[$current] ?? 'Состояние') ?></div>
<h1><?= h($title) ?></h1></div>
<?php if ($notice): ?><div role="status" class="notice"><?= h($notice) ?></div><?php endif; require ROOT.'/views/'.$view.'.php'; ?>
</main></div><?php else: ?><main id="content" tabindex="-1" class="guestmain"><?php require ROOT.'/views/'.$view.'.php'; ?></main><?php endif ?>
</body></html>
