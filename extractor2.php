<?php
// Permitir CORS si tu player lo necesita
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=utf-8");

// 1. Obtener y decodificar la URL objetivo (maneja &amp; y otras entidades HTML)
$target_url = isset($_GET['url']) ? htmlspecialchars_decode(trim($_GET['url'])) : '';

if (empty($target_url) || !filter_var($target_url, FILTER_VALIDATE_URL)) {
    echo json_encode([
        "error" => "URL no válida o faltante. Usa: ?url=https://...",
        "direct_url" => "",
        "proxy_url" => "",
        "SID" => ""
    ]);
    exit;
}

// 2. Configuración de cURL con spoofing de Chromecast
$ch = curl_init();

// User-Agent de Chromecast moderno (evita bloqueos de bots normales)
$chromecast_ua = "Mozilla/5.0 (Linux; Android 12; Chromecast) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/108.0.0.0 Safari/537.36 CrKey/1.56.500000";

// Parsear la URL para obtener el Origin/Referer correcto
$parsed_url = parse_url($target_url);
$origin = $parsed_url['scheme'] . "://" . $parsed_url['host'];

curl_setopt_array($ch, [
    CURLOPT_URL            => $target_url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_USERAGENT      => $chromecast_ua,
    CURLOPT_HTTPHEADER     => [
        "Accept: */*",
        "Accept-Language: es-ES,es;q=0.9,en;q=0.8",
        "Origin: " . $origin,
        "Referer: " . $target_url,
        "Sec-Fetch-Dest: video",
        "Sec-Fetch-Mode: cors",
        "Sec-Fetch-Site: cross-site",
        "X-Playback-Session-Id: " . bin2hex(random_bytes(16)) // Cabecera extra que usan algunos reproductores de Apple/Chromecast
    ]
]);

$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$final_url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL); // URL final tras redirecciones
curl_close($ch);

// 3. Lógica de Extracción
$direct_url = "";
$sid = "";

if ($response && $http_code >= 200 && $http_code < 400) {
    
    // Opción A: Buscar URL m3u8 directa (con o sin parámetros de token)
    if (preg_match('/(https?:\/\/[^\s\"\'<>]+\.m3u8(?:\?[^\s\"\'<>]*)?)/i', $response, $matches)) {
        $direct_url = $matches[1];
    } 
    // Opción B: Buscar string en Base64 que contenga "m3u8" (común en ofuscación básica)
    else if (preg_match('/([A-Za-z0-9+\/]{20,}={0,2})/', $response, $b64_matches)) {
        foreach ($b64_matches as $match) {
            $decoded = base64_decode($match, true);
            if ($decoded && strpos($decoded, '.m3u8') !== false) {
                // Limpiar la URL decodificada
                preg_match('/(https?:\/\/[^\s\"\'<>]+\.m3u8(?:\?[^\s\"\'<>]*)?)/i', $decoded, $clean_match);
                if (!empty($clean_match[1])) {
                    $direct_url = $clean_match[1];
                    break;
                }
            }
        }
    }
    
    // Opción C: Si la URL final de cURL ES el m3u8 (el servidor redirige directamente al stream)
    if (empty($direct_url) && strpos($final_url, '.m3u8') !== false) {
        $direct_url = $final_url;
    }

    // Extraer SID si existe en la respuesta (cookies, variables JS, etc.)
    if (preg_match('/["\']?sid["\']?\s*[:=]\s*["\']([^"\']+)["\']/i', $response, $sid_matches)) {
        $sid = $sid_matches[1];
    }
}

// 4. Construir la Proxy URL (Codificada para Cloudflare Workers / Proxy)
$proxy_url = "";
if (!empty($direct_url)) {
    $encoded_src = urlencode($direct_url);
    $encoded_ref = urlencode($origin); // O la URL del reproductor original si la conoces
    $proxy_url = "https://telef.fachacarlos1.workers.dev/hls-proxy?src={$encoded_src}&ref={$encoded_ref}";
}

// 5. Generar respuesta JSON
$result = [
    "direct_url" => $direct_url,
    "proxy_url"  => $proxy_url,
    "SID"        => $sid,
    "status"     => !empty($direct_url) ? "success" : "failed",
    "message"    => !empty($direct_url) 
        ? "🟢 La URL DIRECTA funciona. El index usará la IP real del usuario → sin bloqueos." 
        : "🔴 No se encontró m3u8. El contenido puede estar cargado vía AJAX/JS dinámico. Revisa la pestaña 'Red' (Network) del navegador."
];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
?>
