<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/views/layout.php';

$user = page_guard('contributor', 'officer', 'admin');
page_header('Contribution summary', 'summary', ['summary.js']);
?>
<div class="page-head">
  <h1>Contribution summary</h1>
  <?php if ($user['role'] !== 'contributor'): ?>
  <div class="segmented" role="group" aria-label="Summary scope">
    <button type="button" data-scope="all" aria-pressed="true">All contributors</button>
    <button type="button" data-scope="mine" aria-pressed="false">My own requests</button>
  </div>
  <?php endif; ?>
</div>
<p class="notice">Totals are built only from <strong>officer-confirmed collection quantities</strong>.
  Contributor estimates and pending, scheduled, cancelled or rejected requests are never counted.</p>
<div id="summary" aria-live="polite" aria-busy="false"></div>
<?php page_footer();
