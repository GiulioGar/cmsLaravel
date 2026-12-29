# Cint Exchange — checklist di collaudo e pubblicazione

Preparata il 28/12/2026 sul commit `afa463d0`. Nulla di quanto segue è stato eseguito. Dettagli tecnici: `docs/cint-exchange-progress.md`.

**Regole valide per tutta la procedura**
- In produzione non eseguire `php artisan migrate`: le tabelle Cint sono state create a mano.
- Le chiavi non vanno mai scritte in chat, email, log o Git. A Cint si comunicano solo indirizzi pubblici, mai quello del CMS.
- `CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED` e `CintManualCreditService::ENABLED` restano `false` fino ai passi indicati.
- Ogni passo con **[OK]** richiede un'autorizzazione esplicita.

## 1. Impedimenti ancora presenti

| # | Impedimento | Effetto | Cosa serve |
|---|---|---|---|
| I1 | **Firma dei redirect non collaudata su un redirect reale** (algoritmo documentato e verificato con l'esempio ufficiale il 29/12/2026) | Redirect mai registrati, `start.php` bloccato, nessun accredito | Un redirect reale firmato (sezione 5) |
| I2 | ~~Conferma d'invio non sviluppata~~ **Risolto in locale il 28/12/2026** («Conferma invio» nell'elenco dei campioni), da pubblicare | – | – |
| I3 | ~~Sottoscrizione Respondent Outcomes senza comando~~ **Risolto in locale il 28/12/2026** (`cint-exchange:outcomes-subscription`), da pubblicare | – | – |
| I4 | **Le pagine di ritorno nuove hanno gli stessi nomi di quelle legacy** su `cint.millebytes.com` | Pubblicarle interrompe la vecchia integrazione, se ancora in uso | Conferma che la vecchia integrazione è ferma |
| I5 | **`survey_id=[%RSFN%]` o `[%TSFN%]`** nei redirect dell'account | Se il valore non è la survey dell'invito, il redirect è rifiutato (`survey_mismatch`) | Risposta di Cint |
| I6 | **Template del mailer senza `{link}`** | L'email non porta a `start.php` | Aggiornamento del template |
| I7 | **Versione del codice in produzione non verificata** | L'elenco FTP potrebbe essere incompleto | Confronto con i file sul server (sezione 3) |
| I8 | **Un solo blocco per accessi e accrediti da redirect** | Aprirlo abilita insieme `start.php`, registrazione degli esiti e accrediti automatici | Primo test su pochissimi inviti (sezione 7) |

I1, I4 e I5 impediscono il test end-to-end. Respondent Outcomes si può attivare prima dei redirect: non accredita nulla.

## 2. Attività nel CMS

- [ ] Suite Cint verde sul commit da pubblicare: `php vendor/bin/phpunit --filter Cint` (579 test attesi al 29/12/2026).
- [ ] Push su `main` **[OK]**.
- [ ] Verificare che gli operatori autorizzati abbiano il ruolo `admin` in `t_users.roles`.
- [ ] Dopo la pubblicazione, in Configurazione: test connessione (lettura reale verso Cint), incentivo, cambio USD/EUR e soglia di rendimento. I valori salvati in locale (incentivo 12%) non arrivano con i file: vanno reinseriti.
- [ ] Aprire Opportunità, Campioni ed Esiti e verifiche: nessun errore, contatori a zero negli Esiti.
- [ ] Attenzione a "Esporta CSV / Copia": per ogni survey senza Supplier Link lo **crea davvero su Cint** **[OK]**. Non usarlo per prova.

## 3. File da pubblicare tramite FTP

Prima di iniziare: backup dei file sovrascritti, **fuori dalle cartelle pubbliche**. Confrontare `routes/web.php`, `routes/api.php` e i due provider con quelli sul server: sono condivisi con il resto del CMS.

L'elenco parte dal commit `409e6492` (webhook Opportunities, già operativo) e contiene solo file Cint. Non comprende le modifiche di altri moduli dello stesso periodo (Primis Settings, FieldControl, Gestione Utenti). `routes/web.php` contiene però anche le rotte di Primis Settings: se quel modulo non è in produzione, va pubblicato insieme.

### 3.1 CMS (`cmsNew`), in quest'ordine
Il webhook Opportunities è attivo durante il caricamento: provider e rotte vanno per ultimi.

**1. Servizi** (35)

```
app/Services/CintExchange/CintClock.php
app/Services/CintExchange/CintEntryLinkBuilder.php
app/Services/CintExchange/CintEntryLinkService.php
app/Services/CintExchange/CintEntryLinkSigner.php
app/Services/CintExchange/CintExchangeClient.php
app/Services/CintExchange/CintGeoMap.php
app/Services/CintExchange/CintInviteAccessLink.php
app/Services/CintExchange/CintInviteIdentity.php
app/Services/CintExchange/CintInviteStartService.php
app/Services/CintExchange/CintManualCreditService.php
app/Services/CintExchange/CintOutcomeBrowser.php
app/Services/CintExchange/CintOutcomeClassifier.php
app/Services/CintExchange/CintOutcomeService.php
app/Services/CintExchange/CintRedirectVerifier.php
app/Services/CintExchange/CintRespondentOutcomeService.php
app/Services/CintExchange/CintRespondentOutcomeStore.php
app/Services/CintExchange/CintReviewPermission.php
app/Services/CintExchange/CintRewardService.php
app/Services/CintExchange/CintSampleBatchService.php
app/Services/CintExchange/CintSampleExportService.php
app/Services/CintExchange/IncentiveCalculator.php
app/Services/CintExchange/IncentiveSettings.php
app/Services/CintExchange/InviteDemandPlanner.php
app/Services/CintExchange/InviteExclusions.php
app/Services/CintExchange/InviteHistoryLoader.php
app/Services/CintExchange/OpportunityBrowser.php
app/Services/CintExchange/OpportunityPresenter.php
app/Services/CintExchange/QualificationLookup.php
app/Services/CintExchange/RedirectBridgeAuthenticator.php
app/Services/CintExchange/RespondentOutcomeKeyRing.php
app/Services/CintExchange/RespondentOutcomeSignatureVerifier.php
app/Services/CintExchange/SampleDistributor.php
app/Services/CintExchange/SimulationService.php
app/Services/CintExchange/SurveyMatcher.php
app/Services/CintExchange/WebhookKeyRing.php
```

**2. Controller e ponte** (6)

```
app/Http/CintRespondentOutcomeBridge.php
app/Http/Controllers/CintExchangeController.php
app/Http/Controllers/CintExchangeOutcomesController.php
app/Http/Controllers/CintExchangeRedirectController.php
app/Http/Controllers/CintExchangeStartController.php
app/Http/Controllers/CintRespondentOutcomeWebhookController.php
```

**3. Configurazione** (1)

```
config/cint_exchange.php
```

**4. CSS e JavaScript** (7)

```
public/css/cintExchange.css
public/css/cintExchangeEsiti.css
public/css/cintExchangeOpportunita.css
public/js/cintExchange.js
public/js/cintExchangeEsiti.js
public/js/cintExchangeOpportunita.js
public/js/csv-export-result.js
```

**5. Viste** (19)

```
resources/views/cintExchange-configurazione.blade.php
resources/views/cintExchange-esiti.blade.php
resources/views/cintExchange-opportunita.blade.php
resources/views/partials/cint-incentive-examples.blade.php
resources/views/partials/cint-opportunity-cards.blade.php
resources/views/partials/cint-opportunity-condition.blade.php
resources/views/partials/cint-opportunity-detail.blade.php
resources/views/partials/cint-opportunity-pager.blade.php
resources/views/partials/cint-opportunity-table.blade.php
resources/views/partials/cint-outcome-cell.blade.php
resources/views/partials/cint-outcome-date-head.blade.php
resources/views/partials/cint-outcome-detail.blade.php
resources/views/partials/cint-outcome-table.blade.php
resources/views/partials/cint-review-table.blade.php
resources/views/partials/cint-sample-confirm.blade.php
resources/views/partials/cint-sample-created.blade.php
resources/views/partials/cint-sample-detail.blade.php
resources/views/partials/cint-sample-list.blade.php
resources/views/partials/cint-simulation-result.blade.php
```

**6. Provider** (2)

```
app/Providers/AppServiceProvider.php
app/Providers/RouteServiceProvider.php
```

**7. Rotte** (2)

```
routes/api.php
routes/web.php
```

**8. Comando** (1)

```
app/Console/Commands/CintExchangeOutcomesSubscription.php
```

- [ ] Se sul server esistono cache di configurazione, rotte o viste, le novità non vengono lette: `php artisan config:clear`, `route:clear`, `view:clear` **[OK]**.
- [ ] Subito dopo: verificare che `storage/logs/cint-exchange-AAAA-MM-GG.log` continui a registrare messaggi Opportunities accettati. In caso contrario, ripristinare il backup.
- [ ] Non caricare `tests/`, `docs/`, `database/`, `.env.example`.

### 3.2 Ponte Respondent Outcomes (`cms_tr`)
- [ ] `deploy/cms_tr/webhook_outcomes.php` → `/var/www/primistats/cms_tr/webhook_outcomes.php`. `webhook.php` non si tocca.

### 3.3 Pagine pubbliche (`cint.millebytes.com`) — solo dopo aver risolto I4
- [ ] Da `tests/cintExchange/redirect_public/`: `complete_it.php`, `screenout_it.php`, `quotafull_it.php`, `start.php` e la cartella `_bridge/` **compreso `.htaccess`**.
- [ ] `config.example.php` **non** va nella cartella pubblica: è il modello per `cint_bridge.config.php`, da creare nella cartella che contiene la document root, leggibile solo dal web server.
- [ ] Le pagine usano la cartella `fonts/` già presente (Lato Light, Medium, Black; OpenSans Regular, Semibold).
- [ ] I vecchi script contengono credenziali del database in chiaro: spostarli fuori dal sito. Mai rinominarli in `.bak` o `.old` nella cartella pubblica, dove sarebbero leggibili.
- [ ] `https://cint.millebytes.com/_bridge/MillebytesCintBridge.php` deve rispondere 403.
- [ ] Aprire `start.php` senza token: messaggio di invito non valido, nessun errore PHP.

## 4. Variabili da configurare

Nel `.env` di `cmsNew`, a mano **[OK]** (poi `config:clear` se la configurazione è in cache):

| Variabile | Obbligatoria | Note |
|---|---|---|
| `CINT_EXCHANGE_API_KEY`, `CINT_EXCHANGE_SUPPLIER_CODE`, `CINT_EXCHANGE_CALLBACK_URL` | sì | Già necessarie a Opportunities: verificare soltanto |
| `CINT_EXCHANGE_OUTCOMES_CALLBACK_URL` | sì, per creare la sottoscrizione | `https://stats.primisoft.com/cms_tr/webhook_outcomes.php`. **Assente anche nel `.env` locale** |
| `CINT_EXCHANGE_HASH_KEY` | sì | Fornita da Cint: firma gli Entry Link e i redirect di ritorno |
| `CINT_EXCHANGE_PID_KEY` | sì | Almeno 32 caratteri. **Permanente**: cambiarla cambia tutti i PID. Conservarne una copia sicura |
| `CINT_EXCHANGE_ACCESS_LINK_KEY` | sì | Almeno 32 caratteri. Cambiarla invalida i link già esportati. **Assente anche nel `.env` locale** |
| `CINT_EXCHANGE_REDIRECT_BRIDGE_KEY` | sì | Almeno 32 caratteri, stesso valore di `cint_bridge.config.php`. Senza, i due endpoint rispondono 404. **Assente anche nel `.env` locale** |
| `CINT_EXCHANGE_RATE_USD_EUR` | sì, se il cambio non è salvato da Configurazione | Senza cambio le opportunità in USD non sono valutabili |
| `CINT_EXCHANGE_INVITE_VALID_HOURS` | no | Predefinito 168 ore |

- [ ] Le chiavi devono essere tutte diverse tra loro, senza spazi iniziali o finali.
- [ ] `cint_bridge.config.php`: `endpoint` = indirizzo HTTPS del CMS che termina con `/api/cint-exchange/redirect`; `key` = chiave del ponte. L'indirizzo per `start.php` è ricavato da questo.
- [ ] Il CMS deve essere raggiungibile in HTTPS dal server di `cint.millebytes.com`, con certificato valido. Dietro un proxy che termina l'HTTPS l'endpoint risponderebbe 404: l'applicazione non riconoscerebbe la richiesta come sicura.
- [ ] Orologi dei due server allineati: scarto massimo 300 secondi.
- [ ] `storage/app/cint_exchange` e `storage/logs` scrivibili dal web server.

## 5. Verifiche da effettuare con Cint

Domande per il referente Cint:
1. ~~Firma dei redirect~~ **Risolta il 29/12/2026**: algoritmo documentato in https://help.cint.com/docs/fr/sha-1-hashing e verificato con gli esempi ufficiali (`tests/Unit/CintSha1OfficialExampleTest.php`). Da chiedere solo se per il nostro account il parametro è quello predefinito, `hash`.
2. **RSFN o TSFN** (I5): quale dei due restituisce il numero della survey dell'invito.
3. Esiste già una sottoscrizione **Respondent Outcomes** per il nostro Supplier Code? Se ne può avere una sola e una nuova la sostituisce. (La risposta in assenza è già nota: 404 "suppliercode not found", Rina, email del 10/12/2026.)
4. Il filtro vuoto `[{}]` comprende le riconciliazioni 11, 26, 28 e 38?
5. Una riconciliazione può arrivare **senza PID e MID**, o prima del redirect? In quali casi (caso C1)?
6. PID e MID sono vuoti solo con 236 o anche con 237? Le FAQ citano solo il 236. Esistono altri casi legati alla privacy?
7. Quale timeout ha il loro webhook, e come si esegue un collaudo? Per la Supply API non risulta una sandbox.

- [ ] **Verifica della firma senza pubblicare nulla**: recuperare un URL di ritorno reale completo di `hash` (dal log degli accessi di `cint.millebytes.com` o da Cint) e controllarlo in locale con `CintRedirectVerifier::verify()`. L'URL contiene identificativi personali: non condividerlo.
  - Motivo `signature_invalid`: schema errato, oppure Hash Key diversa da quella usata da Cint.
  - Esito positivo, o un motivo che inizia con `param_`: la firma corrisponde.
- [ ] La specifica è acquisita: solo con la verifica riuscita su un redirect reale si può proporre `SIGNATURE_SCHEME_CONFIRMED = true` **[OK]**.

## 6. Attivazione Respondent Outcomes

Prerequisiti: sezioni 3.1, 3.2 e 4 completate. Non dipende da I1. I messaggi ricevuti prima di «Conferma invio» risultano "Invito non risultante come inviato".

- [ ] `webhook_outcomes.php` aperto con GET: risposta 405. POST senza firma: 401. Un 500 indica un problema di caricamento del CMS.
- [ ] **Leggere** la sottoscrizione attuale **[OK]**: `php artisan cint-exchange:outcomes-subscription show`. Se esiste, salvarla e fermarsi: potrebbe servire alla vecchia integrazione. In assenza Cint risponde 404 "suppliercode not found" (confermato il 10/12/2026): controllare però che il Supplier Code nel `.env` sia corretto, perché un codice errato potrebbe dare la stessa risposta. Se la risposta è "non riconosciuta", fermarsi.
- [ ] Controllare il body, senza chiamate: `php artisan cint-exchange:outcomes-subscription payload`.
- [ ] Creare la sottoscrizione **[OK]**: `php artisan cint-exchange:outcomes-subscription create --confirm`. Il comando rilegge prima la sottoscrizione e invia la POST solo se non ne esiste una; non può sostituirla né eliminarla. Filtro indicato dalle FAQ Cint per ricevere tutti gli esiti:

```json
{"callback": "https://stats.primisoft.com/cms_tr/webhook_outcomes.php", "outcomes": [{}]}
```

- [ ] Esito atteso: "Sottoscrizione creata e verificata", con almeno una chiave pubblica. Dopo un errore di rete usare `show` prima di ripetere.
- [ ] Al primo messaggio il CMS scarica da solo le chiavi. Nel log: "Respondent Outcomes: messaggio elaborato". Con `invalid_signature`, `unsupported_payload` o `storage_error` intervenire **entro 24 ore**: poi Cint cancella la sottoscrizione.
- [ ] Il Supplier Code è condiviso con la vecchia integrazione: possono arrivare sessioni con "Identificativi non generati da Millebytes". Restano solo statistiche.
- [ ] Controllare Esiti e verifiche e le query V2 e V6.

**Ritorno indietro**: prima eliminare la sottoscrizione Outcomes presso Cint **[OK]** (`DELETE` sullo stesso percorso: volutamente non prevista dal comando), poi togliere `webhook_outcomes.php`. Opportunities non è coinvolta.

## 7. Test end-to-end

### 7.1 Preparazione
- [ ] I1, I4 e I5 risolti; redirect della survey controllati.
- [ ] Una sola survey, pochi inviti. Il campione è scelto dall'algoritmo: **i collaudatori non si possono selezionare a mano**. Vanno cercati tra gli iscritti assegnati, oppure va concordata un'altra modalità.
- [ ] Caricare il file esportato nel mailer, poi «Conferma invio» **immediatamente prima** di inviare le email: abilita **tutti** gli inviti del campione, non solo quelli dei collaudatori, e non si annulla. Usare quindi un campione piccolissimo. Dopo la conferma il file non si può riesportare.
- [ ] Dopo la conferma: campione in stato 3 e una sola data `sent_at`, uguale per campione e inviti.
- [ ] Annotare saldo iniziale, invito, survey e Bytes previsti di ogni collaudatore.

### 7.2 Percorsi con sessioni reali

| Caso | Azione | Risultato atteso |
|---|---|---|
| A1 | Apertura del link | Pulsante "Partecipa al sondaggio", nessuna sessione avviata |
| A2 | Clic sul pulsante | Ingresso su `samplicio.us` |
| A3 | Token alterato | Invito non valido |
| B1 | Completa | Bytes accreditati una sola volta, una riga di storico, nuovo saldo mostrato |
| B2 | Pagina di ritorno ricaricata | Nessun secondo accredito, saldo invariato |
| B3 | Link riaperto dopo l'esito | Invito già utilizzato |
| B4 | Screenout, quota piena, qualità | Esito registrato, nessun Byte |
| B5 | Parametro del redirect modificato | Rifiutato, nessuna scrittura |
| B6 | Webhook della completa già accreditata | Nessuna verifica aperta, nessun secondo accredito |

### 7.3 Casi non provocabili a comando presso Cint
Si provano in ambiente isolato; in produzione si osservano se si presentano.

| Caso | Risultato atteso |
|---|---|
| **C1. Rettifica negativa non identificata, arrivata prima dell'accredito da redirect** | **Da valutare**: oggi il redirect accredita e non si apre alcuna verifica |
| C2. Rettifica negativa identificata, dopo l'accredito | Verifica "Riconciliazione negativa", nessuno storno |
| C3. Rettifica non identificata, dopo l'accredito | Verifica aperta, messaggio non identificato |
| C4. Consenso negato o età minima (236/237) | Solo statistiche, nessuna associazione mostrata |
| C5. Completa senza redirect | "In attesa del redirect" per 10 minuti, poi "Da verificare" all'apertura o aggiornamento della pagina |

**Dettaglio di C1** — sequenza riprodotta il 28/12/2026 su uno schema isolato, poi eliminato:
1. il webhook comunica la completa identificata: verifica programmata a 10 minuti;
2. arriva la rettifica negativa (codici 3/26) senza PID e MID: solo statistiche, perché l'invito non è ancora accreditato;
3. arriva il redirect valido: accredito eseguito;
4. alla scadenza la verifica della completa si chiude da sola come accreditata dal redirect. **Non resta alcun caso aperto**, benché l'ultimo esito Cint sia negativo.

Durante il collaudo eseguire V6 ogni giorno: ogni riga è un accredito da controllare a mano. Se V6 restituisce righe, o se Cint conferma che la sequenza è possibile (domanda 5), decidere se estendere la regola. Per ora nessuna funzionalità è stata aggiunta.

### 7.4 Accredito manuale (ultimo)
- [ ] Finché è disabilitato, il dettaglio di un caso accreditabile deve indicarlo come "non ancora abilitato".
- [ ] Solo dopo l'esito positivo dei punti precedenti: `CintManualCreditService::ENABLED = true` **[OK]** e pubblicazione del file.
- [ ] Un caso reale, un solo operatore `admin`: controllare Bytes, storico, verifica chiusa e nome dell'operatore.

### 7.5 Criteri di arresto
Fermarsi se V2, V3, V4 o V5 restituiscono righe, se un saldo non coincide o se un esito è attribuito all'iscritto sbagliato.

Per bloccare subito accessi e accrediti da redirect: togliere `CINT_EXCHANGE_REDIRECT_BRIDGE_KEY` dal `.env` (poi `config:clear` se in cache). I due endpoint rispondono 404. Se Respondent Outcomes è attivo, le complete delle sessioni in corso arrivano comunque come verifiche.

## 8. Verifiche sul database

Solo letture, da eseguire su `millebytesdb`. Provate il 28/12/2026 su MariaDB locale con `ONLY_FULL_GROUP_BY`, non su MySQL 5.7.42. V1: attese 7 tabelle InnoDB.

```sql
-- V1 tabelle
SELECT TABLE_NAME, ENGINE, TABLE_ROWS FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = 'millebytesdb' AND (TABLE_NAME LIKE 'cint\_exchange\_%' OR TABLE_NAME LIKE 'cint\_sample\_%' OR TABLE_NAME = 'cint_survey_groups');
-- V2 contatore dei casi aperti: atteso 0 righe
SELECT s.respondent_id, s.unresolved_review_count, COUNT(e.id) AS nel_registro
  FROM cint_exchange_sessions s
  LEFT JOIN cint_exchange_outcome_events e ON e.respondent_id = s.respondent_id AND e.review_status IN (1, 2)
 GROUP BY s.respondent_id, s.unresolved_review_count
HAVING s.unresolved_review_count <> COUNT(e.id);
-- V3 accreditati senza la propria riga di storico, o con importo diverso dall'incentivo: atteso 0 righe
SELECT i.id, i.history_id, h.id AS storico, bs.incentive_bytes, h.new_level - h.prev_level AS accreditati
  FROM cint_exchange_invites i
  LEFT JOIN t_user_history h ON h.id = i.history_id AND h.event_type = 'interview_complete_cint' AND h.codice2 = CONCAT('CINTX_INVITE_', i.id)
  LEFT JOIN cint_sample_batch_surveys bs ON bs.batch_id = i.batch_id AND bs.survey_id = i.survey_id
 WHERE i.credit_status = 2 AND (h.id IS NULL OR bs.incentive_bytes IS NULL OR h.new_level - h.prev_level <> bs.incentive_bytes);
-- V4 doppi accrediti: atteso 0 righe
SELECT codice2, COUNT(*) AS n FROM t_user_history
 WHERE event_type = 'interview_complete_cint' AND codice2 LIKE 'CINTX\_INVITE\_%' GROUP BY codice2 HAVING COUNT(*) > 1;
-- V5 accrediti interrotti (1) o da verificare (3): atteso 0 righe
SELECT id, survey_id, outcome, credit_status, credit_started_at FROM cint_exchange_invites WHERE credit_status IN (1, 3);
-- V6 caso C1: rettifica non identificata arrivata prima dell'accredito, senza verifica aperta
SELECT e.id AS evento, e.respondent_id, e.received_at, e.identity_status, e.marketplace_status, e.client_status,
       i.id AS invito_storico, i.credited_at
  FROM cint_exchange_outcome_events e
  JOIN (SELECT respondent_id, MAX(CASE WHEN identity_status = 'matched' THEN invite_id END) AS invite_id
          FROM cint_exchange_outcome_events
         GROUP BY respondent_id
        HAVING COUNT(DISTINCT CASE WHEN identity_status = 'matched' THEN invite_id END) = 1
           AND SUM(marketplace_status IN (236, 237)) = 0) h ON h.respondent_id = e.respondent_id
  JOIN cint_exchange_invites i ON i.id = h.invite_id AND i.credit_status = 2
 WHERE e.identity_status <> 'matched' AND e.is_final = 1 AND e.category <> 'complete' AND e.review_status = 0
 ORDER BY e.id;
```

Prima e dopo ogni completa di collaudo, sostituendo `0` con l'ID dell'invito:

```sql
SELECT i.id, i.survey_id, i.sent_at, i.outcome, i.outcome_at, i.credit_status, i.credited_at, i.history_id,
       bs.incentive_bytes, u.points
  FROM cint_exchange_invites i
  JOIN t_user_info u ON u.user_id = i.user_id
  LEFT JOIN cint_sample_batch_surveys bs ON bs.batch_id = i.batch_id AND bs.survey_id = i.survey_id
 WHERE i.id = 0;
```

## 9. Ordine consigliato

1. Domande a Cint, verifica della firma in locale, conferma sulla vecchia integrazione.
2. Template del mailer.
3. Pubblicazione del CMS con entrambi i blocchi chiusi; controllo di Opportunities.
4. Attivazione di Respondent Outcomes e osservazione per almeno 48 ore.
5. Pagine pubbliche, apertura del blocco dei redirect, test end-to-end su pochi inviti.
6. Abilitazione dell'accredito manuale.
7. Primo invio ridotto con V2–V6 ogni giorno, poi volumi crescenti.
