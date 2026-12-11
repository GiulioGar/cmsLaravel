-- =====================================================================
-- Cint Exchange - stato corrente delle opportunita' (webhook Feed Opportunities)
-- Equivalente a: database/migrations/2026_12_10_000001_create_cint_exchange_surveys_table.php
-- Generato da `php artisan migrate --pretend` e consolidato in un solo CREATE.
--
-- DA ESEGUIRE A MANO IN PRODUZIONE (non eseguito da nessuno script).
-- Idempotente: CREATE TABLE IF NOT EXISTS + registrazione migration solo se assente.
-- Nessun requisito su max_allowed_packet/redo log: il webhook scrive a blocchi da max 512 KB.
-- =====================================================================

CREATE TABLE IF NOT EXISTS `cint_exchange_surveys` (
  `survey_id`               BIGINT UNSIGNED NOT NULL,
  `survey_name`             VARCHAR(255) NULL,
  `account_name`            VARCHAR(255) NULL,
  `country_language`        VARCHAR(16) NULL,
  `study_type`              VARCHAR(32) NULL,
  `is_live`                 TINYINT(1) NOT NULL DEFAULT 0,
  `message_reason`          VARCHAR(32) NULL,
  `revenue_per_interview`   DECIMAL(10,2) NULL,
  `currency_code`           CHAR(3) NULL,
  `bid_length_of_interview` DECIMAL(8,2) NULL,
  `bid_incidence`           DECIMAL(8,2) NULL,
  `total_remaining`         INT NULL,
  `data`                    MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `feed_timestamp`          INT UNSIGNED NOT NULL,
  `created_at`              TIMESTAMP NULL DEFAULT NULL,
  `updated_at`              TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`survey_id`),
  KEY `cx_surveys_live` (`is_live`),
  KEY `cx_surveys_feed_ts` (`feed_timestamp`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registra la migration, cosi' `php artisan migrate` non prova a ricrearla.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_10_000001_create_cint_exchange_surveys_table',
       COALESCE((SELECT MAX(m.batch) FROM (SELECT batch FROM `migrations`) m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT migration FROM `migrations`) x
  WHERE x.migration = '2026_12_10_000001_create_cint_exchange_surveys_table'
);

-- ---------------------------------------------------------------------
-- Controlli (sola lettura)
-- ---------------------------------------------------------------------
-- SHOW CREATE TABLE `cint_exchange_surveys`;
-- SELECT * FROM `migrations` WHERE migration LIKE '2026_12_10_000001%';
--
-- Rollback (solo se necessario):
-- DROP TABLE IF EXISTS `cint_exchange_surveys`;
-- DELETE FROM `migrations` WHERE migration = '2026_12_10_000001_create_cint_exchange_surveys_table';
