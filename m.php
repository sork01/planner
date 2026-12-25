<?php
// The page behind the link: no account, no cookies. js/m.js asks poll.php.
require 'config.php';
require_once __DIR__ . '/src/Polls.php';
$id = pollId($_GET['p'] ?? null);
$poll = $id ? pollRead($id) : null;
if (!$poll) http_response_code(404);
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = fn($f) => '/planner/' . $f . '?v=' . filemtime(__DIR__ . '/' . $f);
$title = $poll ? $poll['title'] : 'This link no longer works';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#09090b">
<meta property="og:title" content="<?= $e($title) ?>">
<?php if ($poll): ?><meta property="og:description" content="<?= $e($poll['name']) ?> asks which time suits you. Tick and send, no account needed."><?php endif ?>

<title><?= $e($title) ?></title>
<link rel="icon" type="image/svg+xml" href="/planner/favicon.svg">
<link rel="stylesheet" href="/lib/fonts/inter.css">
<link rel="stylesheet" href="<?= $v('css/meet.css') ?>">
</head>
<body class="guest" data-id="<?= $e($poll ? $id : '') ?>">
<main>
<?php if (!$poll): ?>
  <h1>This link no longer works</h1>
  <p class="lead">Ask the person who sent it for a new one.</p>
<?php else: ?>
  <p class="from"><?= $e($poll['name']) ?> asks</p>
  <h1><?= $e($poll['title']) ?></h1>
<?php if ($poll['place'] !== ''): ?>  <p class="place"><?= $e($poll['place']) ?></p>
<?php endif; if ($poll['note'] !== ''): ?>  <p class="note"><?= nl2br($e($poll['note'])) ?></p>
<?php endif ?>
  <div id="decided" hidden></div>
  <form id="answer" autocomplete="off" hidden>
    <p class="zone" id="zone" hidden></p>
    <ul class="vote" id="options"></ul>
    <div class="send">
      <label for="name">Your name</label>
      <input id="name" type="text" maxlength="40" autocomplete="given-name">
      <p class="wrong" id="wrong" role="alert"></p>
      <button class="main" id="send">Send my answer</button>
    </div>
  </form>
  <noscript><p class="lead">This page needs JavaScript.</p></noscript>
<?php endif ?>
</main>
<p class="toast" id="toast" role="status"></p>
<script src="<?= $v('js/freetime.js') ?>"></script>
<script src="<?= $v('js/m.js') ?>"></script>
</body>
</html>
