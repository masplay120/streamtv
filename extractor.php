<?php
// ==========================================
// CONFIGURACIÓN DE CABECERAS CORS
// ==========================================
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS, HEAD');
header('Access-Control-Allow-Headers: Range, Referer, User-Agent, Origin, Content-Type');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ==========================================
// RUTA 2: PROXY INVERSO (Para reproducir el M3U8)
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'proxy') {
    $target = $_GET['target'] ?? '';
    $referer = $_GET['ref'] ?? 'https://www.youtube.com/';

    if (!$target) {
        http_response_code(400);
        echo json_encode(['error' => 'Falta el parámetro ?target=']);
        exit;
    }

    // Decodificar la URL si viene codificada
    $target = urldecode($target);
    $referer = urldecode($referer);

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $target);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, false); // Stream directo para no saturar memoria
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

    // Función para interceptar y reenviar solo las cabeceras útiles del origen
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

    // Ejecutar y emitir directamente al cliente
    curl_exec($ch);
    
    if (curl_errno($ch)) {
        http_response_code(502);
        echo json_encode(['error' => 'Fallo en proxy', 'details' => curl_error($ch)]);
    }
    
    curl_close($ch);
    exit;
}

// ==========================================
// RUTA 1: EXTRACTOR DE YOUTUBE (/?url=...)
// ==========================================
$targetUrl = $_GET['url'] ?? '';

if (!$targetUrl) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => "Falta el parámetro '?url='"]);
    exit;
}

// 1. Extraer el ID del video de YouTube
$videoId = '';
if (preg_match('/(?:v=|\/embed\/|\/v\/|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $targetUrl, $matches)) {
    $videoId = $matches[1];
} else {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No se pudo extraer un ID de video de YouTube válido']);
    exit;
}

// 2. URL oficial de watch con parámetros para evitar pantallas intermedias
$watchUrl = 'https://www.youtube.com/watch?v=' . $videoId . '&bpctr=9999999999&has_verified=1';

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

$html = curl_exec($ch);
$resolvedUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
curl_close($ch);

if (!$html) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'No se pudo obtener la página de YouTube']);
    exit;
}

// 3. Extraer el JSON inicial del reproductor (ytInitialPlayerResponse)
$jsonData = null;
if (preg_match('/ytInitialPlayerResponse\s*=\s*({.+?})\s*;\s*(?:var\s+meta|<\/script>)/s', $html, $matches)) {
    // Limpiar posibles caracteres de control al final del JSON
    $jsonStr = rtrim($matches[1], " \t\n\r\0\x0B;");
    $jsonData = json_decode($jsonStr, true);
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

// 4. Buscar la URL HLS (m3u8)
$hlsManifestUrl = $jsonData['streamingData']['hlsManifestUrl'] ?? null;
$dashManifestUrl = $jsonData['streamingData']['dashManifestUrl'] ?? null;

if (!$hlsManifestUrl) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => 'YouTube no proporciona un stream HLS (m3u8) para este video. Solo está disponible en formato DASH.',
        'video_id' => $videoId,
        'is_live' => $jsonData['playabilityStatus']?.['liveStreamability'] ? true : false
    ]);
    exit;
}

// 5. Construir la respuesta
$currentDomain = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];
$scriptName = strtok($_SERVER['REQUEST_URI'], '?'); // Nombre del archivo actual

$proxiedHlsUrl = $currentDomain . $scriptName . '?action=proxy&target=' . urlencode($hlsManifestUrl) . '&ref=' . urlencode('https://www.youtube.com/');

$result = [
    'success' => true,
    'target' => $targetUrl,
    'resolved_page' => $resolvedUrl,
    'video_id' => $videoId,
    'title' => $jsonData['videoDetails']['title'] ?? 'Desconocido',
    'is_live' => isset($jsonData['playabilityStatus']['liveStreamability']),
    'direct_url' => $hlsManifestUrl,
    'url' => $proxiedHlsUrl, // URL para tu player (recomendada)
    'sid' => null,
    'all_urls' => [$proxiedHlsUrl],
    'count' => 1,
    'note' => 'Usa la propiedad "url" (proxy) en tu reproductor para evitar errores de CORS o manifestLoadError.'
];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
exit;
?>
