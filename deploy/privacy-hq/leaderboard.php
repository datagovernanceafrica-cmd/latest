<?php
/**
 * Privacy HQ leaderboard — upload this file to /privacy-hq/leaderboard.php
 *
 *  GET  leaderboard.php                       -> {"leaderboard":[...]}  (top 100)
 *  GET  leaderboard.php?check=NAME&owner=TOK  -> {"available":true|false}
 *  POST leaderboard.php {action:"claim", ownerToken, companyName}
 *         -> 200 {"ok":true}  or  409 {"ok":false,"error":"name_taken"}
 *  POST leaderboard.php {ownerToken, companyName, level, score, trust, ...}
 *         -> saves the score; 409 if the name belongs to another device
 *
 * Company names are UNIQUE (ignoring case, spaces and punctuation, so
 * "Acme Tech", "acme  tech" and "ACME-TECH" are the same name).
 * Data is kept in data/leaderboard.json (blocked from web access).
 */
declare(strict_types=1);

const DATA_DIR   = __DIR__ . '/data';
const DATA_FILE  = DATA_DIR . '/leaderboard.json';
const TOP_ROWS   = 100;
const MAX_BODY   = 4096;
const MAX_PLAYERS = 20000;
const CLAIMS_PER_IP_PER_HOUR = 40;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Max-Age: 86400');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') { http_response_code(204); exit; }

function out(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function lower_u(string $s): string {
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

function substr_u(string $s, int $len): string {
    if (function_exists('mb_substr')) { return mb_substr($s, 0, $len, 'UTF-8'); }
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    return $chars === false ? '' : implode('', array_slice($chars, 0, $len));
}

function clean_name(string $n): string {
    $n = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $n);
    if ($n === null) { return ''; }               // invalid UTF-8
    $n = preg_replace('/\s+/u', ' ', $n) ?? '';
    return substr_u(trim($n), 24);
}

function name_key(string $n): string {
    $k = preg_replace('/[^\p{L}\p{N}]+/u', '', lower_u($n));
    return $k ?? '';
}

function clamp($v, int $min, int $max): int {
    return max($min, min($max, (int)$v));
}

function open_store() {
    if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0750, true); }
    $ht = DATA_DIR . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
    }
    $fh = @fopen(DATA_FILE, 'c+');
    if (!$fh) { out(500, ['ok' => false, 'error' => 'storage_unavailable']); }
    return $fh;
}

function read_all($fh): array {
    rewind($fh);
    $raw = stream_get_contents($fh);
    $d = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($d)) { $d = []; }
    if (!isset($d['players']) || !is_array($d['players'])) { $d['players'] = []; }
    if (!isset($d['claims']) || !is_array($d['claims'])) { $d['claims'] = []; }
    return $d;
}

function write_all($fh, array $d): void {
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($d, JSON_UNESCAPED_UNICODE));
    fflush($fh);
}

function valid_token($t): bool {
    return is_string($t) && preg_match('/^[A-Za-z0-9_\-]{12,128}$/', $t) === 1;
}

/* ------------------------------ GET ------------------------------ */
if ($method === 'GET') {
    $fh = open_store();
    flock($fh, LOCK_SH);
    $d = read_all($fh);
    flock($fh, LOCK_UN);
    fclose($fh);

    if (isset($_GET['check'])) {
        $name = clean_name((string)$_GET['check']);
        $key  = name_key($name);
        if ($key === '') { out(200, ['available' => false, 'error' => 'invalid_name']); }
        $owner = isset($_GET['owner']) && valid_token($_GET['owner']) ? hash('sha256', (string)$_GET['owner']) : '';
        $row = $d['players'][$key] ?? null;
        out(200, ['available' => $row === null || ($owner !== '' && hash_equals((string)$row['owner'], $owner))]);
    }

    $rows = array_values($d['players']);
    usort($rows, function ($a, $b) {
        return [$b['score'], $a['updated']] <=> [$a['score'], $b['updated']];
    });
    $rows = array_slice($rows, 0, TOP_ROWS);
    $list = array_map(function ($r) {
        return [
            'company' => $r['name'],
            'level'   => $r['level'],
            'trust'   => $r['trust'],
            'score'   => $r['score'],
            'status'  => $r['status'],
        ];
    }, $rows);
    out(200, ['leaderboard' => $list]);
}

/* ------------------------------ POST ----------------------------- */
if ($method !== 'POST') { out(405, ['ok' => false, 'error' => 'method_not_allowed']); }

$raw = file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if ($raw === false || strlen($raw) > MAX_BODY) { out(413, ['ok' => false, 'error' => 'too_large']); }
$in = json_decode($raw, true);
if (!is_array($in)) { out(400, ['ok' => false, 'error' => 'bad_json']); }

if (!valid_token($in['ownerToken'] ?? null)) { out(400, ['ok' => false, 'error' => 'bad_owner']); }
$owner = hash('sha256', (string)$in['ownerToken']);

$name = clean_name((string)($in['companyName'] ?? ''));
$key  = name_key($name);
if ($key === '') { out(400, ['ok' => false, 'error' => 'invalid_name']); }

$isClaim = (($in['action'] ?? '') === 'claim');
$now = time();

$fh = open_store();
flock($fh, LOCK_EX);
$d = read_all($fh);

$row = $d['players'][$key] ?? null;
if ($row !== null && !hash_equals((string)$row['owner'], $owner)) {
    flock($fh, LOCK_UN); fclose($fh);
    out(409, ['ok' => false, 'error' => 'name_taken']);
}

if ($row === null) {
    // Limit how many new names one IP can claim per hour (stops mass name-squatting).
    $ip = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $recent = array_values(array_filter($d['claims'][$ip] ?? [], function ($t) use ($now) { return $t > $now - 3600; }));
    if (count($recent) >= CLAIMS_PER_IP_PER_HOUR) {
        flock($fh, LOCK_UN); fclose($fh);
        out(429, ['ok' => false, 'error' => 'too_many_claims']);
    }
    if (count($d['players']) >= MAX_PLAYERS) {
        flock($fh, LOCK_UN); fclose($fh);
        out(503, ['ok' => false, 'error' => 'full']);
    }
    $recent[] = $now;
    $d['claims'][$ip] = $recent;
    foreach ($d['claims'] as $k => $list) {          // drop stale IP entries
        if (!$list || end($list) < $now - 3600) { unset($d['claims'][$k]); }
    }
    $row = ['name' => $name, 'owner' => $owner, 'level' => 1, 'score' => 0, 'trust' => 0,
            'status' => 'in_progress', 'created' => $now, 'updated' => $now];
}
$row['name'] = $name;

if (!$isClaim) {
    $level  = clamp($in['level'] ?? 1, 1, 2);
    $score  = clamp($in['score'] ?? 0, 0, 100000);
    $trust  = clamp($in['trust'] ?? 0, 0, 100);
    $status = (($in['status'] ?? '') === 'completed') ? 'completed' : 'in_progress';

    // Keep each company's best run: higher level wins, then higher score.
    $better = $level > $row['level']
        || ($level === $row['level'] && $score >= $row['score'])
        || ($level === $row['level'] && $status === 'completed' && $row['status'] !== 'completed');
    if ($better) {
        $row['level'] = $level;
        $row['score'] = $score;
        $row['trust'] = $trust;
        $row['status'] = $status;
    }
}
$row['updated'] = $now;
$d['players'][$key] = $row;

write_all($fh, $d);
flock($fh, LOCK_UN);
fclose($fh);
out(200, ['ok' => true]);
