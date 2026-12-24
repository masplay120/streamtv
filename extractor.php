<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
header('Access-Control-Allow-Headers: Range, Referer, User-Agent, Origin, X-Forwarded-For');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
$baseSelf = $scheme . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');

function resolve_url(string $base, string $rel): string {
    if (preg_match('#^https?://#i', $rel)) return $rel;
    if (strpos($rel, '//') === 0) return parse_url($base, PHP_URL_SCHEME) . ':' . $rel;
    $p = parse_url($base);
    $root = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    if (strpos($rel, '/') === 0) return $root . $rel;
    $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');
    return $root . $dir . $rel;
}

function curl_fetch(string $url, string $referer, string $ua, bool $follow = true): array {
    $ch = curl_init($url);
    $headers = [
        'User-Agent: ' . $ua,
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    ];
    if ($referer !== '') $headers[] = 'Referer: ' . $referer;

    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$respHeaders) {
            $respHeaders[] = $h;
            return strlen($h);
        },
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 502;
    $eff  = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $url;
    $err  = curl_error($ch);
    curl_close($ch);

    $ct = '';
    foreach ($respHeaders as $h) {
        if (stripos($h, 'Content-Type:') === 0) $ct = trim(substr($h, 13));
    }
    return [$body, $code, $eff, $ct, $err];
}

// RUTA 2: /proxy?target=...&ref=...
if (isset($_GET['target']) && (str_ends_with($path, '/proxy') || ($_GET['mode'] ?? '') === 'proxy')) {
    $target = trim($_GET['target'] ?? '');
    if (strpos($target, '//') === 0) $target = 'https:' . $target;
    if (!filter_var($target, FILTER_VALIDATE_URL)) {
        http_response_code(400);
        echo 'Falta target válido';
        exit;
    }
    $ref = $_GET['ref'] ?? '';
    $ua  = $_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0';

    [$body, $code, $eff, $ct, $err] = curl_fetch($target, $ref, $ua);
    if ($body === false || $code >= 400) {
        http_response_code($code >= 400 ? $code : 502);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Fallo en proxy', 'status' => $code, 'details' => $err]);
        exit;
    }

    $isM3u8 = stripos($ct, 'mpegurl') !== false || stripos($ct, 'm3u8') !== false
        || stripos($eff, '.m3u8') !== false || strpos(ltrim($body), '#EXTM3U') === 0;

    if ($isM3u8) {
        header('Content-Type: application/vnd.apple.mpegurl');
        header('Cache-Control: no-store');
        $refQ = $ref !== '' ? '&ref=' . urlencode($ref) : '';
        foreach (preg_split('/\r?\n/', $body) as $line) {
            $t = trim($line);
            if ($t === '') { echo "\n"; continue; }
            if ($t[0] === '#') {
                $line = preg_replace_callback('/URI="([^"]+)"/i', function ($m) use ($eff, $baseSelf, $refQ) {
                    $abs = resolve_url($eff, $m[1]);
                    return 'URI="' . $baseSelf . '?mode=proxy&target=' . urlencode($abs) . $refQ . '"';
                }, $line);
                echo $line . "\n";
            } else {
                $abs = resolve_url($eff, $t);
                echo $baseSelf . '?mode=proxy&target=' . urlencode($abs) . $refQ . "\n";
            }
        }
        exit;
    }

    if ($ct !== '') header('Content-Type: ' . $ct);
    echo $body;
    exit;
}

// RUTA 1: ?url=...
$targetUrl = trim($_GET['url'] ?? '');
if ($targetUrl === '') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => "Falta el parámetro '?url='"]);
    exit;
}
if (strpos($targetUrl, '//') === 0) $targetUrl = 'https:' . $targetUrl;

$host = parse_url($targetUrl, PHP_URL_HOST) ?: '';
$origin = (parse_url($targetUrl, PHP_URL_SCHEME) ?: 'https') . '://' . $host;
$correctReferer = $origin . '/';
if (stripos($host, 'saohgdassregions.com') !== false) {
    $correctReferer = 'https://www.tvenvivo.org';
}

$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
[$html, $code, $resolvedPage, $ct, $err] = curl_fetch($targetUrl, $correctReferer, $ua);

if ($html === false) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $err]);
    exit;
}

preg_match_all('/https?:\/\/[^\s"\'`<>]+\.m3u8(?:\?[^\s"\'`<>]+)?/i', $html, $m);
$matches = array_values(array_unique($m[0] ?? []));

if (!$matches) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'No se encontró URL .m3u8']);
    exit;
}

$directUrl = $matches[0];
$encRef = urlencode($correctReferer);
$proxiedUrl = $baseSelf . '?mode=proxy&target=' . urlencode($directUrl) . '&ref=' . $encRef;
$allProxied = array_map(fn($u) => $baseSelf . '?mode=proxy&target=' . urlencode($u) . '&ref=' . $encRef, $matches);

header('Content-Type: application/json');
echo json_encode([
    'success' => true,
    'target' => $targetUrl,
    'resolved_page' => $resolvedPage,
    'url' => $proxiedUrl,
    'direct_url' => $directUrl,
    'sid' => null,
    'all_urls' => $allProxied,
    'count' => count($matches),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
