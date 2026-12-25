<?php
require_once __DIR__ . '/../sso/auth.php';
$user = requireAuth();
$csrf = ssoGenerateCsrfToken();
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = fn($f) => $f . '?v=' . filemtime(__DIR__ . '/' . $f);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#09090b">
<meta name="csrf-token" content="<?= $e($csrf) ?>">
<title>Find a time</title>
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<link rel="stylesheet" href="/lib/fonts/inter.css">
<link rel="stylesheet" href="<?= $v('css/meet.css') ?>">
<script src="/lib/menu/menu.js" defer></script>
</head>
<body>
<header class="top">
  <a href="./">← Calendar</a>
  <app-menu name="<?= $e($user['display_name'] ?: $user['username']) ?>"></app-menu>
</header>
<main>
  <h1>Find a time</h1>
  <p class="lead">Suggest a few times and send the link. Everybody marks what suits them, without an account.</p>

  <form id="ask" class="card" autocomplete="off">
    <label for="title">What is it?</label>
    <input id="title" type="text" maxlength="100" placeholder="Dinner at ours" required>
    <div class="two">
      <div><label for="place">Where <small>if you know</small></label><input id="place" type="text" maxlength="120"></div>
      <div><label for="length">How long</label>
        <select id="length">
          <option value="30">30 minutes</option><option value="60">1 hour</option><option value="90">1½ hours</option><option value="120" selected>2 hours</option>
          <option value="180">3 hours</option><option value="240">4 hours</option><option value="0">The whole day</option>
        </select></div>
    </div>
    <label for="note">Anything they should know <small>if you like</small></label>
    <textarea id="note" rows="2" maxlength="500"></textarea>

    <fieldset>
      <legend>Times</legend>
      <p class="find" id="find"><span>Free in my calendar:</span>
        <button type="button" data-when="morning">Mornings</button><button type="button" data-when="afternoon">Afternoons</button><button type="button" data-when="evening">Evenings</button><button type="button" data-when="weekend">Weekends</button></p>
      <ul class="times" id="times"></ul>
      <p class="own"><label for="day" class="sr">Date</label><input id="day" type="date"><label for="time" class="sr">Time</label><select id="time"></select><button type="button" id="add">Add this time</button></p>
    </fieldset>
    <p class="wrong" id="wrong" role="alert"></p>
    <button class="main" id="send">Make the link</button>
  </form>

  <div id="polls"></div>
</main>
<p class="toast" id="toast" role="status"></p>
<script src="<?= $v('js/freetime.js') ?>"></script>
<script src="<?= $v('js/meet.js') ?>"></script>
</body>
</html>
