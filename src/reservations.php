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
        // A reserva e a criação de reservas usam a mesma ordem de bloqueio:
        // primeiro o espaço, depois a reserva. Isso evita ciclos de deadlock.
        $q = $pdo->prepare('SELECT space_id FROM reservations WHERE id=?');
        $q->execute([$id]);
        $spaceId = $q->fetchColumn();
        if ($spaceId === false) throw new ReservationException('Reserva não encontrada.', 404);
        $q = $pdo->prepare('SELECT id FROM spaces WHERE id=?'.$lock);
        $q->execute([$spaceId]);
        if (!$q->fetchColumn()) throw new ReservationException('Espaço não encontrado.', 404);
        $q = $pdo->prepare('SELECT r.*, s.owner_id FROM reservations r JOIN spaces s ON s.id=r.space_id WHERE r.id=?'.$lock);
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new ReservationException('Reserva não encontrada.', 404);
        if ((int)$row['user_id'] === $userId) $role = 'guest';
        elseif ((int)$row['owner_id'] === $userId) $role = 'host';
        else throw new ReservationException('Reserva não encontrada para esta conta.', 404);
        $status = (string)$row['status'];
        if (in_array($status, ['cancelled', 'failed'], true)) throw new ReservationException('Esta reserva já foi encerrada.', 409);
        // Enquanto o provedor ainda cria a preferência, não há um checkout
        // persistido que possamos encerrar. Cancelar aqui permitiria uma cobrança
        // órfã quando a chamada em andamento retornasse.
        if ($status === 'creating') {
            throw new ReservationException('O checkout ainda está sendo preparado. Aguarde a confirmação antes de cancelar.', 409);
        }
        if ($status !== 'pending') {
            throw new ReservationException('Reservas com pagamento aprovado exigem atendimento para cancelamento e reembolso.', 409);
        }
        if (empty($row['preference_id'])) {
            throw new ReservationException('O checkout ainda não está confirmado. Aguarde e tente novamente.', 409);
        }
        $expirePreference((string)$row['preference_id']);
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


/**
 * Concilia um webhook sob o mesmo bloqueio de espaço usado pela criação de
 * reservas. A leitura inicial só descobre space_id; o estado é relido depois
 * dos bloqueios, evitando decisões baseadas em snapshot obsoleto.
 */
function reconcileReservationPayment(PDO $pdo, array $payment, string $paymentId, bool $sandbox): array {
    $reference = $payment['external_reference'] ?? null;
    if (!is_string($reference) || !preg_match('/^[a-f0-9]{32}$/D', $reference)) {
        throw new InvalidArgumentException('Referência de reserva inválida.');
    }

    $q = $pdo->prepare('SELECT space_id FROM reservations WHERE id=?');
    $q->execute([$reference]);
    $spaceId = $q->fetchColumn();
    if ($spaceId === false) return ['received' => true, 'reservation_found' => false];

    $lock = reservationLock($pdo);
    $pdo->beginTransaction();
    try {
        // Mesmo primeiro lock de reserve(): spaces.id.
        $q = $pdo->prepare('SELECT id FROM spaces WHERE id=?'.$lock);
        $q->execute([$spaceId]);
        if (!$q->fetchColumn()) {
            $pdo->commit();
            return ['received' => true, 'reservation_found' => false];
        }

        // Segundo lock: a linha da reserva, sempre depois do espaço.
        $q = $pdo->prepare('SELECT * FROM reservations WHERE id=?'.$lock);
        $q->execute([$reference]);
        $reservation = $q->fetch(PDO::FETCH_ASSOC);
        if (!$reservation) {
            $pdo->commit();
            return ['received' => true, 'reservation_found' => false];
        }
        if (!paymentMatchesReservation($payment, $reservation, $paymentId, $sandbox)) {
            throw new InvalidArgumentException('Pagamento inconsistente.');
        }

        $next = reservationStatusForPayment((string)($payment['status'] ?? ''), (string)$reservation['status']);
        $manualRefund = $next === 'approved'
            && in_array((string)$reservation['status'], ['cancelled', 'failed'], true)
            && reservationPeriodTaken($pdo, $reservation);

        if ($manualRefund) {
            // Não aprovar sobre período ocupado; preservar a cobrança para
            // conciliação e reembolso manual, sem liberar uma segunda reserva.
            $q = $pdo->prepare('UPDATE reservations SET payment_id=? WHERE id=?');
            $q->execute([$paymentId, $reference]);
        } elseif ($next !== null) {
            $q = $pdo->prepare('UPDATE reservations SET status=?,payment_id=? WHERE id=?');
            $q->execute([$next, $paymentId, $reference]);
        }

        $pdo->commit();
        return [
            'received' => true,
            'reservation_found' => true,
            'status' => $manualRefund ? (string)$reservation['status'] : ($next ?? $reservation['status']),
            'manual_refund_required' => $manualRefund,
        ];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
