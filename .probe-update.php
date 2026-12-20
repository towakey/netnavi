<?php
$ch = curl_init("https://api.github.com/repos/towakey/netnavi/commits/main");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_USERAGENT => "NETNAVI-Updater",
    CURLOPT_HTTPHEADER => ["Accept: application/vnd.github+json"],
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
]);
$body = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$err = curl_error($ch);
curl_close($ch);
echo "status=$status err=$err sha=" . substr((string)$body, 8, 12) . "\n";

// bootstrap経由でUpdateServiceも試す
$app = require '/home/kyosserver/netnavi/app/bootstrap.php';
$svc = App\Services\UpdateService::fromApp($app);
try {
    $latest = $svc->latestCommit(true);
    echo "service sha=" . substr($latest['sha'], 0, 10) . "\n";
} catch (Throwable $e) {
    echo "service error: " . get_class($e) . ": " . $e->getMessage() . "\n";
}
echo "cache exists: " . (is_file('/home/kyosserver/netnavi/storage/cache/update-check.json') ? 'yes' : 'no') . "\n";
