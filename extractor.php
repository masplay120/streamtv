<?php
// ==========================================
// 1. PREVENCIÓN DE ERRORES QUE ROMPEN EL JSON
// ==========================================
error_reporting(0);
ini_set('display_errors', 0);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS, HEAD');
header('Access-Control-Allow-Headers: Range, Referer, User-Agent, Origin, Content-Type');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ==========================================
// 2. RUTA: PROXY INVERSO (Para reproducir el M3U8)
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'proxy') {
    $target = $_GET['target'] ?? '';
    $referer = $_GET['ref'] ?? 'https://www.youtube.com/';

    if (!$target) {
        http_response_code(400);
        echo json_encode(['error' => 'Falta el parámetro ?target=']);
        exit;
    }

    $target = urldecode($target);
    $referer = urldecode($referer);

    if (!function_exists('curl_init')) {
        http_response_code(500);
        echo json_encode(['error' => 'La extensión cURL no está habilitada en este servidor.']);
        exit;
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $target);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, false); // Stream directo para no saturar RAM
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_USERAGENT, $_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

    $headers = [
        'Referer: ' . $referer,
        'Origin: https://www.youtube.com',
        'Accept: */*',
        'Accept-Language: en-US,en;q=0.9'
    ];

    if (isset($_SERVER['HTTP_RANGE'])) {
        $headers[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    // Interceptar y reenviar solo las cabeceras útiles del origen
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($curl, $header) {
        $len = strlen($header);
        $parts = explode(':', $header, 2);
        if (count($parts) < 2) return $len;

        $name = strtolower(trim($parts[0]));
        $value = trim($parts[1]);

        $allowedHeaders = ['content-type', 'content-length', 'content-range', 'accept-ranges', 'cache-control', 'date', 'expires', 'last-modified', 'connection'];
        if (in_array($name, $allowedHeaders)) {
            header("$name: $value", false);
        }
        return $len;
    });

    curl_exec($ch);
    
    if (curl_errno($ch)) {
        http_response_code(502);
        echo json_encode(['error' => 'Fallo en proxy', 'details' => curl_error($ch)]);
    }
    
    curl_close($ch);
    exit;
}

// ==========================================
// 3. RUTA: EXTRACTOR DE YOUTUBE (/?url=...)
// ==========================================
$targetUrl = $_GET['url'] ?? '';

if (!$targetUrl) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => "Falta el parámetro '?url='"]);
    exit;
}

// Extraer el ID del video
$videoId = '';
if (preg_match('/(?:v=|\/embed\/|\/v\/|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $targetUrl, $matches)) {
    $videoId = $matches[1];
} else {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No se pudo extraer un ID de video de YouTube válido']);
    exit;
}

// URL de watch con parámetros para evitar pantallas intermedias
$watchUrl = 'https://www.youtube.com/watch?v=' . $videoId . '&bpctr=9999999999&has_verified=1';

if (!function_exists('curl_init')) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'La extensión cURL no está habilitada.']);
    exit;
}

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $watchUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
    'Accept-Language: en-US,en;q=0.9',
    'Referer: https://www.youtube.com/',
    // 🚨 CLAVE: Cookies de consentimiento para evitar que YouTube sirva una página vacía
    'Cookie: CONSENT=YES+1; SOCS=CAISNQgDEitib3FfaWRlbnRpdHlmcm9udGVuZHVpc2VydmVyXzIwMjMwODI5LjA3X3AxGgJlcyAyGgJlcyAaAmVzIAA'
]);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
curl_setopt($ch, CURLOPT_ENCODING, ''); // Soporte para gzip/deflate

$html = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$html || $httpCode >= 400) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'No se pudo obtener la página de YouTube. Código HTTP: ' . $httpCode]);
    exit;
}

// ✅ REGEX ULTRA-ROBUSTA: Captura desde el primer '{' hasta el último '}' antes de ';' o '</script>'
$jsonData = null;
if (preg_match('/ytInitialPlayerResponse\s*=\s*(\{.*\})\s*;\s*(?:var\s+meta|<\/script>)/s', $html, $matches)) {
    $jsonData = json_decode($matches[1], true);
} elseif (preg_match('/ytInitialPlayerResponse\s*=\s*(\{.*\});/s', $html, $matches)) {
    $jsonData = json_decode($matches[1], true);
}

if (!$jsonData) {
    http_response_code(404);
    echo json_encode([
        'success' => false, 
        'error' => 'No se pudo extraer el JSON del reproductor. YouTube puede haber cambiado su estructura o bloqueado la solicitud.',
        'video_id' => $videoId
    ]);
    exit;
}

// 🚨 DETECTOR DE BLOQUEOS DE YOUTUBE (Te dirá exactamente por qué falla)
if (isset($jsonData['playabilityStatus']) && $jsonData['playabilityStatus']['status'] !== 'OK') {
    $reason = $jsonData['playabilityStatus']['reason'] ?? 'Motivo desconocido';
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'YouTube bloqueó el acceso: ' . $reason,
        'video_id' => $videoId,
        'status' => $jsonData['playabilityStatus']['status']
    ]);
    exit;
}

if (!isset($jsonData['streamingData'])) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'No se encontró streamingData. El video puede ser solo DASH, o YouTube requiere poToken para este stream específico.',
        'video_id' => $videoId,
        'is_live' => isset($jsonData['playabilityStatus']['liveStreamability'])
    ]);
    exit;
}

$hlsManifestUrl = $jsonData['streamingData']['hlsManifestUrl'] ?? null;

if (!$hlsManifestUrl) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'YouTube no proporciona un stream HLS (m3u8) para este video. Solo está disponible en formato DASH.',
        'video_id' => $videoId,
        'is_live' => isset($jsonData['playabilityStatus']['liveStreamability'])
    ]);
    exit;
}

// Construir la respuesta final
$currentDomain = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];
$scriptName = strtok($_SERVER['REQUEST_URI'], '?');

$proxiedHlsUrl = $currentDomain . $scriptName . '?action=proxy&target=' . urlencode($hlsManifestUrl) . '&ref=' . urlencode('https://www.youtube.com/');

$result = [
    'success' => true,
    'target' => $targetUrl,
    'video_id' => $videoId,
    'title' => $jsonData['videoDetails']['title'] ?? 'Desconocido',
    'is_live' => isset($jsonData['playabilityStatus']['liveStreamability']),
    'direct_url' => $hlsManifestUrl,
    'url' => $proxiedHlsUrl, // URL RECOMENDADA PARA TU PLAYER
    'sid' => null,
    'all_urls' => [$proxiedHlsUrl],
    'count' => 1,
    'note' => 'Usa la propiedad "url" (proxy) en tu reproductor para evitar errores de CORS o manifestLoadError.'
];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
exit;
?>
