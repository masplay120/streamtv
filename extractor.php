<?php
// ==========================================
// 1. CONFIGURACIÓN Y CORS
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
// 3. RUTA: EXTRACTOR VÍA API INTERNA DE YOUTUBE
// ==========================================
$targetUrl = $_GET['url'] ?? '';

if (!$targetUrl) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => "Falta el parámetro '?url='"]);
    exit;
}

// Extraer el ID del video
if (!preg_match('/(?:v=|\/embed\/|\/v\/|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $targetUrl, $matches)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No se pudo extraer un ID de video de YouTube válido']);
    exit;
}
$videoId = $matches[1];

// 🚀 MÉTODO PROFESIONAL: Usar la API interna de YouTube (youtubei/v1/player)
// El cliente 'TVHTML5' es el más efectivo para evitar bloqueos y obtener streams HLS directamente
$apiUrl = 'https://www.youtube.com/youtubei/v1/player?key=AIzaSyAO_FJ2SlqU8Q4STEHLGCilw_Y9_11qcW8';

$payload = json_encode([
    'videoId' => $videoId,
    'context' => [
        'client' => [
            'clientName' => 'TVHTML5',
            'clientVersion' => '7.20231024.01.00',
            'hl' => 'es',
            'gl' => 'US',
            'userAgent' => 'Mozilla/5.0 (ChromiumStylePlatform) Cobalt/Version'
        ]
    ]
]);

if (!function_exists('curl_init')) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'La extensión cURL no está habilitada.']);
    exit;
}

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $apiUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'User-Agent: Mozilla/5.0 (ChromiumStylePlatform) Cobalt/Version',
    'Accept: application/json'
]);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$response || $httpCode >= 400) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Fallo al conectar con la API de YouTube. Código HTTP: ' . $httpCode]);
    exit;
}

$data = json_decode($response, true);

if (!$data) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'La respuesta de YouTube no es un JSON válido.']);
    exit;
}

// Verificar si YouTube bloqueó el video (ej: "This live stream will begin soon")
if (isset($data['playabilityStatus']) && $data['playabilityStatus']['status'] !== 'OK') {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'YouTube bloqueó el acceso: ' . ($data['playabilityStatus']['reason'] ?? 'Motivo desconocido'),
        'video_id' => $videoId,
        'status' => $data['playabilityStatus']['status']
    ]);
    exit;
}

if (!isset($data['streamingData'])) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'No se encontró streamingData. El video puede ser solo DASH o no estar disponible.',
        'video_id' => $videoId
    ]);
    exit;
}

$hlsManifestUrl = $data['streamingData']['hlsManifestUrl'] ?? null;

if (!$hlsManifestUrl) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'No se encontró URL HLS (m3u8). YouTube solo ofrece formato DASH para este contenido específico.',
        'video_id' => $videoId,
        'is_live' => isset($data['playabilityStatus']['liveStreamability'])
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
    'title' => $data['videoDetails']['title'] ?? 'Desconocido',
    'is_live' => isset($data['playabilityStatus']['liveStreamability']),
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
