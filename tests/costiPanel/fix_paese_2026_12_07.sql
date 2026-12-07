-- =====================================================================
-- Pulizia anagrafica ricerche per la pagina Costi (2026-12-07)
-- Tabella: t_panel_control. Ogni UPDATE cambia la riga solo se ha ancora
-- il valore vecchio: si puo' rilanciare senza effetti (0 righe la 2a volta).
-- Eseguire identico in locale e in produzione.
-- =====================================================================

START TRANSACTION;

-- 1) "Uk" -> "Regno Unito" (tutti gli anni) ......................... atteso: 39
UPDATE t_panel_control SET paese = 'Regno Unito' WHERE paese = 'Uk';

-- 2) Nazione vuota, ricerche Interactive -> Italia ................... atteso: 21
UPDATE t_panel_control SET paese = 'Italia'
WHERE (paese IS NULL OR TRIM(paese) = '')
  AND (prj, sur_id) IN (
    ('RCK','R2401027'), ('ATN','R2404061'), ('FER','R2404071'), ('PRO','R2405076'),
    ('COS','R2406084'), ('ATN','R2407103'), ('FER','R2407110W2'), ('IPS','R2409123'),
    ('COS','R2501001IT'), ('LME','R2403049'), ('FER','R2501013'), ('PAR','R2501020'),
    ('ABO','R2405075ITW2'), ('FER','R2501053CA'), ('BRS','R2504085'), ('ABO','R2505090'),
    ('FER','R2507122'), ('LMI','R2506111'), ('RSM','R2507147PS'), ('FER','R2511175'),
    ('BRS','R2511174')
  );

-- 3) Nazione vuota -> Spagna ......................................... atteso: 1
UPDATE t_panel_control SET paese = 'Spagna'
WHERE (paese IS NULL OR TRIM(paese) = '') AND (prj, sur_id) IN (('AMP','R2405079'));

-- 4) "Altro" -> nazione reale ........................................ atteso: 34
UPDATE t_panel_control SET paese = 'Polonia' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('HAI','R2404064PL'), ('ABO','R2405075PL'), ('STR','R2409128P'), ('ABO','R2405075PLW2'),
    ('HAI','R2404124PL'), ('HAI','R2501041PL'), ('STR','R2501052PL'), ('ABO','R2505090PL'),
    ('ABO','R2505090PLW2'));                                              -- 9
UPDATE t_panel_control SET paese = 'Brasile' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('FER','R2406087'), ('FER','R2406097'), ('FER','R2409127'), ('FER','R2501008'),
    ('FER','R2507142'), ('FER','R2508151'), ('FER','R2510165'));          -- 7
UPDATE t_panel_control SET paese = 'Olanda' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('ABO','R2405075NLW2'), ('FER','R2501031NL'), ('ABO','R2505090NL'), ('ABO','R2505090NLW2')); -- 4
UPDATE t_panel_control SET paese = 'Messico' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('FER','R2409131'), ('FER','R2409132'), ('FER','R2501042'), ('FER','R2505088'));  -- 4
UPDATE t_panel_control SET paese = 'Stati Uniti' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('BRS','R2501016US'), ('AMP','R2504077'));                           -- 2
UPDATE t_panel_control SET paese = 'Canada' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('AMP','R2509158'), ('AMP','R2509158B'));                            -- 2
UPDATE t_panel_control SET paese = 'Arabia Saudita' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('BRS','R2402040'), ('BRS','R2402040V2'));                           -- 2
UPDATE t_panel_control SET paese = 'Belgio' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('FER','R2501031BL'), ('ABO','R2405075NL'));                         -- 2 (R2405075NL = "Aboca_Tracking_BEL")
UPDATE t_panel_control SET paese = 'India' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('FER','R2405081'));                                                 -- 1
UPDATE t_panel_control SET paese = 'Turchia' WHERE paese = 'Altro' AND (prj, sur_id) IN (
    ('FER','R2506120'));                                                 -- 1

-- 5) Complete segnate Interactive in ricerche estere: sono esterne ... atteso: 3
--    (ricerche chiuse, stato = 1: fieldControl non le ricalcola piu')
UPDATE t_panel_control
SET complete_ext = complete_ext + complete_int, complete_int = 0
WHERE complete_int > 0 AND (prj, sur_id) IN (
    ('ABO','R2505091ES'), ('FER','R2505088'), ('STR','R2509164GE'));

COMMIT;

-- Lasciate invariate (Da lista Costa, escluse comunque dai conteggi, forse multicountry):
--   COS/R2408122 (vuota), COS/R2506103 (Altro), COS/R2407107 (Altro)

-- Verifica dopo l'esecuzione (dal 2024 devono restare solo le 3 Costa):
-- SELECT prj, sur_id, paese, description FROM t_panel_control
-- WHERE YEAR(sur_date) >= 2024 AND (paese IS NULL OR TRIM(paese) = '' OR paese IN ('Altro','Uk'));
