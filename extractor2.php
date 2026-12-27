<?php
// extractor2.php - Versión definitiva con diagnóstico
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=utf-8");

// 1. Obtener y decodificar la URL
$playerUrl = isset($_GET['url']) ? trim($_GET['url']) : '';
$playerUrl = htmlspecialchars_decode($playerUrl);
$debugMode = isset($_GET['debug']) && $_GET['debug'] == '1';

if (empty($playerUrl) || !filter_var($playerUrl, FILTER_VALIDATE_URL)) {
    echo json_encode([
        "status" => "error",
        "message" => "URL no válida. Usa: ?url=https://...",
        "direct_url" => "",
        "proxy_url" => "",
        "SID" => "ninguno"
    ]);
    exit;
}

// 2. Configurar cURL con headers EXACTOS de Chrome (los que me pasaste)
$ch = curl_init();

$headers = [
    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/jxl,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
    'Accept-Language: es-AR,es-419;q=0.9,es;q=0.8',
    'Connection: keep-alive',
    'Sec-Fetch-Dest: document',
    'Sec-Fetch-Mode: navigate',
    'Sec-Fetch-Site: none',
    'Sec-Fetch-User: ?1',
    'Upgrade-Insecure-Requests: 1',
    'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
    'sec-ch-ua: "Google Chrome";v="159", "Not/A)Brand";v="8", "Chromium";v="159"',
    'sec-ch-ua-mobile: ?0',
    'sec-ch-ua-platform: "Windows"'
];

curl_setopt_array($ch, [
    CURLOPT_URL            => $playerUrl,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 10,
    CURLOPT_TIMEOUT        => 25,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_ENCODING       => '', // Aceptar gzip/deflate/brotli
    CURLOPT_COOKIEFILE     => '', // Manejar cookies
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
$responseSize = strlen($response);
curl_close($ch);

$directUrl = "";
$debugInfo = [];

// 3. Diagnóstico inicial
if (!$response || $httpCode >= 400) {
    $debugInfo[] = "❌ Error HTTP: Código $httpCode";
    $debugInfo[] = "Tamaño respuesta: $responseSize bytes";
} else {
    $debugInfo[] = "✅ Respuesta recibida: $responseSize bytes";
    $debugInfo[] = "Content-Type: $contentType";
    $debugInfo[] = "URL final: $finalUrl";
    
    // MÉTODO 1: Buscar el patrón EXACTO del HTML que compartiste
    // const src = "https://...m3u8?token=..."
    if (preg_match('/const\s+src\s*=\s*["\']([^"\']+\.m3u8[^"\']*)["\']/i', $response, $matches)) {
        $directUrl = $matches[1];
        $debugInfo[] = "🎯 Método 1 (const src): ÉXITO";
    }
    // MÉTODO 2: Buscar con var o let
    else if (preg_match('/(?:var|let)\s+src\s*=\s*["\']([^"\']+\.m3u8[^"\']*)["\']/i', $response, $matches)) {
        $directUrl = $matches[1];
        $debugInfo[] = "🎯 Método 2 (var/let src): ÉXITO";
    }
    // MÉTODO 3: Buscar cualquier URL m3u8 con token
    else if (preg_match('/(https?:\/\/[^\s"\'<>]+\.m3u8\?token=[^\s"\'<>]+)/i', $response, $matches)) {
        $directUrl = $matches[1];
        $debugInfo[] = "🎯 Método 3 (m3u8?token=): ÉXITO";
    }
    // MÉTODO 4: Buscar cualquier URL m3u8
    else if (preg_match('/(https?:\/\/[^\s"\'<>]+\.m3u8(?:\?[^\s"\'<>]*)?)/i', $response, $matches)) {
        $directUrl = $matches[1];
        $debugInfo[] = "🎯 Método 4 (cualquier m3u8): ÉXITO";
    }
    // MÉTODO 5: Si la URL final ES el m3u8
    else if (strpos($finalUrl, '.m3u8') !== false) {
        $directUrl = $finalUrl;
        $debugInfo[] = "🎯 Método 5 (URL final): ÉXITO";
    }
    else {
        $debugInfo[] = "❌ Ningún método funcionó";
        
        // Verificar si es página de bloqueo
        if (stripos($response, 'cloudflare') !== false || stripos($response, 'challenge') !== false) {
            $debugInfo[] = "⚠️ Detectado: Posible bloqueo de Cloudflare";
        }
        if (stripos($response, 'captcha') !== false || stripos($response, 'robot') !== false) {
            $debugInfo[] = "⚠️ Detectado: Posible CAPTCHA";
        }
        if ($responseSize < 5000) {
            $debugInfo[] = "⚠️ Respuesta muy pequeña - probablemente página de error/bloqueo";
        }
    }
}

// 4. Construir respuesta
$result = [
    "status" => !empty($directUrl) ? "success" : "failed",
    "direct_url" => $directUrl,
    "proxy_url" => "",
    "SID" => "ninguno",
    "message" => !empty($directUrl) 
        ? "🟢 URL extraída exitosamente" 
        : "🔴 No se encontró la URL .m3u8"
];

// 5. Añadir debug si está activado
if ($debugMode) {
    $result['debug'] = [
        'http_code' => $httpCode,
        'final_url' => $finalUrl,
        'content_type' => $contentType,
        'response_size' => $responseSize,
        'methods_tried' => $debugInfo,
        'response_preview' => substr($response, 0, 3000) // Primeros 3000 caracteres
    ];
    
    // Buscar si hay algún "m3u8" en la respuesta
    if (preg_match_all('/m3u8/i', $response, $m3u8Matches)) {
        $result['debug']['m3u8_occurrences'] = count($m3u8Matches[0]);
    } else {
        $result['debug']['m3u8_occurrences'] = 0;
    }
}

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
?>
