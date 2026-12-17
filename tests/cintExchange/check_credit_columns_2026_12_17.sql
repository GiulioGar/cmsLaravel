-- Cint Exchange: verifica delle colonne di accredito aggiunte a mano a cint_exchange_invites (17/12/2026).
-- SOLA LETTURA: eseguire con millebytesdb selezionato. Ogni riga deve avere esito = 'OK'.
-- Corrisponde a database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php
-- (i nomi degli indici in produzione possono essere diversi: si controllano le colonne, non i nomi).

SELECT 'credit_status TINYINT UNSIGNED NOT NULL DEFAULT 0' AS controllo,
       IF(COUNT(*) = 1, 'OK', 'MANCA O DIVERSA') AS esito
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cint_exchange_invites' AND COLUMN_NAME = 'credit_status'
   AND COLUMN_TYPE = 'tinyint(3) unsigned' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT = '0'
UNION ALL
SELECT 'credit_started_at DATETIME NULL', IF(COUNT(*) = 1, 'OK', 'MANCA O DIVERSA')
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cint_exchange_invites' AND COLUMN_NAME = 'credit_started_at'
   AND DATA_TYPE = 'datetime' AND IS_NULLABLE = 'YES'
UNION ALL
SELECT 'credited_at DATETIME NULL', IF(COUNT(*) = 1, 'OK', 'MANCA O DIVERSA')
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cint_exchange_invites' AND COLUMN_NAME = 'credited_at'
   AND DATA_TYPE = 'datetime' AND IS_NULLABLE = 'YES'
UNION ALL
SELECT 'history_id INT NULL', IF(COUNT(*) = 1, 'OK', 'MANCA O DIVERSA')
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cint_exchange_invites' AND COLUMN_NAME = 'history_id'
   AND DATA_TYPE = 'int' AND IS_NULLABLE = 'YES'
UNION ALL
SELECT 'indice UNIQUE solo su history_id', IF(COUNT(*) >= 1, 'OK', 'MANCA')
  FROM (SELECT INDEX_NAME
          FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cint_exchange_invites' AND NON_UNIQUE = 0
         GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'history_id') u
UNION ALL
SELECT 'indice su (credit_status, credit_started_at)', IF(COUNT(*) >= 1, 'OK', 'MANCA')
  FROM (SELECT INDEX_NAME
          FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cint_exchange_invites'
         GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'credit_status,credit_started_at') c
UNION ALL
SELECT 't_user_info e t_user_history ancora MyISAM', IF(COUNT(*) = 2, 'OK', 'DIVERSO')
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('t_user_info', 't_user_history') AND ENGINE = 'MyISAM';

-- Facoltativo, solo dopo che la verifica e' tutta OK: registra la migration come gia' eseguita,
-- come per le due migration precedenti (non crea nulla, non modifica le tabelle).
-- INSERT INTO `migrations` (migration, batch)
-- SELECT '2026_12_17_000002_add_credit_columns_to_cint_exchange_invites', COALESCE(MAX(batch), 0) + 1 FROM `migrations`
--  WHERE NOT EXISTS (SELECT 1 FROM (SELECT migration FROM `migrations`) x
--                     WHERE x.migration = '2026_12_17_000002_add_credit_columns_to_cint_exchange_invites');
