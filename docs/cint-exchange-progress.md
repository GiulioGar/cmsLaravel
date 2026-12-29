# Cint Exchange — stato di avanzamento

**Collaudo e pubblicazione (28/12/2026): `docs/cint-exchange-collaudo.md`**, con impedimenti e query di controllo.

Ultimo aggiornamento: 17/12/2026 (tabella inviti rinominata in `cint_exchange_invites`, nuovo SQL di produzione). Documento per riprendere il lavoro senza ripetere le analisi.

> **Stato.** I campioni si **preparano e si prenotano** (tabelle Cint, solo in locale), ma **nessun invito parte**:
> non esistono ancora link personalizzati, CSV/Copia, conferma d'invio, esiti o accredito Bytes. Non si scrive nulla sugli
> utenti né sulle tabelle del Campionamento tradizionale.
>
> **17/12/2026 — conflitto di nome risolto.** In `millebytesdb` il nome `cint_invites` appartiene alla **vecchia integrazione
> Cint** (MyISAM, `id` varchar(999), `member_id`, `project_id`, `survey_url`, 1,2 milioni di righe 2023-2024), da non toccare.
> La tabella inviti di Cint Exchange si chiama ora **`cint_exchange_invites`**. In produzione nessuna delle quattro tabelle
> esiste (verificato dall'utente il 17/12): va eseguito il nuovo
> `tests/cintExchange/create_cint_exchange_tables_2026_12_17.sql`. Anche `t_user_info.pid` NON è un PID Cint (token push).

### Firma SHA-1: algoritmo documentato e verificato (29/12/2026)
- Documentazione ufficiale pubblica: https://help.cint.com/docs/fr/sha-1-hashing. Vale sia per gli Entry Link sia per i redirect di
  ritorno: HMAC-SHA1 dell'URL completo fino al `&` prima di `hash=` compreso, Base64 URL-safe senza padding.
- `CintEntryLinkSigner` e `CintRedirectVerifier` erano già conformi: **nessuna modifica alla logica**. I due esempi ufficiali
  coincidono, ricontrollati anche con openssl. `verify()` ammette solo i nostri endpoint: l'esempio ufficiale di redirect è verificato
  sulla firma, il percorso completo su un nostro URL fittizio firmato con openssl e la chiave d'esempio di Cint.
- **Blocchi invariati**: `SIGNATURE_SCHEME_CONFIRMED` e `CintManualCreditService::ENABLED` restano `false` fino al collaudo di un
  redirect effettivo, che deve confermare Hash Key dell'account, nome del parametro (`hash` è il predefinito, personalizzabile da
  Cint) e URL ricevuto identico a quello firmato.
- Test: `tests/Unit/CintSha1OfficialExampleTest.php` (5).

### Comando della sottoscrizione Respondent Outcomes v2 (28/12/2026, mai eseguito contro Cint)
- `php artisan cint-exchange:outcomes-subscription payload|show|create` (`create` richiede `--confirm`). Separato da
  `cint-exchange:subscription` (Opportunities), non modificato. Indirizzo da `CINT_EXCHANGE_OUTCOMES_CALLBACK_URL`: solo HTTPS e
  solo `webhook_outcomes.php`, mai il CMS.
- La POST di Cint sostituisce la sottoscrizione esistente: `create` fa prima la GET e invia la POST **solo** se l'assenza è certa
  (HTTP 404, oppure JSON `null`, `{}` o `[]`). Sottoscrizione diversa o risposta non riconosciuta: si ferma. Identica: nessuna modifica.
  Dopo la POST rilegge e confronta indirizzo e filtro. Nessuna opzione per sostituire o eliminare.
- GET senza sottoscrizione: **404 "suppliercode not found"**, confermato da Cint (Rina, email del 10/12/2026). È già il caso "assente" di `state()`.
  Un Supplier Code errato nel `.env` potrebbe dare la stessa risposta: controllarlo prima di `create`.
- Tra GET e POST resta un intervallo minimo in cui un altro sistema potrebbe creare una sottoscrizione: Cint non offre una POST condizionata.
- Test: `tests/Feature/CintExchangeOutcomesSubscriptionCommandTest.php` (10).

### Conferma invio dei campioni (28/12/2026, `CintSampleBatchService::confirmSent`)
- `POST /cintExchange/campioni/{id}/conferma-invio` con `conferma` obbligatoria; pulsante «Conferma invio» solo per i campioni
  esportati (stato 2). **Non invia email**: abilita gli inviti e va usata **immediatamente prima** dell'invio con il mailer.
- Una transazione con il campione bloccato: stato 2 → 3 e stessa data UTC in `sent_at` del campione e di tutti gli inviti.
  Seconda conferma: 409, nessuna data riscritta. Dopo la conferma niente nuova esportazione né annullamento.
- Rifiutati senza modifiche: campione non esportato, annullato o scaduto; numero di inviti diverso da `invites_count`; date
  d'invio, esiti o accrediti già presenti; incentivo mancante. Survey chiuse: solo avviso.
- Gli iscritti risultano invitati dalla conferma, anche se poi le email non vengono inviate: la conferma non si annulla.
- L'operatore è registrato solo nel log del CMS: non esiste una colonna dedicata.
- Prima della conferma i link sono rifiutati; la validità (`CINT_EXCHANGE_INVITE_VALID_HOURS`, 168 ore) parte dalla conferma.
- Test: 7 in `tests/Feature/CintExchangeSampleExportTest.php`.

## Riepilogo al 16/12/2026

### Funzionalità completate
| Area | Stato |
|---|---|
| Feed Opportunities (webhook, firma, salvataggio) | in produzione (commit precedenti) |
| Pagina Opportunità: tabella/schede, filtri ridotti (cerca, stato, campionabilità, durata massima), selezione multipla, modale | completata |
| Matching cinque qualificazioni + quote (`SurveyMatcher`) | completato |
| Incentivo iscritti (`IncentiveCalculator`) con parametri modificabili da Configurazione (`IncentiveSettings`, JSON) | completato |
| Esclusioni dallo storico (`InviteExclusions`, `InviteHistoryLoader`): riservati, stessa survey, survey group, 2 inviti/24 h, intervallo 4 h | completato (sola lettura) |
| Fabbisogno di inviti (`InviteDemandPlanner`) | completato |
| Distribuzione massiva (`SampleDistributor`) + soglia di rendimento, fabbisogno realistico, sottoquote non verificabili | completato |
| Simulazione dalla pagina (automatica / selezione) | completata |
| Preparazione, elenco, dettaglio, annullamento e scadenza lazy dei campioni (`CintSampleBatchService`) | completata |
| Riepilogo iscritti della simulazione (bacino / già riservati / nuove assegnazioni / non assegnati né riservati) | completato (consolidamento) |
| Convenzione temporale UTC + visualizzazione Europe/Rome (`CintClock`) | completata (consolidamento) |

### Collaudi effettuati
- **Automatici**: 193 test Cint verdi (`php vendor/bin/phpunit --filter Cint`, PHP 7.4, schemi usa e getta `cms_cintx_*`).
- **Su dati locali reali** (transazione annullata, nessun dato rimasto): preparazione in 4,7 s, picco effettivo 71 MB con
  `memory_limit` 128M, 18.076 prenotazioni con UID tutti diversi su 46 opportunità; simulazione successiva: 0 nuove assegnazioni.
- **Manuale nel browser (operatore, 16/12/2026)**: creazione del campione, blocco delle prenotazioni nelle simulazioni
  successive, dettaglio, annullamento, scadenza (forzata con `UPDATE ... SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE`)
  e successiva liberazione degli iscritti: **tutto corretto**. Emersi e risolti: riepilogo dei "liberi" che comprendeva i
  riservati; orari mostrati in UTC.

### Decisioni definitive (modello economico e distribuzione)
- **Incentivo**: 1.000 Bytes = 1 €; percentuale dell'RPI in euro (**25%** di default; in locale **12%** per scelta voluta),
  arrotondamento per difetto a 10 Bytes, minimo 100 (sotto = opportunità esclusa), massimo 1.000; modificabili da Configurazione.
  L'incentivo concordato si congela nello snapshot del campione.
- **Fabbisogno**: clic **7,5%**, prescreener **80%**, conversione globale Cint; prima tranche 50%, poi 100% del residuo;
  max 1.000 inviti per survey; esplorativi 50; 4 h tra tranche; storico affidabile da 20 ingressi.
- **Distribuzione**: greedy per ricavo residuo per invito; iscritti meno contesi e contattati meno di recente per primi;
  una survey per iscritto; tetti proporzionali sulle sottoquote; soglia **2 € ogni 1.000 inviti** (0 = disattivata,
  esplorativi esenti); sottoquote non verificabili e rilevanti = opportunità esclusa.
- **Frequenza**: intervallo minimo **4 h**, massimo **2** inviti Cint in 24 h; prenotazione **60 min**; nessun cron.
- Algoritmo e parametri **congelati** per questa fase: si ricalibrano solo con gli esiti reali.

### Analisi RPC e SystemConversion (concluse, non adottate)
- **RPC/RPI**: nel Feed RPC / RPI coincide esattamente con la conversione Cint: non porta informazione nuova. Usarlo come
  stima equivale a un prescreener al 100%. **Non adottato**: resta il prescreener 80% configurabile, da calibrare con gli esiti.
- **SystemConversion** (GET diagnostico `Supply/v1/SurveyStatistics/All/6942/Global/Trailing`): risponde (HTTP 200, 37.789
  record) ma è inaffidabile: arrotondata a 2 decimali, valori negativi, copertura limitata alle ultime 12 h, API Supply Classic
  in dismissione. **Non integrato**; nessuna sottoscrizione o configurazione modificata.

### Convenzione temporale (`CintClock`)
- Laravel gira in **UTC** (`config app.timezone`), MySQL locale in ora di sistema (`@@time_zone = SYSTEM`, Europe/Berlin = ora
  italiana). Le date Cint sono **DATETIME in UTC**, scritte con `CintClock::sql()` (`gmdate`, indipendente dal fuso di PHP) e
  confrontate con parametri calcolati in PHP: **nessuna query Cint usa `NOW()`**. Vale per creazione, scadenza, annullamento e
  chiusura dei campioni, prenotazioni attive (`expires_at > ora UTC`), `sent_at` dello storico, finestra mobile delle 24 h e
  intervallo minimo.
- `t_user_invites.updated_at` è **DATETIME** (nessun `ON UPDATE`), scritto dal Campionamento tradizionale
  (`CampionamentoController`, `INSERT ... ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)`) con `now()` di Laravel,
  quindi **UTC**: `CintClock::timestamp()` lo interpreta come UTC.
- All'operatore tutti gli orari Cint (scadenza, creazione, chiusura, ultima modifica dell'incentivo, ora di calcolo, ultimo
  aggiornamento del Feed, schede e modale) si mostrano in **Europe/Rome** con ora legale (`CintClock::display()`).
- Nessuna modifica alla configurazione globale di Laravel, di MySQL o alle funzioni tradizionali.
- **Ambiguità segnalate (nessuna conversione applicata)**: (1) in locale `t_user_invites` contiene solo date del 16/03/2026
  (50.406 righe aggiornate tra 14:39 e 15:16, compatibili con una ricostruzione) e la colonna `last_rebuild` non è scritta da
  questo repository: se in produzione esistesse un altro scrittore in ora italiana, l'intervallo risulterebbe **più lungo** di
  1–2 h (prudente, mai più corto). Verifica in sola lettura in produzione subito dopo un campionamento tradizionale:
  `SELECT MAX(updated_at), UTC_TIMESTAMP(), NOW() FROM t_user_invites;`. (2) `cint_exchange_surveys` usa TIMESTAMP (Feed):
  il valore UTC viene interpretato dalla sessione MySQL come ora locale; in lettura torna identico, ma un orario UTC che cade
  nell'ora "saltata" del passaggio all'ora legale verrebbe spostato di un'ora (solo l'orario di aggiornamento mostrato).

### Riprendere da un altro PC
1. `git pull` su `main`; PHP 7.4 (in locale `C:\php74\php.exe`), `composer install`.
2. Ripristinare le configurazioni locali escluse da Git (sotto).
3. Database locale: `php artisan migrate` esegue solo le migration Cint mancanti (`2026_12_10_000001`, `2026_12_16_000001` e
   `2026_12_17_000001`, che rinomina in `cint_exchange_invites` la tabella creata dalla prima versione e ignora quella legacy);
   in alternativa lo SQL di produzione (sotto). Controllare con `php artisan migrate:status`.
4. `php vendor/bin/phpunit --filter Cint` (557 test; crea e cancella schemi `cms_cintx_*`, servono i permessi CREATE DATABASE).
5. Browser: Cint Exchange › Opportunità → "Simula campione automatico" → "Prepara campione" → "Campioni".

### Configurazioni locali escluse da Git (da ripristinare a parte)
- `.env`: `CINT_EXCHANGE_API_URL`, `_API_KEY`, `_SUPPLIER_CODE`, `_HASH_KEY`, `_COUNTRY_LANGUAGE_ID`, `_CALLBACK_URL`,
  `_RATE_USD_EUR` (senza default: senza cambio gli RPI in USD non sono valutabili). Facoltativi con default in
  `config/cint_exchange.php`: `_INTERVAL_HOURS`, `_MAX_INVITES_24H`, `_RESERVATION_MINUTES`, `_INCENTIVE_*`, `_CLICK_RATE`,
  `_PRESCREENER_PASS_RATE`, `_*_TRANCHE_*`, `_MAX_INVITES_PER_SURVEY`, `_EXPLORATORY_INVITES`, `_MIN_RELIABLE_ENTRANTS`,
  `_PENDING_WINDOW_HOURS`, `_MIN_MARGIN_PER_1000`. Modello in `.env.example` (senza segreti).
- `storage/app/cint_exchange/settings.json` (ignorato da `storage/app/.gitignore`): parametri salvati dalla Configurazione
  (in locale incentivo 12%, soglia 2 €). Senza file valgono i valori `.env`/config; si ricrea salvando dalla Configurazione.
- Cache Laravel delle chiavi pubbliche del webhook (si rigenera da sola); dati del Feed in `cint_exchange_surveys` (arrivano dal
  webhook di produzione: in un nuovo ambiente locale vanno copiati dal DB, non sono in Git).

### SQL delle quattro tabelle
- Migration `database/migrations/2026_12_16_000001_create_cint_sample_tables.php` (crea `cint_exchange_invites`) +
  `2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites.php` (schemi locali della prima versione: RENAME solo se
  `cint_invites` ha la struttura Exchange; legacy ignorata; schemi ambigui = eccezione; `down()` vuota).
- **Produzione: tabelle NON ancora create** (verificato il 17/12; lo SQL del 16/12 è stato eliminato). Codice del commit
  `1da910f3` NON ancora distribuito in produzione.
- Produzione: `tests/cintExchange/create_cint_exchange_tables_2026_12_17.sql` (MySQL 5.7, InnoDB, NON idempotente di proposito:
  CREATE senza `IF NOT EXISTS`; registra le due migration). Procedura:
  1. aprire `millebytesdb` in phpMyAdmin (non la vista information_schema) ed eseguire lo script una sola volta;
  2. i controlli iniziali fermano tutto PRIMA di creare tabelle con `#1062 Duplicate entry 'STOP_...'` se: database
     sbagliato, `t_user_info.user_id` non `latin1_swedish_ci`, una delle 4 tabelle già presente, `cint_invites` senza
     `member_id` (non legacy), tabella `migrations` assente;
  3. verificare con la SELECT finale (4 tabelle InnoDB + `cint_invites` MyISAM invariata) e `php artisan migrate:status`.
  Prima dello SQL la pagina in produzione funziona: simulazione con il solo intervallo su `t_user_invites`, preparazione disabilitata.
- Schema: vedi [Campioni multipli: schema](#campioni-multipli-schema-16122026-eseguito-in-locale-e-in-produzione).

### Entry Link per survey (17/12/2026, `CintEntryLinkService`, nessuna UI)
- Prova reale autorizzata: **un solo POST** Create Link (OWS / tracking NONE, senza redirect) sulla survey 86470326, riuscito.
  LiveLink `https://www.samplicio.us/s/default.aspx?SID={GUID}&PID=`; TestLink con un **SID diverso** più FIRID, SUMSTAT, PID; RPI in USD.
  Senza redirect Cint applica quelli predefiniti dell'account, che puntano agli **script della vecchia integrazione**
  (`cint.millebytes.com/complete_it.php`, `quotafull_it.php`, `screenout_it.php`): **non invitare nessuno su quella survey** finché i redirect non sono decisi.
- `app/Services/CintExchange/CintEntryLinkService.php` (riusa `CintExchangeClient`):
  `getLink` (found / absent), `createLink` (redirect facoltativi), `ensureLink` (crea solo se la GET dice "does not exist"),
  `updateRedirects` (GET poi PUT `Supply/v1/SupplierLinks/Update`, conserva tipo e tracking, segnala `redirects_match`),
  `normalizeRedirects` (tutti e cinque, solo https assoluti), `parseEntryLink` (host samplicio.us, `/s/default.aspx`, un SID GUID).
- Esiti distinti: `absent` solo con 404 + risposta Cint "does not exist" sulla lettura; `http_error` (non 2xx), `api_error`
  (2xx con ApiResult/ApiResultCode ≠ 0), `invalid_response` (JSON non Cint o link non valido), `connection_error`.
  Il risultato riporta `redirect_hosts`: il chiamante può rifiutare i redirect legacy. Nessuna credenziale né AccountCode nel risultato o nei log.
- Test: `tests/Feature/CintExchangeEntryLinkTest.php` (26 test, solo risposte simulate). Il PUT Update **non è mai stato provato dal vivo**.

### Firma degli Entry Link (17/12/2026, `CintEntryLinkSigner`)
- Documentazione ufficiale https://help.cint.com/docs/fr/sha-1-hashing (strumento: https://hash.lucidhq.engineering/): HMAC-SHA1 dell'intero URL UTF-8 **compreso il & finale** (aggiunto se manca),
  Base64 URL-safe senza padding (`+`→`-`, `/`→`_`, `=` rimosso), `hash=` come ultimo parametro.
- Chiave da `config('cint_exchange.hash_key')` (`CINT_EXCHANGE_HASH_KEY`); mai argomento di metodo, mai nelle eccezioni, nascosta a var_dump.
- Rifiuta: chiave mancante, URL non https / relativi / senza parametri / con frammento, spazi o controlli, UTF-8 non valido,
  parametri vuoti, URL già firmati (parametro `hash` in qualunque maiuscola o codifica), URL firmato oltre 2048 caratteri.
- Test: `tests/Unit/CintEntryLinkSignerTest.php` (14 test); valori attesi calcolati con .NET HMACSHA1 e openssl, non con PHP.
- Da fare: verifica dei redirect di ritorno, PID/MID per invito.

### Accredito Bytes (17/12/2026, `CintRewardService`, non collegato a redirect o webhook)
- Colonne su `cint_exchange_invites` (in produzione aggiunte a mano il 17/12; in locale e nei test con
  `2026_12_17_000002_add_credit_columns_to_cint_exchange_invites`, che non fa nulla se le colonne ci sono già):
  `credit_status` (0 non accreditato, 1 in elaborazione, 2 accreditato, 3 da verificare), `credit_started_at`, `credited_at`,
  `history_id` UNIQUE, indice `cx_invites_credit_status (credit_status, credit_started_at)`.
  Verifica in produzione, sola lettura: `tests/cintExchange/check_credit_columns_2026_12_17.sql`.
- `credit()` accredita solo un invito inviato con `outcome = 2` (completa già verificata da chi registra l'esito), con i Bytes di
  `cint_sample_batch_surveys.incentive_bytes` del suo batch. Mai `t_respint`, mai le tabelle Cint legacy.
- Utente bannato (`t_user_info.active = 8`) o incentivo non configurato per (batch, survey), 18/12: nessun Byte, l'invito passa da 0 a 3 (da verificare) con un UPDATE condizionale. Incentivo configurato a 0: nessuna scrittura.
- Un nuovo tentativo di accredito parte solo con `credit_status = 0`: 1, 2 e 3 non incrementano mai il saldo.
- Sequenza (t_user_info e t_user_history sono MyISAM, nessun rollback): acquisizione 0→1 con UPDATE condizionale in
  autocommit (rifiutata dentro una transazione aperta) → `points = (@prev := COALESCE(points,0)) + bytes` in una sola istruzione
  → riga `t_user_history` (`interview_complete_cint`, `event_info` "Interview Complete Cint Exchange", `prev_level`/`new_level`,
  `codice` `CINTX_SURVEY_<survey>`, `codice2` `CINTX_INVITE_<id invito>`) → 1→2 con `credited_at` e `history_id`.
- Qualsiasi errore dopo l'acquisizione: stato 3 + `Log::error` con livelli, history_id e chiave invito; mai riaccreditato in automatico.
  Processo interrotto: resta 1, `markStaleAsReview(15)` lo porta a 3. `pendingReview()` elenca gli inviti da verificare.
- Test: `tests/Feature/CintExchangeRewardTest.php` (25 test, schema isolato InnoDB + MyISAM con la struttura reale di `t_user_history`):
  accredito, saldi NULL/negativi, rifiuti senza scritture, chiamate ripetute, 8 processi paralleli sullo stesso invito
  e su 16 inviti dello stesso utente (catena prev/new esatta), guasti reali con trigger SIGNAL e tabelle rinominate.
  Le mutazioni "acquisizione non esclusiva" e "saldo letto e riscritto" fanno fallire i test di concorrenza.

### PID e MID (17/12/2026, `CintInviteIdentity`, non ancora usati nei link)
- PID = `MB1_` + HMAC-SHA256 esadecimale minuscolo di `user_id` (68 caratteri), chiave dedicata `CINT_EXCHANGE_PID_KEY`
  (`config('cint_exchange.pid_key')`, almeno 32 caratteri, rifiutata se uguale alla Hash Key). **Permanente**: cambiarla cambia tutti i PID.
  `user_id` normalizzato in maiuscolo (latin1_swedish_ci lo tratta così); spazi, controlli e non ASCII rifiutati.
  Non reversibile: `verifyPid()` a tempo costante. `t_user_info.pid` (token push) non usato.
- MID = `CX1_` + `cint_exchange_invites.id` decimale (max 24 caratteri); `inviteIdFromMid()` restituisce l'ID come **stringa**
  (BIGINT UNSIGNED fino a 18446744073709551615, nessun int/float), null per zeri iniziali, segni, spazi, prefisso diverso, oltre il massimo.
- Solo `[A-Za-z0-9_]`, entro i 128 caratteri Cint. Il MID non è firmato: l'autenticità dei ritorni va verificata con la firma Cint.
- Test: `tests/Unit/CintInviteIdentityTest.php` (18 test; PID attesi calcolati con .NET HMACSHA256).

### Entry Link individuale (17/12/2026, `CintEntryLinkBuilder`, non collegato a CSV né redirect)
- Dal LiveLink (validato con `CintEntryLinkService::parseEntryLink`, PID vuoto sostituito) compone
  `SID … &PID=MB1_… &MID=CX1_<invito> &cint_email=<sha256> [&<question_id>=<precode>…] &hash=…` e lo firma con `CintEntryLinkSigner`.
- `cint_email` (doc Cint generating-api-entry-links): trim degli spazi, minuscolo; per **gmail.com e googlemail.com** tolti i punti e il
  `+suffisso` della parte locale (googlemail.com **non** diventa gmail.com: la doc non lo dice); UTF-8, SHA-256 esadecimale minuscolo.
  Email in chiaro mai nel link. Esempio ufficiale `example@cint.com` → `a4bb8623…` verificato.
- Qualificazioni facoltative: solo `SurveyMatcher::SUPPORTED` (42, 43, 12423, 12425, 12429) con precode numerici, nella forma di
  `SurveyMatcher::profileValues()`; null/vuoti omessi (mai inventati), una risposta multipla = un parametro per opzione, ordine per question_id.
- Rifiuta LiveLink con PID valorizzato, MID, cint_email, MAID, hash o qualificazioni già presenti (anche il TestLink); link firmato oltre **1999** caratteri.
- Non gestiti: MAID (la doc lo dice obbligatorio ma da omettere se non disponibile), domande "dummy"/SEL non calcolate.
- Test: `tests/Unit/CintEntryLinkBuilderTest.php` (23 test; hash e firme attesi calcolati con .NET).

### Verifica dei redirect di ritorno (17/12/2026, `CintRedirectVerifier`; schema documentato e verificato il 29/12/2026, collaudo reale da fare)
- Schema documentato da Cint (vedi "Firma SHA-1" in alto), uguale agli Entry Link: HMAC-SHA1 con la Hash Key dell'URL ricevuto fino al `&`
  prima di `hash=` compreso, Base64url, hash ultimo. I redirect dell'account non contengono `hash`: lo aggiunge Cint.
  **Prima di qualsiasi accredito serve il collaudo di un redirect effettivo.**
  `SIGNATURE_SCHEME_CONFIRMED = false` e ogni risultato riporta `signature_scheme_confirmed = false`.
- Solo `https://cint.millebytes.com/{complete_it,screenout_it,quotafull_it}.php` (host, schema e path esatti); URL verificato così
  come ricevuto, senza decodifica né riordino. Rifiuti: firma mancante, duplicata (anche `HASH`, `%68ash`), non ultima, malformata
  o diversa; `pid`, `mid`, `survey_id`, `marketplace_status`, `client_status` mancanti, duplicati o non validi (valori senza codifica %).
  Dati restituiti solo dopo la verifica; `verifyPidForUser()` confronta il PID con lo user_id dell'invito. Log: motivo, endpoint, lunghezza.
- screenout_it.php riceve Default, Failure e QualityTermination: l'endpoint da solo non distingue questi esiti.
- Test: `tests/Unit/CintRedirectVerifierTest.php` (22 test).
- Gli script legacy in `tests/cintExchange/redirections/` (non versionati) non verificano firme, leggono `user_id`/`prj`
  e contengono le credenziali del database in chiaro: non vanno committati.

### Classificazione degli esiti (17/12/2026, `CintOutcomeClassifier`, non collegato)
- Fonti: cint-exchange-response-codes, client-response-codes-2, collecting-data-from-redirects (colonna **Standalone**, integrazione Feed).
- `marketplace_status` ([%InitialStatus%]) = 3 → esito da `client_status` ([%ClientStatus%]); altrimenti esito del pre-screener e
  `client_status` deve essere `-1` (Never reached client). Ogni codice ha il suo redirect Standalone, e l'endpoint deve corrispondere:
  Success → complete_it, Over quota → quotafull_it, Failure / Quality termination / Default → screenout_it.
- Completa **solo** con 3 + 10 + complete_it (mai il solo endpoint). Proof complete (70) = altro. Adjusted to complete (11), codici
  non finali, None/N/A, Financial termination (50), codici sconosciuti, endpoint incoerente o survey diversa dall'invito → sconosciuto, nessun accredito.
- Outcome interni: **2 = completa** (già in uso); confermati (18/12) 1 screenout, 3 quota piena, 4 terminazione per qualità, 5 altro; sconosciuto = NULL.
- `credit_authorized` sempre false finché `CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED` è false.
- Il verificatore ora accetta `-1` negli stati (documentato). La doc conferma che Cint aggiunge `hash` a tutti i redirect con la secret key;
  la stringa firmata resta non documentata pubblicamente.
- **Segnalazione:** i redirect dell'account usano `survey_id=[%RSFN%]`, la documentazione attuale indica `[%TSFN%]` (Targeted Survey
  Fielding Number = numero della survey). Finché non è chiarito, `survey_id` va confrontato con la survey dell'invito (`classifyVerified`).
- Test: `tests/Unit/CintOutcomeClassifierTest.php` (21 test, tutte le combinazioni: solo complete/3/10 accreditabile).

### Registrazione degli esiti (18/12/2026, `CintOutcomeService`, non collegato)
- Numerazione outcome **confermata**: 1 screenout, 2 completa, 3 quota piena, 4 terminazione per qualità, 5 altro; sconosciuto non si registra.
- URL dei tre redirect su cint.millebytes.com confermati (complete_it, screenout_it, quotafull_it).
- `handleRedirect($url)`: verifica (CintRedirectVerifier) → invito dal MID: esiste, inviato, stessa survey, PID dell'utente
  dell'invito (CintInviteIdentity) → classificazione (CintOutcomeClassifier) → **blocco** → `UPDATE … WHERE outcome IS NULL`
  → per una completa autorizzata `CintRewardService::credit()` (idempotente; riprende anche un accredito mancato).
- Stati: recorded, duplicate, conflict, blocked, unrecognized, rejected, error. Esiti contrastanti: mai sovrascritti, nessuno storno,
  solo warning a log (nessuna colonna per segnalarli in modo persistente).
- **Blocco:** finché `CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED` è false il servizio risponde `blocked` senza scrivere né accreditare.
  Nessun interruttore da config, .env o richiesta; i test aprono il blocco solo con una sottoclasse di test.
- Log senza URL, PID, user_id o chiavi. Rifiutato dentro una transazione aperta.
- Test: `tests/Feature/CintExchangeOutcomeTest.php` (19 test, schema usa e getta, concorrenza con `tests/cintExchange/outcome_worker.php`).

### Ponte dei redirect (18/12/2026, `POST /api/cint-exchange/redirect`, non pubblicato)
- Gli script pubblici su cint.millebytes.com (complete_it / screenout_it / quotafull_it) inoltreranno al CMS, server to server,
  l'URL originale del redirect. Script legacy **non ancora modificati**.
- `CintExchangeRedirectController` → `RedirectBridgeAuthenticator` → `CintOutcomeService::handleRedirect()` (nessuna logica duplicata).
- Disattivato (404) senza `CINT_EXCHANGE_REDIRECT_BRIDGE_KEY` (≥ 32 caratteri, diversa da Hash Key, chiave PID e API Key),
  per metodi diversi da POST e per richieste non HTTPS. Limite `cint_redirect`: 600/minuto per IP. Body massimo 8 KB.
- Protocollo v1: body = URL del redirect byte per byte (`text/plain`);
  `X-Cint-Bridge-Timestamp` = secondi Unix; `X-Cint-Bridge-Signature` = `v1=` + hex di
  `HMAC-SHA256(chiave, "v1\n" . timestamp . "\n" . body)`. Finestra ±300 s. Un replay nella finestra è un duplicato (nessun doppio accredito).
- Risposta `{"status": ...}`: `credited` (+ `bytes`, `balance`), `already_processed`, `no_incentive`, `review`, `blocked`, `error`.
  HTTP: 200 esiti; 401 autenticazione/scadenza/integrità; 413 body troppo grande; 422 redirect non valido o esito non riconosciuto;
  404 se manca la chiave del ponte (endpoint non attivo); 503 se, con richiesta autentica, manca Hash Key o chiave PID; 500 errore interno. Gli errori non hanno dettagli; i log (canale cint_exchange) solo codici e ID.
- Finché la firma Cint non è confermata la risposta a un redirect valido è sempre `blocked`.
- Client di riferimento (da adattare negli script, URL ricostruito con host fisso e `REQUEST_URI` grezzo, mai rielaborato):
  ```php
  $url  = 'https://cint.millebytes.com' . $_SERVER['REQUEST_URI'];
  $ts   = (string) time();
  $sig  = 'v1=' . hash_hmac('sha256', "v1\n" . $ts . "\n" . $url, $bridgeKey);
  // POST HTTPS a <CMS>/api/cint-exchange/redirect, body $url, Content-Type text/plain,
  // header X-Cint-Bridge-Timestamp: $ts e X-Cint-Bridge-Signature: $sig, verifica del certificato attiva
  ```
- Test: `tests/Feature/CintExchangeRedirectBridgeTest.php` (21 test).

### Pagine pubbliche sostitutive (18/12/2026, `tests/cintExchange/redirect_public/`, non pubblicate)
- `complete_it.php`, `screenout_it.php`, `quotafull_it.php`: tre righe ciascuna, logica in `_bridge/MillebytesCintBridge.php`
  (cartella con `.htaccess` "Require all denied"). PHP 7.4, nessun database, niente t_respint né vecchia integrazione.
- URL originale = `https://cint.millebytes.com` + `REQUEST_URI` grezzo (host mai preso dalla richiesta); inoltro solo per GET.
- cURL: TLS verificato (peer + host), solo HTTPS, nessun redirect seguito, timeout di connessione 3 s e totale 8 s (configurabili).
- Configurazione protetta fuori dalla document root: `MILLEBYTES_CINT_BRIDGE_CONFIG` oppure `cint_bridge.config.php` nella cartella
  che contiene la document root; modello senza valori reali in `config.example.php` (rifiutato se usato così com'è).
- Bytes e saldo mostrati solo con HTTP 200 + `credited` + interi validi. Duplicato, in verifica, bloccato, errore del CMS, risposta
  inattesa o errore di rete: nessun accredito dichiarato.
- Stile Club Millebytes (marchio arancio a gradiente, pulsante a pillola, Lato/Open Sans dalla cartella `fonts/` esistente), responsive,
  CSS in linea: nessuno script, immagine o font esterno; `no-referrer` e CSP restrittiva, link solo a https://millebytes.com/.
- Log (error_log) solo codici brevi. I file legacy non sono stati toccati.
- Test: `tests/Feature/CintRedirectPublicPagesTest.php` (15 test; uno passa la richiesta del client nel vero endpoint Laravel,
  uno esegue gli script con un errore di rete reale verso una porta chiusa locale).

### Esclusione delle qualificazioni SEL (18/12/2026, `SurveyMatcher`)
- Profiling Guide Cint: le domande SEL (livello socio-economico) 199411–199414 e 200721–200737 sono "dummy" non calcolate da Cint;
  se non arrivano nell'Entry Link il rispondente viene terminato. Non le gestiamo (`SurveyMatcher::SEL_QUESTIONS`).
- `analyze()`: una SEL nelle qualificazioni o in **qualunque** quota (anche aperta e non limitante, che prima dava solo un avviso)
  rende il sondaggio non campionabile, con un motivo dedicato in testa ("Richiede qualificazioni SEL … QuestionID …") e senza
  doppioni generici; `sel_questions` nel risultato. Le altre qualificazioni non cambiano.
- Coerenza: lo stesso `analyze()` alimenta filtro "Campionabilità", dettaglio, simulazione del singolo sondaggio, simulazione automatica
  (`InviteDemandPlanner`) e generazione del campione (`SampleDistributor`). Nel dettaglio il criterio è marcato "non supportato (SEL)";
  la simulazione del singolo sondaggio mostra il motivo.

### Link pubblici individuali degli inviti (18/12/2026, `CintInviteAccessLink`, non collegato)
- `https://cint.millebytes.com/start.php?token=cxa1.<id invito>.<firma>`; firma = Base64url di HMAC-SHA256 con
  `CINT_EXCHANGE_ACCESS_LINK_KEY` (≥ 32 caratteri, diversa da Hash Key, chiave PID, chiave del ponte e API Key) su
  `cxa1|id|batch_id|survey_id|user_id|created_at`. Nel token solo l'ID dell'invito: nessun user_id, email o altro dato personale.
- Deterministico: stesso invito → stesso link a ogni esportazione (nessuna colonna o tabella nuova); invio, esito e accredito non lo cambiano.
  Un ID riassegnato a un altro invito non rende valido il vecchio link. Cambiare la chiave invalida tutti i link emessi.
- `url()`, `token()`, `urlFor()`, `urlsFor()` (una query, per le esportazioni), `validate()`, `validateUrl()` (solo la forma esatta),
  `parse()`. Sola lettura: nessuna modifica allo stato di invio. La validazione non decide se l'invito è ancora utilizzabile.
- `start.php` e collegamento al CSV: vedi sezioni successive.
- Test: `tests/Feature/CintInviteAccessLinkTest.php` (15 test).

### Accesso al sondaggio da start.php (18/12/2026, non pubblicato)
- `CintInviteStartService`: `check()` in sola lettura (nessuna chiamata a Cint) e `start()`. Verifiche: token valido;
  invito inviato (sent_at e campione in stato 3); nessun esito (`used`); entro `CINT_EXCHANGE_INVITE_VALID_HOURS`
  dall'invio (predefinito 168, `expired`); iscritto attivo, confermato, maggiorenne, con email utilizzabile; survey nel Feed
  live, campionabile (`SurveyMatcher::analyze`) e profilo ancora compatibile (`qualifies`). Altrimenti `invalid` / `unavailable`.
- `start()`: con `CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED = false` risponde `blocked` PRIMA di qualsiasi chiamata a Cint.
  Aperto: legge il Supplier Link esistente (`getLink`, mai `createLink`/`ensureLink`: se manca, `unavailable`), compone l'Entry Link
  firmato con `CintEntryLinkBuilder` passando solo le qualificazioni mappate usate dal sondaggio. Nessuna scrittura, nessuna riassegnazione.
- `POST /api/cint-exchange/start` (`CintExchangeStartController`): stessa chiave del ponte, firma distinta `"v1-start\n" . ts . "\n" . body`
  (`RedirectBridgeAuthenticator::OP_START`; i redirect restano `"v1\n..."`). Body JSON `{"action":"check"|"start","token":...}`.
  Risposte: `ready`, `redirect` (+ `url`), `blocked`, `invalid`, `expired`, `used`, `unavailable` (200), `error` (503); 401/413/422/404 come il ponte.
- `start.php` + `_bridge/MillebytesCintStart.php`: GET -> verifica e pulsante «Partecipa al sondaggio» (i filtri antispam che aprono i
  link non avviano sessioni); POST del pulsante -> `start`, 303 solo verso un Entry Link `https://www.samplicio.us/s/default.aspx?...`
  verificato. Messaggi: invito non valido, scaduto, già utilizzato, sondaggio non disponibile, errore temporaneo (anche `blocked`).
  Configurazione del ponte riusata: endpoint `.../cint-exchange/start` ricavato da quello dei redirect (o `start_endpoint` facoltativo).
- Test: `tests/Feature/CintInviteStartTest.php` (17), `tests/Feature/CintStartPublicPageTest.php` (11).

### Esportazione CSV / Copia dei campioni (18/12/2026, `CintSampleExportService`)
- `POST /cintExchange/campioni/{id}/esporta` (pulsante "Esporta CSV / Copia" nell'elenco campioni, stati 1 e 2): CSV e Copia
  sono la stessa chiamata e hanno lo stesso contenuto; stato 1 → 2, `exported_at` e `export_count` aggiornati, ripetibile.
  **Nessuna email, nessun `sent_at`** (né sugli inviti né sul campione): la conferma d'invio resta un passo separato.
- Formato di Gestione Campioni con la colonna `link` in coda (scelta 18/12): `uid;email;firstName;genderSuffix;sid;prj;argo;bytes;loi;token;link`.
  `sid` = survey Cint, `prj` = `CX<survey>`, `argo` = "Sondaggio di opinione" (il nome Cint può contenere dati del cliente),
  `bytes` = incentivo memorizzato nel campione (mai ricalcolato), `loi` = durata memorizzata (minuti per eccesso),
  `token` = `t_user_info.token`, `link` = start.php da `CintInviteAccessLink::urlsFor()` (stabile tra esportazioni).
  Il template del mailer va aggiornato per usare `{link}` nel pulsante del sondaggio.
- Prima di qualsiasi riga: controlli locali (iscritti con profilo ed email, incentivo, chiave dei link), poi per ogni survey distinta
  `CintEntryLinkService::ensureLink()` (crea il Supplier Link solo se assente, senza redirect personalizzati) e confronto dei
  cinque redirect con quelli dell'account (`redirectProblems`: https://cint.millebytes.com, script per tipo, `pid=[%PID%]`,
  `mid=[%MID%]`, `survey_id=[%RSFN%]|[%TSFN%]`, `marketplace_status=[%InitialStatus%]`, `client_status=[%ClientStatus%]`, niente `hash`).
  Mai modificati. Un problema qualsiasi: nessun file, nessun cambio di stato, messaggio per l'operatore con la survey.
- Uso reale ancora bloccato: inviti esportati non inviati → start.php "invito non valido"; poi il blocco della firma dei redirect.
- Helper condiviso `public/js/csv-export-result.js` (Download CSV / Copia contenuto come Gestione Campioni, che resta invariata).
- Test: `tests/Feature/CintExchangeSampleExportTest.php` (9).

### Feed Respondent Outcomes v2, prima fase (18/12/2026, `CintRespondentOutcomeService`, nessuna scrittura)
- Fonti: https://developer.lucidhq.com/ (sezione "Feed Respondent Outcomes v2") e https://help.cint.com/docs/ce-feed-faq.
  Documentato: un oggetto `Respondent` per sessione (`respondent_id`, `parent_session_id`, `panelist_id` = PID, `session_id` = MID,
  `marketplace_status`, `client_status`, `entry_date`, `last_date`, `survey_id`, `revenue_per_interview {value, currency_code}`,
  `study_type`, `buyer_id`, `proof_cost_per_interview`, `reconciliation_reason_description`); più messaggi per sessione
  ("store the last message received as the final outcome"); retry fino a 24 h, poi sottoscrizione cancellata; rispondere 2xx subito;
  PID/MID vuoti con marketplace 236/237; riconciliazioni con `client_status` 26/28/38 e motivo. Firma `X-Lucid-Signature` come le Opportunities.
  **Non documentato**: busta (oggetto o lista: accettati entrambi), ID di messaggio o sequenza, ordine, rappresentazione esatta delle
  riconciliazioni (la policy richiede login), tabella dei marketplace status (articolo non raggiungibile: si usano le tabelle già in `CintOutcomeClassifier`).
- `CintOutcomeClassifier::classifyStatus()` (nuovo, `classify()` dei redirect invariato): stesse tabelle, `final` falso per i codici in corso,
  completa = 3 + 10 o 3 + 11 (Adjusted to complete), `reconciliation_code` per client 11/26/28/38, `credit_authorized` sempre falso.
- `CintRespondentOutcomeService`: `parse` (oggetto o lista, max 5.000), `normalize` (tipi, date ISO → UTC, RPI come stringa decimale,
  PID/MID vuoti → null, campi ignoti segnalati, impronta SHA-256 del contenuto normalizzato), `identify` (MID → invito, verifica PID con
  `CintInviteIdentity`, survey, invio; il solo PID non associa; PID/MID estranei = `foreign`;
  236/237 senza PID/MID = `anonymous_documented`), `compare` (nuovo / aggiornamento / duplicato / fuori ordine segnalato;
  riconciliazione positiva o negativa), `decide` (solo PROPOSTA: `record_outcome`, `confirmed`, `credit_review`, `reversal_review`,
  `complete_review`, `outcome_conflict`, `order_review`, `pending`, `stats_only`, `ignore`, `invalid`). Nessun accredito, storno o modifica di `cint_exchange_invites`.
- Fixture simulata `tests/cintExchange/respondent_outcomes/respondent_v2.json`; test `tests/Feature/CintRespondentOutcomeTest.php` (21).

**Regole definitive (confermate il 18/12/2026)**, applicate in `CintRespondentOutcomeService`:
- storico di tutti i messaggi e stato più recente comunicato (ultimo ricevuto);
- duplicato = stessa impronta di un messaggio già ricevuto della sessione (non solo l'ultimo): nessuna riga nuova, si conta la ricezione;
- fuori ordine (`last_date` anteriore al massimo ricevuto): conservato, applicato come ultimo ricevuto, segnalato (`order_review`); mai scartato in automatico;
- riconciliazioni positive (`credit_review`) e negative (`reversal_review`) sempre in verifica manuale, anche senza storico locale;
- completa ricevuta solo dal webhook: `complete_review` programmata a ricezione + 10 minuti; allo scadere `deferredCompleteStatus()` la chiude
  se nel frattempo il redirect ha accreditato (outcome 2 + credit_status 2), altrimenti la apre;
- associazione certa SOLO tramite MID con PID e survey corrispondenti; il solo PID (`pid_only`) non associa e non viene cercato tra gli inviti;
- esiti senza identificazione certa: `stats_only`, esito conservato per le statistiche, `invite_id` NULL (`claimed_invite_id` = invito indicato dal MID, solo indagine);
- **eccezione (28/12/2026)**: un esito finale non completo senza identificazione certa apre un `reversal_review` se i messaggi precedenti della stessa sessione erano associati con certezza
  a un solo invito e questo ha `credit_status` 2 (`withCreditedHistory()`, `creditedHistory()`). Il messaggio resta non identificato (`invite_id` NULL); PID, MID e `claimed_invite_id` non si usano.
  L'associazione storica si legge dal registro solo per il dettaglio ("Associazione precedente"). Esclusa del tutto se la sessione contiene un messaggio 236/237, anche arrivato dopo il caso.
  Se l'accredito arriva dopo la rettifica non identificata, nessun caso si apre: **caso C1 da verificare nel collaudo** (`docs/cint-exchange-collaudo.md`, 7.3 e query V6);
- un nuovo messaggio non fa mai scomparire un caso irrisolto: niente stato "sostituito"; unica transizione automatica `dueReviewStatus()` (completa programmata scaduta → chiusa o da verificare);
- payload: solo `PAYLOAD_FIELDS` + `pid_present` (nessun PID, user_id, email, campi ignoti);
- nessun accredito o storno automatico; `record_outcome` resta una proposta (outcome scrivibile solo se NULL).

**Struttura SQL APPROVATA (18/12/2026), CREATA A MANO IN PRODUZIONE** (comunicato il 28/12/2026: MySQL 5.7.42, due tabelle InnoDB verificate e vuote): `docs/sql/cint_exchange_respondent_outcomes.sql` (MySQL 5.7, InnoDB, nessuna FK,
nessuna modifica alle tabelle esistenti; tabelle qualificate `millebytesdb.`; verifiche preventive 0.1-0.4 e controlli 3.1-3.2 in sola lettura;
tutte le date DATETIME(6), normalizzate dal servizio come 'Y-m-d H:i:s.uuuuuu' UTC con troncamento oltre i microsecondi).
- Impronta: SHA-256 del messaggio normalizzato con il PID incluso (PID diversi = messaggi distinti); il PID non è in payload, risultati o log.
- `unresolved_review_count` mantenuto: aggiornato nella stessa transazione del registro con `unresolvedDelta(da, a)` dopo UPDATE condizionati; query di controllo 3.2.
- I test usano solo lo schema isolato `cms_cintx_ro_test`; lo script è verificato staticamente (qualificazione, assenza di DROP/ALTER/DML, DATETIME(6)); `CintRespondentOutcomeStoreTest` ne esegue le CREATE in uno schema usa e getta.
- 18/12/2026: script ESEGUITO solo in uno schema usa e getta (`cms_cintx_ro_sqlcheck`, millebytesdb sostituito, poi eliminato) con
  `tests/cintExchange/respondent_outcomes/check_sql_isolated.php`, su MariaDB 10.4.28 locale (XAMPP): 2 tabelle InnoDB Dynamic utf8mb4_unicode_ci,
  36 + 22 colonne come da script, 11 DATETIME(6) (microsecondi conservati in scrittura/lettura), 8 + 5 indici, UNIQUE rifiuta il duplicato (1062),
  CREATE ripetute falliscono (1050). Su MySQL 5.7.42 è stato poi eseguito a mano in produzione.
1. `cint_exchange_outcome_events` — registro: UNIQUE (`respondent_id`, `fingerprint`) con `receive_count`; identificazione (`invite_id` certo,
   `claimed_invite_id`), esito, RPI, `event` / `out_of_order` / `reconciliation` / `decision`; caso di verifica persistente
   (`review_type`, `review_status` 0 nessuno / 1 programmato / 2 da verificare / 3 verificato / 4 chiuso da redirect,
   `review_due_at`, `reviewed_at`, `reviewed_by` INT senza FK = `t_users.id` INT(11), `review_resolution`, `review_note`); `payload` con i soli campi necessari.
2. `cint_exchange_sessions` — stato corrente per `respondent_id`: ultimo ricevuto, `max_last_date`, contatori, `unresolved_review_count`
   e `last_review_event_id` (i casi precedenti restano aperti nel registro).
- Coda di verifica: `review_status = 1 AND review_due_at <= now` → `dueReviewStatus()` → 4 oppure 2; elenco operatore su `review_status = 2`.
- **Store transazionale (28/12/2026)**: `CintRespondentOutcomeStore`, scrive solo nelle due tabelle; inviti, accrediti e storico mai toccati, decisioni salvate come proposte.
  - `storeBody()`: una transazione per sessione (fino a 3 tentativi), riga della sessione creata prima del `SELECT ... FOR UPDATE` (evita il deadlock
    tra due primi messaggi), `INSERT ... ON DUPLICATE KEY UPDATE` nel registro, contatore dei casi irrisolti nella stessa transazione.
  - La sessione rispecchia sempre l'ultimo messaggio ricevuto, identificazione compresa; `reconciliation` conserva l'ultima comunicata.
  - Una sessione in errore non annulla le altre: `ok = false`, `reason = storage`, il nuovo invio ritrova come duplicati i messaggi già salvati. Stop dopo 5 sessioni in errore.
  - Stati fuori da INT o date con anno < 1000: messaggio non valido (solo log). RPI o `buyer_id` oltre la colonna: colonna NULL, avviso in `warnings`, valore nel payload.
  - `processDueReviews()`: complete programmate scadute → 4 (`review_resolution = redirect_credited`) oppure 2. La richiama solo la pagina "Esiti e verifiche" (niente cron).
  - Test: `tests/Feature/CintRespondentOutcomeStoreTest.php` (18, con processi concorrenti via `store_worker.php`), solo su MariaDB locale.
- **Webhook (28/12/2026, NON pubblicato, nessuna sottoscrizione creata)**: `deploy/cms_tr/webhook_outcomes.php` → `App\Http\CintRespondentOutcomeBridge` →
  `/api/cint-exchange/respondent-outcomes` (`CintRespondentOutcomeWebhookController`, 404 dal CMS) → firma sul body grezzo → `CintRespondentOutcomeStore`.
  - Separato da Opportunities: script, URL, rotta, limite per IP (`cint_outcomes_webhook`), config `cint_exchange.respondent_outcomes`, chiavi in cache
    (`RespondentOutcomeKeyRing`, dalla GET della sottoscrizione Respondent Outcomes) e verifica (`RespondentOutcomeSignatureVerifier`).
    Nella parte condivisa `WebhookKeyRing` legge le chiavi di cache con `static::` invece di `self::`: comportamento Opportunities invariato.
  - Risposte: 200 solo se ogni messaggio valido è salvato o già presente; 500 se anche uno solo non è salvato; 401 firma; 413 dimensione; 400 JSON;
    422 involucro non riconosciuto (nel log i nomi delle chiavi). Un singolo messaggio malformato in un corpo riconosciuto: 200 e warning, perché secondo la FAQ
    un messaggio mai consegnato per 24 ore fa cancellare la sottoscrizione.
  - `processDueReviews()` non è richiamato dal webhook: i casi scaduti restano "programmati" fino alla prima apertura o aggiornamento della pagina "Esiti e verifiche".
  - Prestazioni (`benchmark_webhook.php`, PHP 7.4.23, MariaDB 10.4.28 locale, commit su disco a ogni sessione): 100 messaggi 0,5-0,7 s; 1.000 messaggi 4,6-6,0 s;
    circa 6 ms a messaggio, 28 MB di picco. Timeout di Cint non documentato. Non misurato in produzione.
  - Test: `tests/Feature/CintRespondentOutcomeWebhookTest.php` (11).
- **Pagina "Esiti e verifiche" (28/12/2026)**: `/cintExchange/esiti` (`CintExchangeOutcomesController`, lettura in `CintOutcomeBrowser`, `cintExchange-esiti.blade.php`,
  `public/js/cintExchangeEsiti.js`). Schede Esiti (`cint_exchange_sessions`) e Verifiche manuali (eventi con `review_status` diverso da 0), filtri e paginazione sul server.
  - UID mostrato e ricercabile solo con `invite_id` (identità certa); mai quello di `claimed_invite_id`. PID e MID non compaiono.
  - Bytes = `incentive_bytes` del campione, solo con `credit_status` 2; nel contatore ogni invito conta una volta. I contatori non dipendono dai filtri.
  - Data della scheda Esiti = ultima modifica della sessione (`updated_at`, indicizzata), non `last_date` di Cint (nel suggerimento e nel dettaglio). Giorni in ora italiana.
  - Verifiche scadute: `POST /cintExchange/esiti/scadute` (CSRF, 60 al minuto) all'apertura e con "Aggiorna", a blocchi di 200, al massimo 10 per volta; mai con filtri, schede o pagine.
    Se fallisce, la consultazione prosegue con un avviso. Nessun accredito o storno.
  - Tempi con circa 100.000 sessioni e 109.000 eventi simulati (MariaDB locale, solo 70 inviti distinti): elenchi 20-40 ms, contatori 120 ms, ricerche e pagine lontane fino a 250 ms. Non misurato in produzione.
  - Test: `tests/Feature/CintOutcomesPageTest.php` (12); percorso provato anche in Edge headless su schema temporaneo.
- **Chiudi verifica (28/12/2026)**: `POST /cintExchange/esiti/verifiche/{eventId}/chiudi` → `CintRespondentOutcomeStore::closeReview()`, 2 → 3, definitiva.
  - `review_resolution`: `outcome_confirmed` (Esito Cint confermato), `credit_not_due` (Accredito non dovuto), `credit_already_done` (Accredito già effettuato),
    `unresolvable` (Anomalia non risolvibile), `other` (Altro). Nota obbligatoria, massimo 1000 caratteri; `reviewed_by` = `t_users.id`, `reviewed_at` in UTC.
  - Transazione con lock sessione → evento e UPDATE condizionato allo stato letto; contatore nella stessa transazione. Caso già chiuso o in attesa del redirect (stato 1): 409, nulla sovrascritto.
  - Autorizzazione (`CintReviewPermission`): ruolo in `t_users.roles` riletto dal database a ogni richiesta, elenco in config `review_close_roles` (solo `admin`, confermato); altrimenti 403.
    È il primo controllo dei ruoli nel CMS: le altre pagine verificano solo il login.
  - "Accredito già effettuato" è ammessa solo se l'invito del caso ha `credit_status` 2 (riletto nella transazione); altrimenti 422.
- **Autorizza accredito (28/12/2026), DISABILITATO**: `CintManualCreditService::ENABLED = false` (costante nel codice, nessun interruttore da config, .env o richiesta;
  si apre solo dopo il collaudo e con autorizzazione esplicita). `POST /cintExchange/esiti/verifiche/{eventId}/accredita` → `CintManualCreditService`, solo `complete_review` e `credit_review` da verificare (stato 2).
  - Solo `admin` (costante `CintReviewPermission::CREDIT_ROLES`, non da configurazione), `conferma: true` e nota obbligatorie.
  - Condizioni (`check()`): invito inviato e identificato con certezza nel caso e nell'ultimo messaggio della sessione; ultimo messaggio = completa finale e non fuori ordine;
    `credit_status` 0 senza `history_id`/`credited_at`; `incentive_bytes` > 0 nel campione; iscritto esistente e non bannato; per `complete_review` nessun esito da redirect, oppure completa registrata dal redirect e mai accreditata.
  - Saldo, storico e stati solo da `CintRewardService::creditAuthorized()`: stesso codice di `credit()`, ma l'esito dell'invito è quello letto nelle verifiche
    (`outcome <=> ?` nell'acquisizione) e **non viene mai scritto**. Una completa senza redirect accreditata a mano ha quindi `outcome` NULL e `credit_status` 2
    (non conta in `completes_recorded` di `InviteHistoryLoader`).
  - Tracciabilità: `recordAuthorization()` salva operatore, data e nota (massimo 500 caratteri) sul caso ancora in stato 2, con `review_resolution = credit_authorized`, **prima** dell'accredito;
    se non riesce, niente accredito. Si toglie solo se è certo che non è stato accreditato nulla. Una chiusura manuale successiva (nota massimo 400) conserva in `review_note` autorizzazione e chiusura.
  - Il caso si chiude (`credit_authorized`) solo dopo `RESULT_CREDITED` e rileggendo `credit_status` 2. Chiusura fallita: caso aperto, chiudibile con "Accredito già effettuato".
    Stati 1, 2, 3: sempre rifiutati, nessun nuovo tentativo.
  - Concorrenza: `GET_LOCK` per caso (`withReviewLock`, anche in "Chiudi verifica") + acquisizione 0→1 dell'invito, che esclude anche i redirect contemporanei.
  - `start.php`: `CintInviteStartService` risponde `used` anche con un accredito iniziato o concluso (`credit_recorded`); prima guardava solo l'esito.
  - Rettifiche negative: l'acquisizione 0→1 richiede, nella stessa istruzione, che la sessione sia ancora completa e che il suo ultimo messaggio sia quello verificato
    (attende anche un webhook in corso di salvataggio). Quelle successive aprono `reversal_review`, nessuno storno.
  - Le rettifiche senza identificazione certa su sessioni già accreditate aprono un caso: vedi l'eccezione nelle regole definitive.
  - Blocchi invariati: `SIGNATURE_SCHEME_CONFIRMED` false, ponte non pubblicato, nessuna sottoscrizione.
  - Test: `tests/Feature/CintManualCreditTest.php` (19, con `credit_worker.php`).
- Fase successiva (solo su richiesta): pubblicazione del ponte; comando per la sottoscrizione `POST /supply/respondent-outcomes/v2/subscriptions/{supplier-code}`
  (solo a mano, filtro con client 26, 28, 38); storni.

### Prossimo sviluppo
1. **Link personalizzati**: decidere i redirect (nuovi endpoint o script legacy; specifica dell'hash acquisita il 29/12/2026), poi PID/MID per invito sul LiveLink.
2. **Esportazione CSV / Copia** (stato 1 → 2, ripetibile, formato di Gestione Campioni), poi conferma d'invio (2 → 3, `sent_at`).
3. Esiti (Respondent Outcomes) e accredito Bytes idempotente solo per le complete.

### Criticità ancora aperte
- Tabelle create in produzione, ma **deploy del codice non ancora fatto**: dopo il deploy servono `CINT_EXCHANGE_RATE_USD_EUR` nel `.env` e `storage/app` scrivibile.
- Ambiguità su eventuali altri scrittori di `t_user_invites.updated_at` in produzione (vedi convenzione temporale).
- Dopo annullamento o scadenza il numero di iscritti per sondaggio di quel campione non è più disponibile (le prenotazioni
  vengono cancellate e `cint_sample_batch_surveys` non ha una colonna di conteggio).
- La prova reale ha fatto avanzare l'AUTO_INCREMENT: i primi ID dei campioni non partono da 1.
- Stime economiche basate su ipotesi (clic 7,5%, prescreener 80%, inviti recenti produttivi al 100%) finché non arrivano gli esiti.
- Greedy a una passata, tetti delle sottoquote prudenziali, esplorativi non redistribuiti.
- Dati anagrafici Millebytes da correggere a parte (Campobasso, VCO, provincia 39, "Altro") e province Cint non mappabili.

## Architettura e file principali

**Ricezione (Feed Opportunities, operativo in produzione).** Cint invia i sondaggi al ponte pubblico
`https://stats.primisoft.com/cms_tr/webhook.php` (`deploy/cms_tr/webhook.php`), che inoltra al kernel
Laravel sulla rotta interna `api/cint-exchange/opportunities` (raggiungibile solo dal ponte).

| Area | File |
|---|---|
| Ponte e webhook | `deploy/cms_tr/webhook.php`, `app/Http/CintExchangeBridge.php`, `app/Http/Middleware/CintExchangeBridgeOnly.php`, `app/Http/Controllers/CintExchangeWebhookController.php` |
| Firma e chiavi | `app/Services/CintExchange/WebhookSignatureVerifier.php`, `WebhookKeyRing.php` (chiavi pubbliche in cache Laravel) |
| Salvataggio | `app/Services/CintExchange/OpportunityStore.php` → tabella `cint_exchange_surveys` (una riga per survey, solo stato corrente, JSON completo in `data`) |
| API e sottoscrizione | `CintExchangeClient.php`, comando `php artisan cint-exchange:subscription payload|show|keys|create|delete` |
| Pagina Opportunità | `CintExchangeController.php`, `OpportunityBrowser.php` (filtri, ordinamenti, KPI), `OpportunityPresenter.php` (scheda e modale), `QualificationLookup.php` (traduzione con cache) |
| Matching | `CintGeoMap.php` (mapping geografico), `SurveyMatcher.php` (campionabilità e simulazione) |
| Viste | `cintExchange-opportunita.blade.php`, `partials/cint-opportunity-{table,cards,pager,detail,condition}.blade.php`, `public/js/cintExchangeOpportunita.js`, `public/css/cintExchangeOpportunita.css` |
| Config | `config/cint_exchange.php` (chiavi solo da `.env`) |
| Test | `tests/Feature/CintExchange*Test.php`, `tests/Unit/CintExchange*Test.php`, `tests/Unit/CintSurveyMatcherTest.php`, fixture anonimizzata `tests/fixtures/cintExchange/survey_feed_anonimo.json` |

Rotte della pagina (login obbligatorio): `cintExchange.opportunita`, `.lista` (AJAX), `.ids` (ID filtrati, max 5000),
`.dettaglio/{id}` (modale), `.campione/{id}?ore=N` (simulazione, throttle 20/min).

## Funzionalità implementate
- **Tabella** predefinita (le schede restano disponibili): Survey ID, committente, nome, target sintetico, RPI, RPC
  (3 decimali, `0,000` diverso da `n.d.`), LOI, incidenza dichiarata, conversione Cint, disponibilità con tipo
  (complete/prescreen), stato, dettaglio.
- **Filtri**: ricerca ID/nome/committente, cliente, stato, RPI minimo, LOI massima, incidenza minima, conversione minima
  (in %), disponibilità minima, RPC minimo. **Ordinamento** da intestazione (rpi, rpc, loi, ir, conversion, remaining, id).
  25/50/100 righe, 50 predefinito. Valori mancanti sempre in fondo.
- **Selezione multipla** lato browser: singola, pagina, tutti i filtrati; mantenuta tra pagine/ordinamenti, azzerata al
  cambio filtri. "Simula selezione" lavora sulla selezione (vedi Interfaccia della simulazione).
- **Modale**: Dettagli (indicatori, qualificazioni tradotte via Lookup, quote, altri campi JSON) e **Campione**
  (campionabilità, motivi, intervallo in ore, "Calcola utenti compatibili" solo su richiesta).

## Mapping delle cinque qualificazioni

Verificato su Lookup (`AllQuestionOptions/13/{12429,12425}`) e sui dati locali. Regione e macroarea sono ricavate da
`t_user_info.province_id`, **mai** da `reg`/`area` (contengono errori). I dati anagrafici non sono stati modificati.

| Cint | Campo Millebytes | Note |
|---|---|---|
| 42 Età | `birth_date` → anni compiuti oggi | minimo 18; precodes sotto i 18 ignorati |
| 43 Sesso | `gender` | 1 Uomo, 2 Donna (identici) |
| 12423 Macroarea (NUTS I) | da regione | 1 Centro, 2 Isole, 3 Nord-Est, 4 Nord-Ovest, 5 Sud |
| 12429 Regione (NUTS II, 21 voci) | da `province_id` | Cint 1–12 = reg 1–12; 13 Bolzano = prov 15; 14 Trento = prov 92; 15→13, 16→14, 17→15, 18→16, 19→18, 20→19, 21→20 |
| 12425 Provincia (vecchio elenco 107) | `CintGeoMap::PROVINCES` | solo corrispondenze esatte (98 province) |

**Anomalie geografiche Millebytes** (corrette solo nel mapping):
- Campobasso (`province_id` 20) salvato con `reg` 14 Sardegna → per questo il Molise risulta a 0. Mappato su Molise/Sud.
- `province_id` 39 "Imperia / Isernia" (Liguria e Molise insieme) e 104 "Altro" (Ancona, Agrigento, Monza, Sud Sardegna…): **nessun valore geografico**.
- Verbano-Cusio-Ossola (98) con `reg`/`area` 99 → mappato su Piemonte/Nord-Ovest. `area`/`reg` 99 non è "estero".
- Codici doppi: 5 e 6 Ascoli Piceno, 74 e 75 Reggio Calabria.
- Provincia Cint esclusa (regione valida): Cagliari, Nuoro, Oristano, Sassari (confini cambiati nel 2005), Barletta-Andria-Trani.
  Ascoli Piceno Cint = CMS 5 + 6 + 105 Fermo (nel vecchio elenco Fermo è dentro Ascoli).
- Iscritti senza geografia verificabile: 824 (89 senza provincia, 563 "Altro", 172 provincia mista). Restano
  selezionabili per i sondaggi senza requisiti geografici.

## Regole di matching (`SurveyMatcher`)
- Iscritti: `active = 1`, `confirm = 1`, età ≥ 18.
- Ogni qualificazione deve essere soddisfatta; dentro una domanda OR tra i precodes. `AND` accettato solo su un valore
  singolo; qualunque altro operatore rende il sondaggio non campionabile. Un dato mancante non soddisfa mai.
- Quote (documentazione Cint "Matching respondents to survey data"): quota Total aperta; escluso chi ricade in una quota
  chiusa **o potrebbe ricaderci** per dato mancante. Quota chiusa con condizioni non supportate = sondaggio non
  campionabile; quota aperta non supportata = solo avviso.
- Bloccano: non live, `message_reason = deactivated`, quota Total esaurita o assente, `total_remaining = 0`, recontact
  (`recontact_count` > 0 o `respondent_pids`), qualificazioni diverse dalle cinque supportate.
- Avvisi: `collects_pii`, precodes geografici senza corrispondenza esatta (l'avviso sui survey group è stato rimosso: il controllo è attivo).
- **Storico inviti** (16/12/2026, `InviteExclusions` + `InviteHistoryLoader`, solo lettura). Bacino: `active = 1`, `confirm = 1`,
  nessun requisito di attività negli ultimi 12 mesi. Ogni compatibile è escluso per un solo motivo, in quest'ordine:
  1. **riservato** in un campione preparato non scaduto (status 1, `expires_at` futuro) o esportato in attesa di conferma
     (status 2); prenotazioni scadute, campioni annullati o in altro stato non contano anche se le righe esistono ancora;
  2. **stessa survey** (invito confermato o prenotazione attiva);
  3. **stesso survey group**: gruppi storici di `cint_survey_groups` + `survey_group_ids` attuali del Feed, survey in più gruppi gestite;
  4. **limite 24 ore**: almeno `max_invites_24h` inviti Cint confermati (`sent_at`) nelle ultime 24 ore (default 2, da 1 a 50);
  5. **intervallo**: ultimo contatto = data più recente tra `t_user_invites.updated_at` e `MAX(cint_exchange_invites.sent_at)`, più vicino
     dell'intervallo (default **4 h**, da 0 a 720).
  Chi non ha storico è ammesso. user_id confrontati senza distinzione di maiuscole (collation di t_user_info).
  Parametri predefiniti: `config cint_exchange.sampling` (`CINT_EXCHANGE_INTERVAL_HOURS`, `CINT_EXCHANGE_MAX_INVITES_24H`);
  il tab Campione permette di variarli per la simulazione (`?ore=`, `?max24=`).
- **Riuso per la distribuzione massiva**: `SurveyMatcher::loadProfiles()` (profili una volta) + `InviteHistoryLoader::load([survey_id =>
  group_ids, ...])` con tutte le opportunità (numero FISSO di query: 1-5 + 1 per blocchi da 1000 survey, verificato da test) +
  `InviteExclusions::forSurvey()` una volta per survey e `reason()` in memoria per iscritto; `lastContact()` serve anche a
  ordinare per contatto meno recente. Se le tabelle Cint mancano (prod prima dello SQL) la simulazione resta disponibile con il
  solo intervallo su `t_user_invites` e lo segnala (`history_available = false`).
- Tab Campione: KPI "Esclusi per storico inviti", elenco sintetico dei motivi presenti, secondo campo per il limite 24 ore.
  Locale: circa 1 s per sondaggio su ~40mila profili (tabelle Cint vuote, nessun escluso).

## Risultati delle analisi (dati locali, 357 sondaggi attivi)
| Livello supportato | Sondaggi gestibili |
|---|---|
| Età + Sesso | 128 (35,9%) |
| + Macroarea | 154 (43,1%) |
| + Regione | 165 (46,2%) |
| + Provincia | 184 (51,5%) |

- Con tutte le regole del matcher (restrizioni e quote chiuse): **175 campionabili**; 13 hanno 0 compatibili, per motivi
  corretti (target 16–17 anni, celle di quota esaurite).
- Principali blocchi: reddito familiare (61076), ruolo lavorativo (15297), situazione lavorativa (2189), istruzione (48741), figli (1249).
- Conversione 0 su 140 sondaggi: 19 senza ingressi (nessuno storico) e 121 con ingressi ma 0 complete (zero reale). Si
  distinguono con `total_client_entrants` e `overall_completes`.
- 202 sondaggi contano in prescreen: la disponibilità non va corretta con la conversione.
- Prestazioni: circa 40mila profili caricati in circa 0,4 s; simulazione di un sondaggio in poche centinaia di ms.
- Test: 193 test Cint verdi (feature su schemi usa e getta `cms_cintx_*` + unit), di cui 14 sullo schema dei campioni, 19 sull'incentivo e 12 sulle esclusioni (`CintInviteExclusionsTest`, `CintExchangeInviteHistoryTest`, `test_campione_con_storico_inviti_cint_e_motivi_di_esclusione`)
  (`CintExchangeSampleTablesTest`: migration = SQL, idempotenza, UNIQUE, collation, FK, rollback).
  Comando: `php vendor/bin/phpunit --filter "CintExchange|CintSurveyMatcher"` con PHP 7.4.

## Limiti e problemi aperti
- `t_user_invites` registra solo gli inviti del Campionamento CMS (in locale è fermo a marzo 2026): non vede altri
  canali e non ha il dettaglio per sondaggio. `t_respint` non ha date.
- Le partecipazioni della vecchia integrazione Cint (`interview_complete_cint` in `t_user_history`) non sono considerate
  (non collegabili alle survey del Feed).
- Province Cint non mappabili: Agrigento, Ancona, Carbonia-Iglesias, Medio Campidano, Ogliastra, Olbia-Tempio, Imperia, Isernia.
- Dati Millebytes da correggere a parte (decisione aperta): Campobasso/reg, VCO/reg 99, provincia mista 39, "Altro".
- Campionamento CMS esistente (non modificato): il filtro ampiezza invia `1-149k` ecc. ma `amp` contiene popolazioni
  (restituisce 0 utenti); `livello_attivita` è ignorato dal server.

## Decisioni già prese
- Solo Opportunities Feed (Supply Classic dismesso da Cint); mercato `ita_it`, `include_quotas = true`.
- Niente cron, scheduler o queue worker; gestione manuale dal CMS. A Cint non si comunica mai un indirizzo di cmsNew.
- Una sola tabella `cint_exchange_surveys` con lo stato corrente; i sondaggi chiusi restano con `is_live = 0`.
- Prima versione del matching limitata a età, sesso, macroarea, regione, provincia; requisiti sconosciuti mai considerati soddisfatti.
- `t_user_info.actions` e i dati anagrafici non vanno modificati dal modulo Cint.

## Campioni multipli: schema (16/12/2026; tabella inviti rinominata il 17/12/2026; produzione da creare)

Migration `2026_12_16_000001_create_cint_sample_tables.php` (+ rinomina `2026_12_17_000001`) e SQL di produzione
`tests/cintExchange/create_cint_exchange_tables_2026_12_17.sql` (verificati identici dai test su schemi usa e getta).
Nessuna modifica alle tabelle esistenti; `t_user_invites` resta in sola lettura.

| Tabella | Contenuto |
|---|---|
| `cint_sample_batches` | Un campione con più opportunità. `status` 1 preparato, 2 esportato, 3 inviato, 8 annullato, 9 scaduto; parametri `interval_hours` (4), `max_invites_24h` (2); `expires_at` (prenotazione 60 min, solo stato 1); date distinte `created_at` (preparazione), `exported_at`, `sent_at`, `closed_at`; `export_count`, `invites_count`, `surveys_count`, `created_by` (t_users.id, senza FK) |
| `cint_sample_batch_surveys` | Una riga per `(batch_id, survey_id)` (PK composta, FK RESTRICT verso il campione, indice `survey_id`): valori originali al momento della preparazione `revenue_per_interview` e `revenue_per_click` DECIMAL(16,9) (RPC NULL = n.d.), `currency_code`, `length_of_interview` DECIMAL(8,2), `conversion` DECIMAL(8,6) (frazione come nel Feed); incentivo concordato `eur_exchange_rate` DECIMAL(12,6) (euro = valuta × cambio), `incentive_percent` DECIMAL(5,2), `incentive_bytes` SMALLINT UNSIGNED |
| `cint_exchange_invites` (indici e FK `cx_invites_*`) | `batch_id` INT UNSIGNED (FK RESTRICT), `survey_id` BIGINT UNSIGNED, `user_id` VARCHAR(10) **latin1_swedish_ci come `t_user_info.user_id`**, `created_at`, `sent_at` (NULL = prenotato), `outcome`, `outcome_at`. UNIQUE `(survey_id,user_id)` e `(batch_id,user_id)`; indici `(sent_at,user_id)` e `(user_id,sent_at)` |
| `cint_survey_groups` | PK `(survey_group_id, survey_id)`, indice `survey_id`. Solo aggiunte (INSERT IGNORE), mai cancellate: storico per l'anti-duplicato per gruppo |

Flusso previsto (da implementare):
- Preparazione sotto `GET_LOCK`, pulizia lazy delle scadute, esclusioni caricate una volta, una transazione con INSERT normali
  (un conflitto annulla tutto: nessun campione parziale).
- CSV e Copia sono la stessa chiamata: stato 1 → 2, ripetibile, contenuto rigenerato dal DB. Gli esportati non scadono.
- Conferma unica dell'intero campione (stato 2 → 3, `sent_at` su tutti gli inviti). Annullamento: cancella le prenotazioni,
  il batch resta come traccia. Cambi di stato con `SELECT ... FOR UPDATE` e condizione sullo stato atteso.
- CSV con lo stesso formato di Gestione Campioni (`uid;email;firstName;genderSuffix;sid;prj;argo;bytes;loi;token`),
  pulsanti Download/Copia come `renderCsvResult()` di `campionamento.js` (estrarre un helper condiviso, non modificare il Campionamento).
- PID definito nella fase di generazione link.

## Decisioni per il motore di distribuzione (implementate in `SampleDistributor`)
- Base: tutti gli iscritti `active = 1` e `confirm = 1`, senza vincoli di attività negli ultimi 12 mesi.
- Nessun limite complessivo di utenti imposto dall'operatore; un solo sondaggio per iscritto nel campione.
- Nessun reinvito alla stessa survey o allo stesso survey group.
- Intervallo minimo 4 h (configurabile) su `t_user_invites.updated_at` + inviti Cint; massimo 2 inviti Cint nelle ultime 24 h (configurabile).
- A parità di compatibilità, prima gli iscritti contattati meno di recente.
- Tasso storico di clic Millebytes: **7,5%**. Disponibilità calcolata distintamente per complete e prescreen.
- Distribuzione automatica orientata alla redditività, preservando i target più difficili da soddisfare.
- Considerare gli inviti precedenti ancora potenzialmente produttivi (inviati di recente, senza esito).
- Unico CSV o pulsante Copia; nessun cron, scheduler o invio automatico.

## Politica incentivi Cint (approvata 16/12/2026; calcolo implementato, accredito NO)
- **1.000 Bytes = 1 euro.**
- Incentivo base: **25% dell'RPI convertito in euro** (RPI × cambio verso EUR).
- Arrotondamento **per difetto a multipli di 10 Bytes**.
- **Minimo 100 Bytes**: le opportunità sotto la soglia sono escluse dal campionamento. **Massimo 1.000 Bytes.**
- Cambio e parametri economici (percentuale, cambio, minimo, massimo) modificabili dalla pagina Configurazione (fatto, vedi sotto).
- L'incentivo concordato si conserva nello storico del campione (`cint_sample_batch_surveys`): cambi successivi di parametri,
  cambio o RPI non modificano quanto promesso agli iscritti già invitati.
- Accredito dei Bytes **solo per le interviste complete**; la futura gestione degli esiti deve impedire accrediti duplicati
  (un solo accredito per invito, idempotente rispetto a esiti ripetuti).
- Esempio: RPI 4,409568160 USD, cambio 0,92 → 4,0568 € × 25% = 1,0142 € → 1.014,2 → **1.010 Bytes** → limitato a **1.000**.

### Calcolo (`IncentiveCalculator`, 16/12/2026)
- `app/Services/CintExchange/IncentiveCalculator.php`: `forOpportunity($json)` / `calculate($rpi, $valuta)`, nessuna query.
  Usa il valore originale `revenue_per_interview.value` del JSON (non la colonna DECIMAL(10,2)) in **aritmetica decimale
  esatta** su stringhe (niente float su soglie e arrotondamento; nessuna estensione PHP richiesta). Restituisce `status`,
  `eligible`, `message`, `rpi`, `currency`, `rate`, `percent`, `rpi_eur`, `bytes_raw`, `bytes`, `capped`, `cost_eur`,
  `margin_eur` (ricavo residuo per complete), `min_bytes`, `max_bytes`; `params()` per lo storico del campione.
- Stati: `ok`, `below_minimum` (Bytes visibili, non idonea), `missing_rpi`, `invalid_rpi` (non numerico, negativo, >9 decimali
  o >7 cifre intere), `unsupported_currency` (valuta assente o senza cambio previsto), `missing_rate`, `invalid_rate`
  (≤0 o >6 decimali), `invalid_config`.
- Parametri in `config/cint_exchange.php` → `incentive` (da `.env`: `CINT_EXCHANGE_RATE_USD_EUR` **senza default**,
  `CINT_EXCHANGE_INCENTIVE_PERCENT`, `_MIN_BYTES`, `_MAX_BYTES`) come valori di partenza. EUR ha sempre cambio 1.
- **Modificabili dal CMS** (Cint Exchange › Configurazione, riquadro "Incentivo iscritti"): percentuale, cambio USD→EUR,
  minimo e massimo Bytes. `IncentiveSettings` salva in `storage/app/cint_exchange/settings.json` (config `settings_path`,
  fuori da public/ e da git) con lock esclusivo + rename atomico + chmod 664; i valori salvati prevalgono su `.env`, file
  assente o illeggibile = valori `.env`. Validazione: percentuale 0–100 (2 decimali), cambio > 0 (6 decimali), min/max
  multipli di 10, max ≤ 65.535 (SMALLINT di `incentive_bytes`), min ≤ max; virgola decimale accettata. Salvataggio AJAX
  (`POST cintExchange.incentive.save`, throttle 20/min, utente da `session(user_name)`), anteprima su RPI 0,50/1/2,50/5 USD
  ricalcolata dal server. Fissi: 1.000 Bytes = 1 €, arrotondamento a 10. In produzione `storage/app` deve essere scrivibile.
- Pagina Opportunità: colonna "Incentivo" (Bytes + ricavo residuo, tooltip con il calcolo; "non idonea" in rosso, "n.d." con
  motivo), riga compatta nelle schede, voce "Incentivo iscritto" nella modale (RPI in euro sotto l'RPI) e avviso nel tab
  Campione. Le non idonee restano consultabili; nessun filtro o ordinamento per Bytes (lato SQL non calcolabile in modo esatto).
- Test: `tests/Unit/CintIncentiveCalculatorTest.php` (13), `tests/Unit/CintIncentiveSettingsTest.php` (4),
  `test_incentivo_in_tabella_schede_e_modale`, `test_parametri_incentivo_modificabili_dalla_configurazione`.

## Dati economici ancora da gestire (fasi successive, senza tabelle preventive)
- RPI, RPC, valuta, LOI, conversione e incentivo al momento della preparazione: **coperti** da `cint_sample_batch_surveys`.
- IR dichiarata e disponibilità al momento della preparazione non sono storicizzate (solo stato corrente in `cint_exchange_surveys`).
- Ricavo effettivo per complete (CPI dagli esiti Cint) e cambio alla data dell'esito.
- Identificativi Cint del rispondente/sessione e rettifiche successive (reconciliation/reversal dei complete).
- `outcome` ha una sola data: se servono clic e LOI reale, la data di ingresso va registrata nella fase esiti.

## Fabbisogno di inviti (16/12/2026, `InviteDemandPlanner`, solo lettura, nessuna UI)

Stime, non risultati garantiti. Catena: invito → clic (**7,5%**, storico Millebytes) → superamento prescreener (**80%**) =
ingresso nel questionario del cliente → complete (**conversione globale Cint**, riferita agli ingressi, NON agli inviti).
- `completes`: fabbisogno = disponibilità / (clic × prescreener × conversione); `prescreens`: disponibilità / (clic × prescreener).
- Disponibilità = `total_remaining` limitato dalla quota Total; **mai** somma di sottoquote (restano al motore di distribuzione).
- Storico Cint: `measured` (conversione > 0 e ≥ 20 ingressi) → fabbisogno calcolato; `unreliable` (< 20 ingressi), `no_entrants`,
  `missing` → **esplorativo** (max 50 inviti, anche per i prescreen: il ricavo arriva solo dalle complete); `zero` (≥ 20 ingressi
  e conversione 0 o nessuna complete) → **scarsamente produttivo**, 0 inviti.
- Esclusi (0 inviti): chiusi, senza disponibilità, non campionabili (`SurveyMatcher::analyze`), economicamente non idonei
  (`IncentiveCalculator`).
- Tranche: prima tranche **50%** del fabbisogno, successive **100%** del residuo; massimo **1.000** inviti per survey per
  elaborazione; nessuna nuova tranche se l'ultima è stata inviata da meno di **4 ore** o se c'è un campione aperto sulla survey.
- **Ipotesi prudenziale senza esiti**: gli inviti confermati da meno di 24 h senza esito e le prenotazioni attive sono ancora
  produttivi al 100% della resa attesa e si sottraggono alla disponibilità; quelli più vecchi si considerano già riflessi nella
  disponibilità aggiornata dal Feed. Con gli esiti reali (Respondent Outcomes) l'ipotesi andrà sostituita.
- Output per survey: `status` (plan / exploratory / low_productivity / waiting / excluded), `theoretical`, `pending`,
  `pending_yield`, `residual`, `recommended`, `limits` (codice + motivo), `estimate` (clic, ingressi, complete, ricavo lordo,
  costo incentivi, ricavo residuo in EUR); `plan()` aggiunge i totali e legge lo storico con UNA query
  (`InviteHistoryLoader::surveyStats`).
- Parametri: `config cint_exchange.demand` (`CINT_EXCHANGE_CLICK_RATE`, `_PRESCREENER_PASS_RATE`, `_FIRST_TRANCHE_SHARE`,
  `_NEXT_TRANCHE_SHARE`, `_MAX_INVITES_PER_SURVEY`, `_EXPLORATORY_INVITES`, `_TRANCHE_INTERVAL_HOURS`, `_MIN_RELIABLE_ENTRANTS`,
  `_PENDING_WINDOW_HOURS`).
- **Simulazione locale** (370 sondaggi, 93 ms, incentivo locale 12% e cambio 0,92): 269 esclusi (195 non campionabili,
  149 non idonei economicamente, 13 chiusi, 12 senza disponibilità; motivi sovrapposti), 66 con fabbisogno, 10 esplorativi,
  25 scarsamente produttivi. Fabbisogno teorico 7,27 milioni di inviti (71% da 5 survey a bassa conversione), **consigliati
  40.813** (30 survey al tetto di 1.000; mediana 431): circa 3.060 clic, 164 complete, ricavi 315 €, incentivi 37 €, residuo
  278 €. Il totale consigliato è dello stesso ordine del bacino (~40mila iscritti): l'unicità per campione e i limiti di
  frequenza saranno decisivi nella distribuzione.
- Test: `tests/Unit/CintInviteDemandPlannerTest.php` (11) + `test_statistiche_per_survey_per_il_fabbisogno`.

## Distribuzione massiva (16/12/2026, `SampleDistributor`, SOLO SIMULAZIONE, nessuna UI né scrittura)

`simulate($opportunità)`: `InviteDemandPlanner::plan()` (fabbisogno, 1 query sullo storico) → `InviteHistoryLoader::load()` per
le sole opportunità con fabbisogno → profili in streaming (`SurveyMatcher::profileCursor()`) → `distribute()` in memoria.
- Bacino `active = 1`, `confirm = 1`, 18+; nessun tetto complessivo; **una sola survey per iscritto**; chi non ha
  un'opportunità adeguata resta libero.
- Idonei per opportunità: qualificazioni e quote chiuse (versione compilata `SurveyMatcher::compile()` /
  `qualifiesCompiled()`, equivalente a `qualifies()`, verificato da test) + esclusioni storico (`InviteExclusions::reasonFor()`).
- **Ordine delle opportunità**: ricavo residuo atteso per invito (`InviteDemandPlanner::marginPerInvite()` = clic ×
  prescreener × conversione × (RPI € − costo Bytes)), a parità prima le più ristrette; **esplorativi = 0** (nessun rendimento
  inventato) e quindi per ultimi.
- **Preservazione dei target ristretti**: pressione = fabbisogno / idonei; contesa dell'iscritto = somma delle pressioni delle
  opportunità per cui è idoneo. Ogni opportunità prende prima gli iscritti **meno contesi** (i più sostituibili: i generalisti
  lasciano ai target ristretti chi serve loro), a parità quelli **contattati meno di recente** (mai contattati per primi).
- **Sottoquote aperte**: nessuna somma di quote sovrapposte; ogni sottoquota ha un tetto proprio = fabbisogno × residuo quota /
  residuo survey, controllato indipendentemente (un iscritto può consumarne più d'una). Dato mancante = conta nella quota
  (prudenziale, segnalato); condizioni non gestite = quota non verificabile, nessun tetto, segnalata.
- Output: `users` (`base` = `reserved` + `assigned` + `free`; `free` = non assegnati né riservati, di cui `paused` in pausa per
  intervallo o limite 24 h e `no_opportunity` senza opportunità utilizzabili; `with_opportunity`), `surveys` (fabbisogno, idonei, esclusi da storico,
  assegnati, ammanco con motivi `few_eligible` / `taken_by_others` / `quota_caps`, pressione, valore per invito, quote con tetto e
  uso, stime), `totals` (complete, ricavi, incentivi, residuo **solo fabbisogni misurati**; esplorativi a parte come indicativi;
  residuo ogni 1.000 inviti), `critical`, `assignments` (uid → survey), `duplicates`.
- Memoria: indici degli idonei in stringhe `pack('V*')` (4 byte per iscritto invece di ~32 in PHP 7.4), espansi una
  opportunità alla volta; profili grezzi mai materializzati.
- **Simulazione locale** (357 opportunità attive, incentivo 12%): 39.489 iscritti, **32.142 assegnati**, 7.347 liberi (tutti con
  almeno un'opportunità: liberi perché i fabbisogni sono pieni); 76 opportunità con fabbisogno, **65 utilizzate**
  (256 escluse, 25 scarsamente produttive). Inviti consigliati 40.813, assegnati 32.142 (340 esplorativi). Stime: **86 complete,
  145 € ricavi, 17 € incentivi, 128 € residuo**, ovvero **3,99 € ogni 1.000 inviti**. **0 duplicati.** 5,6 s, 14 query,
  picco 140 MB (con tinker, ~44 MB di base).
- Criticità emerse: 11 target ristretti sotto fabbisogno, quasi tutti per **0 idonei** nel panel (sondaggi campionabili ma senza
  compatibili, es. 16–17 anni o celle chiuse); 86339195 resta a 0 perché ha gli stessi 302 idonei di 86371887 (valore più alto);
  9 opportunità limitate da **sottoquote quasi piene** (37 sottoquote al tetto, es. 86381138: 75/1.000); 52 opportunità
  candidate con 209 sottoquote aperte, nessuna non verificabile, nessun iscritto con dato mancante in quota.
- Limiti noti (migliorabili): greedy a una passata (nessun ribilanciamento successivo); il tetto proporzionale delle sottoquote
  è prudente; ammanco degli esplorativi non redistribuito; nessuna stima della resa per singola cella di quota.
- Test: `tests/Unit/CintSampleDistributorTest.php` (9: priorità economica e fabbisogno, target ristretto preservato, contatto
  meno recente, esclusioni, sottoquote sovrapposte, quote non verificabili e dati mancanti, esplorativi e iscritti senza
  opportunità, stati non validi, equivalenza delle condizioni compilate).

### Miglioramenti approvati dopo l'analisi del rendimento (16/12/2026)
- **Rendimento minimo**: soglia `min_margin_per_1000` (predefinita **2 €** di ricavo residuo atteso ogni 1.000 inviti, dopo i
  Bytes; `0` = disattivata) in `config cint_exchange.demand` / `CINT_EXCHANGE_MIN_MARGIN_PER_1000`, modificabile dalla
  Configurazione (riquadro "Incentivo iscritti", sezione `distribution` del JSON delle impostazioni, `IncentiveSettings::minMarginPer1000()`).
  `SampleDistributor` esclude prima dell'assegnazione le opportunità misurate sotto soglia (`not_distributed`, motivo
  `below_min_margin`); gli **esplorativi sono esenti** ma rispettano tutti gli altri requisiti.
- **Fabbisogno realistico** (nessuna query in più): per survey `demand` = teorico → consigliato → compatibili → limitato dal bacino
  (min tra consigliato e compatibili) → **realizzabile da sola** (seconda passata in memoria con le stesse sottoquote e
  sovrapposizioni, senza competizione) → assegnato; `margin_levels` e `totals.levels` con il ricavo residuo atteso per livello;
  `margin_per_1000_measured` esclude gli esplorativi.
- **Sottoquote non verificabili**: in `SurveyMatcher::analyze()` una sottoquota aperta con condizioni non gestite e disponibilità
  **inferiore al totale** è un blocco (non campionabile in automatico: planner, distributore e tab Campione coerenti, motivo
  visibile); se la disponibilità non è inferiore al totale resta un avviso (non può limitare). Le condizioni sconosciute non
  sono mai considerate soddisfatte. Una sottoquota aperta **senza condizioni** vale per tutti ed è verificabile (tetto applicato).
  Il distributore ricontrolla `sampleable` e mette le opportunità bloccate in `not_distributed` (`not_sampleable`).
- **Confronto locale** (incentivo 12%):

  | | Prima (soglia 0) | Soglia 2 €/1.000 |
  |---|---|---|
  | Opportunità utilizzate | 65 su 76 | 46 su 57 (19 sotto soglia) |
  | Iscritti assegnati / liberi | 32.142 / 7.347 | 18.076 / 21.413 |
  | Complete stimate (misurati) | 86,1 | 77,5 |
  | Ricavi / incentivi / residuo | 145,22 / 17,01 / 128,20 € | 133,28 / 15,63 / 117,66 € |
  | Residuo ogni 1.000 inviti (tutti / misurati) | 3,99 / 4,03 € | **6,51 / 6,63 €** |
  | Livelli (misurati): consigliato → bacino → realizzabile → assegnato | 40.313 → 34.406 → 32.249 → 31.802 | 25.761 → 19.854 → 18.038 → 17.736 |

  Con soglia 0 il risultato coincide con la simulazione precedente (algoritmo invariato). La soglia toglie 14.066 inviti (44%)
  perdendo 10,54 € di residuo (8%). Esplorativi invariati: 340 inviti, 1,4 complete indicative. Nessuna sottoquota non
  verificabile rilevante tra le candidate locali (l'unico caso, 86362461, era già senza inviti).
- Test: 5 nuovi (soglia ed esplorativi esenti, quote non verificabili rilevanti, livelli del fabbisogno, impostazioni della
  soglia, quota non verificabile che blocca in `analyze`) + aggiornamenti; 179 test Cint verdi.

## Interfaccia della simulazione massiva (16/12/2026, sola lettura)
- **Pagina Opportunità semplificata**: filtri solo Cerca (ID/nome/committente), Stato, **Campionabilità** (tutte / campionabili /
  non campionabili) e Durata massima. Rimossi dall'interfaccia e da `OpportunityBrowser` RPI, RPC, incidenza, conversione,
  disponibilità minima e cliente (parametri vecchi nell'URL ignorati). Colonne, ordinamenti, paginazione, schede, selezione e
  modale invariati. La campionabilità usa `SurveyMatcher::analyze()` sul JSON (senza Lookup e senza matching sugli iscritti),
  valutata in streaming sulle righe già filtrate.
- **Azioni**: "Simula campione automatico" (principale, in testata: tutte le attive, indipendentemente da filtri, pagine e
  selezione) e "Simula selezione" (barra di selezione, anche su più pagine, max 5.000). Nessun parametro richiesto: impostazioni
  correnti (Configurazione + config).
- **Backend**: `POST cintExchange.opportunita.simula` (gruppo web: login + CSRF; throttle 6/min; `Cache::lock` 300 s contro
  richieste duplicate, 409 se già in corso) → `SimulationService::run()` → `SampleDistributor::simulate()`. Risposta: HTML della
  modale + riepilogo, **mai UID** (assignments esclusi). Errori: selezione vuota o > 5.000, modalità non valida, nessuna
  opportunità ancora attiva (422); opportunità selezionate chiuse o non più presenti segnalate nel risultato.
- **Modale risultati** (`partials/cint-simulation-result`): iscritti in prima riga (bacino, già riservati, nuove assegnazioni,
  non assegnati né riservati con il dettaglio di chi è in pausa o senza opportunità: non tutti sono invitabili), poi
  opportunità analizzate/utilizzate, complete, ricavo lordo, incentivi, ricavo residuo e rendimento ogni 1.000 inviti (solo stime misurate); inviti
  esplorativi a parte senza ricavi; parametri in sola lettura; dettaglio per sondaggio espandibile (fabbisogno, compatibili,
  assegnati, €/1.000, residuo, motivazione). `simulate()` restituisce anche `plan_excluded` (motivi del planner) e `params`.
- **Prestazioni** (357 opportunità attive locali, avvio come richiesta, `memory_limit` 128M): **3,4 s, picco effettivo 71 MB**
  (86 MB allocati), risposta 374 KB. Ottimizzazioni senza cambiare i risultati: valori Cint condivisi per combinazione
  età/sesso/provincia e idoneità calcolata una volta per combinazione; array di ordinamento liberati subito
  (prima: 5,0 s e 115 MB effettivi).
- Test: 3 nuovi sull'endpoint (automatica senza UID e sola lettura, selezione con non disponibili ed errori, protezione/lock) +
  filtro campionabilità + pagina aggiornata; 182 test Cint verdi.

## Salvataggio dei campioni (16/12/2026: prenotazione, nessun invio)
- `CintSampleBatchService::prepare()` (POST `cintExchange.campioni.prepara`, login + CSRF, throttle 6/min), sotto
  `GET_LOCK('cint_exchange_prepare', 5)` (altrimenti 423): pulizia lazy delle scadute → nuova simulazione lato server
  (`SimulationService::compute`) → confronto dell'**impronta** (`SimulationService::fingerprint`: per survey fabbisogno, assegnati,
  valore per invito, stato; iscritti assegnati; parametri del planner, soglia, intervallo, limite 24 h, incentivo). Impronta
  diversa = **409** con il riepilogo aggiornato e nessun salvataggio. Poi una transazione: `cint_sample_batches` (status 1,
  `expires_at` = +60 min da `config cint_exchange.sampling.reservation_minutes`, `created_by` = t_users.id dalla sessione),
  `cint_sample_batch_surveys` (snapshot: RPI originale, RPC, valuta, LOI dichiarata, conversione, cambio, percentuale, Bytes),
  `cint_survey_groups` (INSERT IGNORE), `cint_exchange_invites` (INSERT normali a blocchi da 1.000, `sent_at` NULL). Qualunque errore,
  compreso un duplicato sui vincoli UNIQUE, annulla tutto (500 "nessun dato salvato"). Tabelle assenti: preparazione impedita.
- Il browser invia solo modalità, ID selezionati e impronta: i conteggi non vengono mai presi dal browser.
- Gestione: pulsante "Campioni" nella testata della pagina Opportunità → modale con gli ultimi 20 (ID, creazione, stato con
  scadenza, opportunità, iscritti prenotati/preparati), dettaglio aggregato per sondaggio (iscritti, RPI, Bytes concordati,
  conversione, complete e residuo stimati; nessun UID) e "Annulla" (status 8, prenotazioni cancellate, snapshot e survey group
  conservati; dopo l'annullamento il numero per sondaggio non è più disponibile perché le righe degli inviti sono rimosse).
- Scadenza lazy (nessun cron) in preparazione, elenco, dettaglio e annullamento: status 9 e prenotazioni cancellate (libera
  anche i vincoli UNIQUE). Le esclusioni ignorano comunque le prenotazioni scadute anche prima della pulizia.
- Con un campione aperto il planner mette le survey coinvolte in attesa (`open_sample`) e le prenotazioni escludono gli iscritti:
  una nuova simulazione non riassegna gli stessi iscritti.
- Prestazioni locali (357 attive, 128M): preparazione 4,7 s, picco effettivo 71 MB, 18.076 inviti su 46 opportunità, 36 survey
  group (misurato in una transazione annullata: nessun dato rimasto).
- Test: `tests/Feature/CintExchangeSampleBatchTest.php` (9: creazione e snapshot, duplicati, riservati esclusi, simulazione
  obsoleta e cambio impostazioni, concorrenza con un'altra sessione MySQL, rollback, annullamento, scadenza lazy, autenticazione/CSRF/
  richieste non valide, tabelle assenti) + verifica UTC/Europe/Rome nella creazione; 193 test Cint verdi (con `CintClockTest`).
- Non ancora: esportazione CSV/Copia (stato 2), link personalizzati, conferma invio (stato 3), esiti, accredito Bytes.

## Prossimi step
1. ~~Persistenza degli inviti Cint~~: schema a quattro tabelle pronto (locale); produzione da creare con
   `tests/cintExchange/create_cint_exchange_tables_2026_12_17.sql`.
2. ~~**Service dei campioni**~~: preparazione, annullamento e scadenza fatti e collaudati (`CintSampleBatchService`); restano link, esportazione/copia del CSV e conferma dell'invio (vedi [Prossimo sviluppo](#prossimo-sviluppo)).
3. ~~**Distribuzione massiva**~~ (simulazione pronta: `SampleDistributor`, vedi sopra; resta da collegare a campioni persistenti e UI) tra più opportunità (per esempio per RPC, conversione o disponibilità). **Non interrogare
   l'intero panel per ogni sondaggio**: caricare una volta i profili, già con la geografia Cint (`CintGeoMap`), e
   distribuirli in memoria su tutti i sondaggi selezionati, rispettando disponibilità e quote. Quantità per survey già pronte
   in `InviteDemandPlanner` (`recommended`), esclusioni in `InviteExclusions`.
4. **Verifica delle restrizioni Cint** prima dell'invio (stato live, quote aggiornate, PII, survey group, recontact).
5. **Generazione link** (entry link con Hash Key) e invio.
6. **Gestione degli esiti** (Respondent Outcomes) e aggiornamento dello storico.
