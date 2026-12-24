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

$schemeReq = parse_url($target, PHP_URL_SCHEME);
if (!in_array(strtolower((string)$schemeReq), ['http', 'https'], true)) {
    http_response_code(400);
    echo "Esquema no permitido";
    exit;
}

$referer = $_GET['ref'] ?? '';
$isManifestHint = (bool)preg_match('/\.m3u8(\?|$)/i', $target);

$headersOut = [
    'User-Agent: VLC/3.0.20 LibVLC/3.0.20',
    'Accept: */*',
    'Accept-Language: es-AR,es;q=0.9,en;q=0.8',
    'Connection: keep-alive',
    'Icy-MetaData: 1',
];
if ($referer !== '' && filter_var($referer, FILTER_VALIDATE_URL)) {
    $headersOut[] = 'Referer: ' . $referer;
}

function resolveUrl(string $base, string $rel): string {
    if (preg_match('#^https?://#i', $rel)) return $rel;
    $parts = parse_url($base);
    $scheme = $parts['scheme'] ?? 'http';
    $host = $parts['host'] ?? '';
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    if (strpos($rel, '/') === 0) return "$scheme://$host$port$rel";
    $dir = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/');
    return "$scheme://$host$port$dir$rel";
}

$httpsActive = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$selfUrl = ($httpsActive ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');

$contentType = '';
$effectiveUrl = $target;
$headersSent = false;

$ch = curl_init($target);
curl_setopt_array($ch, [
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 5,
    CURLOPT_CONNECTTIMEOUT => 6,
    CURLOPT_TIMEOUT => 0,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_HTTPHEADER => $headersOut,
    CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$contentType, &$effectiveUrl) {
        if (stripos($header, 'Content-Type:') === 0) {
            $contentType = trim(substr($header, 13));
        }
        $eff = curl_getinfo($curl, CURLINFO_EFFECTIVE_URL);
        if ($eff) $effectiveUrl = $eff;
        return strlen($header);
    },
]);

if ($isManifestHint) {
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 502;
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false || $code >= 400) {
        http_response_code($code >= 400 ? $code : 502);
        echo "Error origen ($code): " . ($err ?: 'sin detalle');
        exit;
    }

    $isM3u8 = stripos($contentType, 'mpegurl') !== false
        || stripos($contentType, 'm3u8') !== false
        || stripos($effectiveUrl, '.m3u8') !== false
        || strpos(ltrim($body), '#EXTM3U') === 0;

    if ($isM3u8) {
        header("Content-Type: application/vnd.apple.mpegurl");
        header("Cache-Control: no-store");
        $refParam = $referer !== '' ? '&ref=' . urlencode($referer) : '';
        foreach (preg_split('/\r?\n/', $body) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') { echo "\n"; continue; }
            if ($trimmed[0] === '#') {
                $line = preg_replace_callback('/URI="([^"]+)"/i', function ($m) use ($effectiveUrl, $selfUrl, $refParam) {
                    $abs = resolveUrl($effectiveUrl, $m[1]);
                    return 'URI="' . $selfUrl . '?url=' . urlencode($abs) . $refParam . '"';
                }, $line);
                echo $line . "\n";
            } else {
                $abs = resolveUrl($effectiveUrl, $trimmed);
                echo $selfUrl . '?url=' . urlencode($abs) . $refParam . "\n";
            }
        }
        exit;
    }

    header("Content-Type: " . ($contentType ?: 'video/mp2t'));
    echo $body;
    exit;
}

// Segmentos (.ts, .m4s, audio/video crudo): enviar en streaming
@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) { @ob_end_flush(); }

curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($curl, $chunk) use (&$headersSent, &$contentType) {
    if (!$headersSent) {
        $code = curl_getinfo($curl, CURLINFO_HTTP_CODE) ?: 200;
        http_response_code($code);
        if ($code < 400) {
            header("Content-Type: " . ($contentType ?: 'video/mp2t'));
            header("Cache-Control: no-store");
        }
        $headersSent = true;
    }
    echo $chunk;
    if (connection_aborted()) return 0;
    return strlen($chunk);
});

$ok = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 502;
curl_close($ch);

if (!$ok && !$headersSent) {
    http_response_code($code >= 400 ? $code : 502);
    echo "Fallo al transmitir segmento";
}
