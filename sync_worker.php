<?php
// ==========================================
// ১. কনফিগারেশন (অটোমেটিক যুক্ত করা হয়েছে)
// ==========================================
$SECRET_KEY = 'a3977eb5c3b5a17cad1160ebd7727484';

ini_set('display_errors', '0');
ignore_user_abort(true);
if (function_exists('set_time_limit') && strpos((string)ini_get('disable_functions'), 'set_time_limit') === false) {
    set_time_limit(120);
}
ini_set('memory_limit', '128M');
date_default_timezone_set('Asia/Dhaka');

$baseDir     = __DIR__;
$configFile  = $baseDir . '/worker_config.json';
$pendingFile = $baseDir . '/local_pending.json';
$sentFile    = $baseDir . '/local_sent.json';
$lockFile    = $baseDir . '/worker.lock';

function w_read($path) {
    if (strpos($path, 'php://') !== 0 && !file_exists($path)) return '';
    $res = file_get_contents($path);
    return ($res !== false) ? $res : '';
}

function w_write($path, $content) {
    return file_put_contents($path, $content, LOCK_EX) !== false;
}

function w_curl_get($url, $timeout = 5) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, trim($url));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'User-Agent: Mozilla/5.0',
        'Accept: application/json'
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return $res;
}

function w_curl_post($url, $data, $timeout = 4) {
    $ch = curl_init(trim($url));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64)'
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    $res = curl_exec($ch);
    curl_close($ch);
    return $res;
}

function w_finish_http($jsonArray) {
    $output = json_encode($jsonArray);
    if (!headers_sent()) {
        header('Content-Type: application/json');
        header('Connection: close');
    }
    echo $output;
    if (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();

    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } elseif (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
}

function w_add_pending($pendingFile, $items) {
    $fp = fopen($pendingFile, 'c+');
    if (!$fp) return false;
    if (flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $data = !empty($raw) ? json_decode($raw, true) : [];
        if (!is_array($data)) $data = [];

        foreach ($items as $it) {
            $num = preg_replace('/\D/', '', (string)($it['number'] ?? ''));
            if (empty($num)) continue;
            $data[$num] = [
                'number'     => $num,
                'srv_name'   => $it['srv_name'] ?? 'Service',
                'rid'        => $it['rid'] ?? substr($num, 0, 5),
                'chat_id'    => (string)($it['chat_id'] ?? ''),
                'created_at' => (int)($it['created_at'] ?? time())
            ];
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    return true;
}

function w_claim_pending($pendingFile, $matchedNums, $expiredNums) {
    $claimed = [];
    $fp = fopen($pendingFile, 'c+');
    if (!$fp) return $claimed;
    if (flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $data = !empty($raw) ? json_decode($raw, true) : [];
        if (!is_array($data)) $data = [];

        $changed = false;
        foreach ($expiredNums as $exp) {
            if (isset($data[$exp])) {
                unset($data[$exp]);
                $changed = true;
            }
        }
        foreach ($matchedNums as $m) {
            if (isset($data[$m])) {
                $claimed[$m] = $data[$m];
                unset($data[$m]);
                $changed = true;
            }
        }

        if ($changed) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
            fflush($fp);
        }
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    return $claimed;
}

function w_save_config($configFile, $input) {
    $existing = file_exists($configFile) ? json_decode(w_read($configFile), true) : [];
    if (!is_array($existing)) $existing = [];

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $selfUrl = (!empty($_SERVER['HTTP_HOST']) && !empty($_SERVER['SCRIPT_NAME']))
        ? ($scheme . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME'])
        : ($existing['self_url'] ?? '');

    $cfg = [
        'callback_url' => $input['callback_url'] ?? ($existing['callback_url'] ?? ''),
        'poll_url'     => $input['poll_url'] ?? ($existing['poll_url'] ?? ''),
        'self_url'     => $selfUrl
    ];
    w_write($configFile, json_encode($cfg, JSON_PRETTY_PRINT));
    return $cfg;
}

$isCli = (php_sapi_name() === 'cli');
$hop   = 0;

if (!$isCli) {
    $rawBody = w_read('php://input');
    $jsonIn  = !empty($rawBody) ? json_decode($rawBody, true) : null;

    if (is_array($jsonIn) && isset($jsonIn['action'])) {
        if (!hash_equals((string)$SECRET_KEY, (string)($jsonIn['secret_key'] ?? ''))) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'msg' => 'Secret Key mismatch!']);
            exit;
        }

        $action = $jsonIn['action'];

        if ($action === 'ping') {
            w_save_config($configFile, $jsonIn);
            header('Content-Type: application/json');
            echo json_encode(['status' => 'ok', 'msg' => 'Worker Connected']);
            exit;
        }

        if ($action === 'push') {
            w_save_config($configFile, $jsonIn);
            $items = $jsonIn['numbers'] ?? [];
            if (is_array($items) && !empty($items)) {
                w_add_pending($pendingFile, $items);
            }
            w_finish_http(['status' => 'ok', 'queued' => count($items)]);
        } elseif ($action === 'continue') {
            $hop = (int)($jsonIn['hop'] ?? 0);
            w_finish_http(['status' => 'ok', 'hop' => $hop]);
        } else {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'msg' => 'Unknown action']);
            exit;
        }
    } else {
        $getKey = $_GET['key'] ?? '';
        if (!hash_equals((string)$SECRET_KEY, (string)$getKey)) {
            http_response_code(403);
            exit('Unauthorized');
        }
        w_finish_http(['status' => 'ok', 'mode' => 'cron']);
    }
}

$lockFp = fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    exit;
}

$cfg = file_exists($configFile) ? json_decode(w_read($configFile), true) : [];
if (!is_array($cfg) || empty($cfg['poll_url']) || empty($cfg['callback_url'])) {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
    exit;
}

$startTime      = time();
$maxLoopSeconds = 45;
$sleepSeconds   = 3;
$stillPending   = false;

while ((time() - $startTime) < $maxLoopSeconds) {
    $rawPending = trim(w_read($pendingFile));
    if (empty($rawPending) || $rawPending === '[]' || $rawPending === '{}') {
        $stillPending = false;
        break;
    }

    $pending = json_decode($rawPending, true);
    if (!is_array($pending) || empty($pending)) {
        $stillPending = false;
        break;
    }

    $now         = time();
    $activeNums  = [];
    $expiredNums = [];

    foreach ($pending as $num => $item) {
        $created = (int)($item['created_at'] ?? 0);
        if (($now - $created) > 240) {
            $expiredNums[] = $num;
        } else {
            $activeNums[$num] = $item;
        }
    }

    if (empty($activeNums)) {
        if (!empty($expiredNums)) {
            w_claim_pending($pendingFile, [], $expiredNums);
        }
        $stillPending = false;
        break;
    }

    $stillPending = true;

    $apiResRaw = w_curl_get($cfg['poll_url'], 5);
    $apiData   = !empty($apiResRaw) ? json_decode($apiResRaw, true) : null;

    $matchedNums    = [];
    $matchedPayload = [];

    if (is_array($apiData) && ($apiData['status'] ?? '') === 'success') {
        $rows = [];
        foreach ($apiData as $val) {
            if (is_array($val) && !empty($val) && is_array(reset($val))) {
                $rows = $val;
                break;
            }
        }

        $pool = [];
        foreach ($rows as $row) {
            $cNum = preg_replace('/\D/', '', (string)($row['number'] ?? ''));
            if (!empty($cNum)) {
                $pool[$cNum][] = $row;
            }
        }

        $sentHistory = file_exists($sentFile) ? json_decode(w_read($sentFile), true) : [];
        if (!is_array($sentHistory)) $sentHistory = [];
        $sentLookup = array_flip($sentHistory);

        foreach ($activeNums as $num => $item) {
            if (!isset($pool[$num])) continue;

            foreach ($pool[$num] as $row) {
                $codeVal = (string)($row['code'] ?? '');
                $fullMsg = (string)($row['text'] ?? $row['message'] ?? 'N/A');
                if ($codeVal === '' && preg_match('/\b(\d{3}-\d{3}|\d{4,8})\b/', $fullMsg, $m)) {
                    $codeVal = $m[1];
                }
                $rowTime = (string)($row['time'] ?? '');
                $bHash   = md5($num . '_' . $codeVal . '_' . $rowTime . '_' . $fullMsg);

                if (isset($sentLookup[$bHash])) continue;

                $matchedNums[] = $num;
                $matchedPayload[$num] = [
                    'code'     => $codeVal,
                    'full_msg' => $fullMsg,
                    'b_hash'   => $bHash
                ];
                break;
            }
        }
    }

    if (!empty($expiredNums) || !empty($matchedNums)) {
        $claimed = w_claim_pending($pendingFile, $matchedNums, $expiredNums);

        if (!empty($claimed)) {
            $sentHistory = file_exists($sentFile) ? json_decode(w_read($sentFile), true) : [];
            if (!is_array($sentHistory)) $sentHistory = [];

            foreach ($claimed as $num => $item) {
                $p = $matchedPayload[$num];
                $sentHistory[] = $p['b_hash'];

                w_curl_post($cfg['callback_url'], [
                    'secret_key' => $SECRET_KEY,
                    'number'     => $num,
                    'chat_id'    => $item['chat_id'] ?? '',
                    'srv_name'   => $item['srv_name'] ?? 'Service',
                    'rid'        => $item['rid'] ?? substr($num, 0, 5),
                    'code'       => $p['code'],
                    'full_msg'   => $p['full_msg']
                ], 5);
            }

            if (count($sentHistory) > 1000) {
                $sentHistory = array_slice($sentHistory, -500);
            }
            w_write($sentFile, json_encode($sentHistory, JSON_PRETTY_PRINT));
        }
    }

    if ((time() - $startTime) >= $maxLoopSeconds) {
        break;
    }

    sleep($sleepSeconds);
}

flock($lockFp, LOCK_UN);
fclose($lockFp);

if ($stillPending && $hop < 6 && !empty($cfg['self_url'])) {
    $remainRaw = trim(w_read($pendingFile));
    $remainArr = !empty($remainRaw) ? json_decode($remainRaw, true) : [];
    if (is_array($remainArr) && !empty($remainArr)) {
        w_curl_post($cfg['self_url'], [
            'action'     => 'continue',
            'secret_key' => $SECRET_KEY,
            'hop'        => $hop + 1
        ], 2);
    }
}
?>