<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/reservations.php';

$dsn = getenv('MYSQL_TEST_DSN') ?: '';
$user = getenv('MYSQL_TEST_USER') ?: 'root';
$password = getenv('MYSQL_TEST_PASSWORD') ?: '';
if ($dsn === '') throw new RuntimeException('MYSQL_TEST_DSN não configurado.');

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$first = new PDO($dsn, $user, $password, $options);
$second = new PDO($dsn, $user, $password, $options);
$spaceId = (int)$first->query('SELECT id FROM spaces ORDER BY id LIMIT 1')->fetchColumn();
if ($spaceId < 1) throw new RuntimeException('O teste MySQL precisa de pelo menos um espaço no schema.');

$suffix = bin2hex(random_bytes(6));
$uid = 'race-test-'.$suffix;
$email = $uid.'@example.invalid';
$q = $first->prepare('INSERT INTO users(firebase_uid,email) VALUES (?,?)');
$q->execute([$uid, $email]);
$userId = (int)$first->lastInsertId();

$cancelledId = bin2hex(random_bytes(16));
$occupyingId = bin2hex(random_bytes(16));
$pendingId = bin2hex(random_bytes(16));
$start = '2035-04-10 09:00:00';
$end = '2035-04-11 09:00:00';
$insert = $first->prepare(
    'INSERT INTO reservations(id,user_id,space_id,event_date,check_in,check_out,blocked_until,plan,billable_days,contact_name,guests,phone,message,total,status,preference_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
);
$insert->execute([$cancelledId,$userId,$spaceId,'2035-04-10',$start,$end,$end,'daily',1,'Teste webhook',1,'11999999999','teste concorrência','100.00','cancelled','pref-cancelled']);
$insert->execute([$occupyingId,$userId,$spaceId,'2035-04-10',$start,$end,$end,'daily',1,'Reserva ocupante',1,'11999999999','teste concorrência','100.00','creating',null]);
$insert->execute([$pendingId,$userId,$spaceId,'2035-04-13','2035-04-13 09:00:00','2035-04-14 09:00:00','2035-04-14 09:00:00','daily',1,'Teste aprovado',1,'11999999999','teste webhook','100.00','pending','pref-pending']);

try {
    // Simula a transação de reserve(): mantém a linha do espaço bloqueada.
    $first->beginTransaction();
    $lock = $first->prepare('SELECT id FROM spaces WHERE id=? FOR UPDATE');
    $lock->execute([$spaceId]);
    $second->exec('SET SESSION innodb_lock_wait_timeout=1');

    $payment = [
        'id' => '880001', 'external_reference' => $cancelledId,
        'transaction_amount' => '100.00', 'currency_id' => 'BRL',
        'live_mode' => false, 'status' => 'approved',
    ];
    $blocked = false;
    try {
        reconcileReservationPayment($second, $payment, '880001', true);
    } catch (PDOException $error) {
        $blocked = isset($error->errorInfo[1]) && (int)$error->errorInfo[1] === 1205;
        if (!$blocked) throw $error;
    }
    if (!$blocked) throw new RuntimeException('Webhook não aguardou o lock do espaço mantido pela criação de reserva.');
    $first->commit();

    // Depois de serializar, o webhook vê a reserva concorrente e não aprova
    // sobre o mesmo intervalo; registra a cobrança para reembolso manual.
    $result = reconcileReservationPayment($second, $payment, '880001', true);
    if (empty($result['manual_refund_required']) || $result['status'] !== 'cancelled') {
        throw new RuntimeException('Conflito de período não foi convertido em reembolso manual.');
    }
    $q = $second->prepare('SELECT status,payment_id FROM reservations WHERE id=?');
    $q->execute([$cancelledId]);
    $state = $q->fetch();
    if ($state['status'] !== 'cancelled' || $state['payment_id'] !== '880001') {
        throw new RuntimeException('Estado da reserva cancelada foi alterado incorretamente.');
    }

    // Um pagamento aprovado sem conflito deve mudar o estado atomicamente.
    $payment2 = [
        'id' => '880002', 'external_reference' => $pendingId,
        'transaction_amount' => '100.00', 'currency_id' => 'BRL',
        'live_mode' => false, 'status' => 'approved',
    ];
    $result2 = reconcileReservationPayment($second, $payment2, '880002', true);
    if ($result2['status'] !== 'approved' || !empty($result2['manual_refund_required'])) {
        throw new RuntimeException('Pagamento válido sem conflito não foi aprovado.');
    }
    $q = $second->prepare('SELECT status,payment_id FROM reservations WHERE id=?');
    $q->execute([$pendingId]);
    $state = $q->fetch();
    if ($state['status'] !== 'approved' || $state['payment_id'] !== '880002') {
        throw new RuntimeException('Aprovação e payment_id não foram persistidos juntos.');
    }

    echo "PASS: webhook e reserve disputam o mesmo lock; conflitos não são aprovados; aprovação sem conflito é atômica.\n";
} finally {
    if ($first->inTransaction()) $first->rollBack();
    if ($second->inTransaction()) $second->rollBack();
    $q = $first->prepare('DELETE FROM reservations WHERE id IN (?,?,?)');
    $q->execute([$cancelledId,$occupyingId,$pendingId]);
    $q = $first->prepare('DELETE FROM users WHERE id=?');
    $q->execute([$userId]);
}
