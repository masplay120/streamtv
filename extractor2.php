<?php
// extractor2.php - Versión mejorada con headers de navegador real
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=utf-8");

// Obtener la URL del player
$playerUrl = isset($_GET['url']) ? trim($_GET['url']) : '';
$debugMode = isset($_GET['debug']) && $_GET['debug'] == '1';

// Decodificar entidades HTML
$playerUrl = htmlspecialchars_decode($playerUrl);

if (empty($playerUrl) || !filter_var($playerUrl, FILTER_VALIDATE_URL)) {
    echo json_encode([
        "status" => "error",
        "message" => "URL no válida o faltante. Ejemplo: ?url=https://deportes.ksdjugfssddeports.com/stream.php?canal=foxsports"
    ]);
    exit;
}

// Configurar cURL con headers EXACTOS del navegador Chrome
$ch = curl_init();

// Headers del navegador real (copiados de tu cURL)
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
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_ENCODING       => '', // Aceptar gzip/deflate
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
curl_close($ch);

$directUrl = "";
$debugInfo = [];

if ($response && $httpCode >= 200 && $httpCode < 400) {
    
    // MÉTODO 1: Buscar "const src = "...m3u8..."
    if (preg_match('/const\s+src\s*=\s*["\']([^"\']+\.m3u8[^"\']*)["\']/i', $response, $matches)) {
        $directUrl = $matches[1];
        $debugInfo[] = "Método 1 (const src): ÉXITO";
    }
    // MÉTODO 2: Buscar "var src = "...m3u8..."
    else if (preg_match('/var\s+src\s*=\s*["\']([^"\']+\.m3u8[^"\']*)["\']/i', $response, $matches)) {
        $directUrl = $matches[1];
        $debugInfo[] = "Método 2 (var src): ÉXITO";
    }
    // MÉTODO 3: Buscar cualquier URL m3u8 con token
    else if (preg_match('/(https?:\/\/[^\s"\'<>]+\.m3u8\?token=[^\s"\'<>]+)/i', $response, $matches)) {
        $directUrl = $matches[1];
        $debugInfo[] = "Método 3 (m3u8?token=): ÉXITO";
    }
    // MÉTODO 4: Buscar cualquier URL m3u8 (con o sin parámetros)
    else if (preg_match('/(https?:\/\/[^\s"\'<>]+\.m3u8(?:[?][^\s"\'<>]*)?)/i', $response, $matches)) {
        $directUrl = $matches[1];
        $debugInfo[] = "Método 4 (cualquier m3u8): ÉXITO";
    }
    // MÉTODO 5: Buscar en Base64
    else if (preg_match_all('/atob\([\'"]([A-Za-z0-9+\/=]+)[\'"]\)/i', $response, $b64_matches)) {
        foreach ($b64_matches[1] as $encoded) {
            $decoded = base64_decode($encoded);
            if (strpos($decoded, '.m3u8') !== false) {
                if (preg_match('/(https?:\/\/[^\s"\'<>]+\.m3u8(?:\?[^\s"\'<>]*)?)/i', $decoded, $clean)) {
                    $directUrl = $clean[1];
                    $debugInfo[] = "Método 5 (Base64): ÉXITO";
                    break;
                }
            }
        }
    }
    
    // Si la URL final de cURL ES el m3u8
    if (empty($directUrl) && strpos($finalUrl, '.m3u8') !== false) {
        $directUrl = $finalUrl;
        $debugInfo[] = "Método 6 (URL final): ÉXITO";
    }
}

// Preparar respuesta
if (!empty($directUrl)) {
    $result = [
        "status" => "success",
        "direct_url" => $directUrl,
        "proxy_url" => "",
        "SID" => "ninguno",
        "message" => "🟢 URL extraída exitosamente. El token es válido al momento de la petición."
    ];
} else {
    $result = [
        "status" => "failed",
        "direct_url" => "",
        "proxy_url" => "",
        "SID" => "ninguno",
        "message" => "🔴 No se encontró la URL .m3u8. El sitio pudo haber cambiado o bloqueado cURL."
    ];
    
    // Añadir información de debug si está activado
    if ($debugMode) {
        $result['debug'] = [
            'http_code' => $httpCode,
            'final_url' => $finalUrl,
            'response_length' => strlen($response),
            'methods_tried' => $debugInfo,
            'response_sample' => substr($response, 0, 2000) // Primeros 2000 caracteres
        ];
        
        // Buscar si hay algún script con "src" en el HTML
        if (preg_match_all('/<script[^>]*>([\s\S]*?)<\/script>/i', $response, $scripts)) {
            $result['debug']['scripts_found'] = count($scripts[1]);
            foreach ($scripts[1] as $idx => $script) {
                if (strpos($script, 'm3u8') !== false || strpos($script, 'const src') !== false) {
                    $result['debug']['script_with_m3u8_' . $idx] = substr($script, 0, 500);
                }
            }
        }
    }
}

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
?>
