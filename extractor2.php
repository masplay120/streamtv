<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=utf-8");

// ==========================================
// ⚙️ CONFIGURACIÓN
// ==========================================
// Si tienes tu propio proxy, pon la URL base aquí. 
// Si lo dejas vacío ("") o null, el campo "proxy_url" en el JSON estará vacío.
$PROXY_BASE_URL = ""; // Ejemplo: "https://mi-propio-worker.dev/hls-proxy?src="
// ==========================================

$target_url = isset($_GET['url']) ? htmlspecialchars_decode(trim($_GET['url'])) : '';

if (empty($target_url) || !filter_var($target_url, FILTER_VALIDATE_URL)) {
    echo json_encode([
        "status" => "error",
        "message" => "URL no válida o faltante. Usa: ?url=https://..."
    ]);
    exit;
}

// 1. Configuración de cURL con spoofing de Chromecast/Smart TV
$ch = curl_init();
$chromecast_ua = "Mozilla/5.0 (Linux; Android 12; Chromecast) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/108.0.0.0 Safari/537.36 CrKey/1.56.500000";
$parsed_url = parse_url($target_url);
$origin = $parsed_url['scheme'] . "://" . $parsed_url['host'];

curl_setopt_array($ch, [
    CURLOPT_URL            => $target_url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_USERAGENT      => $chromecast_ua,
    CURLOPT_HTTPHEADER     => [
        "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8",
        "Accept-Language: es-ES,es;q=0.9,en;q=0.8",
        "Origin: " . $origin,
        "Referer: " . $target_url,
        "Sec-Fetch-Dest: document",
        "Sec-Fetch-Mode: navigate",
        "Sec-Fetch-Site: cross-site"
    ]
]);

$response = curl_exec($ch);
$final_url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
curl_close($ch);

$direct_url = "";
$sid = "ninguno";

if ($response) {
    // Intento 1: Búsqueda directa de URL m3u8
    if (preg_match('/(https?:\/\/[^\s\"\'<>]+\.m3u8(?:\?[^\s\"\'<>]*)?)/i', $response, $m)) {
        $direct_url = $m[1];
    }
    
    // Intento 2: Búsqueda en Base64 (muy común en ofuscación JS con atob)
    if (empty($direct_url) && preg_match_all('/atob\([\'"]([A-Za-z0-9+\/=]+)[\'"]\)/i', $response, $b64_matches)) {
        foreach ($b64_matches[1] as $encoded) {
            $decoded = base64_decode($encoded);
            if (strpos($decoded, '.m3u8') !== false) {
                preg_match('/(https?:\/\/[^\s\"\'<>]+\.m3u8(?:\?[^\s\"\'<>]*)?)/i', $decoded, $clean);
                if (!empty($clean[1])) { $direct_url = $clean[1]; break; }
            }
        }
    }

    // Intento 3: Búsqueda en Hexadecimal
    if (empty($direct_url) && preg_match_all('/(?:0x)?([0-9a-fA-F]{30,})/', $response, $hex_matches)) {
        foreach ($hex_matches[1] as $hex) {
            $decoded = @hex2bin($hex);
            if ($decoded && strpos($decoded, '.m3u8') !== false) {
                preg_match('/(https?:\/\/[^\s\"\'<>]+\.m3u8(?:\?[^\s\"\'<>]*)?)/i', $decoded, $clean);
                if (!empty($clean[1])) { $direct_url = $clean[1]; break; }
            }
        }
    }

    // Intento 4: Si la URL final tras redirecciones ES el m3u8
    if (empty($direct_url) && strpos($final_url, '.m3u8') !== false) {
        $direct_url = $final_url;
    }

    // Extraer SID o tokens comunes si existen
    if (preg_match('/["\']?sid["\']?\s*[:=]\s*["\']([^"\']+)["\']/i', $response, $sid_m)) {
        $sid = $sid_m[1];
    }
}

// 2. Construir la Proxy URL solo si está configurada y hay direct_url
$proxy_url = "";
if (!empty($direct_url) && !empty($PROXY_BASE_URL)) {
    $proxy_url = $PROXY_BASE_URL . urlencode($direct_url) . "&ref=" . urlencode($origin);
}

// 3. Generar respuesta JSON
$result = [
    "status"     => !empty($direct_url) ? "success" : "failed",
    "direct_url" => $direct_url,
    "proxy_url"  => $proxy_url,
    "SID"        => $sid,
    "message"    => !empty($direct_url) 
        ? "🟢 URL directa encontrada. Tu reproductor puede usar esta URL." 
        : "🔴 No se encontró m3u8 en el HTML estático. El sitio probablemente lo carga vía AJAX/JS dinámico."
];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
?>
