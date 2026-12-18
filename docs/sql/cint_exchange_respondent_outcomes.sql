-- Cint Exchange - Feed Respondent Outcomes v2: storico dei messaggi e stato corrente per sessione.
-- Script DEFINITIVO per la produzione (schema millebytesdb), approvato il 18/12/2026. Esecuzione solo manuale.
-- MySQL 5.7+, InnoDB. Nessuna modifica alle tabelle esistenti, nessuna chiave esterna
-- (cint_exchange_invites e t_users restano invariate).
-- Separate da accrediti (cint_exchange_invites.credit_*) e storico Millebytes (t_user_history): da qui non parte
-- nessun accredito o storno (CintRespondentOutcomeService).
--
-- Identificativi Cint (respondent_id, impronte) in ASCII binario: confronto esatto e indici compatti
-- (UNIQUE respondent_id + fingerprint = 192 byte, sotto il limite di 767 anche senza large prefix).
-- Date in UTC (CintClock) con microsecondi: DATETIME(6), come normalizzate dal servizio ('Y-m-d H:i:s.uuuuuu').
-- Nessun dato personale: niente PID, user_id o email; l'iscritto si raggiunge solo tramite invite_id.
-- L'impronta (SHA-256 del messaggio normalizzato) include il PID: messaggi con PID diversi restano distinti,
-- ma il PID non e' recuperabile dall'impronta e non e' conservato in nessuna colonna.
--
-- Coerenza di cint_exchange_sessions.unresolved_review_count (casi con review_status 1 o 2):
-- - INSERT di un evento con caso di verifica: nella stessa transazione, sessione letta con SELECT ... FOR UPDATE
--   e contatore incrementato;
-- - ogni cambio di review_status: UPDATE condizionato dell'evento (WHERE id = ? AND review_status = <stato letto>)
--   e, nella stessa transazione e solo se l'UPDATE ha toccato una riga, contatore aggiornato di
--   CintRespondentOutcomeService::unresolvedDelta(da, a);
-- - il contatore e' ricalcolabile in ogni momento dal registro (query di controllo in fondo allo script).


-- ---------------------------------------------------------------------------------------------------------------------
-- 0. Verifiche preventive (eseguire e controllare PRIMA delle CREATE TABLE)
-- ---------------------------------------------------------------------------------------------------------------------

-- 0.1 Versione e schema: atteso 5.7.x o successiva, e una riga per millebytesdb.
SELECT VERSION() AS mysql_version;
SELECT SCHEMA_NAME, DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME
  FROM information_schema.SCHEMATA
 WHERE SCHEMA_NAME = 'millebytesdb';

-- 0.2 Le due tabelle NON devono esistere: atteso 0 righe. Se compaiono righe, fermarsi.
SELECT TABLE_NAME, ENGINE, CREATE_TIME
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = 'millebytesdb'
   AND TABLE_NAME IN ('cint_exchange_outcome_events', 'cint_exchange_sessions');

-- 0.3 Tabelle collegate (senza FK) presenti con i tipi attesi: atteso
--     cint_exchange_invites.id = bigint unsigned, t_users.id = int.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = 'millebytesdb'
   AND ((TABLE_NAME = 'cint_exchange_invites' AND COLUMN_NAME = 'id') OR (TABLE_NAME = 't_users' AND COLUMN_NAME = 'id'));

-- 0.4 InnoDB disponibile: atteso SUPPORT = YES o DEFAULT.
SELECT ENGINE, SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB';

-- Le CREATE TABLE non usano IF NOT EXISTS: se una tabella esistesse comunque, l'istruzione fallisce
-- invece di proseguire con uno schema diverso.


-- ---------------------------------------------------------------------------------------------------------------------
-- 1. Registro dei messaggi ricevuti: una riga per contenuto distinto di una sessione.
--    Un retry identico non crea righe nuove: INSERT ... ON DUPLICATE KEY UPDATE receive_count / last_received_at.
--    Il contenuto del messaggio non si modifica mai; si aggiornano solo i campi del caso di verifica (review_*),
--    e solo dall'operatore oppure dalla transizione automatica della completa programmata (1 -> 2 o 4).
--    Un nuovo messaggio non chiude, non sostituisce e non modifica i casi gia' aperti.
-- ---------------------------------------------------------------------------------------------------------------------
CREATE TABLE `millebytesdb`.`cint_exchange_outcome_events` (
  `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `respondent_id`         VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `fingerprint`           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 del messaggio normalizzato (PID incluso)',
  `received_at`           DATETIME(6) NOT NULL,
  `last_received_at`      DATETIME(6) NOT NULL,
  `receive_count`         INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'ricezioni identiche (retry Cint)',

  -- identificazione: invite_id solo se certa (MID + PID + survey corrispondenti);
  -- claimed_invite_id = invito indicato dal MID anche se non verificato, solo per indagine; il solo PID non associa
  `identity_status`       VARCHAR(24) CHARACTER SET ascii NOT NULL COMMENT 'matched, pid_only, pid_mismatch, survey_mismatch, invite_not_found, invite_not_sent, pid_missing, foreign, anonymous_documented, anonymous_unexpected, no_match',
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
  `entry_date`            DATETIME(6) NULL,
  `last_date`             DATETIME(6) NULL,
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
  `review_status`         TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 nessuno, 1 programmato, 2 da verificare, 3 verificato, 4 chiuso (accreditato da redirect)',
  `review_due_at`         DATETIME(6) NULL COMMENT 'completa dal solo webhook: ricezione + 10 minuti; altri casi: ricezione',
  `reviewed_at`           DATETIME(6) NULL,
  `reviewed_by`           INT NULL COMMENT 't_users.id (INT(11)), senza FK',
  `review_resolution`     VARCHAR(24) CHARACTER SET ascii NULL,
  `review_note`           VARCHAR(1000) NULL,

  `warnings`              VARCHAR(500) NULL,
  `payload`               TEXT NOT NULL COMMENT 'JSON con i soli PAYLOAD_FIELDS + pid_present: nessun PID, user_id o email',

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


-- ---------------------------------------------------------------------------------------------------------------------
-- 2. Stato corrente di ogni sessione: l'ultimo messaggio ricevuto (anche se fuori ordine), con il massimo di
--    last_date per riconoscere i successivi fuori ordine. Aggiornato nella stessa transazione dell'INSERT nel registro,
--    con SELECT ... FOR UPDATE sulla riga della sessione (messaggi concorrenti della stessa sessione serializzati).
--    I casi di verifica restano nel registro: qui il conteggio di quelli irrisolti (stato 1 o 2) e l'ultimo caso
--    aperto, senza mai sostituire i precedenti.
-- ---------------------------------------------------------------------------------------------------------------------
CREATE TABLE `millebytesdb`.`cint_exchange_sessions` (
  `respondent_id`         VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `parent_session_id`     VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
  `identity_status`       VARCHAR(24) CHARACTER SET ascii NOT NULL,
  `invite_id`             BIGINT UNSIGNED NULL COMMENT 'solo se identificata con certezza',
  `survey_id`             BIGINT UNSIGNED NULL,
  `marketplace_status`    INT NOT NULL,
  `client_status`         INT NOT NULL,
  `category`              VARCHAR(24) CHARACTER SET ascii NOT NULL,
  `outcome`               TINYINT UNSIGNED NULL,
  `is_final`              TINYINT(1) NOT NULL DEFAULT 0,
  `entry_date`            DATETIME(6) NULL,
  `last_date`             DATETIME(6) NULL COMMENT 'dell ultimo messaggio ricevuto',
  `max_last_date`         DATETIME(6) NULL COMMENT 'piu recente ricevuto',
  `reconciliation`        VARCHAR(8) CHARACTER SET ascii NULL COMMENT 'ultima riconciliazione comunicata',
  `first_event_id`        BIGINT UNSIGNED NOT NULL,
  `last_event_id`         BIGINT UNSIGNED NOT NULL,
  `event_count`           INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'messaggi distinti',
  `out_of_order_count`    INT UNSIGNED NOT NULL DEFAULT 0,
  `unresolved_review_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'casi con review_status 1 o 2, aggiornato nella stessa transazione del registro',
  `last_review_event_id`  BIGINT UNSIGNED NULL COMMENT 'ultimo caso aperto (i precedenti restano aperti nel registro)',
  `created_at`            DATETIME(6) NOT NULL,
  `updated_at`            DATETIME(6) NOT NULL,

  PRIMARY KEY (`respondent_id`),
  KEY `idx_cxs_invite` (`invite_id`),
  KEY `idx_cxs_survey_category` (`survey_id`, `category`),
  KEY `idx_cxs_unresolved` (`unresolved_review_count`),
  KEY `idx_cxs_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC
  COMMENT='Cint Exchange: stato corrente delle sessioni Respondent Outcomes v2';


-- ---------------------------------------------------------------------------------------------------------------------
-- 3. Controlli dopo la creazione (sola lettura)
-- ---------------------------------------------------------------------------------------------------------------------

-- 3.1 Atteso 2 righe, ENGINE = InnoDB.
SELECT TABLE_NAME, ENGINE, ROW_FORMAT, TABLE_COLLATION
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = 'millebytesdb'
   AND TABLE_NAME IN ('cint_exchange_outcome_events', 'cint_exchange_sessions');

-- 3.2 Coerenza del contatore dei casi irrisolti: atteso 0 righe (anche in seguito, come controllo periodico).
SELECT s.respondent_id, s.unresolved_review_count, COUNT(e.id) AS unresolved_in_log
  FROM `millebytesdb`.`cint_exchange_sessions` s
  LEFT JOIN `millebytesdb`.`cint_exchange_outcome_events` e
         ON e.respondent_id = s.respondent_id AND e.review_status IN (1, 2)
 GROUP BY s.respondent_id, s.unresolved_review_count
HAVING s.unresolved_review_count <> COUNT(e.id);
