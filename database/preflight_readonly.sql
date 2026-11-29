-- Verificação somente leitura: não altera dados nem estrutura.
-- Uso: mysql -h <host> -u <usuario> -p < database/preflight_readonly.sql
-- Rode antes e depois de aplicar as migrações 002, 003 e 004.
USE encontro;

SELECT table_name, column_name, column_type, is_nullable, column_default
FROM information_schema.columns
WHERE table_schema = COALESCE(DATABASE(), 'encontro')
  AND table_name IN ('users', 'spaces', 'reservations')
ORDER BY table_name, ordinal_position;

SELECT '002_booking_periods' AS migracao,
       (SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = COALESCE(DATABASE(), 'encontro') AND table_name = 'reservations'
           AND column_name IN ('check_in', 'check_out', 'plan', 'billable_days', 'contact_name')) AS colunas_encontradas,
       5 AS colunas_esperadas
UNION ALL
SELECT '003_space_management',
       (SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = COALESCE(DATABASE(), 'encontro') AND table_name = 'spaces'
           AND column_name IN ('owner_id', 'description', 'photos', 'event_types', 'amenities',
                               'check_in_time', 'check_out_time', 'minimum_days', 'cleanup_minutes',
                               'active', 'is_demo')),
       11
UNION ALL
SELECT '004_reservation_cancellation',
       (SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = COALESCE(DATABASE(), 'encontro') AND table_name = 'reservations'
           AND column_name IN ('cancelled_by', 'cancelled_at')),
       2;

-- Não consulta cancelled_by: este script precisa rodar também antes da migração 004.
SELECT COUNT(*) AS reservas_existentes,
       SUM(status = 'cancelled') AS reservas_com_status_cancelado
FROM reservations;
