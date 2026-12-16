-- =====================================================================
-- Cint Exchange - campioni multipli e inviti
-- Equivalente a: database/migrations/2026_12_16_000001_create_cint_sample_tables.php
-- Generato da `php artisan migrate --pretend` e consolidato in quattro CREATE.
--
-- DA ESEGUIRE A MANO IN PRODUZIONE (non eseguito da nessuno script).
-- Idempotente: CREATE TABLE IF NOT EXISTS + registrazione migration solo se assente.
-- Nessuna modifica alle tabelle esistenti. Compatibile MySQL 5.7 (InnoDB, nessun JSON/CHECK).
--
-- PRIMA DI ESEGUIRE (sola lettura): user_id deve avere charset/collation di t_user_info.user_id.
--   SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS
--   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 't_user_info' AND COLUMN_NAME = 'user_id';
-- Atteso: latin1 / latin1_swedish_ci (come in locale). Se diverso, NON eseguire: va allineata la
-- migration prima.
-- =====================================================================

CREATE TABLE IF NOT EXISTS `cint_sample_batches` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `status`          TINYINT UNSIGNED NOT NULL DEFAULT '1',
  `interval_hours`  SMALLINT UNSIGNED NOT NULL DEFAULT '4',
  `max_invites_24h` TINYINT UNSIGNED NOT NULL DEFAULT '2',
  `expires_at`      DATETIME NOT NULL,
  `invites_count`   INT UNSIGNED NOT NULL DEFAULT '0',
  `surveys_count`   SMALLINT UNSIGNED NOT NULL DEFAULT '0',
  `created_by`      INT NULL,
  `exported_at`     DATETIME NULL,
  `export_count`    SMALLINT UNSIGNED NOT NULL DEFAULT '0',
  `sent_at`         DATETIME NULL,
  `closed_at`       DATETIME NULL,
  `created_at`      DATETIME NOT NULL,
  `updated_at`      DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `cx_batches_status_exp` (`status`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una riga per (batch, survey): valori economici originali e incentivo concordato.
-- euro = valuta originale * eur_exchange_rate; conversion e' una frazione (come nel Feed).
CREATE TABLE IF NOT EXISTS `cint_sample_batch_surveys` (
  `batch_id`              INT UNSIGNED NOT NULL,
  `survey_id`             BIGINT UNSIGNED NOT NULL,
  `revenue_per_interview` DECIMAL(16,9) NOT NULL,
  `revenue_per_click`     DECIMAL(16,9) NULL,
  `currency_code`         CHAR(3) NOT NULL,
  `length_of_interview`   DECIMAL(8,2) NULL,
  `conversion`            DECIMAL(8,6) NULL,
  `eur_exchange_rate`     DECIMAL(12,6) NOT NULL,
  `incentive_percent`     DECIMAL(5,2) NOT NULL,
  `incentive_bytes`       SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (`batch_id`, `survey_id`),
  KEY `cx_batch_surveys_survey` (`survey_id`),
  CONSTRAINT `cx_batch_surveys_batch_fk` FOREIGN KEY (`batch_id`)
    REFERENCES `cint_sample_batches` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cint_invites` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `batch_id`   INT UNSIGNED NOT NULL,
  `survey_id`  BIGINT UNSIGNED NOT NULL,
  `user_id`    VARCHAR(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `created_at` DATETIME NOT NULL,
  `sent_at`    DATETIME NULL,
  `outcome`    TINYINT UNSIGNED NULL,
  `outcome_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cx_invites_survey_user` (`survey_id`, `user_id`),
  UNIQUE KEY `cx_invites_batch_user` (`batch_id`, `user_id`),
  KEY `cx_invites_sent_user` (`sent_at`, `user_id`),
  KEY `cx_invites_user_sent` (`user_id`, `sent_at`),
  CONSTRAINT `cx_invites_batch_fk` FOREIGN KEY (`batch_id`)
    REFERENCES `cint_sample_batches` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cint_survey_groups` (
  `survey_group_id` BIGINT UNSIGNED NOT NULL,
  `survey_id`       BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`survey_group_id`, `survey_id`),
  KEY `cx_groups_survey` (`survey_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registra la migration, cosi' `php artisan migrate` non prova a ricrearla.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_16_000001_create_cint_sample_tables',
       COALESCE((SELECT MAX(m.batch) FROM (SELECT batch FROM `migrations`) m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT migration FROM `migrations`) x
  WHERE x.migration = '2026_12_16_000001_create_cint_sample_tables'
);

-- ---------------------------------------------------------------------
-- Controlli (sola lettura)
-- ---------------------------------------------------------------------
-- SHOW CREATE TABLE `cint_sample_batches`;
-- SHOW CREATE TABLE `cint_sample_batch_surveys`;
-- SHOW CREATE TABLE `cint_invites`;
-- SHOW CREATE TABLE `cint_survey_groups`;
-- SELECT * FROM `migrations` WHERE migration LIKE '2026_12_16_000001%';
--
-- Rollback (solo se necessario; nell'ordine, per la FK):
-- DROP TABLE IF EXISTS `cint_survey_groups`;
-- DROP TABLE IF EXISTS `cint_invites`;
-- DROP TABLE IF EXISTS `cint_sample_batch_surveys`;
-- DROP TABLE IF EXISTS `cint_sample_batches`;
-- DELETE FROM `migrations` WHERE migration = '2026_12_16_000001_create_cint_sample_tables';
