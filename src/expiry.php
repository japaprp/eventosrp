<?php
declare(strict_types=1);

require_once __DIR__.'/reservations.php';

/** Status em que o Mercado Pago ainda pode concluir ou manter uma cobrança. */
const PAYABLE_PAYMENT_STATUSES = ['approved', 'authorized', 'in_process', 'pending'];

/**
 * Reservas `pending` (checkout persistido) que a rotina pode encerrar.
 *
 * Sem `$maxAgeDays` só entram reservas cujo período já terminou: liberar uma
 * data passada não pode gerar sobreposição com outra reserva. Com
 * `$maxAgeDays`, entram também checkouts abandonados há mais tempo que o
 * limite — caso em que a preferência é encerrada antes da liberação e qualquer
 * pagamento já existente cancela a operação. `creating` nunca entra: não há
 * preferência persistida que possamos encerrar.
 *
 * `created_at` é TIMESTAMP do MySQL (fuso do servidor) e o limite é comparado
 * no horário de Brasília; a diferença de algumas horas não importa para uma
 * janela em dias.
 *
 * @return list<array<string,mixed>>
 */
function pendingExpiryCandidates(PDO $pdo, DateTimeImmutable $now, ?int $maxAgeDays = null, int $limit = 50): array {
    $sql = "SELECT id,space_id,check_in,check_out,blocked_until,preference_id,created_at
            FROM reservations
            WHERE status='pending' AND preference_id IS NOT NULL AND preference_id<>''";
    $params = [$now->format('Y-m-d H:i:s')];
    if ($maxAgeDays === null) {
        $sql .= ' AND blocked_until <= ?';
    } else {
        $sql .= ' AND (blocked_until <= ? OR created_at < ?)';
        $params[] = $now->modify('-'.max(1, $maxAgeDays).' days')->format('Y-m-d H:i:s');
    }
    $sql .= ' ORDER BY created_at ASC LIMIT '.max(1, min(500, $limit));
    $query = $pdo->prepare($sql);
    $query->execute($params);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Reservas presas em `creating` além do tempo esperado.
 *
 * Elas não são alteradas automaticamente: sem preferência persistida não há
 * checkout para encerrar, e um timeout pode ter deixado uma cobrança paga. A
 * lista serve para conciliação manual antes de liberar o período.
 */
function staleCreatingReservations(PDO $pdo, DateTimeImmutable $now, int $minutes = 15, int $limit = 50): array {
    $query = $pdo->prepare("SELECT id,space_id,check_in,check_out,created_at FROM reservations WHERE status='creating' AND created_at < ? ORDER BY created_at ASC LIMIT ".max(1, min(500, $limit)));
    $query->execute([$now->modify('-'.max(1, $minutes).' minutes')->format('Y-m-d H:i:s')]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Encerra reservas pendentes que não podem mais ser pagas com segurança.
 *
 * Ordem de segurança, igual à do cancelamento: encerra a preferência no
 * provedor, confere se existe pagamento aproveitável e só então grava o
 * encerramento (`failed` com `cancelled_by='system'`) sob a mesma trava de
 * espaço usada por `reserve()` e `reconcileReservationPayment()`.
 *
 * Falha do provedor, pagamento encontrado ou mudança de estado mantêm a
 * reserva como está: é sempre melhor deixar o período bloqueado do que liberar
 * uma data que ainda poderia receber pagamento. Um pagamento que chegue depois
 * de um encerramento continua conciliado pelo webhook, que reabre a reserva se
 * o período estiver livre e pede reembolso manual se estiver ocupado.
 */
function expirePendingReservations(PDO $pdo, callable $expirePreference, callable $paymentsForReservation, DateTimeImmutable $now, ?int $maxAgeDays = null, bool $dryRun = false, int $limit = 50): array {
    $summary = [
        'dry_run' => $dryRun,
        'max_age_days' => $maxAgeDays,
        'candidates' => 0,
        'expired' => [],
        'skipped_payment' => [],
        'skipped_provider' => [],
        'skipped_changed' => [],
        'failed' => [],
        'stale_creating' => [],
    ];
    $candidates = pendingExpiryCandidates($pdo, $now, $maxAgeDays, $limit);
    $summary['stale_creating'] = array_column(staleCreatingReservations($pdo, $now, 15, $limit), 'id');
    $summary['candidates'] = count($candidates);
    $lock = reservationLock($pdo);
    $at = $now->format('Y-m-d H:i:s');

    foreach ($candidates as $candidate) {
        $id = (string)$candidate['id'];
        if ($dryRun) {
            $summary['expired'][] = $id;
            continue;
        }
        try {
            $pdo->beginTransaction();
            // Mesma ordem de bloqueio da criação e do cancelamento: espaço, depois reserva.
            $query = $pdo->prepare('SELECT id FROM spaces WHERE id=?'.$lock);
            $query->execute([$candidate['space_id']]);
            if (!$query->fetchColumn()) {
                $pdo->rollBack();
                $summary['skipped_changed'][] = $id;
                continue;
            }
            $query = $pdo->prepare('SELECT id,status,preference_id FROM reservations WHERE id=?'.$lock);
            $query->execute([$id]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['status'] !== 'pending' || (string)$row['preference_id'] === '') {
                $pdo->rollBack();
                $summary['skipped_changed'][] = $id;
                continue;
            }
            try {
                $expirePreference((string)$row['preference_id']);
            } catch (Throwable $error) {
                $pdo->rollBack();
                $summary['skipped_provider'][] = $id;
                continue;
            }
            $payments = $paymentsForReservation($id);
            foreach ($payments as $payment) {
                $status = is_array($payment) ? (string)($payment['status'] ?? '') : '';
                if (in_array($status, PAYABLE_PAYMENT_STATUSES, true)) {
                    $pdo->rollBack();
                    $summary['skipped_payment'][] = $id;
                    continue 2;
                }
            }
            $query = $pdo->prepare("UPDATE reservations SET status='failed',cancelled_by='system',cancelled_at=? WHERE id=? AND status='pending'");
            $query->execute([$at, $id]);
            if ($query->rowCount() < 1) {
                $pdo->rollBack();
                $summary['skipped_changed'][] = $id;
                continue;
            }
            $pdo->commit();
            $summary['expired'][] = $id;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $summary['failed'][] = $id;
        }
    }

    $summary['counts'] = [
        'candidates' => $summary['candidates'],
        'stale_creating' => count($summary['stale_creating']),
        'expired' => count($summary['expired']),
        'skipped_payment' => count($summary['skipped_payment']),
        'skipped_provider' => count($summary['skipped_provider']),
        'skipped_changed' => count($summary['skipped_changed']),
        'failed' => count($summary['failed']),
    ];
    return $summary;
}
