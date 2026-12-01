<?php
/**
 * GitHub -> cPanel auto-deploy for orama.
 *
 * - Verifies GitHub's X-Hub-Signature-256 (HMAC-SHA256) with hash_equals.
 * - Only deploys on a "push" to refs/heads/main.
 * - If PHP exec() is enabled, runs `git fetch origin main && git reset --hard origin/main`.
 * - If PHP exec() is disabled (e.g. cPanel lsphp disable_functions), queues a deploy flag
 *   outside the web root at /home/hakilico/.deploy-flags/orama.pending for the
 *   1-minute cPanel cron runner (/home/hakilico/bin/deploy-queued.sh) and returns 202.
 * - Secret is read from a file OUTSIDE the web root (never stored in the repo):
 *       /home/hakilico/.deploy-secrets/orama.txt
 * - Brief log: /home/hakilico/.deploy-logs/orama.log
 */

declare(strict_types=1);

const SITE        = 'orama';
const HOME_DIR    = '/home/hakilico';
const SECRET_FILE = HOME_DIR . '/.deploy-secrets/' . SITE . '.txt';
const FLAG_DIR    = HOME_DIR . '/.deploy-flags';
const FLAG_FILE   = FLAG_DIR . '/' . SITE . '.pending';
const LOG_DIR     = HOME_DIR . '/.deploy-logs';
const DEPLOY_DIR  = __DIR__;   // the site folder, which must be a git clone of the repo
const BRANCH      = 'main';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

function deploy_log(string $msg): void {
    if (!is_dir(LOG_DIR)) { @mkdir(LOG_DIR, 0700, true); }
    @file_put_contents(LOG_DIR . '/' . SITE . '.log', gmdate('c') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function finish(int $code, string $msg): void {
    http_response_code($code);
    echo $msg . "\n";
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    finish(405, 'Method Not Allowed');
}

$secretPath = getenv('MANTONIES_DEPLOY_SECRET_FILE');
$secretFile = (is_string($secretPath) && $secretPath !== '') ? $secretPath : SECRET_FILE;
$secret = is_readable($secretFile) ? trim((string) file_get_contents($secretFile)) : '';
if ($secret === '') {
    deploy_log('ERROR secret file missing or empty');
    finish(500, 'Deploy not configured');
}

$payload   = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
$expected  = 'sha256=' . hash_hmac('sha256', $payload === false ? '' : $payload, $secret);
if ($signature === '' || !hash_equals($expected, $signature)) {
    deploy_log('DENIED bad signature from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    finish(403, 'Forbidden');
}

$event = $_SERVER['HTTP_X_GITHUB_EVENT'] ?? '';
if ($event === 'ping') {
    deploy_log('ping ok');
    finish(200, 'pong');
}
if ($event !== 'push') {
    finish(202, 'Ignored event: ' . preg_replace('/[^a-z_]/', '', $event));
}

// Body may be JSON or form-encoded (payload=...).
$data = json_decode((string) $payload, true);
if (!is_array($data) && isset($_POST['payload'])) {
    $data = json_decode((string) $_POST['payload'], true);
}
$ref = is_array($data) ? (string) ($data['ref'] ?? '') : '';
if ($ref !== 'refs/heads/' . BRANCH) {
    finish(202, 'Ignored ref');
}

if (!is_dir(DEPLOY_DIR . '/.git')) {
    deploy_log('ERROR ' . DEPLOY_DIR . ' is not a git checkout');
    finish(500, 'Deploy folder is not a git checkout');
}

$after = preg_replace('/[^a-f0-9]/i', '', substr((string) ($data['after'] ?? ''), 0, 12));

if (!function_exists('exec')) {
    $flagDirPath = getenv('MANTONIES_DEPLOY_FLAG_DIR');
    $flagDir = (is_string($flagDirPath) && $flagDirPath !== '') ? rtrim($flagDirPath, '/') : FLAG_DIR;
    $flagFile = $flagDir . '/' . SITE . '.pending';

    if (!is_dir($flagDir) && !@mkdir($flagDir, 0700, true)) {
        deploy_log('ERROR exec() disabled and could not create flag dir');
        finish(500, 'Deploy queue unavailable');
    }

    $trigger = json_encode([
        'site'     => SITE,
        'dir'      => DEPLOY_DIR,
        'branch'   => BRANCH,
        'commit'   => $after,
        'queuedAt' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES);

    if (@file_put_contents($flagFile, $trigger . "\n", LOCK_EX) === false) {
        deploy_log("ERROR failed to queue commit=$after");
        finish(500, 'Deploy queue write failed');
    }
    @chmod($flagFile, 0600);
    deploy_log("QUEUED commit=$after");
    finish(202, 'Queued ' . $after);
}

$cmd = 'export HOME=' . escapeshellarg(HOME_DIR)
     . ' && export PATH="$PATH:/usr/local/bin:/usr/bin:/bin:/usr/local/cpanel/3rdparty/bin"'
     . ' && cd ' . escapeshellarg(DEPLOY_DIR)
     . ' && git fetch --quiet origin ' . BRANCH
     . ' && git reset --hard origin/' . BRANCH
     . ' 2>&1';
$out = [];
$rc  = 1;
exec($cmd, $out, $rc);
$summary = trim(implode(' | ', array_slice($out, -3)));

if ($rc !== 0) {
    deploy_log("FAIL rc=$rc commit=$after $summary");
    finish(500, 'Deploy failed');
}
deploy_log("OK commit=$after $summary");
finish(200, 'Deployed ' . $after);
