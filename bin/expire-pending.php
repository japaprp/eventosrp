#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', ['max-age-days:', 'dry-run', 'help']);

if (isset($options['help'])) {
    fwrite(STDOUT, <<<TXT
    Encerra reservas pendentes cujo checkout não pode mais ser pago.

      php bin/expire-pending.php [--max-age-days=N] [--dry-run]

    Sem --max-age-days, encerra apenas reservas cujo período já terminou.
    Com --max-age-days=N, inclui também checkouts criados há mais de N dias.
    Em qualquer modo, a preferência é encerrada no Mercado Pago e a reserva só
    é liberada quando não existe pagamento aprovado, autorizado, em processo ou
    pendente. Falha do provedor mantém o período bloqueado.

    Reservas presas em `creating` aparecem em `stale_creating` para conferência
    manual; elas nunca são encerradas automaticamente.

    --dry-run lista o que seria encerrado sem chamar o provedor nem gravar.
    Saída em JSON; código de saída 0 quando a rotina executou, 2 para uso ou
    configuração incorreta e 1 para falha inesperada.

    TXT);
    exit(0);
}

$maxAgeDays = null;
if (array_key_exists('max-age-days', $options)) {
    $raw = (string)$options['max-age-days'];
    if (!ctype_digit($raw) || (int)$raw < 1) {
        fwrite(STDERR, "Valor inválido para --max-age-days: use um inteiro de dias maior que zero.\n");
        exit(2);
    }
    $maxAgeDays = (int)$raw;
}
$dryRun = array_key_exists('dry-run', $options);

require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/expiry.php';
date_default_timezone_set('America/Sao_Paulo');

if (env('MP_ACCESS_TOKEN') === '') {
    fwrite(STDERR, "MP_ACCESS_TOKEN não configurado; nada foi alterado.\n");
    exit(2);
}

try {
    $summary = expirePendingReservations(
        database(),
        static fn(string $preferenceId) => expireCheckoutPreference(
            $preferenceId,
            static fn(string $path, array $payload, string $method) => mp($path, $payload, $method)
        ),
        static fn(string $reservationId) => mp('/v1/payments/search?external_reference='.rawurlencode($reservationId).'&sort=date_created&criteria=desc')['results'] ?? [],
        new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')),
        $maxAgeDays,
        $dryRun
    );
} catch (Throwable $error) {
    fwrite(STDERR, 'Falha ao executar a rotina: '.get_class($error)."\n");
    exit(1);
}

fwrite(STDOUT, json_encode($summary, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n");
exit(0);
