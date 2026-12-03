<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/expiry.php';
$count = 0;
function check(bool $value, string $label): void { global $count; if (!$value) throw new RuntimeException($label); $count++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE spaces(id INTEGER PRIMARY KEY,owner_id INTEGER)');
$pdo->exec('CREATE TABLE reservations(id TEXT PRIMARY KEY,user_id INTEGER,space_id INTEGER,check_in TEXT,check_out TEXT,blocked_until TEXT,status TEXT,preference_id TEXT,payment_id TEXT,cancelled_by TEXT,cancelled_at TEXT,created_at TEXT)');
$pdo->exec('INSERT INTO spaces VALUES (10,500)');
$insert = $pdo->prepare('INSERT INTO reservations(id,user_id,space_id,check_in,check_out,blocked_until,status,preference_id,created_at) VALUES (?,?,?,?,?,?,?,?,?)');
$status = function (string $id) use ($pdo): array {
    $q = $pdo->prepare('SELECT status,cancelled_by,cancelled_at FROM reservations WHERE id=?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
};

$now = new DateTimeImmutable('2026-11-29 12:00:00', new DateTimeZone('America/Sao_Paulo'));
$expiredPreferences = [];
$providerFails = false;
$mutateTo = null;
$expire = function (string $preferenceId) use (&$expiredPreferences, &$providerFails, &$mutateTo, $pdo): void {
    if ($providerFails) throw new RuntimeException('provedor indisponível');
    $expiredPreferences[] = $preferenceId;
    if ($mutateTo !== null) {
        $pdo->prepare('UPDATE reservations SET status=? WHERE preference_id=?')->execute([$mutateTo, $preferenceId]);
    }
};
$payments = [];
$paymentsFor = function (string $id) use (&$payments): array { return $payments[$id] ?? []; };

// 1. Pendente com período encerrado e sem pagamento é liberada.
$past = str_repeat('a', 32);
$insert->execute([$past, 1, 10, '2026-11-01 09:00:00', '2026-11-02 09:00:00', '2026-11-02 09:00:00', 'pending', 'pref-a', '2026-10-20 10:00:00']);
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now);
$row = $status($past);
check(in_array($past, $result['expired'], true), 'Reserva vencida é encerrada');
check($result['counts']['candidates'] === 1 && $result['counts']['expired'] === 1, 'Resumo conta candidata e encerrada');
check($row['status'] === 'failed' && $row['cancelled_by'] === 'system', 'Encerramento usa failed com origem system');
check($row['cancelled_at'] === '2026-11-29 12:00:00', 'Data do encerramento é gravada em Brasília');
check($expiredPreferences === ['pref-a'], 'Preferência é encerrada antes de liberar o período');

// 2. Pendente com período futuro não é tocada sem --max-age-days.
$future = str_repeat('b', 32);
$insert->execute([$future, 1, 10, '2030-01-04 09:00:00', '2030-01-05 09:00:00', '2030-01-05 09:00:00', 'pending', 'pref-b', '2026-11-20 10:00:00']);
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now);
check($result['counts']['candidates'] === 0 && $status($future)['status'] === 'pending', 'Período futuro fica bloqueado por padrão');

// 3. Checkout abandonado entra com --max-age-days.
$abandoned = str_repeat('c', 32);
$insert->execute([$abandoned, 1, 10, '2027-01-04 09:00:00', '2027-01-05 09:00:00', '2027-01-05 09:00:00', 'pending', 'pref-c', '2026-10-01 10:00:00']);
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now, 30);
check(in_array($abandoned, $result['expired'], true) && $status($abandoned)['status'] === 'failed', 'Checkout abandonado é encerrado com --max-age-days');

// 4. Reserva recente não entra mesmo com --max-age-days.
$recent = str_repeat('d', 32);
$insert->execute([$recent, 1, 10, '2027-02-04 09:00:00', '2027-02-05 09:00:00', '2027-02-05 09:00:00', 'pending', 'pref-d', '2026-11-25 10:00:00']);
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now, 30);
check(!in_array($recent, $result['expired'], true) && $status($recent)['status'] === 'pending', 'Reserva recente não é encerrada pela janela');

// 5. Pagamento aproveitável mantém o período bloqueado.
$paid = str_repeat('e', 32);
$insert->execute([$paid, 1, 10, '2026-11-03 09:00:00', '2026-11-04 09:00:00', '2026-11-04 09:00:00', 'pending', 'pref-e', '2026-10-21 10:00:00']);
$payments[$paid] = [['status' => 'in_process']];
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now);
check(in_array($paid, $result['skipped_payment'], true) && $status($paid)['status'] === 'pending', 'Pagamento em processo impede o encerramento');
$payments[$paid] = [['status' => 'rejected']];
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now);
check(in_array($paid, $result['expired'], true) && $status($paid)['status'] === 'failed', 'Pagamento recusado libera o período');

// 6. Falha do provedor mantém a reserva pendente.
$providerDown = str_repeat('f', 32);
$insert->execute([$providerDown, 1, 10, '2026-11-05 09:00:00', '2026-11-06 09:00:00', '2026-11-06 09:00:00', 'pending', 'pref-f', '2026-10-22 10:00:00']);
$providerFails = true;
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now);
check(in_array($providerDown, $result['skipped_provider'], true) && $status($providerDown)['status'] === 'pending', 'Falha do provedor mantém o período bloqueado');
$providerFails = false;

// 7. Estados que nunca entram: creating, approved, cancelled.
$creating = str_repeat('1', 32);
$approved = str_repeat('2', 32);
$cancelled = str_repeat('3', 32);
$insert->execute([$creating, 1, 10, '2026-11-07 09:00:00', '2026-11-08 09:00:00', '2026-11-08 09:00:00', 'creating', 'pref-g', '2026-10-23 10:00:00']);
$insert->execute([$approved, 1, 10, '2026-11-09 09:00:00', '2026-11-10 09:00:00', '2026-11-10 09:00:00', 'approved', 'pref-h', '2026-10-24 10:00:00']);
$insert->execute([$cancelled, 1, 10, '2026-11-11 09:00:00', '2026-11-12 09:00:00', '2026-11-12 09:00:00', 'cancelled', 'pref-i', '2026-10-25 10:00:00']);
$before = count($expiredPreferences);
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now);
$touched = array_merge($result['expired'], $result['skipped_payment'], $result['skipped_changed'], $result['failed']);
check(!in_array($creating, $touched, true) && !in_array($approved, $touched, true) && !in_array($cancelled, $touched, true), 'Rotina ignora creating, approved e cancelled');
check($status($creating)['status'] === 'creating' && $status($approved)['status'] === 'approved' && $status($cancelled)['status'] === 'cancelled', 'Estados existentes são preservados');
check(!in_array('pref-g', $expiredPreferences, true) && !in_array('pref-h', $expiredPreferences, true) && !in_array('pref-i', $expiredPreferences, true), 'Nenhuma preferência desses estados é encerrada');
check(count($expiredPreferences) >= $before, 'Execução não perde as chamadas anteriores ao provedor');

// 8. Mudança de estado durante a execução não é sobrescrita.
// O UPDATE condicional (WHERE status='pending') é a proteção real: em MySQL o
// lock da linha serializa a aprovação concorrente; aqui o mesmo UPDATE afeta
// zero linhas e a rotina desfaz a transação em vez de gravar 'failed'.
$racing = str_repeat('4', 32);
$insert->execute([$racing, 1, 10, '2026-11-13 09:00:00', '2026-11-14 09:00:00', '2026-11-14 09:00:00', 'pending', 'pref-j', '2026-10-26 10:00:00']);
$payments[$racing] = [];
$mutateTo = 'approved';
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now);
$mutateTo = null;
check(in_array($racing, $result['skipped_changed'], true), 'Mudança de estado é detectada');
check($status($racing)['status'] !== 'failed', 'Encerramento não grava sobre estado concorrente');

// 9. Dry-run só lista candidatos, sem provedor e sem gravar.
$dry = str_repeat('5', 32);
$insert->execute([$dry, 1, 10, '2026-11-15 09:00:00', '2026-11-16 09:00:00', '2026-11-16 09:00:00', 'pending', 'pref-k', '2026-10-27 10:00:00']);
$before = count($expiredPreferences);
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now, null, true);
check($result['dry_run'] === true && in_array($dry, $result['expired'], true), 'Dry-run lista a reserva candidata');
check($status($dry)['status'] === 'pending' && count($expiredPreferences) === $before, 'Dry-run não altera dados nem encerra preferência');

// 10. Reservas presas em creating são listadas para conciliação, sem alteração.
$stuck = str_repeat('6', 32);
$fresh = str_repeat('7', 32);
$insert->execute([$stuck, 1, 10, '2026-12-01 09:00:00', '2026-12-02 09:00:00', '2026-12-02 09:00:00', 'creating', null, '2026-11-29 10:00:00']);
$insert->execute([$fresh, 1, 10, '2026-12-03 09:00:00', '2026-12-04 09:00:00', '2026-12-04 09:00:00', 'creating', null, '2026-11-29 11:55:00']);
$stale = array_column(staleCreatingReservations($pdo, $now), 'id');
check(in_array($stuck, $stale, true), 'Reserva presa em creating é listada');
check(!in_array($fresh, $stale, true), 'Creating recente não é listada');
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now, null, true);
check(in_array($stuck, $result['stale_creating'], true) && $status($stuck)['status'] === 'creating', 'Rotina reporta creating presa sem alterar o estado');

// 11. Creating antiga com preferência persistida também não é encerrada.
$creatingWithPreference = str_repeat('8', 32);
$insert->execute([$creatingWithPreference, 1, 10, '2026-11-17 09:00:00', '2026-11-18 09:00:00', '2026-11-18 09:00:00', 'creating', 'pref-l', '2026-10-28 10:00:00']);
$result = expirePendingReservations($pdo, $expire, $paymentsFor, $now);
check($status($creatingWithPreference)['status'] === 'creating', 'Creating nunca é encerrada pela rotina');

 echo "$count verificações de expiração passaram.\n";
