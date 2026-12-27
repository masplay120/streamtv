<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=utf-8");

// 1. Obtener y limpiar la URL
$target_url = isset($_GET['url']) ? htmlspecialchars_decode(trim($_GET['url'])) : '';

if (empty($target_url) || !filter_var($target_url, FILTER_VALIDATE_URL)) {
    echo json_encode(["status" => "error", "message" => "URL no válida. Usa: ?url=https://..."]);
    exit;
}

// 2. Configurar cURL con suplantación de Chromecast
$parsed_url = parse_url($target_url);
$origin = $parsed_url['scheme'] . "://" . $parsed_url['host'];

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => $target_url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_SSL_VERIFYPEER => false,
    // User-Agent de Chromecast para evitar bloqueos básicos de bots
    CURLOPT_USERAGENT      => "Mozilla/5.0 (Linux; Android 12; Chromecast) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/108.0.0.0 Safari/537.36 CrKey/1.56.500000",
    CURLOPT_HTTPHEADER     => [
        "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8",
        "Accept-Language: es-ES,es;q=0.9,en;q=0.8",
        "Origin: " . $origin,
        "Referer: " . $target_url,
        "Sec-Fetch-Dest: document",
        "Sec-Fetch-Mode: navigate"
    ]
]);

$html_response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$direct_url = "";

// 3. Extraer la URL usando Regex específica para el patrón encontrado
if ($html_response && $http_code >= 200 && $http_code < 400) {
    // Busca específicamente: https://...algo...m3u8?token=...algo...
    if (preg_match('/(https?:\/\/[^\s"\'<>]+\.m3u8\?token=[^\s"\'<>]+)/i', $html_response, $matches)) {
        $direct_url = $matches[1];
    } 
    // Fallback: busca cualquier m3u8 por si cambian el nombre de la variable
    else if (preg_match('/(https?:\/\/[^\s"\'<>]+\.m3u8(?:\?[^\s"\'<>]*)?)/i', $html_response, $matches)) {
        $direct_url = $matches[1];
    }
}

// 4. Generar respuesta JSON
$result = [
    "status"     => !empty($direct_url) ? "success" : "failed",
    "direct_url" => $direct_url,
    "proxy_url"  => "", // Vacío como solicitaste
    "SID"        => "ninguno",
    "message"    => !empty($direct_url) 
        ? "🟢 URL extraída exitosamente. El token es válido al momento de la petición." 
        : "🔴 No se encontró la URL .m3u8 con token. El sitio pudo haber cambiado o bloqueado cURL."
];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
?>
