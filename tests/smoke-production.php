#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$base = rtrim((string)($argv[1] ?? getenv('SMOKE_URL') ?: ''), '/');
if ($base === '') {
    fwrite(STDERR, "Uso: php tests/smoke-production.php https://seu-dominio\n");
    exit(2);
}

$checks = 0;
$failures = 0;
$warnings = 0;

function request(string $url, string $method = 'GET', array $headers = []): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Expect:'], $headers),
    ]);
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    return ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $error];
}

function check(string $label, bool $passed, string $detail = ''): void {
    global $checks, $failures;
    $checks++;
    if (!$passed) $failures++;
    printf("%s %s%s\n", $passed ? 'PASS' : 'FAIL', $label, $detail !== '' ? ' — '.$detail : '');
}

function warn(string $label, string $detail = ''): void {
    global $warnings;
    $warnings++;
    printf("WARN %s%s\n", $label, $detail !== '' ? ' — '.$detail : '');
}

/** Repete uma requisição pública depois de um 5xx: hospedagem hibernada responde 503 na primeira chamada. */
function requestRetry(string $url, string $method = 'GET', array $headers = []): array {
    $response = request($url, $method, $headers);
    if ($response['error'] !== '' || in_array($response['status'], [502, 503, 504], true)) {
        sleep(4);
        $retry = request($url, $method, $headers);
        if ($retry['status'] < 500) return $retry;
    }
    return $response;
}

function jsonBody(array $response): ?array {
    $data = json_decode($response['body'], true);
    return is_array($data) ? $data : null;
}

echo "Fumaça em $base\n\n";

$badToken = ['Authorization: Bearer token-invalido-de-fumaca'];

// 1. Página pública.
$page = request($base.'/');
check('Página inicial responde 200', $page['status'] === 200 && $page['error'] === '', 'HTTP '.$page['status'].($page['error'] !== '' ? ' '.$page['error'] : ''));
check('Página inicial tem o nome do produto', str_contains($page['body'], 'Reservas RP'));

// 2. Configuração pública do Firebase.
$config = request($base.'/config.php');
$configBody = jsonBody($config);
$firebaseConfigured = is_array($configBody) && ($configBody['firebase']['apiKey'] ?? '') !== '';
check('config.php responde 200', $config['status'] === 200, 'HTTP '.$config['status']);
check('Firebase público preenchido', $firebaseConfigured, $firebaseConfigured ? '' : 'apiKey ausente');

// 3. Saúde do serviço (banco e integrações).
$health = requestRetry($base.'/api.php?action=health');
$healthBody = jsonBody($health);
check('Endpoint de saúde responde 200', $health['status'] === 200, 'HTTP '.$health['status'].($health['status'] === 404 ? ' (versão sem /health publicada)' : ''));
if (is_array($healthBody) && isset($healthBody['checks'])) {
    foreach ($healthBody['checks'] as $name => $value) {
        check('Saúde: '.$name, $value === true, $value === true ? '' : 'não configurado');
    }
    if (array_key_exists('published_spaces', $healthBody)) {
        check('Saúde: banco consultado', $healthBody['published_spaces'] !== null, 'sem resposta do MySQL');
    }
}

// 4. Catálogo público.
$spaces = requestRetry($base.'/api.php?action=spaces');
$decoded = jsonBody($spaces);
$spaceList = is_array($decoded) && array_is_list($decoded) ? $decoded : null;
check('Catálogo responde 200', $spaces['status'] === 200, 'HTTP '.$spaces['status'].($spaceList === null ? ' '.substr($spaces['body'], 0, 80) : ''));
check('Catálogo devolve lista JSON', $spaceList !== null, $spaceList === null ? substr($spaces['body'], 0, 80) : '');
if (is_array($spaceList) && count($spaceList) === 0) {
    warn('Catálogo vazio', 'nenhum anúncio real publicado (is_demo=0); o cliente não vê espaços para reservar');
} elseif (is_array($spaceList)) {
    echo 'INFO catálogo com '.count($spaceList)." anúncio(s)\n";
}

// 5. Rotas autenticadas existem e o header Bearer chega ao PHP.
foreach ([
    'reservations' => 'GET',
    'host-reservations' => 'GET',
] as $action => $method) {
    $response = request($base.'/api.php?action='.$action, $method, $badToken);
    check('Rota '.$action.' exige sessão válida', $response['status'] === 401 && str_contains($response['body'], 'Sessão inválida'), 'HTTP '.$response['status'].' '.substr($response['body'], 0, 80));
}
$cancel = request($base.'/api.php?action=cancel-reservation', 'POST', $badToken);
check('cancel-reservation publicada', $cancel['status'] === 401 && str_contains($cancel['body'], 'Sessão inválida'), 'HTTP '.$cancel['status'].' '.substr($cancel['body'], 0, 80));

// 6. Sem header, a API não inventa sessão.
$anonymous = request($base.'/api.php?action=reservations');
check('Sem token a API responde 401', $anonymous['status'] === 401, 'HTTP '.$anonymous['status']);

// 7. Webhook recusa notificação sem assinatura.
$webhook = request($base.'/api.php?action=webhook', 'POST');
check('Webhook recusa assinatura ausente', in_array($webhook['status'], [401, 405], true), 'HTTP '.$webhook['status']);

printf("\n%d verificações, %d falha(s), %d aviso(s).\n", $checks, $failures, $warnings);
exit($failures === 0 ? 0 : 1);
