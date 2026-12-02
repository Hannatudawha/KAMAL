<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/views/layout.php';

$user = page_guard('contributor', 'officer', 'admin');
page_header('SOAP / XML service demo', 'soap', ['soap-demo.js']);
?>
<h1>SOAP / XML service demo</h1>
<p class="lead">This page calls the read-only SOAP operation <code>GetPickupStatus(requestId)</code>, shows the raw XML
  exchange and parses the XML response in the browser with <code>DOMParser</code>. It uses your signed-in session, so the
  same access rules as <code>GET /api/pickup-requests/{id}</code> apply<?= $user['role'] === 'contributor' ? ' &ndash; you can only look up your own requests' : '' ?>.</p>
<p><a href="<?= e(url('soap/server.php?wsdl')) ?>" target="_blank" rel="noopener">View the WSDL service contract</a></p>

<section class="card">
  <form id="soap-form" class="filters" novalidate>
    <div class="field">
      <label for="soap-id">Request ID</label>
      <input id="soap-id" name="requestId" type="number" min="1" required value="1">
      <p class="field-error" data-for="requestId"></p>
    </div>
    <div class="field"><label for="soap-pick">or pick one of yours</label><select id="soap-pick"><option value="">–</option></select></div>
    <button class="btn btn-primary" type="submit">Call GetPickupStatus</button>
  </form>
  <div id="soap-result" aria-live="polite"></div>
</section>

<div class="two-col">
  <section class="card"><h2>XML request</h2><pre class="xml" id="soap-req">–</pre></section>
  <section class="card"><h2>XML response <span id="soap-status" class="muted"></span></h2><pre class="xml" id="soap-res">–</pre></section>
</div>
<?php page_footer();
