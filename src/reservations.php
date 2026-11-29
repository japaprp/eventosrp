<?php
declare(strict_types=1);

require_once __DIR__.'/payments.php';

/** Erro de domínio com o status HTTP que a API deve devolver. */
final class ReservationException extends RuntimeException {
    public function __construct(string $message, public readonly int $status = 409) {
        parent::__construct($message);
    }
}

function reservationId(mixed $value): string {
    if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D', $value)) {
        throw new ReservationException('Reserva inválida.', 422);
    }
    return $value;
}

/** MySQL precisa da trava de linha; o SQLite usado nos testes não aceita FOR UPDATE. */
function reservationLock(PDO $pdo): string {
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

/**
 * Cancela uma reserva ainda sem pagamento aprovado, pelo cliente ou pelo
 * anfitrião. Quando já existe checkout, ele é encerrado antes da liberação:
 * falhar nessa etapa mantém a reserva bloqueada, em vez de liberar uma data
 * que ainda poderia receber pagamento.
 */
function cancelReservation(PDO $pdo, mixed $id, int $userId, callable $expirePreference): array {
    $id = reservationId($id);
    $lock = reservationLock($pdo);
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT r.*, s.owner_id FROM reservations r JOIN spaces s ON s.id=r.space_id WHERE r.id=?'.$lock);
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new ReservationException('Reserva não encontrada.', 404);
        if ((int)$row['user_id'] === $userId) $role = 'guest';
        elseif ((int)$row['owner_id'] === $userId) $role = 'host';
        else throw new ReservationException('Reserva não encontrada para esta conta.', 404);
        $status = (string)$row['status'];
        if (in_array($status, ['cancelled', 'failed'], true)) throw new ReservationException('Esta reserva já foi encerrada.', 409);
        if (!in_array($status, ['creating', 'pending'], true)) {
            throw new ReservationException('Reservas com pagamento aprovado exigem atendimento para cancelamento e reembolso.', 409);
        }
        if ($status === 'pending' && !empty($row['preference_id'])) $expirePreference((string)$row['preference_id']);
        $at = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        $q = $pdo->prepare("UPDATE reservations SET status='cancelled',cancelled_by=?,cancelled_at=? WHERE id=? AND status IN ('creating','pending')");
        $q->execute([$role, $at, $id]);
        if ($q->rowCount() < 1) throw new ReservationException('A reserva mudou de estado. Atualize a página e tente novamente.', 409);
        $pdo->commit();
        return ['status' => 'cancelled', 'cancelled_by' => $role, 'cancelled_at' => $at];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Indica se outra reserva ativa ocupa o mesmo período, incluindo a preparação. */
function reservationPeriodTaken(PDO $pdo, array $reservation): bool {
    $q = $pdo->prepare("SELECT id FROM reservations WHERE space_id=? AND id<>? AND status IN ('creating','pending','approved') AND check_in < ? AND blocked_until > ? LIMIT 1");
    $q->execute([$reservation['space_id'], $reservation['id'], $reservation['blocked_until'], $reservation['check_in']]);
    return (bool)$q->fetchColumn();
}
