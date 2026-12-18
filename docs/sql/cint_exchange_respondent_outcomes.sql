-- Cint Exchange - Feed Respondent Outcomes v2: storico dei messaggi e stato corrente per sessione.
-- PROPOSTA del 18/12/2026, DA NON ESEGUIRE senza approvazione. MySQL 5.7+, InnoDB.
-- Nessuna modifica alle tabelle esistenti, nessuna chiave esterna (cint_exchange_invites resta invariata).
-- Separate da accrediti (cint_exchange_invites.credit_*) e storico Millebytes (t_user_history): da qui non parte
-- nessun accredito o storno (CintRespondentOutcomeService).
-- CREATE TABLE senza IF NOT EXISTS: se una tabella esiste gia' lo script si ferma invece di proseguire con uno schema diverso.
--
-- Identificativi Cint (respondent_id, impronte) in ASCII binario: confronto esatto e indici compatti
-- (UNIQUE respondent_id + fingerprint = 192 byte, sotto il limite di 767 anche senza large prefix).
-- Date in UTC (CintClock), come le altre tabelle Cint Exchange.

-- 1. Registro dei messaggi ricevuti: una riga per contenuto distinto di una sessione.
--    Un retry identico non crea righe nuove: INSERT ... ON DUPLICATE KEY UPDATE receive_count / last_received_at.
--    Il contenuto del messaggio non si modifica mai; si aggiornano solo i campi del caso di verifica (review_*).
CREATE TABLE `cint_exchange_outcome_events` (
  `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `respondent_id`         VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `fingerprint`           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 del messaggio normalizzato',
  `received_at`           DATETIME NOT NULL,
  `last_received_at`      DATETIME NOT NULL,
  `receive_count`         INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'ricezioni identiche (retry Cint)',

  -- identificazione: invite_id solo se certa; claimed_invite_id = invito indicato dal MID, solo per indagine
  `identity_status`       VARCHAR(24) CHARACTER SET ascii NOT NULL,
  `invite_id`             BIGINT UNSIGNED NULL,
  `claimed_invite_id`     BIGINT UNSIGNED NULL,
  `survey_id`             BIGINT UNSIGNED NULL,
  `parent_session_id`     VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,

  -- esito comunicato
  `marketplace_status`    INT NOT NULL,
  `client_status`         INT NOT NULL,
  `category`              VARCHAR(24) CHARACTER SET ascii NOT NULL COMMENT 'complete, screenout, quota_full, quality_termination, other, unknown',
  `outcome`               TINYINT UNSIGNED NULL COMMENT '1 screenout, 2 completa, 3 quota piena, 4 qualita, 5 altro; NULL non finale',
  `is_final`              TINYINT(1) NOT NULL DEFAULT 0,
  `entry_date`            DATETIME NULL,
  `last_date`             DATETIME NULL,
  `revenue_value`         DECIMAL(16,9) NULL,
  `revenue_currency`      CHAR(3) CHARACTER SET ascii NULL,
  `buyer_id`              INT UNSIGNED NULL,
  `study_type`            VARCHAR(32) CHARACTER SET ascii NULL,

  -- confronto con la sessione
  `event`                 VARCHAR(16) CHARACTER SET ascii NOT NULL COMMENT 'new, update, out_of_order',
  `out_of_order`          TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'last_date anteriore al massimo gia ricevuto',
  `reconciliation`        VARCHAR(8) CHARACTER SET ascii NULL COMMENT 'positive, negative',
  `reconciliation_reason` VARCHAR(500) NULL,
  `decision`              VARCHAR(24) CHARACTER SET ascii NOT NULL COMMENT 'decisione proposta (CintRespondentOutcomeService::D_*)',

  -- caso di verifica manuale (solo per le decisioni in REVIEW_DECISIONS)
  `review_type`           VARCHAR(24) CHARACTER SET ascii NULL COMMENT 'complete_review, credit_review, reversal_review, outcome_conflict, order_review',
  `review_status`         TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 nessuno, 1 programmato, 2 da verificare, 3 verificato, 4 chiuso (accreditato da redirect), 5 sostituito',
  `review_due_at`         DATETIME NULL COMMENT 'completa dal solo webhook: ricezione + 10 minuti',
  `reviewed_at`           DATETIME NULL,
  `reviewed_by`           BIGINT UNSIGNED NULL COMMENT 'operatore CMS',
  `review_resolution`     VARCHAR(24) CHARACTER SET ascii NULL,
  `review_note`           VARCHAR(1000) NULL,

  `warnings`              VARCHAR(500) NULL,
  `payload`               TEXT NOT NULL COMMENT 'messaggio normalizzato in JSON, senza PID',

  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cxoe_respondent_fingerprint` (`respondent_id`, `fingerprint`),
  KEY `idx_cxoe_respondent_received` (`respondent_id`, `received_at`),
  KEY `idx_cxoe_invite` (`invite_id`),
  KEY `idx_cxoe_claimed_invite` (`claimed_invite_id`),
  KEY `idx_cxoe_review` (`review_status`, `review_due_at`),
  KEY `idx_cxoe_survey_received` (`survey_id`, `received_at`),
  KEY `idx_cxoe_received` (`received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC
  COMMENT='Cint Exchange: messaggi Respondent Outcomes v2 (storico)';

-- 2. Stato corrente di ogni sessione: l'ultimo messaggio ricevuto (anche se fuori ordine), con il massimo di
--    last_date per riconoscere i successivi fuori ordine. Aggiornato nella stessa transazione dell'INSERT nel registro,
--    con SELECT ... FOR UPDATE sulla riga della sessione (messaggi concorrenti della stessa sessione serializzati).
CREATE TABLE `cint_exchange_sessions` (
  `respondent_id`         VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `parent_session_id`     VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
  `identity_status`       VARCHAR(24) CHARACTER SET ascii NOT NULL,
  `invite_id`             BIGINT UNSIGNED NULL,
  `survey_id`             BIGINT UNSIGNED NULL,
  `marketplace_status`    INT NOT NULL,
  `client_status`         INT NOT NULL,
  `category`              VARCHAR(24) CHARACTER SET ascii NOT NULL,
  `outcome`               TINYINT UNSIGNED NULL,
  `is_final`              TINYINT(1) NOT NULL DEFAULT 0,
  `entry_date`            DATETIME NULL,
  `last_date`             DATETIME NULL COMMENT 'dell ultimo messaggio ricevuto',
  `max_last_date`         DATETIME NULL COMMENT 'piu recente ricevuto',
  `reconciliation`        VARCHAR(8) CHARACTER SET ascii NULL COMMENT 'ultima riconciliazione comunicata',
  `first_event_id`        BIGINT UNSIGNED NOT NULL,
  `last_event_id`         BIGINT UNSIGNED NOT NULL,
  `event_count`           INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'messaggi distinti',
  `out_of_order_count`    INT UNSIGNED NOT NULL DEFAULT 0,
  `open_review_event_id`  BIGINT UNSIGNED NULL COMMENT 'caso di verifica aperto o programmato (uno per sessione; il precedente diventa sostituito)',
  `created_at`            DATETIME NOT NULL,
  `updated_at`            DATETIME NOT NULL,

  PRIMARY KEY (`respondent_id`),
  KEY `idx_cxs_invite` (`invite_id`),
  KEY `idx_cxs_survey_category` (`survey_id`, `category`),
  KEY `idx_cxs_open_review` (`open_review_event_id`),
  KEY `idx_cxs_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC
  COMMENT='Cint Exchange: stato corrente delle sessioni Respondent Outcomes v2';
