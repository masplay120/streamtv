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
        echo json_encode(['error' => 'La extensión cURL no está habilitada en este servidor PHP.']);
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
        'Accept-Language: en-US,en;q=0.5'
    ];

    // Forward del header Range para segmentos de video (.ts)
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

// Extraer el ID del video de YouTube
$videoId = '';
if (preg_match('/(?:v=|\/embed\/|\/v\/|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $targetUrl, $matches)) {
    $videoId = $matches[1];
} else {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No se pudo extraer un ID de video de YouTube válido']);
    exit;
}

// URL oficial con parámetros para evitar pantallas intermedias de verificación
$watchUrl = 'https://www.youtube.com/watch?v=' . $videoId . '&bpctr=9999999999&has_verified=1';

if (!function_exists('curl_init')) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'La extensión cURL no está habilitada en este servidor PHP.']);
    exit;
}

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $watchUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
    'Accept-Language: en-US,en;q=0.5',
    'Referer: https://www.youtube.com/'
]);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

$html = curl_exec($ch);
$resolvedUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$html || $httpCode >= 400) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'No se pudo obtener la página de YouTube. Código HTTP: ' . $httpCode]);
    exit;
}

// ✅ REGEX CORREGIDA: Las llaves {} ahora están escapadas (\{ \}) para evitar el Error 500 de compilación PCRE
if (preg_match('/ytInitialPlayerResponse\s*=\s*(\{.*\})\s*;\s*(?:var\s+meta|<\/script>)/s', $html, $matches)) {
    $jsonStr = $matches[1];
    $jsonData = json_decode($jsonStr, true);
} else {
    // Fallback por si la estructura de YouTube cambia ligeramente
    if (preg_match('/ytInitialPlayerResponse\s*=\s*(\{.*?\})\s*;/s', $html, $matches)) {
         $jsonStr = $matches[1];
         $jsonData = json_decode($jsonStr, true);
    }
}

if (!$jsonData || !isset($jsonData['streamingData'])) {
    http_response_code(404);
    echo json_encode([
        'success' => false, 
        'error' => 'No se encontró streamingData. El video puede ser privado, solo para miembros, o YouTube bloqueó la extracción.',
        'video_id' => $videoId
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
    'resolved_page' => $resolvedUrl,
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
