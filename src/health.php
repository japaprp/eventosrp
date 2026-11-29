<?php
declare(strict_types=1);

/**
 * Diagnóstico somente de leitura para monitoramento e para o gate de entrega.
 * Devolve apenas booleanos e contagens: nenhum valor de configuração, caminho
 * ou credencial sai por aqui. `published_spaces` existe porque um catálogo
 * vazio (todos os anúncios ainda demonstrativos) é a diferença entre "site no
 * ar" e "site pronto para o cliente".
 */
function serviceHealth(): array {
    $checks = ['database' => false];
    $published = null;
    try {
        $pdo = database();
        $pdo->query('SELECT 1')->fetchColumn();
        $checks['database'] = true;
        $published = (int)$pdo->query('SELECT COUNT(*) FROM spaces WHERE active=1 AND is_demo=0')->fetchColumn();
    } catch (Throwable $error) {
        $published = null;
    }
    $checks['payments'] = env('MP_ACCESS_TOKEN') !== '' && env('MP_WEBHOOK_SECRET') !== '';
    $url = rtrim(env('APP_URL'), '/');
    $checks['public_url'] = filter_var($url, FILTER_VALIDATE_URL) !== false
        && parse_url($url, PHP_URL_SCHEME) === 'https'
        && parse_url($url, PHP_URL_USER) === null;
    $checks['firebase'] = env('FIREBASE_API_KEY') !== '' && env('FIREBASE_CREDENTIALS') !== '';
    return [
        'ok' => !in_array(false, $checks, true),
        'checks' => $checks,
        'published_spaces' => $published,
        'checked_at' => gmdate('c'),
    ];
}
