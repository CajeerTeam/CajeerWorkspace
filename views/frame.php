<?php namespace Workspace;
$notice = $_SESSION['notice'] ?? null;
unset($_SESSION['notice']);
$nav=workspaceNavigation($user,($_SESSION['auth_kind']??null)==='emergency'&&!($_SESSION['emergency_verified']??false));
$groups=workspaceNavGroups($nav);
$current = match ($view) {'project','project_management','task','workload','oss','oss_maintenance','github','releases','infrastructure','deployments'=>'projects','document'=>'documents','lead','delivery','service_ops','release_trace'=>'projects',default=>$view};
?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light">
<title><?= h($title) ?> · CajeerWorkspace</title><link rel="stylesheet" href="./style.css"></head>
<body class="<?= $user ? 'signed-in' : 'guest' ?>"><a class="skip" href="#content">К содержимому</a>
<?php if ($user): ?><div class="shell">
<aside class="sidebar"><a class="brand" href="<?= h(url('overview')) ?>"><span class="brandmark" aria-hidden="true"><i></i><i></i><i></i><i></i></span><span>Cajeer<span class="brandlight">Workspace</span></span></a>
<nav class="workspace-nav" aria-label="Основная навигация"><?php foreach($groups as $group): $links=$group['links']; ?>
<?php if(count($links)===1): $n=array_key_first($links); ?><a href="<?= h(url($n)) ?>" <?= $current===$n?'aria-current="page"':'' ?>><?= h($links[$n]) ?></a>
<?php else: ?><details class="nav-group" <?= isset($links[$current])?'open':'' ?>><summary><?= h($group['label']) ?></summary><div class="nav-links"><?php foreach($links as $n=>$label): ?><a href="<?= h(url($n)) ?>" <?= $current===$n?'aria-current="page"':'' ?>><?= h($label) ?></a><?php endforeach ?></div></details><?php endif ?>
<?php endforeach ?></nav>
<details class="profile"><summary><?= h($user['name']) ?> · <?= h(ROLES[$user['role']]) ?></summary><?php if (!empty($user['organizations'])): ?><form method="post"><?php formFields('org.switch') ?><label>Организация<select name="org"><?php selectOptions(array_column($user['organizations'],'name','id'),$user['organization_id']) ?></select></label><button class="secondary compact">Переключить</button></form><?php endif ?><form method="post"><?php formFields('logout') ?><button class="logout">Выйти</button></form></details></aside>
<main id="content" class="main"><div class="heading"><div class="crumb"><a href="<?= h(url('overview')) ?>">Workspace</a><span>/</span><?= h($nav[$current] ?? 'Состояние') ?></div>
<h1><?= h($title) ?></h1></div>
<?php if ($notice): ?><div role="status" class="notice"><?= h($notice) ?></div><?php endif; require ROOT.'/views/'.$view.'.php'; ?>
</main></div><?php else: ?><main id="content" class="guestmain"><?php require ROOT.'/views/'.$view.'.php'; ?></main><?php endif ?>
</body></html>
