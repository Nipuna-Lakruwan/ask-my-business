<?php
require __DIR__ . '/page.php';
page('Ask about the business', 'index.php');
?>
<form id="ask" data-token="<?= e($_SESSION['token']) ?>">
  <label for="question">Your question</label>
  <div class="row"><input id="question" maxlength="300" autocomplete="off" required placeholder="Which customers owe us the most?"><button>Ask</button></div>
</form>
<div class="examples" id="examples">
  <button type="button">Which 5 customers owe us the most?</button>
  <button type="button">What do we need to reorder?</button>
  <button type="button">Total sales by month this year</button>
  <button type="button">Show me staff salaries</button>
</div>
<section id="answer" aria-live="polite"></section>
<p class="note">It can read approved fields only and can't change anything. All data here is made up.<?= stripos((string) getenv('AI_MODEL'), 'llama') === 0 ? ' Built with Llama.' : '' ?></p>
<script src="ask.js"></script>
