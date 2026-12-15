# Cint Exchange — stato di avanzamento

Ultimo aggiornamento: 15/12/2026. Documento per riprendere il lavoro senza ripetere le analisi.

> **Il matching è ancora una SIMULAZIONE.** Non vengono creati campioni, link, sessioni o inviti, e non
> si scrive nulla sugli utenti. Prima degli invii reali servono: persistenza degli inviti, controllo
> duplicati per survey e survey group, distribuzione massiva, verifica delle restrizioni Cint, generazione
> dei link e gestione degli esiti (vedi [Prossimi step](#prossimi-step)).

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
  cambio filtri. "Prepara campioni" disabilitato (futuro).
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
- Avvisi: `collects_pii`, survey group presenti, precodes geografici senza corrispondenza esatta.
- **Frequenza inviti**: escluso chi ha `t_user_invites.updated_at` più recente dell'intervallo (default 24 h, da 0 a 720);
  chi non ha storico è ammesso.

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
- Test: 108 test Cint verdi (feature su schema usa e getta `cms_cintx_test` + unit).
  Comando: `php vendor/bin/phpunit --filter "CintExchange|CintSurveyMatcher"` con PHP 7.4.

## Limiti e problemi aperti
- `t_user_invites` registra solo gli inviti del Campionamento CMS (in locale è fermo a marzo 2026): non vede altri
  canali e non ha il dettaglio per sondaggio. `t_respint` non ha date.
- Manca l'anti-duplicato per survey e survey group Cint, e le partecipazioni della vecchia integrazione Cint
  (`interview_complete_cint` in `t_user_history`) non sono considerate.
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

## Prossimi step
1. **Persistenza degli inviti Cint** (migration da proporre): utente, survey_id, survey_group_ids, data dell'invito, esito.
2. **Anti-duplicato** per survey e survey group, e intervallo minimo calcolato anche sugli inviti Cint.
3. **Distribuzione massiva** tra più opportunità (per esempio per RPC, conversione o disponibilità). **Non interrogare
   l'intero panel per ogni sondaggio**: caricare una volta i profili, già con la geografia Cint (`CintGeoMap`), e
   distribuirli in memoria su tutti i sondaggi selezionati, rispettando disponibilità e quote.
4. **Verifica delle restrizioni Cint** prima dell'invio (stato live, quote aggiornate, PII, survey group, recontact).
5. **Generazione link** (entry link con Hash Key) e invio.
6. **Gestione degli esiti** (Respondent Outcomes) e aggiornamento dello storico.
