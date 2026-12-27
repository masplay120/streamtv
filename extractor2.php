<?php
// extractor2.php - Versión Anti-Bloqueo Avanzada (WAF Evasion)
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, User-Agent");
header("Content-Type: application/json; charset=utf-8");

// 1. Obtener y limpiar la URL
$targetUrl = isset($_GET['url']) ? trim($_GET['url']) : '';
$targetUrl = htmlspecialchars_decode($targetUrl);

if (empty($targetUrl) || !filter_var($targetUrl, FILTER_VALIDATE_URL)) {
    echo json_encode([
        "status" => "error",
        "message" => "URL no válida o faltante."
    ]);
    exit;
}

// 2. Configurar cURL para imitar un navegador Chrome REAL al 100%
$ch = curl_init();

// User-Agent de Chrome 120 en Windows 10 (el más común y menos sospechoso)
$userAgent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36";

// Headers que los firewalls (como Cloudflare o Imperva) EXIGEN para considerar la petición legítima
$headers = [
    "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7",
    "Accept-Language: es-ES,es;q=0.9,en-US;q=0.8,en;q=0.7",
    "Accept-Encoding: gzip, deflate, br", // ¡CRUCIAL! Muchos WAF bloquean si no aceptas 'br' (Brotli)
    "Connection: keep-alive",
    "Upgrade-Insecure-Requests: 1",
    "Sec-Fetch-Dest: document",
    "Sec-Fetch-Mode: navigate",
    "Sec-Fetch-Site: none", // Indica que la petición viene directa del usuario, no de un iframe
    "Sec-Fetch-User: ?1",
    "Sec-Ch-Ua: \"Google Chrome\";v=\"120\", \"Chromium\";v=\"120\", \"Not_A Brand\";v=\"24\"",
    "Sec-Ch-Ua-Mobile: ?0",
    "Sec-Ch-Ua-Platform: \"Windows\"",
    "Cache-Control: max-age=0",
    "Referer: " . $targetUrl // A veces el WAF valida que el referer sea el mismo dominio
];

curl_setopt_array($ch, [
    CURLOPT_URL            => $targetUrl,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_USERAGENT      => $userAgent,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_ENCODING       => "", // Le dice a cURL que maneje automáticamente gzip, deflate y br
    CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2_0, // Usar HTTP/2 (los navegadores modernos lo usan, los bots viejos no)
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$responseSize = strlen($response);
curl_close($ch);

$directUrl = "";

// 3. Procesar la respuesta
if ($response && $httpCode === 200) {
    // Descomprimir si el servidor ignoró nuestro header Accept-Encoding y envió gzip/br manualmente
    if (function_exists('gzdecode') && substr($response, 0, 2) === "\x1f\x8b") {
        $response = @gzdecode($response);
    }

    // Buscar el patrón exacto que vimos en tu HTML: const src = "https://...m3u8?token=..."
    if (preg_match('/const\s+src\s*=\s*["\']([^"\']+\.m3u8[^"\']*)["\']/i', $response, $matches)) {
        $directUrl = $matches[1];
    } 
    // Fallback: buscar cualquier URL m3u8 con parámetros
    else if (preg_match('/(https?:\/\/[^\s"\'<>]+\.m3u8\?[^\s"\'<>]+)/i', $response, $matches)) {
        $directUrl = $matches[1];
    }
}

// 4. Generar respuesta JSON
if (!empty($directUrl)) {
    echo json_encode([
        "status" => "success",
        "direct_url" => $directUrl,
        "proxy_url" => "",
        "SID" => "ninguno",
        "message" => "🟢 URL extraída exitosamente."
    ]);
} else {
    // Si sigue fallando, devolvemos el diagnóstico exacto para saber por qué
    echo json_encode([
        "status" => "failed",
        "direct_url" => "",
        "proxy_url" => "",
        "SID" => "ninguno",
        "message" => "🔴 El servidor bloqueó la petición o no se encontró el m3u8.",
        "debug" => [
            "http_code" => $httpCode,
            "response_size" => $responseSize,
            "first_100_chars" => substr($response, 0, 100) // Para ver si es un mensaje de Cloudflare o similar
        ]
    ]);
}
?>
