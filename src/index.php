<?php
declare(strict_types=1);

const REST_BASE_URL = 'https://www.flip-flop.it/apicoltura-digitale/rest/';
date_default_timezone_set('Europe/Rome');

$requestIsHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$scriptDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
$sessionCookiePath = rtrim($scriptDirectory, '/') . '/';

session_set_cookie_params([
    'lifetime' => 0,
    'path' => $sessionCookiePath,
    'secure' => $requestIsHttps,
    'httponly' => true,
    'samesite' => 'Lax'
]);
session_start();

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function appUrl(array $params = []): string
{
    $path = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    if (!$params) {
        return $path;
    }

    return $path . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function redirectTo(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}

function validCsrfToken(): bool
{
    $posted = $_POST['csrf_token'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';

    return is_string($posted) && is_string($expected) && $expected !== ''
        && hash_equals($expected, $posted);
}

function restUrl(string $resource, array $query = []): string
{
    $url = REST_BASE_URL . rawurlencode(trim($resource, '/')) . '/';
    if ($query) {
        $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    return $url;
}

function restGet(string $resource, array $query, string $apiKey): array
{
    $url = restUrl($resource, $query);
    $body = false;
    $status = 0;
    $error = '';

    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'x-apikey: ' . $apiKey
            ]
        ]);
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($body === false) {
            $error = curl_error($curl);
        }
        curl_close($curl);
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 15,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => "Accept: application/json\r\nx-apikey: " . $apiKey . "\r\n"
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true
            ]
        ]);
        $body = @file_get_contents($url, false, $context);
        foreach ($http_response_header ?? [] as $headerLine) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerLine, $matches)) {
                $status = (int)$matches[1];
            }
        }
        if ($body === false) {
            $error = 'Connessione REST non riuscita';
        }
    }

    $data = is_string($body) ? json_decode($body, true) : null;
    $validJson = json_last_error() === JSON_ERROR_NONE && is_array($data);

    return [
        'ok' => $status >= 200 && $status < 300 && $validJson,
        'status' => $status,
        'data' => $validJson ? $data : null,
        'error' => $error
    ];
}

function restRows($data): array
{
    if (!is_array($data)) {
        return [];
    }
    if (isset($data['data']) && is_array($data['data'])) {
        return restRows($data['data']);
    }
    if (!$data) {
        return [];
    }

    $keys = array_keys($data);
    if ($keys === range(0, count($keys) - 1)) {
        return $data;
    }

    return [$data];
}

function truthy($value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_numeric($value)) {
        return (float)$value !== 0.0;
    }

    return in_array(strtolower(trim((string)$value)), ['1', 'true', 'si', 'sì', 'yes', 'on'], true);
}

function formatNumber($value, int $decimals = 2): string
{
    if (!is_numeric($value)) {
        return '—';
    }

    return number_format((float)$value, $decimals, ',', '.');
}

function formatDate($value): string
{
    if (!$value) {
        return 'Data non disponibile';
    }
    $timestamp = strtotime((string)$value);
    if ($timestamp === false) {
        return (string)$value;
    }

    return date('d/m/Y H:i', $timestamp);
}

function routeParams(string $view, ?int $apiaryId, ?int $hiveId): array
{
    $params = ['view' => $view];
    if ($apiaryId !== null) {
        $params['apiario'] = $apiaryId;
    }
    if ($hiveId !== null) {
        $params['arnia'] = $hiveId;
    }

    return $params;
}

function mapEmbedUrl($latitude, $longitude): ?string
{
    if (!is_numeric($latitude) || !is_numeric($longitude)) {
        return null;
    }

    $lat = (float)$latitude;
    $lon = (float)$longitude;
    $delta = 0.025;
    $bbox = implode(',', [
        number_format($lon - $delta, 6, '.', ''),
        number_format($lat - $delta, 6, '.', ''),
        number_format($lon + $delta, 6, '.', ''),
        number_format($lat + $delta, 6, '.', '')
    ]);

    return 'https://www.openstreetmap.org/export/embed.html?bbox=' . rawurlencode($bbox)
        . '&layer=mapnik&marker=' . rawurlencode($lat . ',' . $lon);
}

function mapLinkUrl($latitude, $longitude): ?string
{
    if (!is_numeric($latitude) || !is_numeric($longitude)) {
        return null;
    }

    return 'https://www.openstreetmap.org/?mlat=' . rawurlencode((string)$latitude)
        . '&mlon=' . rawurlencode((string)$longitude) . '#map=14/'
        . rawurlencode((string)$latitude) . '/' . rawurlencode((string)$longitude);
}

function sparklineSvg(array $readings): string
{
    $points = [];
    foreach (array_reverse($readings) as $reading) {
        if (isset($reading['ril_dato']) && is_numeric($reading['ril_dato'])) {
            $points[] = (float)$reading['ril_dato'];
        }
    }
    if (count($points) < 2) {
        return '<div class="chart-empty">Servono almeno due letture per il grafico.</div>';
    }

    $width = 520;
    $height = 118;
    $padding = 10;
    $min = min($points);
    $max = max($points);
    if ($min === $max) {
        $min -= 1;
        $max += 1;
    }

    $coordinates = [];
    $lastIndex = count($points) - 1;
    foreach ($points as $index => $value) {
        $x = $padding + ($lastIndex === 0 ? 0 : $index * ($width - 2 * $padding) / $lastIndex);
        $y = $height - $padding - (($value - $min) / ($max - $min)) * ($height - 2 * $padding);
        $coordinates[] = number_format($x, 1, '.', '') . ',' . number_format($y, 1, '.', '');
    }

    $polyline = implode(' ', $coordinates);
    $firstX = $padding;
    $lastX = $width - $padding;
    $area = $firstX . ',' . ($height - $padding) . ' ' . $polyline . ' ' . $lastX . ',' . ($height - $padding);

    return '<svg class="sparkline" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Andamento delle ultime letture">'
        . '<line x1="0" y1="' . (int)($height / 2) . '" x2="' . $width . '" y2="' . (int)($height / 2) . '" class="chart-grid" />'
        . '<polygon points="' . $area . '" class="chart-area" />'
        . '<polyline points="' . $polyline . '" class="chart-line" />'
        . '</svg>';
}

$loginError = '';
$pageError = '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    if (!validCsrfToken()) {
        http_response_code(400);
        $loginError = 'La sessione è scaduta. Ricarica la pagina e riprova.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            redirectTo($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        }

        if ($action === 'login') {
            $candidateKey = trim((string)($_POST['api_key'] ?? ''));
            if ($candidateKey === '' || strlen($candidateKey) > 256 || preg_match('/[\r\n\x00]/', $candidateKey)) {
                $loginError = 'Inserisci una chiave API valida.';
            } else {
                $check = restGet('apiari', ['max' => 1], $candidateKey);
                if ($check['ok']) {
                    session_regenerate_id(true);
                    $_SESSION['api_key'] = $candidateKey;
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    redirectTo($_SERVER['SCRIPT_NAME'] ?? '/index.php');
                }
                $loginError = $check['status'] === 401
                    ? 'Chiave API non valida.'
                    : 'Non riesco a raggiungere il servizio REST. Riprova tra poco.';
            }
        }
    }
}

$apiKey = isset($_SESSION['api_key']) && is_string($_SESSION['api_key'])
    ? $_SESSION['api_key']
    : '';

if ($apiKey === ''):
?>
<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Accesso | Bee Life</title>
    <style>
        :root{--ink:#18352b;--moss:#345548;--gold:#d3a33d;--cream:#f5f2e8;--paper:#fffdf7;--line:#d8dfd1;--muted:#68776d;--error:#9b3f31}
        *{box-sizing:border-box}body{margin:0;min-height:100vh;background:radial-gradient(circle at 82% 14%,rgba(211,163,61,.2),transparent 27%),radial-gradient(circle at 12% 84%,rgba(52,85,72,.13),transparent 30%),var(--cream);color:var(--ink);font-family:"Trebuchet MS","Segoe UI",sans-serif;display:grid;place-items:center;padding:24px}
        .login{width:min(100%,480px);background:var(--paper);border:1px solid var(--line);border-radius:22px;padding:clamp(26px,6vw,46px);box-shadow:0 24px 70px rgba(24,53,43,.12)}
        .brand{display:flex;align-items:center;gap:13px;margin-bottom:34px}.brand-mark{width:48px;height:48px;border-radius:15px;background:var(--ink);display:grid;place-items:center;color:var(--gold)}.brand-name{font-family:Georgia,serif;font-size:1.3rem;font-weight:bold;letter-spacing:.01em}.brand-sub{display:block;color:var(--muted);font:700 .67rem "Trebuchet MS",sans-serif;letter-spacing:.18em;margin-top:4px}
        .eyebrow{color:#9a7222;font-size:.72rem;font-weight:800;letter-spacing:.19em;text-transform:uppercase}h1{font:500 clamp(2rem,7vw,2.8rem)/1.05 Georgia,serif;margin:10px 0 12px;letter-spacing:-.035em}.intro{color:var(--muted);line-height:1.6;margin:0 0 28px}
        label{display:block;font-size:.78rem;font-weight:800;letter-spacing:.06em;margin-bottom:9px}input{width:100%;padding:15px 16px;border:1px solid #c9d2c5;border-radius:11px;background:#fff;color:var(--ink);font:inherit;outline:none}input:focus{border-color:#aa812e;box-shadow:0 0 0 3px rgba(211,163,61,.19)}button{width:100%;margin-top:14px;padding:14px 16px;border:0;border-radius:11px;background:var(--ink);color:white;font:700 .95rem "Trebuchet MS",sans-serif;cursor:pointer}button:hover{background:var(--moss)}.error{padding:12px 14px;border-radius:10px;background:#f9e9e3;color:var(--error);font-size:.88rem;margin:0 0 18px}.secure-note{margin:19px 0 0;color:var(--muted);font-size:.76rem;line-height:1.5}.honeycomb{position:fixed;right:-78px;bottom:-92px;width:240px;height:240px;opacity:.15;pointer-events:none}
    </style>
</head>
<body>
    <main class="login">
        <div class="brand">
            <span class="brand-mark" aria-hidden="true"><svg width="30" height="30" viewBox="0 0 32 32" fill="none"><path d="M16 4 25 9v14l-9 5-9-5V9l9-5Z" stroke="currentColor" stroke-width="2"/><path d="M11 12h10M10 16h12M12 20h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
            <span><span class="brand-name">Bee Life</span><span class="brand-sub">APICOLTURA DIGITALE</span></span>
        </div>
        <span class="eyebrow">Area apicoltore</span>
        <h1>Un occhio sulle tue arnie.</h1>
        <p class="intro">Accedi con la chiave API per consultare apiari, sensori, rilevazioni e notifiche.</p>
        <?php if ($loginError !== ''): ?><p class="error" role="alert"><?= h($loginError) ?></p><?php endif; ?>
        <form method="post" action="<?= h($_SERVER['SCRIPT_NAME'] ?? '/index.php') ?>" autocomplete="on">
            <input type="hidden" name="action" value="login">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
            <label for="api-key">CHIAVE API</label>
            <input id="api-key" name="api_key" type="password" autocomplete="current-password" required maxlength="256" placeholder="Incolla la chiave x-apikey">
            <button type="submit">Accedi al gestionale</button>
        </form>
        <p class="secure-note">La chiave viene usata dal server per le richieste di sola lettura e resta nella sessione PHP.</p>
    </main>
    <svg class="honeycomb" viewBox="0 0 240 240" fill="none" aria-hidden="true"><g stroke="#9a7222" stroke-width="2"><path d="M60 7 86 22v30L60 67 34 52V22L60 7Z"/><path d="M112 37 138 52v30l-26 15-26-15V52l26-15Z"/><path d="M164 7 190 22v30l-26 15-26-15V22l26-15Z"/><path d="M60 67 86 82v30l-26 15-26-15V82l26-15Z"/><path d="M164 67 190 82v30l-26 15-26-15V82l26-15Z"/><path d="M112 97 138 112v30l-26 15-26-15v-30l26-15Z"/><path d="M60 127 86 142v30l-26 15-26-15v-30l26-15Z"/><path d="M164 127 190 142v30l-26 15-26-15v-30l26-15Z"/><path d="M112 157 138 172v30l-26 15-26-15v-30l26-15Z"/></g></svg>
</body>
</html>
<?php
exit;
endif;

$apiariesResult = restGet('apiari', ['max' => 1000], $apiKey);
$hivesResult = restGet('arnie', ['max' => 1000], $apiKey);
$sensorsResult = restGet('sensoriarnia', ['max' => 1000], $apiKey);
$typesResult = restGet('tipirilevazione', ['max' => 1000], $apiKey);
$notificationsResult = restGet('notifiche', ['max' => 20], $apiKey);

$apiaries = $apiariesResult['ok'] ? restRows($apiariesResult['data']) : [];
$allHives = $hivesResult['ok'] ? restRows($hivesResult['data']) : [];
$allSensors = $sensorsResult['ok'] ? restRows($sensorsResult['data']) : [];
$allTypes = $typesResult['ok'] ? restRows($typesResult['data']) : [];
$notifications = $notificationsResult['ok'] ? restRows($notificationsResult['data']) : [];
$typesById = [];
foreach ($allTypes as $typeRow) {
    $typeId = (int)($typeRow['tip_id'] ?? 0);
    if ($typeId > 0) {
        $typesById[$typeId] = $typeRow;
    }
}

if (!$apiariesResult['ok'] || !$hivesResult['ok'] || !$sensorsResult['ok'] || !$typesResult['ok']) {
    $pageError = 'Alcuni dati non sono raggiungibili dal servizio REST. Verifica la chiave o riprova più tardi.';
}

$apiaryId = filter_input(INPUT_GET, 'apiario', FILTER_VALIDATE_INT);
$apiaryId = $apiaryId !== false && $apiaryId !== null ? (int)$apiaryId : null;
$selectedApiary = null;
foreach ($apiaries as $apiary) {
    if ($apiaryId !== null && (int)($apiary['api_id'] ?? 0) === $apiaryId) {
        $selectedApiary = $apiary;
        break;
    }
}
if ($selectedApiary === null && $apiaries) {
    $selectedApiary = $apiaries[0];
    $apiaryId = (int)($selectedApiary['api_id'] ?? 0);
}

$hives = array_values(array_filter($allHives, static function ($hive) use ($apiaryId) {
    return $apiaryId === null || (int)($hive['arn_api_id'] ?? 0) === $apiaryId;
}));
$hiveId = filter_input(INPUT_GET, 'arnia', FILTER_VALIDATE_INT);
$hiveId = $hiveId !== false && $hiveId !== null ? (int)$hiveId : null;
$selectedHive = null;
foreach ($hives as $hive) {
    if ($hiveId !== null && (int)($hive['arn_id'] ?? 0) === $hiveId) {
        $selectedHive = $hive;
        break;
    }
}
if ($selectedHive === null && $hives) {
    $selectedHive = $hives[0];
    $hiveId = (int)($selectedHive['arn_id'] ?? 0);
}

$sensors = $hiveId === null ? [] : array_values(array_filter($allSensors, static function ($sensor) use ($hiveId) {
    return (int)($sensor['sea_arn_id'] ?? 0) === $hiveId;
}));
$macAddress = (string)($selectedHive['arn_MacAddress'] ?? '');
$runtimeStatuses = [];
if ($macAddress !== '') {
    $statusQuery = json_encode(['sts_macAddress' => $macAddress], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $statusResult = restGet('statosensori', ['q' => $statusQuery, 'max' => 200], $apiKey);
    $statusRows = $statusResult['ok'] ? restRows($statusResult['data']) : [];
    usort($statusRows, static function ($a, $b) {
        return strcmp((string)($b['sts_timestamp'] ?? ''), (string)($a['sts_timestamp'] ?? ''));
    });
    foreach ($statusRows as $status) {
        $type = (string)($status['sts_tipoSensore'] ?? '');
        if ($type !== '' && !isset($runtimeStatuses[$type])) {
            $runtimeStatuses[$type] = $status;
        }
    }
}

$sensorViews = [];
$latestTimestamp = '';
foreach ($sensors as $sensor) {
    $sensorId = (int)($sensor['sea_id'] ?? 0);
    $query = json_encode(['ril_sea_id' => $sensorId], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $readingResult = $sensorId > 0
        ? restGet('rilevazioni', ['q' => $query, 'max' => 12], $apiKey)
        : ['ok' => false, 'data' => null];
    $readings = $readingResult['ok'] ? restRows($readingResult['data']) : [];
    usort($readings, static function ($a, $b) {
        $dateOrder = strcmp((string)($b['ril_dataOra'] ?? ''), (string)($a['ril_dataOra'] ?? ''));
        return $dateOrder !== 0 ? $dateOrder : ((int)($b['ril_id'] ?? 0) <=> (int)($a['ril_id'] ?? 0));
    });

    $typeId = (int)($sensor['sea_tip_id'] ?? 0);
    $type = $typesById[$typeId] ?? ($sensor['tipoRilevazione'] ?? []);
    $typeCode = (string)($type['tip_codice'] ?? '');
    $typeLabel = (string)($type['tip_tipologia'] ?? 'Sensore');
    $unit = (string)($type['tip_unita'] ?? '');
    $latest = $readings[0] ?? null;
    $status = $runtimeStatuses[$typeCode] ?? null;
    $value = $latest['ril_dato'] ?? null;
    $min = $sensor['sea_min'] ?? null;
    $max = $sensor['sea_max'] ?? null;
    $outsideThreshold = is_numeric($value) && ((is_numeric($min) && (float)$value < (float)$min)
        || (is_numeric($max) && (float)$value > (float)$max));
    $enabled = truthy($sensor['sea_stato'] ?? $sensor['sea_attivo'] ?? $sensor['sea_on'] ?? true);
    $date = (string)($latest['ril_dataOra'] ?? '');
    if ($date !== '' && ($latestTimestamp === '' || strcmp($date, $latestTimestamp) > 0)) {
        $latestTimestamp = $date;
    }

    $sensorViews[] = [
        'sensor' => $sensor,
        'type' => $typeCode,
        'label' => $typeLabel,
        'unit' => $unit,
        'readings' => $readings,
        'latest' => $latest,
        'status' => $status,
        'outside' => $outsideThreshold,
        'enabled' => $enabled
    ];
}

usort($notifications, static function ($a, $b) {
    $dateOrder = strcmp((string)($b['not_timestamp'] ?? ''), (string)($a['not_timestamp'] ?? ''));
    return $dateOrder !== 0 ? $dateOrder : ((int)($b['not_id'] ?? 0) <=> (int)($a['not_id'] ?? 0));
});

$view = (string)($_GET['view'] ?? 'home');
if (!in_array($view, ['home', 'apiario', 'arnia', 'notifiche'], true)) {
    $view = 'home';
}
$activeSensors = count(array_filter($allSensors, static function ($sensor) {
    return truthy($sensor['sea_stato'] ?? $sensor['sea_attivo'] ?? $sensor['sea_on'] ?? true);
}));
$selectedMapUrl = $selectedApiary !== null
    ? mapEmbedUrl($selectedApiary['api_lat'] ?? null, $selectedApiary['api_lon'] ?? null)
    : null;
$selectedMapLink = $selectedApiary !== null
    ? mapLinkUrl($selectedApiary['api_lat'] ?? null, $selectedApiary['api_lon'] ?? null)
    : null;
$csrfToken = (string)$_SESSION['csrf_token'];
?>
<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Bee Life | Gestionale Apiario</title>
    <style>
        :root{--ink:#18352b;--ink-2:#24483a;--moss:#486b55;--gold:#d3a33d;--gold-dark:#9a7222;--cream:#f3f0e6;--paper:#fffdf7;--paper-2:#f8f6ee;--line:#d9dfd2;--muted:#68776d;--red:#a14c3c;--green:#477455;--shadow:0 15px 42px rgba(26,53,42,.08)}
        *{box-sizing:border-box}body{margin:0;background:var(--cream);color:var(--ink);font-family:"Trebuchet MS","Segoe UI",sans-serif;font-size:14px}a{color:inherit;text-decoration:none}button,input,select{font:inherit}.shell{min-height:100vh;display:grid;grid-template-columns:246px minmax(0,1fr)}
        .sidebar{background:var(--ink);color:#f4f1e5;padding:24px 16px;display:flex;flex-direction:column;min-height:100vh}.brand{display:flex;gap:12px;align-items:center;padding:2px 10px 27px;border-bottom:1px solid rgba(255,255,255,.13)}.brand-mark{width:42px;height:42px;border-radius:14px;background:#27493b;color:#e4bd63;display:grid;place-items:center}.brand-name{font:700 1.15rem Georgia,serif;letter-spacing:.01em}.brand-sub{display:block;color:#aebdb0;font:700 .6rem "Trebuchet MS",sans-serif;letter-spacing:.19em;margin-top:4px}.nav-label{padding:25px 12px 9px;color:#9eafa2;font-size:.62rem;font-weight:800;letter-spacing:.18em;text-transform:uppercase}.nav{display:grid;gap:5px}.nav a{display:flex;align-items:center;gap:11px;padding:11px 12px;border-radius:10px;color:#c9d3ca;font-weight:700;font-size:.88rem;transition:background .18s,color .18s}.nav a:hover,.nav a.active{background:#2a4b3d;color:#fff}.nav a.active:before{content:"";width:4px;height:18px;border-radius:5px;background:var(--gold);margin-left:-8px;margin-right:4px}.nav-icon{width:19px;height:19px;display:grid;place-items:center;color:#e5bd5e}.side-foot{margin-top:auto;padding:16px 11px 0;border-top:1px solid rgba(255,255,255,.13);color:#aebdb0;font-size:.75rem;line-height:1.6}.side-foot strong{display:block;color:#f4f1e5;font-size:.79rem}
        .main{min-width:0;padding:26px clamp(18px,3.5vw,54px) 52px;background-image:radial-gradient(rgba(48,81,63,.045) .7px,transparent .7px);background-size:16px 16px}.topbar{display:flex;align-items:center;justify-content:space-between;gap:20px;margin-bottom:27px}.mobile-brand{display:none}.top-actions{display:flex;align-items:center;gap:11px;margin-left:auto}.top-note{font-size:.75rem;color:var(--muted);white-space:nowrap}.logout{border:1px solid var(--line);border-radius:9px;background:var(--paper);color:var(--ink);padding:9px 12px;font-size:.78rem;font-weight:800;cursor:pointer}.logout:hover{border-color:var(--gold)}.toolbar{display:flex;align-items:end;gap:9px}.field{display:grid;gap:5px}.field label{font-size:.62rem;color:var(--muted);font-weight:800;letter-spacing:.1em;text-transform:uppercase}.field select{max-width:180px;min-width:135px;padding:9px 29px 9px 10px;border:1px solid var(--line);border-radius:9px;background:var(--paper);color:var(--ink);outline:none}.field select:focus{border-color:var(--gold-dark)}.go{padding:9px 13px;border:0;border-radius:9px;background:var(--ink);color:white;font-size:.78rem;font-weight:800;cursor:pointer}
        .page-head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;margin:0 0 20px}.eyebrow{color:var(--gold-dark);font-size:.68rem;font-weight:900;letter-spacing:.2em;text-transform:uppercase}h1{font:500 clamp(2rem,4vw,3rem)/1 Georgia,serif;letter-spacing:-.045em;margin:9px 0 0}.subhead{color:var(--muted);margin:9px 0 0;line-height:1.5}.stamp{color:var(--muted);font-size:.72rem;white-space:nowrap}.stamp b{color:var(--ink)}.alert{padding:12px 15px;border:1px solid #e6c8b8;border-left:4px solid var(--red);border-radius:10px;background:#fff6f0;color:#754235;margin-bottom:17px;font-size:.86rem}
        .stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:17px}.stat{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:16px 18px;box-shadow:0 5px 18px rgba(26,53,42,.035);position:relative;overflow:hidden}.stat:after{content:"";position:absolute;right:-17px;top:-25px;width:74px;height:74px;border:1px solid rgba(211,163,61,.28);border-radius:24px;transform:rotate(30deg)}.stat-label{color:var(--muted);font-size:.65rem;font-weight:900;letter-spacing:.14em;text-transform:uppercase}.stat-value{font:500 1.8rem Georgia,serif;margin-top:9px}.stat-note{font-size:.72rem;color:var(--muted);margin-top:5px}
        .grid-main{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(290px,.9fr);gap:16px;align-items:stretch}.panel{background:var(--paper);border:1px solid var(--line);border-radius:15px;box-shadow:var(--shadow);min-width:0;overflow:hidden}.panel-head{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:17px 20px 13px}.panel-title{font:600 1.2rem Georgia,serif;margin:0}.panel-kicker{color:var(--muted);font-size:.73rem;margin-top:5px}.panel-body{padding:0 20px 20px}.map-frame{width:100%;height:316px;border:0;border-radius:11px;background:#e3e8dc;display:block}.map-fallback{height:316px;border-radius:11px;background:radial-gradient(circle at 30% 38%,rgba(211,163,61,.42),transparent 9%),linear-gradient(35deg,#e8ecdf,#d7e3d3 55%,#e7e1ce);display:grid;place-items:center;color:var(--moss);text-align:center;padding:24px}.location-link{display:inline-flex;margin-top:12px;color:var(--gold-dark);font-weight:800;font-size:.78rem}.location-copy{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-top:12px;color:var(--muted);font-size:.76rem;line-height:1.5}.location-copy strong{color:var(--ink)}
        .apiary-list,.hive-list,.notice-list{display:grid;gap:9px}.apiary-item,.hive-item{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 13px;border:1px solid var(--line);border-radius:11px;background:#fff}.apiary-item:hover,.hive-item:hover{border-color:#b1c2ae;background:#fbfaf4}.item-name{font-weight:800;font-size:.88rem}.item-sub{color:var(--muted);font-size:.73rem;margin-top:4px}.arrow{color:var(--gold-dark);font-size:1.1rem}.notice{padding:12px 0;border-bottom:1px solid #e8e9df}.notice:last-child{border-bottom:0}.notice-top{display:flex;justify-content:space-between;gap:12px;align-items:center}.notice-title{font-size:.82rem;font-weight:900}.notice-date{font-size:.67rem;color:var(--muted);white-space:nowrap}.notice-text{color:var(--muted);font-size:.76rem;line-height:1.45;margin-top:5px}.level{display:inline-flex;align-items:center;padding:4px 7px;border-radius:6px;background:#f5e2dc;color:var(--red);font-size:.6rem;font-weight:900;letter-spacing:.08em;text-transform:uppercase}
        .hive-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.hive-card{border:1px solid var(--line);border-radius:13px;padding:15px;background:#fff}.hive-card-head{display:flex;justify-content:space-between;gap:10px;align-items:center}.hive-card h3{font:600 1.1rem Georgia,serif;margin:0}.hive-meta{font-size:.72rem;color:var(--muted);margin:7px 0 12px}.mini-values{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px}.mini-value{padding:9px;background:var(--paper-2);border-radius:9px}.mini-value small{display:block;color:var(--muted);font-size:.63rem}.mini-value b{display:block;margin-top:4px;font-size:.92rem}.pill{display:inline-flex;align-items:center;gap:6px;padding:6px 9px;border-radius:99px;font-size:.68rem;font-weight:900;background:#e8efe6;color:#3e704b}.pill:before{content:"";width:6px;height:6px;background:currentColor;border-radius:50%}.pill.off{background:#f5e2dc;color:var(--red)}.pill.warn{background:#f6edd7;color:#8a6921}
        .sensors-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:13px}.sensor-card{padding:17px;border-radius:14px;background:var(--paper);border:1px solid var(--line);box-shadow:0 6px 20px rgba(26,53,42,.04);min-width:0}.sensor-top{display:flex;align-items:flex-start;justify-content:space-between;gap:10px}.sensor-label{font:600 1.05rem Georgia,serif;margin:0}.sensor-code{color:var(--muted);font-size:.68rem;margin-top:5px}.reading{display:flex;align-items:baseline;gap:7px;margin:17px 0 2px}.reading-value{font:500 clamp(2rem,4vw,2.75rem)/1 Georgia,serif;letter-spacing:-.055em}.reading-unit{color:var(--muted);font-size:.85rem}.reading-time{color:var(--muted);font-size:.69rem}.range-line{display:flex;justify-content:space-between;color:var(--muted);font-size:.68rem;margin:11px 0 8px}.range-track{height:5px;border-radius:9px;background:#e7e9df;overflow:hidden;position:relative}.range-progress{height:100%;background:var(--gold);border-radius:inherit}.sensor-message{min-height:32px;margin:10px 0 5px;color:var(--muted);font-size:.73rem;line-height:1.4}.sensor-message.issue{color:var(--red)}.sparkline{display:block;width:100%;height:98px;margin:4px 0 5px;overflow:visible}.chart-grid{stroke:#e8e9df;stroke-width:1;stroke-dasharray:4 5}.chart-area{fill:rgba(211,163,61,.13)}.chart-line{fill:none;stroke:#b88825;stroke-width:3;stroke-linecap:round;stroke-linejoin:round}.chart-empty{height:98px;display:grid;place-items:center;color:var(--muted);font-size:.72rem}.details{border-top:1px solid #e8e9df;margin-top:9px;padding-top:8px}.details summary{cursor:pointer;color:var(--moss);font-size:.72rem;font-weight:900}.readings-table{width:100%;border-collapse:collapse;margin-top:9px;font-size:.7rem}.readings-table th,.readings-table td{padding:7px 5px;text-align:left;border-bottom:1px solid #ebece4}.readings-table th{color:var(--muted);font-size:.6rem;letter-spacing:.08em;text-transform:uppercase}.empty{padding:17px 13px;border:1px dashed #cbd4c8;border-radius:11px;color:var(--muted);font-size:.8rem;text-align:center;line-height:1.5}.section-space{margin-top:16px}.section-head{display:flex;justify-content:space-between;align-items:end;gap:12px;margin:26px 0 13px}.section-head h2{font:500 1.55rem Georgia,serif;margin:0}.section-head p{color:var(--muted);font-size:.75rem;margin:5px 0 0}.coordinate{font:700 .69rem ui-monospace,Consolas,monospace;color:var(--moss)}.footer{color:var(--muted);font-size:.68rem;margin-top:25px;text-align:center}
        @media(max-width:1120px){.shell{grid-template-columns:205px minmax(0,1fr)}.grid-main{grid-template-columns:1fr}.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.sidebar{padding-inline:11px}}
        @media(max-width:760px){.shell{display:block}.sidebar{min-height:0;padding:12px 14px 10px;position:sticky;top:0;z-index:10}.brand{display:none}.nav-label,.side-foot{display:none}.nav{display:flex;overflow-x:auto;gap:4px}.nav a{white-space:nowrap;padding:9px 11px;font-size:.76rem}.nav a.active:before{display:none}.mobile-brand{display:flex;align-items:center;gap:9px;margin:0 0 10px 4px}.mobile-brand .brand-mark{width:32px;height:32px;border-radius:10px}.mobile-brand .brand-name{font-size:1rem}.mobile-brand .brand-sub{font-size:.53rem}.main{padding:18px 14px 35px}.topbar{align-items:flex-start;margin-bottom:21px;flex-wrap:wrap}.top-actions{gap:7px}.top-note{display:none}.toolbar{width:100%;order:3;overflow-x:auto}.field select{max-width:none;min-width:130px}.page-head{align-items:flex-start;flex-direction:column}.stamp{white-space:normal}.grid-main{gap:12px}.panel-body{padding-inline:14px}.panel-head{padding-inline:14px}.map-frame,.map-fallback{height:240px}.hive-grid,.sensors-grid{grid-template-columns:1fr}.stats{gap:8px}.stat{padding:13px}.stat-value{font-size:1.55rem}.sensor-card{padding:15px}.sensor-top{align-items:center}}
        @media(max-width:390px){.stats{grid-template-columns:1fr 1fr}.stat-label{font-size:.57rem}.stat-value{font-size:1.4rem}.logout{padding:8px 9px}.field select{min-width:112px}}
    </style>
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <div class="brand">
            <span class="brand-mark" aria-hidden="true"><svg width="27" height="27" viewBox="0 0 32 32" fill="none"><path d="M16 4 25 9v14l-9 5-9-5V9l9-5Z" stroke="currentColor" stroke-width="2"/><path d="M11 12h10M10 16h12M12 20h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
            <span><span class="brand-name">Bee Life</span><span class="brand-sub">APICOLTURA DIGITALE</span></span>
        </div>
        <div class="nav-label">Osservatorio</div>
        <nav class="nav" aria-label="Navigazione principale">
            <a class="<?= $view === 'home' ? 'active' : '' ?>" href="<?= h(appUrl(routeParams('home', $apiaryId, $hiveId))) ?>"><span class="nav-icon">⌂</span>Panoramica</a>
            <a class="<?= $view === 'apiario' ? 'active' : '' ?>" href="<?= h(appUrl(routeParams('apiario', $apiaryId, $hiveId))) ?>"><span class="nav-icon">◈</span>Apiario</a>
            <a class="<?= $view === 'arnia' ? 'active' : '' ?>" href="<?= h(appUrl(routeParams('arnia', $apiaryId, $hiveId))) ?>"><span class="nav-icon">⬡</span>Arnia e sensori</a>
            <a class="<?= $view === 'notifiche' ? 'active' : '' ?>" href="<?= h(appUrl(routeParams('notifiche', $apiaryId, $hiveId))) ?>"><span class="nav-icon">◉</span>Notifiche</a>
        </nav>
        <div class="side-foot"><strong><?= h($selectedApiary['api_nome'] ?? 'Nessun apiario') ?></strong><?= h($selectedApiary['api_luogo'] ?? 'Collegamento REST attivo') ?><br>Consultazione in sola lettura</div>
    </aside>

    <main class="main">
        <div class="mobile-brand">
            <span class="brand-mark" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 32 32" fill="none"><path d="M16 4 25 9v14l-9 5-9-5V9l9-5Z" stroke="currentColor" stroke-width="2"/><path d="M11 12h10M10 16h12M12 20h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
            <span><span class="brand-name">Bee Life</span><span class="brand-sub">APICOLTURA DIGITALE</span></span>
        </div>

        <header class="topbar">
            <form class="toolbar" method="get" action="<?= h($_SERVER['SCRIPT_NAME'] ?? '/index.php') ?>">
                <input type="hidden" name="view" value="<?= h($view) ?>">
                <label class="field"><span>Apiario</span><select name="apiario">
                    <?php foreach ($apiaries as $apiary): ?>
                        <option value="<?= (int)($apiary['api_id'] ?? 0) ?>" <?= (int)($apiary['api_id'] ?? 0) === $apiaryId ? 'selected' : '' ?>><?= h($apiary['api_nome'] ?? ('Apiario ' . ($apiary['api_id'] ?? ''))) ?></option>
                    <?php endforeach; ?>
                    <?php if (!$apiaries): ?><option value="">Nessun apiario</option><?php endif; ?>
                </select></label>
                <label class="field"><span>Arnia</span><select name="arnia">
                    <?php foreach ($hives as $hive): ?>
                        <option value="<?= (int)($hive['arn_id'] ?? 0) ?>" <?= (int)($hive['arn_id'] ?? 0) === $hiveId ? 'selected' : '' ?>><?= h($hive['arn_nome'] ?? ('Arnia ' . ($hive['arn_id'] ?? ''))) ?></option>
                    <?php endforeach; ?>
                    <?php if (!$hives): ?><option value="">Nessuna arnia</option><?php endif; ?>
                </select></label>
                <button class="go" type="submit">Apri</button>
            </form>
            <div class="top-actions"><span class="top-note"><b>REST</b> · <?= h(date('d/m/Y H:i')) ?></span>
                <form method="post" action="<?= h($_SERVER['SCRIPT_NAME'] ?? '/index.php') ?>">
                    <input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                    <button class="logout" type="submit">Esci</button>
                </form>
            </div>
        </header>

        <?php if ($pageError !== ''): ?><div class="alert" role="alert"><?= h($pageError) ?></div><?php endif; ?>

        <?php if ($view === 'home'): ?>
            <div class="page-head">
                <div><span class="eyebrow">La tua stagione, in tempo reale</span><h1>Panoramica apiari</h1><p class="subhead">Stato delle arnie, ultimi dati ricevuti e notifiche del sistema.</p></div>
                <div class="stamp">Ultimo aggiornamento pagina<br><b><?= h(date('d/m/Y H:i:s')) ?></b></div>
            </div>
            <section class="stats" aria-label="Riepilogo">
                <article class="stat"><div class="stat-label">Apiari</div><div class="stat-value"><?= count($apiaries) ?></div><div class="stat-note">Registrati nel sistema</div></article>
                <article class="stat"><div class="stat-label">Arnie</div><div class="stat-value"><?= count($allHives) ?></div><div class="stat-note">Distribuite nei tuoi apiari</div></article>
                <article class="stat"><div class="stat-label">Sensori attivi</div><div class="stat-value"><?= $activeSensors ?></div><div class="stat-note">Configurati sulle arnie</div></article>
                <article class="stat"><div class="stat-label">Ultima rilevazione</div><div class="stat-value" style="font-size:1.2rem"><?= $latestTimestamp !== '' ? h(formatDate($latestTimestamp)) : '—' ?></div><div class="stat-note">Arnia selezionata</div></article>
            </section>
            <section class="grid-main">
                <article class="panel">
                    <div class="panel-head"><div><h2 class="panel-title">Territorio</h2><div class="panel-kicker"><?= h($selectedApiary['api_nome'] ?? 'Seleziona un apiario') ?> · <?= h($selectedApiary['api_luogo'] ?? '') ?></div></div><span class="pill">Apiario</span></div>
                    <div class="panel-body">
                        <?php if ($selectedMapUrl !== null): ?><iframe class="map-frame" title="Mappa dell'apiario" loading="lazy" referrerpolicy="no-referrer" src="<?= h($selectedMapUrl) ?>"></iframe>
                        <?php else: ?><div class="map-fallback">Coordinate dell'apiario non disponibili</div><?php endif; ?>
                        <div class="location-copy"><span><strong><?= h($selectedApiary['api_luogo'] ?? 'Luogo non indicato') ?></strong><br>Posizione registrata per l'apiario selezionato</span><?php if ($selectedApiary && is_numeric($selectedApiary['api_lat'] ?? null) && is_numeric($selectedApiary['api_lon'] ?? null)): ?><span class="coordinate"><?= h($selectedApiary['api_lat']) ?>, <?= h($selectedApiary['api_lon']) ?></span><?php endif; ?></div>
                        <?php if ($selectedMapLink !== null): ?><a class="location-link" href="<?= h($selectedMapLink) ?>" target="_blank" rel="noopener noreferrer">Apri la mappa completa ↗</a><?php endif; ?>
                    </div>
                </article>
                <article class="panel">
                    <div class="panel-head"><div><h2 class="panel-title">Apiari</h2><div class="panel-kicker">Seleziona un apiario per esplorare le arnie</div></div><span class="nav-icon">◈</span></div>
                    <div class="panel-body apiary-list">
                        <?php if (!$apiaries): ?><div class="empty">Nessun apiario restituito dal servizio REST.</div><?php endif; ?>
                        <?php foreach ($apiaries as $apiary): $id = (int)($apiary['api_id'] ?? 0); $apiaryHives = array_filter($allHives, static function ($hive) use ($id) { return (int)($hive['arn_api_id'] ?? 0) === $id; }); ?>
                            <a class="apiary-item" href="<?= h(appUrl(routeParams('apiario', $id, null))) ?>"><span><span class="item-name"><?= h($apiary['api_nome'] ?? ('Apiario ' . $id)) ?></span><span class="item-sub"><?= h($apiary['api_luogo'] ?? 'Luogo non indicato') ?> · <?= count($apiaryHives) ?> arnie</span></span><span class="arrow">→</span></a>
                        <?php endforeach; ?>
                    </div>
                </article>
            </section>
            <section class="grid-main section-space">
                <article class="panel">
                    <div class="panel-head"><div><h2 class="panel-title">Arnie dell'apiario</h2><div class="panel-kicker">Apri una scheda per consultare sensori e storico</div></div><a class="location-link" href="<?= h(appUrl(routeParams('apiario', $apiaryId, $hiveId))) ?>">Dettaglio apiario →</a></div>
                    <div class="panel-body hive-grid">
                        <?php if (!$hives): ?><div class="empty">Nessuna arnia associata all'apiario selezionato.</div><?php endif; ?>
                        <?php foreach ($hives as $hive): $id = (int)($hive['arn_id'] ?? 0); $hiveSensors = array_values(array_filter($allSensors, static function ($sensor) use ($id) { return (int)($sensor['sea_arn_id'] ?? 0) === $id; })); ?>
                            <a class="hive-card" href="<?= h(appUrl(routeParams('arnia', $apiaryId, $id))) ?>"><div class="hive-card-head"><h3><?= h($hive['arn_nome'] ?? ('Arnia ' . $id)) ?></h3><span class="pill <?= truthy($hive['arn_attiva'] ?? true) ? '' : 'off' ?>"><?= truthy($hive['arn_attiva'] ?? true) ? 'Attiva' : 'Inattiva' ?></span></div><div class="hive-meta">ID <?= $id ?> · MAC <?= h($hive['arn_MacAddress'] ?? 'non associato') ?></div><div class="mini-values"><div class="mini-value"><small>Sensori configurati</small><b><?= count($hiveSensors) ?></b></div><div class="mini-value"><small>Installazione</small><b><?= h($hive['arn_dataInst'] ?? '—') ?></b></div></div></a>
                        <?php endforeach; ?>
                    </div>
                </article>
                <article class="panel">
                    <div class="panel-head"><div><h2 class="panel-title">Notifiche recenti</h2><div class="panel-kicker">Ultimi eventi registrati dal sistema</div></div><a class="location-link" href="<?= h(appUrl(routeParams('notifiche', $apiaryId, $hiveId))) ?>">Tutte →</a></div>
                    <div class="panel-body notice-list">
                        <?php if (!$notifications): ?><div class="empty">Nessuna notifica disponibile.</div><?php endif; ?>
                        <?php foreach (array_slice($notifications, 0, 5) as $notification): ?>
                            <div class="notice"><div class="notice-top"><span class="notice-title"><?= h($notification['not_titolo'] ?? 'Notifica') ?></span><span class="notice-date"><?= h(formatDate($notification['not_timestamp'] ?? null)) ?></span></div><div class="notice-text"><?= h($notification['not_dex'] ?? '') ?></div></div>
                        <?php endforeach; ?>
                    </div>
                </article>
            </section>

        <?php elseif ($view === 'apiario'): ?>
            <div class="page-head"><div><span class="eyebrow">Dettaglio territorio</span><h1><?= h($selectedApiary['api_nome'] ?? 'Apiario') ?></h1><p class="subhead"><?= h($selectedApiary['api_luogo'] ?? 'Luogo non indicato') ?> · <?= count($hives) ?> arnie registrate</p></div><div class="stamp">Consultazione in sola lettura</div></div>
            <section class="grid-main">
                <article class="panel"><div class="panel-head"><div><h2 class="panel-title">Posizione</h2><div class="panel-kicker"><?= h($selectedApiary['api_luogo'] ?? 'Coordinate non indicate') ?></div></div></div><div class="panel-body"><?php if ($selectedMapUrl !== null): ?><iframe class="map-frame" title="Mappa dell'apiario" loading="lazy" referrerpolicy="no-referrer" src="<?= h($selectedMapUrl) ?>"></iframe><?php else: ?><div class="map-fallback">Coordinate dell'apiario non disponibili</div><?php endif; ?><div class="location-copy"><span><strong>Coordinate</strong><br><?= $selectedApiary ? h($selectedApiary['api_lat'] ?? '—') . ', ' . h($selectedApiary['api_lon'] ?? '—') : '—' ?></span><?php if ($selectedMapLink !== null): ?><a class="location-link" href="<?= h($selectedMapLink) ?>" target="_blank" rel="noopener noreferrer">Apri OpenStreetMap ↗</a><?php endif; ?></div></div></article>
                <article class="panel"><div class="panel-head"><div><h2 class="panel-title">Arnie presenti</h2><div class="panel-kicker">Scegli un'arnia per vedere le misurazioni</div></div></div><div class="panel-body hive-grid" style="grid-template-columns:1fr">
                    <?php if (!$hives): ?><div class="empty">Nessuna arnia associata a questo apiario.</div><?php endif; ?>
                    <?php foreach ($hives as $hive): $id = (int)($hive['arn_id'] ?? 0); $hiveSensors = array_values(array_filter($allSensors, static function ($sensor) use ($id) { return (int)($sensor['sea_arn_id'] ?? 0) === $id; })); ?>
                        <a class="hive-item" href="<?= h(appUrl(routeParams('arnia', $apiaryId, $id))) ?>"><span><span class="item-name"><?= h($hive['arn_nome'] ?? ('Arnia ' . $id)) ?></span><span class="item-sub">MAC <?= h($hive['arn_MacAddress'] ?? 'non associato') ?> · <?= count($hiveSensors) ?> sensori</span></span><span class="pill <?= truthy($hive['arn_attiva'] ?? true) ? '' : 'off' ?>"><?= truthy($hive['arn_attiva'] ?? true) ? 'Attiva' : 'Inattiva' ?></span></a>
                    <?php endforeach; ?>
                </div></article>
            </section>
            <div class="section-head"><div><h2>Stato delle arnie</h2><p>Seleziona una scheda per consultare i dettagli dei sensori.</p></div></div>
            <section class="hive-grid">
                <?php foreach ($hives as $hive): $id = (int)($hive['arn_id'] ?? 0); $hiveSensors = array_values(array_filter($allSensors, static function ($sensor) use ($id) { return (int)($sensor['sea_arn_id'] ?? 0) === $id; })); ?>
                    <a class="hive-card" href="<?= h(appUrl(routeParams('arnia', $apiaryId, $id))) ?>"><div class="hive-card-head"><h3><?= h($hive['arn_nome'] ?? ('Arnia ' . $id)) ?></h3><span class="pill <?= truthy($hive['arn_attiva'] ?? true) ? '' : 'off' ?>"><?= truthy($hive['arn_attiva'] ?? true) ? 'Attiva' : 'Inattiva' ?></span></div><div class="hive-meta">Installata il <?= h($hive['arn_dataInst'] ?? '—') ?></div><div class="mini-values"><div class="mini-value"><small>MAC device</small><b><?= h($hive['arn_MacAddress'] ?? '—') ?></b></div><div class="mini-value"><small>Sensori</small><b><?= count($hiveSensors) ?></b></div></div></a>
                <?php endforeach; ?>
            </section>

        <?php elseif ($view === 'arnia'): ?>
            <div class="page-head"><div><span class="eyebrow">Monitoraggio dispositivo</span><h1><?= h($selectedHive['arn_nome'] ?? 'Arnia') ?></h1><p class="subhead"><?= h($selectedApiary['api_nome'] ?? '') ?> · MAC <?= h($macAddress !== '' ? $macAddress : 'non associato') ?></p></div><div class="stamp">Ultimo dato<br><b><?= $latestTimestamp !== '' ? h(formatDate($latestTimestamp)) : 'Nessuna rilevazione' ?></b></div></div>
            <section class="stats" aria-label="Riepilogo arnia"><article class="stat"><div class="stat-label">Sensori configurati</div><div class="stat-value"><?= count($sensors) ?></div><div class="stat-note">Associati a questa arnia</div></article><article class="stat"><div class="stat-label">Sensori abilitati</div><div class="stat-value"><?= count(array_filter($sensorViews, static function ($sensorView) { return $sensorView['enabled']; })) ?></div><div class="stat-note">Stato dalla configurazione</div></article><article class="stat"><div class="stat-label">Letture mostrate</div><div class="stat-value"><?= array_sum(array_map(static function ($sensorView) { return count($sensorView['readings']); }, $sensorViews)) ?></div><div class="stat-note">Fino a 12 per sensore</div></article><article class="stat"><div class="stat-label">Installazione</div><div class="stat-value" style="font-size:1.25rem"><?= h($selectedHive['arn_dataInst'] ?? '—') ?></div><div class="stat-note">Data registrata</div></article></section>
            <div class="section-head"><div><h2>Misurazioni e stato sensori</h2><p>Il valore in evidenza è l'ultima lettura registrata per ciascun sensore.</p></div><span class="stamp">Soglie e intervalli da configurazione</span></div>
            <section class="sensors-grid">
                <?php if (!$sensorViews): ?><div class="empty">Nessun sensore associato a questa arnia.</div><?php endif; ?>
                <?php foreach ($sensorViews as $sensorView): $sensor = $sensorView['sensor']; $latest = $sensorView['latest']; $status = $sensorView['status']; $value = $latest['ril_dato'] ?? null; $min = $sensor['sea_min'] ?? null; $max = $sensor['sea_max'] ?? null; $progress = 0; if (is_numeric($value) && is_numeric($min) && is_numeric($max) && (float)$max > (float)$min) { $progress = max(0, min(100, ((float)$value - (float)$min) * 100 / ((float)$max - (float)$min))); } ?>
                    <article class="sensor-card">
                        <div class="sensor-top"><div><h3 class="sensor-label"><?= h($sensorView['label']) ?></h3><div class="sensor-code"><?= h($sensorView['type'] !== '' ? $sensorView['type'] : ('Sensore ' . ($sensor['sea_id'] ?? ''))) ?> · ID <?= (int)($sensor['sea_id'] ?? 0) ?></div></div><span class="pill <?= !$sensorView['enabled'] ? 'off' : ($sensorView['outside'] ? 'warn' : '') ?>"><?= !$sensorView['enabled'] ? 'Disabilitato' : ($sensorView['outside'] ? 'Fuori soglia' : 'Attivo') ?></span></div>
                        <div class="reading"><span class="reading-value"><?= h(formatNumber($value)) ?></span><span class="reading-unit"><?= h($sensorView['unit']) ?></span></div>
                        <div class="reading-time">Rilevato il <?= h(formatDate($latest['ril_dataOra'] ?? null)) ?></div>
                        <div class="range-line"><span>Min <?= h(formatNumber($min)) ?> <?= h($sensorView['unit']) ?></span><span>Max <?= h(formatNumber($max)) ?> <?= h($sensorView['unit']) ?></span></div><div class="range-track"><div class="range-progress" style="width:<?= h((string)$progress) ?>%"></div></div>
                        <?php if ($status && !empty($status['sts_causaDettaglio'])): ?><p class="sensor-message <?= ((int)($status['sts_codiceStato'] ?? 9000) >= 1000 && (int)($status['sts_codiceStato'] ?? 9000) < 9000) ? 'issue' : '' ?>"><strong><?= h($status['sts_evento'] ?? 'Stato') ?>:</strong> <?= h($status['sts_causaDettaglio']) ?> · <?= h(formatDate($status['sts_timestamp'] ?? null)) ?></p>
                        <?php elseif (!$latest): ?><p class="sensor-message issue">Nessuna lettura disponibile per questo sensore.</p>
                        <?php else: ?><p class="sensor-message">Ultimo stato: <?= h($status['sts_evento'] ?? 'lettura presente') ?><?= $status ? ' · ' . h(formatDate($status['sts_timestamp'] ?? null)) : '' ?></p><?php endif; ?>
                        <?= sparklineSvg($sensorView['readings']) ?>
                        <details class="details"><summary>Ultime <?= count($sensorView['readings']) ?> letture</summary>
                            <?php if ($sensorView['readings']): ?><table class="readings-table"><thead><tr><th>Data e ora</th><th>Valore</th></tr></thead><tbody><?php foreach ($sensorView['readings'] as $reading): ?><tr><td><?= h(formatDate($reading['ril_dataOra'] ?? null)) ?></td><td><?= h(formatNumber($reading['ril_dato'] ?? null)) ?> <?= h($sensorView['unit']) ?></td></tr><?php endforeach; ?></tbody></table><?php else: ?><p class="sensor-message">Nessuna lettura storica.</p><?php endif; ?>
                        </details>
                    </article>
                <?php endforeach; ?>
            </section>

        <?php else: ?>
            <div class="page-head"><div><span class="eyebrow">Registro eventi</span><h1>Notifiche</h1><p class="subhead">Ultimi eventi disponibili sul server REST.</p></div><div class="stamp"><?= count($notifications) ?> elementi caricati</div></div>
            <article class="panel"><div class="panel-head"><div><h2 class="panel-title">Attività recente</h2><div class="panel-kicker">Elenco in sola lettura</div></div></div><div class="panel-body notice-list">
                <?php if (!$notifications): ?><div class="empty">Nessuna notifica disponibile.</div><?php endif; ?>
                <?php foreach ($notifications as $notification): ?><div class="notice"><div class="notice-top"><span class="notice-title"><?= h($notification['not_titolo'] ?? 'Notifica') ?></span><span class="notice-date"><?= h(formatDate($notification['not_timestamp'] ?? null)) ?></span></div><div class="notice-text"><?= h($notification['not_dex'] ?? '') ?></div><div class="notice-text">Sensore: <?= h($notification['not_tipoSensore'] ?? 'non specificato') ?> · Livello: <?= h($notification['not_livelloStr'] ?? $notification['not_livello'] ?? '—') ?></div></div><?php endforeach; ?>
            </div></article>
            <div class="section-head"><div><h2>Diagnostica dispositivo</h2><p>Ultimo motivo registrato per i sensori dell'arnia selezionata.</p></div></div>
            <section class="panel"><div class="panel-body notice-list" style="padding-top:12px">
                <?php if (!$runtimeStatuses): ?><div class="empty">Nessun evento diagnostico disponibile per questo device.</div><?php endif; ?>
                <?php foreach ($runtimeStatuses as $type => $status): ?><div class="notice"><div class="notice-top"><span class="notice-title"><?= h($type) ?> · <?= h($status['sts_evento'] ?? 'Stato') ?></span><span class="notice-date"><?= h(formatDate($status['sts_timestamp'] ?? null)) ?></span></div><div class="notice-text"><?= h($status['sts_causaDettaglio'] ?? $status['sts_causaCodice'] ?? 'Nessuna causa segnalata') ?> · codice <?= h($status['sts_codiceStato'] ?? '—') ?></div></div><?php endforeach; ?>
            </div></section>
        <?php endif; ?>

        <footer class="footer">Bee Life · Dati consultati dal servizio REST · <?= h(date('Y')) ?></footer>
    </main>
</div>
</body>
</html>
