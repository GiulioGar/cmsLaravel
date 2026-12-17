-- =====================================================================
-- Cint Exchange - campioni multipli e inviti (versione definitiva 17/12/2026)
-- Sostituisce create_cint_sample_tables_2026_12_16.sql, da NON usare piu'.
--
-- Equivale a:
--   database/migrations/2026_12_16_000001_create_cint_sample_tables.php
--   database/migrations/2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites.php
--
-- Crea 4 tabelle nuove: cint_sample_batches, cint_sample_batch_surveys,
-- cint_exchange_invites, cint_survey_groups. La tabella cint_invites della VECCHIA integrazione
-- Cint non viene letta per modifiche, rinominata o toccata in alcun modo.
--
-- DA ESEGUIRE A MANO IN PRODUZIONE, UNA SOLA VOLTA, con il database millebytesdb SELEZIONATO
-- (in phpMyAdmin: aprire millebytesdb e poi la scheda SQL, non dalla vista information_schema).
-- Compatibile MySQL 5.7: InnoDB, nessun JSON/CHECK, nessuna procedura.
--
-- NON idempotente di proposito: nessun IF NOT EXISTS, cosi' un conflitto non passa sotto silenzio.
-- I controlli iniziali fermano lo script PRIMA di creare qualsiasi tabella con un errore
--   #1062 - Duplicate entry 'STOP_...' for key 'PRIMARY'
-- dove STOP_... indica il motivo:
--   STOP_database_errato_manca_t_user_info         database non selezionato o sbagliato
--   STOP_user_id_non_latin1_swedish_ci             t_user_info.user_id con collation diversa
--   STOP_tabella_cint_exchange_gia_esistente       una delle 4 tabelle esiste gia'
--   STOP_cint_invites_non_e_la_tabella_legacy      cint_invites esiste ma non ha member_id
--   STOP_manca_tabella_migrations                  tabella migrations assente
-- In caso di STOP non e' stato creato nulla: comunicare il codice prima di riprovare.
-- =====================================================================

DROP TEMPORARY TABLE IF EXISTS `cx_guard`;

CREATE TEMPORARY TABLE `cx_guard` (
  `stop` VARCHAR(64) NOT NULL,
  PRIMARY KEY (`stop`)
) ENGINE=MEMORY;

INSERT INTO `cx_guard` (`stop`) VALUES
  ('STOP_database_errato_manca_t_user_info'),
  ('STOP_user_id_non_latin1_swedish_ci'),
  ('STOP_tabella_cint_exchange_gia_esistente'),
  ('STOP_cint_invites_non_e_la_tabella_legacy'),
  ('STOP_manca_tabella_migrations');

-- 1. database corretto
INSERT INTO `cx_guard` (`stop`)
SELECT 'STOP_database_errato_manca_t_user_info' FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 't_user_info'
);

-- 2. user_id allineato a t_user_info.user_id (JOIN sull'anagrafica)
INSERT INTO `cx_guard` (`stop`)
SELECT 'STOP_user_id_non_latin1_swedish_ci' FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 't_user_info' AND COLUMN_NAME = 'user_id'
    AND CHARACTER_SET_NAME = 'latin1' AND COLLATION_NAME = 'latin1_swedish_ci'
);

-- 3. nessuna delle 4 tabelle nuove deve esistere
INSERT INTO `cx_guard` (`stop`)
SELECT 'STOP_tabella_cint_exchange_gia_esistente' FROM DUAL
WHERE EXISTS (
  SELECT 1 FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME IN ('cint_sample_batches', 'cint_sample_batch_surveys', 'cint_exchange_invites', 'cint_survey_groups')
);

-- 4. se cint_invites esiste deve essere quella della vecchia integrazione (con member_id)
INSERT INTO `cx_guard` (`stop`)
SELECT 'STOP_cint_invites_non_e_la_tabella_legacy' FROM DUAL
WHERE EXISTS (
  SELECT 1 FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cint_invites'
) AND NOT EXISTS (
  SELECT 1 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cint_invites' AND COLUMN_NAME = 'member_id'
);

-- 5. tabella migrations presente (serve per registrare le migration in fondo)
INSERT INTO `cx_guard` (`stop`)
SELECT 'STOP_manca_tabella_migrations' FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'migrations'
);

DROP TEMPORARY TABLE `cx_guard`;

-- ---------------------------------------------------------------------
-- Tabelle (CREATE senza IF NOT EXISTS: se una esiste, errore #1050)
-- ---------------------------------------------------------------------

CREATE TABLE `cint_sample_batches` (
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
-- euro = valuta originale * eur_exchange_rate, conversion e' una frazione (come nel Feed).
CREATE TABLE `cint_sample_batch_surveys` (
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

-- Inviti Cint Exchange (NON e' la cint_invites della vecchia integrazione).
CREATE TABLE `cint_exchange_invites` (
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

CREATE TABLE `cint_survey_groups` (
  `survey_group_id` BIGINT UNSIGNED NOT NULL,
  `survey_id`       BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`survey_group_id`, `survey_id`),
  KEY `cx_groups_survey` (`survey_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Registrazione delle due migration (cosi' `php artisan migrate` non le riesegue).
-- Se una riga esiste gia' non viene duplicata.
-- ---------------------------------------------------------------------

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_16_000001_create_cint_sample_tables',
       COALESCE((SELECT MAX(m.batch) FROM (SELECT batch FROM `migrations`) m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT migration FROM `migrations`) x
  WHERE x.migration = '2026_12_16_000001_create_cint_sample_tables'
);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites',
       (SELECT MAX(m.batch) FROM (SELECT batch FROM `migrations`) m)
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT migration FROM `migrations`) x
  WHERE x.migration = '2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites'
);

-- ---------------------------------------------------------------------
-- Verifica finale (sola lettura): attese 4 righe InnoDB + cint_invites MyISAM invariata
-- ---------------------------------------------------------------------

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION, TABLE_ROWS
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('cint_sample_batches', 'cint_sample_batch_surveys', 'cint_exchange_invites', 'cint_survey_groups', 'cint_invites')
ORDER BY TABLE_NAME;

-- Altri controlli manuali (sola lettura):
-- SHOW CREATE TABLE `cint_exchange_invites`;
-- SELECT * FROM `migrations` WHERE migration LIKE '2026_12_16_000001%' OR migration LIKE '2026_12_17_000001%';
--
-- Rollback (solo se necessario, nell'ordine per le FK; NON toccare cint_invites):
-- DROP TABLE IF EXISTS `cint_survey_groups`;
-- DROP TABLE IF EXISTS `cint_exchange_invites`;
-- DROP TABLE IF EXISTS `cint_sample_batch_surveys`;
-- DROP TABLE IF EXISTS `cint_sample_batches`;
-- DELETE FROM `migrations` WHERE migration IN ('2026_12_16_000001_create_cint_sample_tables', '2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites');
