<?php
/**
 * StreamHub Admin - Importador de Sofascore
 *
 * Uso:
 * admin/sofa.php?filtrarLiga=17   (ID de torneo en Sofascore, ej. sofascore.com/.../premier-league/17)
 *
 * Solo se usa cuando el proveedor activo es Sofascore (Configuración →
 * proveedor_datos, ver dataProvider() en includes/config.php). Los IDs se
 * guardan tal cual los da Sofascore, sin offset, igual que fotmob.php.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

/* ─────────────────────────────────────────────
   Seguridad
───────────────────────────────────────────── */
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Sin permisos.');
}

// Cada llamada al bridge abre un Chromium (5-15 s) y luego se bajan ~60 logos:
// los 30 s por defecto de PHP no alcanzan.
set_time_limit(180);

// Mismo tope que fotmob.php — solo los próximos que se van a transmitir pronto.
const MAX_PARTIDOS_IMPORT = 30;

// La SPA de Sofascore pide sus datos a www.sofascore.com/api/v1 (mismo
// origen). api.sofascore.com responde 403 "Forbidden" incluso desde el bridge,
// y api.sofascore.app también para las imágenes — el CDN de imágenes es
// img.sofascore.com, que sí responde a un curl simple.
const SOFA_API = 'https://www.sofascore.com/api/v1';
const SOFA_IMG = 'https://img.sofascore.com/api/v1';

/* ─────────────────────────────────────────────
   Liga recibida
───────────────────────────────────────────── */
$apiLeague = isset($_POST['filtrarLiga'])
    ? (int)$_POST['filtrarLiga']
    : (int)($_GET['filtrarLiga'] ?? 0);

if (!$apiLeague) {
    exit('Error: no se especificó liga.');
}

/* ─────────────────────────────────────────────
   Carpetas imágenes
───────────────────────────────────────────── */
$ligaImgDir  = __DIR__ . '/../assets/img/ligas/sf/';
$ligaDarkDir = __DIR__ . '/../assets/img/ligas/sf/dark/';
$equipoImgDir = __DIR__ . '/../assets/img/equipos/sf/';

foreach ([$ligaImgDir, $ligaDarkDir, $equipoImgDir] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

/* ─────────────────────────────────────────────
   Helpers
───────────────────────────────────────────── */
$sofaLastError = '';

// Sofascore bloquea a nivel de fingerprint TLS (Fastly Bot Manager) cualquier
// cliente que no sea un navegador real — curl con cualquier combinación de
// headers recibe 403 siempre, incluso en el home. tools/sofascore-bridge abre
// un Chromium real vía Playwright para pasar ese chequeo.
//
// - Si SOFA_BRIDGE_URL está seteado (.env.php): se le pega por HTTP a un
//   bridge ya corriendo (local en dev, o desplegado en Render en producción,
//   donde el hosting compartido no puede correr Chromium).
// - Si no está seteado (caso típico en local): se invoca tools/sofascore-bridge/fetch.js
//   directo con proc_open, sin necesidad de tener el server HTTP corriendo aparte.
function sofaFetch(string $url): ?array
{
    global $sofaLastError;
    $sofaLastError = '';

    if (SOFA_BRIDGE_URL !== '') {
        return sofaFetchViaHttpBridge($url);
    }
    return sofaFetchViaLocalProcess($url);
}

function sofaFetchViaHttpBridge(string $url): ?array
{
    global $sofaLastError;

    $endpoint = rtrim(SOFA_BRIDGE_URL, '/') . '/fetch?' . http_build_query(['url' => $url]);

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 45, // Render free tier puede tardar en despertar (cold start)
        CURLOPT_HTTPHEADER     => SOFA_BRIDGE_SECRET !== '' ? ["x-bridge-key: " . SOFA_BRIDGE_SECRET] : [],
    ]);

    $body      = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        $sofaLastError = "bridge HTTP: error de conexión: {$curlError}";
        return null;
    }

    if ($httpCode !== 200) {
        $detalle = is_string($body) ? trim(substr($body, 0, 200)) : '';
        $sofaLastError = "bridge HTTP respondió {$httpCode}" . ($detalle !== '' ? " — {$detalle}" : '');
        return null;
    }

    $data = json_decode($body, true);
    if ($data === null) {
        $sofaLastError = 'la respuesta del bridge no es JSON válido';
        return null;
    }

    return $data;
}

function sofaFetchViaLocalProcess(string $url): ?array
{
    global $sofaLastError;

    $node   = 'node';
    $script = __DIR__ . '/../tools/sofascore-bridge/fetch.js';
    $cmd    = escapeshellarg($node) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($url);

    $descriptors = [
        1 => ['pipe', 'w'], // stdout
        2 => ['pipe', 'w'], // stderr
    ];
    $process = proc_open($cmd, $descriptors, $pipes);

    if (!is_resource($process)) {
        $sofaLastError = 'no se pudo iniciar el bridge de Node/Playwright';
        return null;
    }

    $body   = stream_get_contents($pipes[1]);
    $errOut = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
        $detalle = trim($errOut) !== '' ? trim($errOut) : "exit code {$exitCode}";
        $sofaLastError = "bridge Playwright falló: {$detalle}";
        return null;
    }

    $data = json_decode($body, true);
    if ($data === null) {
        $sofaLastError = 'la respuesta no es JSON válido';
        return null;
    }

    return $data;
}

function downloadFile(string $url, string $dest): void
{
    if (file_exists($dest)) return;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    ]);
    $bin  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // Solo guardar si es una imagen de verdad: guardar un 403/HTML dejaría un
    // .png roto que file_exists() nunca volvería a reintentar.
    if ($bin && $code === 200) {
        @file_put_contents($dest, $bin);
    }
}

function asignarCanalesDefecto(int $ligaId, string $sport): array
{
    $c = [
        'starp' => null,
        'vix'   => null,
        'canal1'=> null,
        'canal2'=> null,
        'canal3'=> null,
        'canal4'=> null,
        'canal5'=> null,
        'canal6'=> null,
        'canal7'=> null
    ];

    if ($sport === 'tennis') {
        $c['canal1']=49;
        $c['canal2']=90;
        $c['canal3']=314;
        $c['canal4']=315;
        $c['canal5']=144;
        $c['canal6']=145;
        $c['canal7']=146;
        $c['starp']=1;
        return $c;
    }

    switch ($ligaId) {
        case 8:
            $c['canal3']=314;
            break;

        case 54:
            $c['canal1']=32;
            $c['canal2']=33;
            $c['canal3']=34;
            $c['canal4']=35;
            $c['canal5']=36;
            break;

        case 7:
        case 679:
            $c['starp']=1;
            $c['vix']=1;
            break;

        case 17:
        case 23:
        case 35:
        case 278:
        case 17015:
            $c['starp']=1;
            break;

        case 325:
        case 279:
        case 11621:
        case 11536:
        case 11539:
        case 13475:
            $c['vix']=1;
            break;
    }

    return $c;
}

/* ─────────────────────────────────────────────
   DB
───────────────────────────────────────────── */
$conn = getDBConnection();
$conn->set_charset("utf8mb4");

// IDs de fuentes que realmente existen (para evitar FK violations al insertar)
$fuentesValidas = array_flip(array_column(
    $conn->query("SELECT id FROM fuentes")->fetch_all(MYSQLI_ASSOC),
    'id'
));


/* ─────────────────────────────────────────────
   Temporada
───────────────────────────────────────────── */
$seasonData = sofaFetch(SOFA_API . "/unique-tournament/{$apiLeague}/seasons");

if (!$seasonData || empty($seasonData['seasons'])) {
    $motivo = $sofaLastError !== '' ? $sofaLastError : 'la liga no tiene temporadas registradas en Sofascore';
    exit("No se encontró temporada ({$motivo}).");
}

$seasonId = (int)$seasonData['seasons'][0]['id'];

/* ─────────────────────────────────────────────
   Próximos partidos (si no hay, los últimos jugados)
───────────────────────────────────────────── */
$eventsData = sofaFetch(SOFA_API . "/unique-tournament/{$apiLeague}/season/{$seasonId}/events/next/0");

if (!$eventsData || empty($eventsData['events'])) {
    $eventsData = sofaFetch(SOFA_API . "/unique-tournament/{$apiLeague}/season/{$seasonId}/events/last/0");
    // events/last viene del más viejo al más nuevo: los más recientes primero
    if (!empty($eventsData['events'])) {
        $eventsData['events'] = array_reverse($eventsData['events']);
    }
}

if (!$eventsData || empty($eventsData['events'])) {
    $motivo = $sofaLastError !== '' ? $sofaLastError : 'no hay partidos próximos ni recientes para esta liga';
    exit("No hay partidos ({$motivo}).");
}

$eventos = array_slice($eventsData['events'], 0, MAX_PARTIDOS_IMPORT);

/* ─────────────────────────────────────────────
   País + liga (iguales para todos los eventos de un torneo)
───────────────────────────────────────────── */
$ut          = $eventos[0]['tournament']['uniqueTournament'] ?? [];
$ligaId      = (int)($ut['id'] ?? $apiLeague);
// uniqueTournament.name y no tournament.name: en copas/fases de grupos
// tournament.name es el de la fase ("Champions League, Group A").
$ligaName    = $ut['name'] ?? ($eventos[0]['tournament']['name'] ?? '');
$ligaSlug    = $ut['slug'] ?? '';
$countryCode = $ut['category']['slug'] ?? 'international';
$countryName = $ut['category']['name'] ?? 'International';
$sport       = $ut['category']['sport']['slug'] ?? 'football';

$stmt = $conn->prepare("INSERT IGNORE INTO paises (paisCodigo, paisNombre) VALUES (?, ?)");
$stmt->bind_param("ss", $countryCode, $countryName);
$stmt->execute();
$stmt->close();

// UPSERT (igual que fotmob.php): si hay una liga con el mismo ID que vino de
// otro proveedor, se sobreescribe con los datos reales de Sofascore.
$stmt = $conn->prepare("
    INSERT INTO ligas (id, ligaNombre, ligaImg, ligaPais, tipo, season)
    VALUES (?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE ligaNombre=VALUES(ligaNombre), ligaImg=VALUES(ligaImg), ligaPais=VALUES(ligaPais), tipo=VALUES(tipo), season=VALUES(season)
");
$stmt->bind_param("issssi", $ligaId, $ligaName, $ligaSlug, $countryCode, $sport, $seasonId);
$stmt->execute();
$stmt->close();

downloadFile(SOFA_IMG . "/unique-tournament/{$ligaId}/image",      $ligaImgDir . $ligaId . ".png");
downloadFile(SOFA_IMG . "/unique-tournament/{$ligaId}/image/dark", $ligaDarkDir . $ligaId . ".png");

/* ─────────────────────────────────────────────
   Procesar eventos
───────────────────────────────────────────── */
date_default_timezone_set('America/Tegucigalpa');

$agregados = 0;

$stmtEquipo = $conn->prepare("
    INSERT INTO equipos (id, nombre, logo, pais)
    VALUES (?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), logo=VALUES(logo), pais=VALUES(pais)
");
$stmtExiste = $conn->prepare("SELECT id FROM partidos WHERE id=?");
$stmtPartido = $conn->prepare("
    INSERT INTO partidos (
        id, local, visitante, liga, fecha_hora, tipo,
        starp, vix,
        canal1, canal2, canal3, canal4, canal5, canal6, canal7
    )
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");

foreach ($eventos as $event) {

    $gameId = (int)($event['id'] ?? 0);
    $homeId = (int)($event['homeTeam']['id'] ?? 0);
    $awayId = (int)($event['awayTeam']['id'] ?? 0);
    $ts     = (int)($event['startTimestamp'] ?? 0);

    if (!$gameId || !$homeId || !$awayId || !$ts) continue;

    /* Equipos */
    foreach ([
        [$homeId, $event['homeTeam']['name'] ?? ''],
        [$awayId, $event['awayTeam']['name'] ?? ''],
    ] as [$tId, $tName]) {
        $logo = "assets/img/equipos/sf/{$tId}.png";
        $stmtEquipo->bind_param("isss", $tId, $tName, $logo, $countryCode);
        $stmtEquipo->execute();

        downloadFile(SOFA_IMG . "/team/{$tId}/image", $equipoImgDir . $tId . ".png");
    }

    /* Partido */
    $stmtExiste->bind_param("i", $gameId);
    $stmtExiste->execute();
    if ($stmtExiste->get_result()->num_rows > 0) continue;

    $fecha   = date('Y-m-d H:i:s', $ts);
    $canales = asignarCanalesDefecto($ligaId, $sport);

    // Nullificar cualquier canal cuyo ID no exista en fuentes
    foreach ($canales as &$v) {
        if ($v !== null && !isset($fuentesValidas[$v])) $v = null;
    }
    unset($v);

    $stmtPartido->bind_param(
        "iiiissiiiiiiiii",
        $gameId,
        $homeId,
        $awayId,
        $ligaId,
        $fecha,
        $sport,
        $canales['starp'],
        $canales['vix'],
        $canales['canal1'],
        $canales['canal2'],
        $canales['canal3'],
        $canales['canal4'],
        $canales['canal5'],
        $canales['canal6'],
        $canales['canal7']
    );
    $stmtPartido->execute();

    $agregados++;
}

$stmtEquipo->close();
$stmtExiste->close();
$stmtPartido->close();

/* ─────────────────────────────────────────────
   Resultado
───────────────────────────────────────────── */
if ($agregados > 0) {
    echo "✓ Se agregaron {$agregados} partidos de {$ligaName} (Sofascore).";
} else {
    echo "No se agregaron partidos nuevos.";
}
