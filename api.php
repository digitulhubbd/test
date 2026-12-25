<?php
$PASS = 'recentdentistry1988';   // শুধু প্রথম লগইনের পাসওয়ার্ড (ইংরেজিতে)। পরে সেটিংস থেকে বদলাবেন
$PUB = __DIR__ . '/data.json';
$PRI = __DIR__ . '/private.php';   // রোগীর তথ্য; ব্রাউজার থেকে খোলা যায় না
$G = "<?php exit;?>\n";
header('Cache-Control: no-store');
$lock = @fopen(__DIR__ . '/api.lock', 'c'); if ($lock) flock($lock, LOCK_EX);
$AF = __DIR__ . '/auth.php';
$A = is_file($AF) ? (json_decode(substr(file_get_contents($AF), strlen($G)), true) ?: []) : [];
$A['tok'] = array_filter($A['tok'] ?? [], fn($exp) => $exp > time());
$me = hash('sha256', $_COOKIE['rd_s'] ?? '');
$auth = isset($A['tok'][$me]);
$ready = !empty($A['hash']) || $PASS !== 'CHANGE-ME';
function saveAuth() { global $AF, $G, $A; put($AF, $G . json_encode($A)); }
function limit($name, $max, $sec) {
    global $A;
    $k = $name . md5($_SERVER['REMOTE_ADDR'] ?? '');
    $A['lim'] = array_filter($A['lim'] ?? [], fn($v) => $v[1] > time());
    $v = $A['lim'][$k] ?? [0, time() + $sec];
    if ($v[0] >= $max) { http_response_code(429); exit; }
    $v[0]++; $A['lim'][$k] = $v; saveAuth();
}
if (isset($_GET['ping'])) {   // সংযোগ পরীক্ষা
    header('Content-Type: application/json');
    echo json_encode(['ok' => 1, 'configured' => $ready, 'write' => is_writable(__DIR__), 'auth' => $auth]);
    exit;
}
if (isset($_GET['login']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    limit('login', 8, 300);
    $pw = (string) (json_decode(file_get_contents('php://input'), true)['pw'] ?? '');
    $ok = !empty($A['hash']) ? password_verify($pw, $A['hash']) : ($ready && hash_equals($PASS, $pw));
    if (!$ok) { http_response_code(403); exit; }
    if (empty($A['hash'])) $A['hash'] = password_hash($pw, PASSWORD_DEFAULT);
    $t = bin2hex(random_bytes(32));
    $A['tok'][hash('sha256', $t)] = time() + 34560000;
    saveAuth();
    setcookie('rd_s', $t, ['expires' => time() + 34560000, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Strict']);
    exit('ok');
}
if (isset($_GET['passwd']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth) { http_response_code(403); exit; }
    $pw = (string) (json_decode(file_get_contents('php://input'), true)['pw'] ?? '');
    if (strlen($pw) < 8) { http_response_code(400); exit; }
    $A['hash'] = password_hash($pw, PASSWORD_DEFAULT);
    $A['tok'] = [$me => $A['tok'][$me]];   // অন্য সব ডিভাইস থেকে লগআউট
    saveAuth(); exit('ok');
}
$pub = is_file($PUB) ? (json_decode(file_get_contents($PUB), true) ?: []) : [];
$pri = is_file($PRI) ? (json_decode(substr(file_get_contents($PRI), strlen($G)), true) ?: []) : [];
$bk = $pri['bk'] ?? [];
$del = $pri['del'] ?? [];
$in = json_decode(file_get_contents('php://input'), true);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$now = (int) round(microtime(true) * 1000);
function put($f, $s) { if (@file_put_contents($f, $s) === false) { http_response_code(500); exit('write-failed'); } }

if (isset($_GET['book']) && $post) {
    if (!is_array($in) || empty($in['d']) || empty($in['k']) || empty($in['n']) || strlen(json_encode($in)) > 2000 || count($bk) > 20000) { http_response_code(400); exit; }
    foreach ($in as $v) if (!is_scalar($v)) { http_response_code(400); exit; }
    if (!preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', (string) $in['d']) || !preg_match('/^\d{1,2}:\d{2}$/', (string) $in['k']) || strlen((string) $in["n"]) > 240) { http_response_code(400); exit; }
    limit('book', 20, 3600);
    $d = $in['d'];
    $used = array_merge($pub['blk'][$d] ?? [], $pub['sb'][$d] ?? []);
    foreach ($bk as $b) if (($b['d'] ?? '') === $d && ($b['st'] ?? '') !== 'rejected') $used[] = $b['k'] ?? '';
    if (in_array($in['k'], $used, true)) { http_response_code(409); exit; }
    $at = isset($in['at']) && is_numeric($in['at']) ? (int) $in['at'] : $now;
    foreach ($bk as $b) if (($b['at'] ?? 0) === $at) $at = $now;
    $in['st'] = 'pending'; $in['at'] = $at; $in['rt'] = $now;
    $pri['bk'] = array_merge($bk, [$in]);
    put($PRI, $G . json_encode($pri)); exit('ok');
}
if (isset($_GET['kv'])) {   // বিল / ক্যাশ / অর্থো রেকর্ড: প্রতিটি entry আলাদাভাবে মেলানো হয়
    if (!$auth) { http_response_code(403); exit; }
    $KV = __DIR__ . '/kv.php';
    $raw = json_decode(file_get_contents('php://input'));
    $k = is_object($raw) ? ($raw->key ?? '') : '';
    if (!$post || !in_array($k, ['cash', 'bills', 'ortho'], true)) { http_response_code(400); exit; }
    $all = is_file($KV) ? json_decode(substr(file_get_contents($KV), strlen($G))) : null;
    if (!is_object($all)) $all = new stdClass;
    $map = isset($all->$k) && is_object($all->$k) ? $all->$k : new stdClass;
    if (isset($raw->patch) && is_object($raw->patch)) foreach ($raw->patch as $id => $v) { if ($v === null) unset($map->$id); else $map->$id = $v; }
    $all->$k = $map;
    put($KV, $G . json_encode($all));
    header('Content-Type: application/json'); echo json_encode($map); exit;
}
if (isset($_GET['p'])) {
    if (!$auth) { http_response_code(403); exit; }
    if ($post && is_array($in)) {
        $del = array_values(array_unique(array_merge($del, array_map('intval', $in['del'] ?? []))));
        $old = []; foreach ($bk as $b) $old[$b['at'] ?? 0] = $b;
        $list = []; $have = [];
        foreach (($in['bk'] ?? []) as $b) {
            $at = $b['at'] ?? 0; if (in_array($at, $del, true)) continue;
            if (isset($old[$at]['rt'])) $b['rt'] = $old[$at]['rt'];
            $list[] = $b; $have[] = $at;
        }
        foreach ($bk as $b) {   // আড়ালে আসা নতুন বুকিং হারাবে না
            $at = $b['at'] ?? 0;
            if (!in_array($at, $del, true) && !in_array($at, $have, true) && ($b['rt'] ?? 0) > (int) ($in['seen'] ?? 0)) $list[] = $b;
        }
        put($PRI, $G . json_encode(['bk' => $list, 'del' => array_slice($del, -2000), 'apsh' => (object) ($in['apsh'] ?? [])])); exit('ok');
    }
    header('Content-Type: application/json');
    echo json_encode(['bk' => $bk, 'del' => $del, 'apsh' => (object) ($pri['apsh'] ?? []), 'now' => $now]); exit;
}
if ($post) {
    if (!$auth) { http_response_code(403); exit; }
    if (!is_array($in)) { http_response_code(400); exit; }
    put($PUB, json_encode($in)); exit('ok');
}
$busy = [];
foreach ($bk as $b) if (($b['st'] ?? '') !== 'rejected' && isset($b['d'], $b['k'])) $busy[$b['d']][] = $b['k'];
$pub['busy'] = (object) $busy;
header('Content-Type: application/json'); echo json_encode($pub);
