<?php
/**
 * One-time database installer for hosted deployments (e.g. Railway) where you
 * cannot run the mysql command-line client.
 *
 * It is DISABLED unless the environment variable INSTALL_TOKEN is set (16+ characters).
 *   1. Set INSTALL_TOKEN on the web service and redeploy.
 *   2. Open https://<your-app>/install.php?token=<INSTALL_TOKEN>
 *   3. Click "Install". It runs database/railway.sql (schema + synthetic seed data).
 *   4. Delete the INSTALL_TOKEN variable afterwards, which switches this page off again.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$token = (string)(getenv('INSTALL_TOKEN') ?: '');
$given = (string)($_GET['token'] ?? $_POST['token'] ?? '');
if (strlen($token) < 16 || !hash_equals($token, $given)) {
    http_response_code(404);
    echo '<!doctype html><title>Not found</title><p>Not found.</p>';
    exit;
}

$db = config('db');
$messages = [];
$ok = false;

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $m = new mysqli($db['host'], $db['user'], $db['password'], $db['name'], (int)$db['port']);
    $m->set_charset('utf8mb4');
    $existing = (int)$m->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'")->fetch_row()[0];
    $messages[] = sprintf('Connected to database "%s" on %s:%d. Tables already installed: %s.', $db['name'], $db['host'], $db['port'], $existing ? 'yes' : 'no');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($existing && empty($_POST['reset'])) {
            $messages[] = 'Tables already exist. Tick "reset" to drop them and reload the demo data.';
        } else {
            $sql = file_get_contents(dirname(__DIR__) . '/database/railway.sql');
            $m->multi_query($sql);
            $n = 0;
            do {
                $n++;
                if ($r = $m->store_result()) { $r->free(); }
            } while ($m->more_results() && $m->next_result());
            $counts = [];
            foreach (['users', 'material_types', 'collection_points', 'collection_slots', 'pickup_requests', 'collections'] as $t) {
                $counts[] = $t . ': ' . $m->query("SELECT COUNT(*) FROM `$t`")->fetch_row()[0];
            }
            $messages[] = "Installed ($n statements). Rows: " . implode(', ', $counts) . '.';
            $messages[] = 'Done. Now DELETE the INSTALL_TOKEN variable in Railway to disable this page.';
            $ok = true;
        }
    }
} catch (Throwable $e) {
    $messages[] = 'Error: ' . $e->getMessage();
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>EcoCollect installer</title><link rel="stylesheet" href="assets/css/app.css"></head>
<body><main class="container"><section class="card narrow">
  <h1>EcoCollect database installer</h1>
  <?php foreach ($messages as $msg): ?><p class="<?= str_starts_with($msg, 'Error') ? 'form-alert' : 'notice' ?>"><?= e($msg) ?></p><?php endforeach; ?>
  <?php if (!$ok): ?>
  <form method="post" class="stack">
    <input type="hidden" name="token" value="<?= e($given) ?>">
    <label class="checkbox"><input type="checkbox" name="reset" value="1"> Reset: drop existing EcoCollect tables and reload the demo data</label>
    <button class="btn btn-primary" type="submit">Install schema + demo data</button>
  </form>
  <?php else: ?>
  <p><a class="btn btn-primary" href="login.php">Go to sign in</a> (all demo accounts use <code>Passw0rd!</code>)</p>
  <?php endif; ?>
</section></main></body></html>
