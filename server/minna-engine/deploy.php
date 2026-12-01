<?php
declare(strict_types=1);
// Staging-only updater. No WordPress writes, paid source uploads, or AI requests.
umask(0077);
const REPO = 'kattun8969/slot-intelligence-demo';
const BRANCH = 'dev/minna-engine';
const ISSUE = 339;
$root = rtrim((string)getenv('HOME'), '/').'/minna-system';
$deployDir = $root.'/deploy';
$releaseDir = $root.'/releases';
$current = $root.'/current';
$tokenFile = $root.'/config/github.token';
foreach ([$deployDir, $releaseDir, $root.'/logs'] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException('Directory creation failed');
}
function line(string $message): void {
    global $root;
    $text = gmdate('c').' '.preg_replace('/[^A-Za-z0-9 :_.=,\/-]/', '_', $message)."\n";
    file_put_contents($root.'/logs/deploy.log', $text, FILE_APPEND | LOCK_EX);
    if (filesize($root.'/logs/deploy.log') > 800000) {
        $lines = file($root.'/logs/deploy.log');
        file_put_contents($root.'/logs/deploy.log', implode('', array_slice($lines, -250)), LOCK_EX);
    }
}
function safeName(string $name): bool {
    return (bool)preg_match('/\A(?:[a-z][a-z0-9_]*\.php|README\.txt)\z/D', $name);
}
function fetchHttps(string $url, ?string $token, ?string $post = null): array {
    $h = curl_init($url);
    $headers = ['Accept: application/vnd.github+json', 'User-Agent: minna-engine-update/1', 'X-GitHub-Api-Version: 2022-11-28'];
    if ($token !== null) $headers[] = 'Authorization: Bearer '.$token;
    if ($post !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($h, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 35,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($post !== null) curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
    $body = curl_exec($h);
    $status = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
    curl_close($h);
    if ($body === false || ($post === null ? $status !== 200 : $status !== 201)) {
        throw new RuntimeException('GitHub HTTP '.$status);
    }
    return [$status, (string)$body];
}
function reportIssue(string $token, string $message): void {
    try {
        fetchHttps('https://api.github.com/repos/'.REPO.'/issues/'.ISSUE.'/comments', $token,
            json_encode(['body'=>$message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) { line('Issue report unavailable'); }
}
function commandOK(array $args, string $cwd): bool {
    $cmd = implode(' ', array_map('escapeshellarg', $args));
    $previous = getcwd();
    if (!chdir($cwd)) return false;
    $output = [];
    $exit = 1;
    exec($cmd.' 2>&1', $output, $exit);
    if ($previous !== false) chdir($previous);
    return $exit === 0;
}
function copyBaseline(string $from, string $to): int {
    if (!is_dir($from)) throw new RuntimeException('Baseline application missing');
    $n = 0;
    foreach (scandir($from) ?: [] as $name) {
        if (!safeName($name) || !is_file($from.'/'.$name)) continue;
        if (!copy($from.'/'.$name, $to.'/'.$name)) throw new RuntimeException('Copy baseline failed');
        chmod($to.'/'.$name, 0600);
        $n++;
    }
    if ($n < 20 || !is_file($to.'/verify.php')) throw new RuntimeException('Unexpected baseline inventory');
    return $n;
}
function promote(string $target, string $link): void {
    if (file_exists($link) && !is_link($link)) throw new RuntimeException('Current path is not a symlink');
    $tmp = $link.'.tmp.'.getmypid();
    if (file_exists($tmp) || is_link($tmp)) unlink($tmp);
    if (!symlink($target, $tmp)) throw new RuntimeException('Symlink creation failed');
    if (!rename($tmp, $link)) { unlink($tmp); throw new RuntimeException('Symlink promotion failed'); }
}
if (($argv[1] ?? '') === '--test') {
    foreach (['scan.php','README.txt','../config/github.token','x/y.php','foo.zip'] as $n) {
        $expected = in_array($n, ['scan.php','README.txt'], true);
        if (safeName($n) !== $expected) throw new RuntimeException('Filename validation failed');
    }
    echo "Deployment filename checks: PASS\n";
    exit(0);
}
if (($argv[1] ?? '') === '--status') {
    echo (is_link($current) ? basename(readlink($current)) : 'not-installed')."\n";
    exit(0);
}
if (($argv[1] ?? '') !== '--once') { fwrite(STDERR, "Use --once / --test / --status\n"); exit(2); }
$lock = fopen($deployDir.'/update.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "Already running\n"; exit(0); }
$staging = null;
try {
    if (!is_file($tokenFile) || (fileperms($tokenFile) & 0077) !== 0) throw new RuntimeException('Token permissions invalid');
    $token = trim((string)file_get_contents($tokenFile));
    if (strlen($token) < 20) throw new RuntimeException('Token missing');
    [, $commitJson] = fetchHttps('https://api.github.com/repos/'.REPO.'/commits/'.rawurlencode(BRANCH), $token);
    $commit = json_decode($commitJson, true, 512, JSON_THROW_ON_ERROR)['sha'] ?? '';
    if (!preg_match('/\A[a-f0-9]{40}\z/D', $commit)) throw new RuntimeException('Invalid commit');
    if (is_link($current) && basename(readlink($current)) === $commit) { exit(0); }
    $prefix = 'https://raw.githubusercontent.com/'.REPO.'/'.$commit.'/server/minna-engine/';
    [, $manifestJson] = fetchHttps($prefix.'manifest.json', null);
    $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['schema'] ?? null) !== 1 || !is_array($manifest['patches'] ?? null)) throw new RuntimeException('Invalid manifest');
    if (count($manifest['patches']) > 40) throw new RuntimeException('Manifest too large');
    $base = is_link($current) ? readlink($current) : $root.'/app';
    if (!is_dir($base)) throw new RuntimeException('Previous release missing');
    $staging = $releaseDir.'/.candidate-'.$commit.'-'.getmypid();
    if (!mkdir($staging, 0700)) throw new RuntimeException('Staging creation failed');
    $baselineCount = copyBaseline($base, $staging);
    foreach ($manifest['patches'] as $p) {
        $name = $p['name'] ?? '';
        $sha = $p['sha256'] ?? '';
        if (!is_string($name) || !safeName($name) || !is_string($sha) || !preg_match('/\A[a-f0-9]{64}\z/D',$sha)) {
            throw new RuntimeException('Unsafe patch manifest');
        }
        [, $contents] = fetchHttps($prefix.'patches/'.$name, null);
        if (!hash_equals($sha, hash('sha256', $contents))) throw new RuntimeException('Patch checksum mismatch');
        if (file_put_contents($staging.'/'.$name, $contents, LOCK_EX) === false) throw new RuntimeException('Patch write failed');
        chmod($staging.'/'.$name, 0600);
    }
    foreach (glob($staging.'/*.php') ?: [] as $file) {
        if (!commandOK([PHP_BINARY, '-l', $file], $staging)) throw new RuntimeException('PHP lint failed');
    }
    if (!commandOK([PHP_BINARY, $staging.'/verify.php'], $staging)) throw new RuntimeException('Offline verification failed');
    file_put_contents($staging.'/.minna-release.json', json_encode(['commit'=>$commit, 'patches'=>count($manifest['patches']), 'baseline_files'=>$baselineCount], JSON_THROW_ON_ERROR));
    $target = $releaseDir.'/'.$commit;
    if (is_dir($target)) throw new RuntimeException('Release already exists; manual review required');
    if (!rename($staging, $target)) throw new RuntimeException('Release install failed');
    $staging = null;
    promote($target, $current);
    @unlink($deployDir.'/last-error.txt');
    line('DEPLOYED commit='.substr($commit,0,12).' patches='.count($manifest['patches']));
    reportIssue($token, "### ConoHa開発環境の自動更新\n- 結果: 開発用コードの検証・切替成功\n- ブランチ: `".BRANCH."`\n- commit: `".$commit."`\n- 適用パッチ: ".count($manifest['patches'])."件\n- PHP構文チェックとオフラインテスト: 合格\n- WordPress公開・外部AI送信・旧Pages変更: なし");
    echo "DEPLOYED ".substr($commit,0,12)." patches=".count($manifest['patches'])."\n";
} catch (Throwable $e) {
    // Only fixed error categories are logged or transmitted; no private payloads.
    $reason = $e->getMessage();
    if (!preg_match('/\A(?:GitHub HTTP \d{1,3}|Token permissions invalid|Token missing|Invalid commit|Invalid manifest|Manifest too large|Previous release missing|Staging creation failed|Unexpected baseline inventory|Copy baseline failed|Unsafe patch manifest|Patch checksum mismatch|Patch write failed|PHP lint failed|Offline verification failed|Release already exists; manual review required|Release install failed|Current path is not a symlink|Symlink creation failed|Symlink promotion failed)\z/', $reason)) $reason = 'Unexpected deployment error';
    line('FAILED '.$reason);
    $tag = hash('sha256', $reason);
    $last = $deployDir.'/last-error.txt';
    if (!is_file($last) || trim((string)file_get_contents($last)) !== $tag) {
        file_put_contents($last, $tag);
        if (is_file($tokenFile)) {
            $t = trim((string)file_get_contents($tokenFile));
            if ($t !== '') reportIssue($t, "### ConoHa開発環境の自動更新エラー\n- 原因分類: `".$reason."`\n- 既存の開発用バージョンは維持\n- WordPress/外部AIへの操作なし");
        }
    }
    if ($staging !== null && is_dir($staging)) {
        foreach (glob($staging.'/*') ?: [] as $p) if (is_file($p)) unlink($p);
        @rmdir($staging);
    }
    fwrite(STDERR, "FAILED ".$reason." (previous release retained)\n");
    exit(1);
} finally { flock($lock, LOCK_UN); fclose($lock); }
