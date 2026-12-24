<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, HEAD, OPTIONS");
header("Access-Control-Allow-Headers: *");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$target = $_GET['url'] ?? '';
if (!filter_var($target, FILTER_VALIDATE_URL)) {
    http_response_code(400);
    echo "URL inválida";
    exit;
}

$ch = curl_init($target);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_CONNECTTIMEOUT => 6,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
    CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$contentType) {
        if (stripos($header, 'Content-Type:') === 0) {
            $contentType = trim(substr($header, 13));
        }
        return strlen($header);
    }
]);

$body = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 502;
$effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $target;
curl_close($ch);

if ($body === false || $httpCode >= 400) {
    http_response_code(502);
    echo "Error al obtener señal ($httpCode)";
    exit;
}

$isM3u8 = stripos($contentType, 'mpegurl') !== false
    || stripos($contentType, 'm3u8') !== false
    || stripos($effectiveUrl, '.m3u8') !== false;

function resolveUrl($base, $rel) {
    if (preg_match('#^https?://#i', $rel)) return $rel;
    $parts = parse_url($base);
    $scheme = $parts['scheme'] ?? 'http';
    $host = $parts['host'] ?? '';
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    if (strpos($rel, '/') === 0) return "$scheme://$host$port$rel";
    $dir = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/');
    return "$scheme://$host$port$dir$rel";
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$selfUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');

if ($isM3u8) {
    header("Content-Type: application/vnd.apple.mpegurl");
    header("Cache-Control: no-store");
    $lines = preg_split('/\r?\n/', $body);
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '') {
            echo "\n";
            continue;
        }
        if ($trimmed[0] === '#') {
            $line = preg_replace_callback('/URI="([^"]+)"/i', function ($m) use ($effectiveUrl, $selfUrl) {
                $abs = resolveUrl($effectiveUrl, $m[1]);
                return 'URI="' . $selfUrl . '?url=' . urlencode($abs) . '"';
            }, $line);
            echo $line . "\n";
        } else {
            $abs = resolveUrl($effectiveUrl, $trimmed);
            echo $selfUrl . '?url=' . urlencode($abs) . "\n";
        }
    }
    exit;
}

if (!empty($contentType)) {
    header("Content-Type: $contentType");
}
echo $body;
