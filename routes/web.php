<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SurveyController;
use App\Http\Controllers\FieldControlController;
use App\Http\Controllers\PrimisController;
use App\Http\Controllers\TargetFieldController;
use App\Http\Controllers\PanoramicaController;
use App\Http\Controllers\FieldQualityController;
use App\Http\Controllers\SimilarityController;
use App\Http\Controllers\CampionamentoController;
use App\Http\Controllers\AbilitaUidController;
use App\Http\Controllers\AutotestController;
use App\Http\Controllers\ConceptToolController;
use App\Http\Controllers\PanelUsersController;
use App\Http\Controllers\PanelQualityController;
use App\Http\Controllers\UserProfileController;
use App\Http\Controllers\PremiPanelController;
use App\Http\Controllers\RecruitmentController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\NotificationsController;

/*
|--------------------------------------------------------------------------
| ROTTE PUBBLICHE (solo login)
|--------------------------------------------------------------------------
*/
Route::get('/login',  [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->name('login.submit');

/*
|--------------------------------------------------------------------------
| ROTTE PROTETTE (tutto il gestionale)
|--------------------------------------------------------------------------
| Tutte le route qui sotto richiedono sessione valida (auth.custom).
*/
Route::middleware(['auth.custom'])->group(function () {

    // Home: da / vai alla dashboard
    Route::get('/', function () {
        return redirect()->route('index');
    });

    // Logout (ha senso solo se autenticato)
    Route::get('/logout', [LoginController::class, 'logout'])->name('logout');

    // Dashboard
    Route::get('/index', [DashboardController::class, 'index'])->name('index');

    // ============================================
    // SURVEYS
    // ============================================
    Route::get('/surveys', [SurveyController::class, 'index'])->name('surveys.index');
    Route::get('/surveys/data', [SurveyController::class, 'getData'])->name('surveys.data');
    Route::get('/surveys/multicountry-detect', [SurveyController::class, 'detectMulticountry'])->name('surveys.multicountry-detect');
    Route::get('/surveys/{id}/edit', [SurveyController::class, 'edit'])->name('surveys.edit');
    Route::put('/surveys/{id}', [SurveyController::class, 'update'])->name('surveys.update');
    Route::post('/surveys', [SurveyController::class, 'store'])->name('surveys.store');
    Route::get('/surveys/available-sids', [SurveyController::class, 'getAvailableSurIds'])->name('surveys.available-sids');
    Route::get('/surveys/prj-info', [SurveyController::class, 'getPrjInfo'])->name('surveys.prj-info');
    Route::get('/surveys/get-client-by-prj', [SurveyController::class, 'getClientByPrj'])->name('surveys.getClientByPrj');

    // ============================================
    // FIELD CONTROL
    // ============================================
    Route::get('/fieldControl', [FieldControlController::class, 'index']);
    Route::get('/download-csv', [FieldControlController::class, 'downloadCSV'])->name('download.csv');
    Route::get('/fieldControl/uploads-summary', [FieldControlController::class, 'uploadsSummary'])->name('fieldControl.uploadsSummary');
    Route::get('/download-uploads', [FieldControlController::class, 'downloadUploads'])->name('download.uploads');
    Route::get('/fieldControl/exit-filters', [FieldControlController::class, 'exitFilters'])->name('fieldControl.exitFilters');
    Route::get('/fieldControl/search-log', [FieldControlController::class, 'searchLog'])->name('fieldControl.searchLog');
    Route::post('/close-survey', [FieldControlController::class, 'closeSurvey'])->name('close.survey');
    Route::post('/reopen-survey', [FieldControlController::class, 'reopenSurvey'])->name('reopen.survey');
    Route::post('/reset-bloccate', [FieldControlController::class, 'resetBloccate'])->name('reset.bloccate');
    Route::post('/update-redirections', [FieldControlController::class, 'updateRedirections'])->name('redirections.update');
    Route::post('/parse-redirections', [FieldControlController::class, 'parseRedirectionsText'])->name('redirections.parse');
    Route::post('/add-redirections', [FieldControlController::class, 'addRedirections'])->name('redirections.add');
    Route::post('/delete-redirections-group', [FieldControlController::class, 'deleteRedirectionsGroup'])->name('redirections.deleteGroup');
    Route::post('/add-quota-target', [FieldControlController::class, 'addQuotaTarget'])->name('quotaTargets.add');
    Route::post('/update-quota-target', [FieldControlController::class, 'updateQuotaTarget'])->name('quotaTargets.update');
    Route::post('/delete-quota-target', [FieldControlController::class, 'deleteQuotaTarget'])->name('quotaTargets.delete');
    Route::post('/update-quota-total-interviews', [FieldControlController::class, 'updateQuotaTotalInterviews'])->name('quotaTargets.updateTotal');
    Route::post('/publish-quota-config', [FieldControlController::class, 'publishQuotaConfig'])->name('quotaTargets.publish');
    Route::post('/confirm-quota-demographic', [FieldControlController::class, 'confirmQuotaDemographic'])->name('quotaDemographic.confirm');
    Route::post('/reject-quota-demographic', [FieldControlController::class, 'rejectQuotaDemographic'])->name('quotaDemographic.reject');
    Route::post('/save-panel-cost', [FieldControlController::class, 'savePanelCost'])->name('panelCosts.save');
    Route::post('/delete-panel-cost', [FieldControlController::class, 'deletePanelCost'])->name('panelCosts.delete');
    Route::post('/confirm-all-quota-demographic', [FieldControlController::class, 'confirmAllQuotaDemographic'])->name('quotaDemographic.confirmAll');

    // ============================================
    // FIELD QUALITY
    // ============================================
    Route::get('/fieldQuality', [FieldQualityController::class, 'index'])->name('fieldQuality.index');
    Route::post('/fieldQuality/addToWhiteList', [FieldQualityController::class, 'addToWhiteList'])->name('fieldQuality.addToWhiteList');
    Route::post('/fieldQuality/addToBlackList', [FieldQualityController::class, 'addToBlackList'])->name('fieldQuality.addToBlackList');
    Route::post('/fieldQuality/similarity-check', [SimilarityController::class, 'check'])->name('fieldQuality.similarityCheck');
    Route::post('/fieldQuality/similarity-flag', [SimilarityController::class, 'flag'])->name('fieldQuality.similarityFlag');
    Route::post('/fieldQuality/similarity-unflag', [SimilarityController::class, 'unflag'])->name('fieldQuality.similarityUnflag');
    Route::post('/fieldQuality/similarity-answers', [SimilarityController::class, 'answers'])->name('fieldQuality.similarityAnswers');
    Route::get('/fieldQuality/similarity-flags', [SimilarityController::class, 'flags'])->name('fieldQuality.similarityFlaggedUids');
    Route::get('/fieldQuality/questions-meta', [FieldQualityController::class, 'questionsMeta'])->name('fieldQuality.questionsMeta');
    Route::post('/fieldQuality/bad-quality/flag', [FieldQualityController::class, 'flagBadQuality'])->name('fieldQuality.badQuality.flag');
    Route::post('/fieldQuality/bad-quality/unflag', [FieldQualityController::class, 'unflagBadQuality'])->name('fieldQuality.badQuality.unflag');
    Route::post('/fieldQuality/bad-quality/flag-bulk', [FieldQualityController::class, 'flagBadQualityBulk'])->name('fieldQuality.badQuality.flagBulk');

    // ============================================
    // CAMPIONAMENTO
    // ============================================
    Route::get('/campionamento', [CampionamentoController::class, 'index'])->name('campionamento');
    Route::get('/campionamento/panel-data/{sur_id}', [CampionamentoController::class, 'panelData'])->name('campionamento.panel-data');
    Route::post('/campionamento/utenti-disponibili', [CampionamentoController::class, 'utentiDisponibili'])->name('campionamento.utenti');
    Route::post('/campionamento/crea', [CampionamentoController::class, 'creaCampioni'])->name('campionamento.crea');

    // ============================================
    // ABILITA UID + PANEL CRUD (collegato)
    // ============================================
    Route::get('/abilita-uid', [AbilitaUidController::class, 'index'])->name('abilita.uid');
    Route::post('/abilita-uid/genera', [AbilitaUidController::class, 'store'])->name('abilita.uid.genera');

    Route::post('/panel/store', [AbilitaUidController::class, 'storePanel']);
    Route::post('/panel/update', [AbilitaUidController::class, 'updatePanel']);
    Route::delete('/panel/delete/{id}', [AbilitaUidController::class, 'deletePanel']);

    Route::post('/abilita-uid/show-data', [AbilitaUidController::class, 'showRightPanelData']);
    Route::post('/abilita-uid/enable-uids', [AbilitaUidController::class, 'enableUids']);
    Route::post('/abilita-uid/reset-iids', [AbilitaUidController::class, 'resetIids']);
    Route::post('/abilita-uid/preview-reset-iids', [AbilitaUidController::class, 'previewResetIids']);
    Route::post('/abilita-uid/search-records', [AbilitaUidController::class, 'searchRespintRecords'])
    ->name('abilita.uid.search-records');
    Route::get('/abilita-uid/download-links/{token}', [AbilitaUidController::class, 'downloadGeneratedLinksCsv'])
    ->name('abilita.uid.download-links');
    Route::get('/abilita-uid/copy-links/{token}', [AbilitaUidController::class, 'copyGeneratedLinksText'])
        ->name('abilita.uid.copy-links');

    // ============================================
    // AUTOTEST
    // ============================================
    Route::get('/autotest', [AutotestController::class, 'index'])->name('autotest.index');
    Route::post('/autotest/start', [AutotestController::class, 'start'])->name('autotest.start');
    Route::post('/autotest/progress', [AutotestController::class, 'progress'])->name('autotest.progress');
    Route::post('/autotest/status', [AutotestController::class, 'status'])->name('autotest.status');

    // ============================================
    // CONCEPT TOOL
    // ============================================
    Route::get('/concept-tool', [ConceptToolController::class, 'index'])->name('concept.index');
    Route::post('/concept-tool', [ConceptToolController::class, 'process'])->name('concept.process');

    // ============================================
    // PANEL - Controllo Qualità
    // ============================================

        Route::get('/panelQuality', [PanelQualityController::class, 'index'])->name('panelQuality.index');
        Route::get('/panelQuality/export-panelisti', [PanelQualityController::class, 'exportPanelisti'])->name('panelQuality.exportPanelisti');
        Route::get('/panelQuality/export-gruppi', [PanelQualityController::class, 'exportGruppi'])->name('panelQuality.exportGruppi');
        // Contenuto delle tab 2-4 caricato via AJAX al primo click (lazy load, vedi memoria panelquality_monitor)
        Route::get('/panelQuality/tab/ricerche', [PanelQualityController::class, 'tabRicerche'])->name('panelQuality.tabRicerche');
        Route::get('/panelQuality/tab/panel-esterni', [PanelQualityController::class, 'tabPanelEsterni'])->name('panelQuality.tabPanelEsterni');
        Route::get('/panelQuality/tab/duplicati', [PanelQualityController::class, 'tabDuplicati'])->name('panelQuality.tabDuplicati');
        // Tab Panelisti: la pagina mostra subito le prime 30 righe, questa route porta il resto in background
        Route::get('/panelQuality/tab/panelisti-full', [PanelQualityController::class, 'tabPanelistiFull'])->name('panelQuality.tabPanelistiFull');
        // Modale "Utenti del gruppo" — dettaglio per analizzare se un gruppo sospetto è davvero la stessa persona
        Route::get('/panelQuality/group-detail', [PanelQualityController::class, 'groupDetail'])->name('panelQuality.groupDetail');
        // Ammonisce i membri attivi (non bannati) di un gruppo sospetto — traccia l'evento su t_user_history
        Route::post('/panelQuality/group-warn', [PanelQualityController::class, 'groupWarn'])->name('panelQuality.groupWarn');

    // ============================================
    // PANEL - Panelbook (composizione del panel e target)
    // ============================================
        Route::get('/panelbook', [\App\Http\Controllers\PanelbookController::class, 'index'])->name('panelbook.index');
        Route::get('/panelbook/target/{id}', [\App\Http\Controllers\PanelbookController::class, 'target'])->whereNumber('id')->name('panelbook.target');
        Route::post('/panelbook/target/{id}/icon', [\App\Http\Controllers\PanelbookController::class, 'saveIcon'])->whereNumber('id')->name('panelbook.icon');
        Route::get('/panelbook/report', [\App\Http\Controllers\PanelbookController::class, 'report'])->name('panelbook.report');

    // ============================================
    // PANEL - Costi (utilizzo e costi annuali Interactive / panel esterni)
    // ============================================
        Route::get('/panelCosti', [\App\Http\Controllers\PanelCostsController::class, 'index'])->name('panelCosti.index');
        Route::get('/panelCosti/data', [\App\Http\Controllers\PanelCostsController::class, 'data'])->name('panelCosti.data');

    // ============================================
    // PARTNERSHIP - Cint Exchange (Feed API Cint): Dashboard + Configurazione
    // ============================================
        Route::get('/cintExchange', [\App\Http\Controllers\CintExchangeController::class, 'index'])->name('cintExchange.index');
        Route::get('/cintExchange/opportunita', [\App\Http\Controllers\CintExchangeController::class, 'opportunita'])->name('cintExchange.opportunita');
        Route::get('/cintExchange/opportunita/lista', [\App\Http\Controllers\CintExchangeController::class, 'opportunitaLista'])->name('cintExchange.opportunita.lista');
        Route::get('/cintExchange/opportunita/ids', [\App\Http\Controllers\CintExchangeController::class, 'opportunitaIds'])->name('cintExchange.opportunita.ids');
        // simulazione massiva (sola lettura): POST con CSRF, max 6 al minuto
        Route::post('/cintExchange/opportunita/simula', [\App\Http\Controllers\CintExchangeController::class, 'opportunitaSimula'])
            ->middleware('throttle:6,1')->name('cintExchange.opportunita.simula');
        // campioni Cint: prenotazione degli iscritti (nessun invio). Scritture solo in POST con CSRF.
        Route::get('/cintExchange/campioni', [\App\Http\Controllers\CintExchangeController::class, 'campioni'])->name('cintExchange.campioni');
        Route::post('/cintExchange/campioni/prepara', [\App\Http\Controllers\CintExchangeController::class, 'campionePrepara'])
            ->middleware('throttle:6,1')->name('cintExchange.campioni.prepara');
        Route::get('/cintExchange/campioni/{batchId}', [\App\Http\Controllers\CintExchangeController::class, 'campioneDettaglio'])
            ->where('batchId', '[0-9]{1,10}')->name('cintExchange.campioni.dettaglio');
        Route::post('/cintExchange/campioni/{batchId}/annulla', [\App\Http\Controllers\CintExchangeController::class, 'campioneAnnulla'])
            ->where('batchId', '[0-9]{1,10}')->middleware('throttle:20,1')->name('cintExchange.campioni.annulla');
        // CSV / Copia: stessa chiamata (stato 1 -> 2, ripetibile); verifica i Supplier Link su Cint, nessun invio
        Route::post('/cintExchange/campioni/{batchId}/esporta', [\App\Http\Controllers\CintExchangeController::class, 'campioneEsporta'])
            ->where('batchId', '[0-9]{1,10}')->middleware('throttle:10,1')->name('cintExchange.campioni.esporta');
        // conferma immediatamente prima dell'invio con il mailer (stato 2 -> 3, sent_at): nessuna email dal CMS
        Route::post('/cintExchange/campioni/{batchId}/conferma-invio', [\App\Http\Controllers\CintExchangeController::class, 'campioneConfermaInvio'])
            ->where('batchId', '[0-9]{1,10}')->middleware('throttle:20,1')->name('cintExchange.campioni.confermaInvio');
        Route::get('/cintExchange/opportunita/{surveyId}', [\App\Http\Controllers\CintExchangeController::class, 'opportunitaDettaglio'])
            ->where('surveyId', '[0-9]{1,18}')->name('cintExchange.opportunita.dettaglio');
        // simulazione del campione: solo lettura, calcolata su richiesta (max 20 al minuto)
        Route::get('/cintExchange/opportunita/{surveyId}/campione', [\App\Http\Controllers\CintExchangeController::class, 'opportunitaCampione'])
            ->where('surveyId', '[0-9]{1,18}')->middleware('throttle:20,1')->name('cintExchange.opportunita.campione');
        // esiti Respondent Outcomes e verifiche: consultazione, verifiche scadute e chiusura manuale dei casi (ruoli autorizzati)
        Route::get('/cintExchange/esiti', [\App\Http\Controllers\CintExchangeOutcomesController::class, 'index'])->name('cintExchange.esiti');
        Route::get('/cintExchange/esiti/dati', [\App\Http\Controllers\CintExchangeOutcomesController::class, 'data'])->name('cintExchange.esiti.dati');
        Route::post('/cintExchange/esiti/scadute', [\App\Http\Controllers\CintExchangeOutcomesController::class, 'overdue'])
            ->middleware('throttle:60,1')->name('cintExchange.esiti.scadute');
        Route::post('/cintExchange/esiti/verifiche/{eventId}/chiudi', [\App\Http\Controllers\CintExchangeOutcomesController::class, 'close'])
            ->where('eventId', '[0-9]{1,18}')->middleware('throttle:30,1')->name('cintExchange.esiti.chiudi');
        Route::post('/cintExchange/esiti/verifiche/{eventId}/accredita', [\App\Http\Controllers\CintExchangeOutcomesController::class, 'credit'])
            ->where('eventId', '[0-9]{1,18}')->middleware('throttle:20,1')->name('cintExchange.esiti.accredita');
        Route::get('/cintExchange/esiti/comunicazioni/{eventId}', [\App\Http\Controllers\CintExchangeOutcomesController::class, 'detail'])
            ->where('eventId', '[0-9]{1,18}')->name('cintExchange.esiti.comunicazioni');
        Route::get('/cintExchange/configurazione', [\App\Http\Controllers\CintExchangeController::class, 'configurazione'])->name('cintExchange.configurazione');
        // chiamata reale verso Cint: POST (CSRF) e max 6 test al minuto
        Route::post('/cintExchange/configurazione/test', [\App\Http\Controllers\CintExchangeController::class, 'testConnection'])
            ->middleware('throttle:6,1')->name('cintExchange.testConnection');
        // parametri economici dell'incentivo (file JSON in storage/app, nessuna tabella)
        Route::post('/cintExchange/configurazione/incentivo', [\App\Http\Controllers\CintExchangeController::class, 'saveIncentive'])
            ->middleware('throttle:20,1')->name('cintExchange.incentive.save');

    // ============================================
    // TOOLS - Primis Settings (impostazioni Primis in sola lettura: lingue disponibili)
    // ============================================
        Route::get('/primisSettings', [\App\Http\Controllers\PrimisSettingsController::class, 'index'])->name('primisSettings.index');

    // ============================================
    // PANEL - Gestione Utenti
    // ============================================

        Route::get('/panelUsers', [PanelUsersController::class, 'index'])->name('panelUsers.index');
        Route::get('/panelUsers/data', [PanelUsersController::class, 'getData'])->name('panelUsers.data');
        Route::get('/panelUsers/panel-stats', [PanelUsersController::class, 'getPanelStats'])->name('panelUsers.panelStats');
        Route::post('/panelUsers/search-preview', [PanelUsersController::class, 'searchPreview'])->name('panelUsers.searchPreview');
        Route::post('/panelUsers/search-download', [PanelUsersController::class, 'searchDownload'])->name('panelUsers.searchDownload');
        Route::get('/panelUsers/inactive-summary', [PanelUsersController::class, 'getInactiveSummary'])->name('panelUsers.inactiveSummary');
        Route::get('/panelUsers/inactive-list', [PanelUsersController::class, 'getInactiveList'])->name('panelUsers.inactiveList');
        Route::get('/panelUsers/inactive-download', [PanelUsersController::class, 'downloadInactiveList'])->name('panelUsers.downloadInactiveList');
        Route::post('/panelUsers/inactive-disable', [PanelUsersController::class, 'disableInactiveUsers'])->name('panelUsers.disableInactiveUsers');
        Route::get('/panelUsers/active-summary', [PanelUsersController::class, 'getActiveSummary'])->name('panelUsers.activeSummary');
        Route::post('/panelUsers/sync-actions', [PanelUsersController::class, 'syncActions'])->name('panelUsers.syncActions');
        Route::get('/panelUsers/anomalies/summary', [PanelUsersController::class, 'getAnomaliesSummary'])->name('panelUsers.anomalies.summary');
        Route::get('/panelUsers/anomalies/unconfirmed', [PanelUsersController::class, 'getUnconfirmedList'])->name('panelUsers.anomalies.unconfirmed');
        Route::get('/panelUsers/anomalies/implausible-age', [PanelUsersController::class, 'getImplausibleAgeList'])->name('panelUsers.anomalies.implausibleAge');
        Route::post('/panelUsers/anomalies/update-birth-date/{user_id}', [PanelUsersController::class, 'updateBirthDate'])->name('panelUsers.anomalies.updateBirthDate');
        Route::get('/panelUsers/anomalies/suspicious-email', [PanelUsersController::class, 'getSuspiciousEmailList'])->name('panelUsers.anomalies.suspiciousEmail');
        Route::post('/panelUsers/anomalies/update-email/{user_id}', [PanelUsersController::class, 'updateEmail'])->name('panelUsers.anomalies.updateEmail');
        Route::post('/panelUsers/anomalies/whitelist-domain', [PanelUsersController::class, 'whitelistEmailDomain'])->name('panelUsers.anomalies.whitelistDomain');
        Route::get('/panelUsers/anomalies/missing-geo', [PanelUsersController::class, 'getMissingGeoSummary'])->name('panelUsers.anomalies.missingGeo');
        Route::post('/panelUsers/anomalies/missing-geo/apply', [PanelUsersController::class, 'applyMissingGeo'])->name('panelUsers.anomalies.applyMissingGeo');
        Route::get('/panelUsers/anomalies/data-summary', [PanelUsersController::class, 'getDataAnomaliesSummary'])->name('panelUsers.anomalies.dataSummary');
        Route::get('/panelUsers/anomalies/reg-date', [PanelUsersController::class, 'getInvalidRegDateList'])->name('panelUsers.anomalies.regDate');
        Route::post('/panelUsers/anomalies/update-reg-date/{user_id}', [PanelUsersController::class, 'updateRegDate'])->name('panelUsers.anomalies.updateRegDate');
        Route::get('/panelUsers/anomalies/birth-date-format', [PanelUsersController::class, 'getInvalidBirthDateFormatList'])->name('panelUsers.anomalies.birthDateFormat');
        Route::get('/panelUsers/anomalies/missing-gender', [PanelUsersController::class, 'getMissingGenderList'])->name('panelUsers.anomalies.missingGender');
        Route::get('/panelUsers/anomalies/name-gender-mismatch', [PanelUsersController::class, 'getNameGenderMismatchList'])->name('panelUsers.anomalies.nameGenderMismatch');
        Route::post('/panelUsers/anomalies/update-gender/{user_id}', [PanelUsersController::class, 'updateGender'])->name('panelUsers.anomalies.updateGender');
        Route::post('/panelUsers/anomalies/hash-plaintext-passwords', [PanelUsersController::class, 'hashPlaintextPasswords'])->name('panelUsers.anomalies.hashPasswords');

    // ============================================
    // USER actions
    // ============================================
    Route::get('/user/{user_id}', [UserProfileController::class, 'show'])->name('user.profile');

    Route::get('/user/{user_id}/respint-log/summary', [UserProfileController::class, 'respintLogSummary'])->name('user.respint.summary');
    Route::get('/user/{user_id}/respint-log', [UserProfileController::class, 'respintLogDetail'])->name('user.respint.log');
    Route::post('/user/{user_id}/deactivate', [UserProfileController::class, 'deactivate'])->name('user.deactivate');
    Route::post('/user/{user_id}/delete', [UserProfileController::class, 'delete'])->name('user.delete');
    Route::post('/user/{user_id}/activate', [UserProfileController::class, 'activate'])->name('user.activate');
    Route::post('/user/{user_id}/update-info', [UserProfileController::class, 'updateAnagrafica'])->name('user.update.info');
    Route::post('/user/{user_id}/bonus-malus', [UserProfileController::class, 'assignBonusMalus'])->name('user.bonus.malus');
    Route::post('/user/{user_id}/quality-malus', [UserProfileController::class, 'assignQualityMalus'])->name('user.quality.malus');
    Route::post('/user/{user_id}/ban', [UserProfileController::class, 'ban'])->name('user.ban');
    Route::post('/user/{user_id}/notes', [UserProfileController::class, 'storeNote'])->name('user.notes.store');
    Route::post('/user/{user_id}/notes/{note}/update', [UserProfileController::class, 'updateNote'])->name('user.notes.update');
    Route::post('/user/{user_id}/notes/{note}/delete', [UserProfileController::class, 'deleteNote'])->name('user.notes.delete');


    // ============================================
    // TARGET FIELD
    // ============================================
    Route::get('/fieldControl/targetField', [TargetFieldController::class, 'index'])->name('targetField.index');
    Route::get('/fieldControl/targetField/getQuestionDetail', [TargetFieldController::class, 'getQuestionDetail'])->name('targetField.getQuestionDetail');
    Route::get('/fieldControl/targetField/getTargetUIDs', [TargetFieldController::class, 'getTargetUIDs'])->name('targetField.getTargetUIDs');
    Route::get('/fieldControl/targetField/fetchTargets', [TargetFieldController::class, 'fetchTargets'])->name('targetField.fetchTargets');
    Route::post('/fieldControl/targetField/addTarget', [TargetFieldController::class, 'addTarget'])->name('targetField.addTarget');
    Route::post('/fieldControl/targetField/assignTarget', [TargetFieldController::class, 'assignTarget'])->name('targetField.assignTarget');

    // ============================================
    // PANORAMICA (analisi field domanda per domanda)
    // ============================================
    Route::get('/fieldControl/panoramica', [PanoramicaController::class, 'index'])->name('panoramica.index');
    Route::get('/fieldControl/panoramica/question', [PanoramicaController::class, 'question'])->name('panoramica.question');
    Route::get('/fieldControl/panoramica/family', [PanoramicaController::class, 'family'])->name('panoramica.family');
    Route::get('/fieldControl/panoramica/export-open', [PanoramicaController::class, 'exportOpen'])->name('panoramica.exportOpen');

    // ============================================
    // PREMI PANEL
    // ============================================

    Route::get('/premi-panel', [PremiPanelController::class, 'index'])->name('premi.panel');
    Route::post('/premi-panel/paypal/{id}/pay', [PremiPanelController::class, 'payPaypal']) ->name('premi.panel.paypal.pay');
    Route::post('/premi-panel/{id}/delete', [PremiPanelController::class, 'deleteReward']) ->name('premi.panel.delete');
    Route::get('/premi-panel/data', [PremiPanelController::class, 'data'])->name('premi.panel.data');
    Route::get('/premi-panel/summary', [PremiPanelController::class, 'summary'])->name('premi.panel.summary');
    Route::post('/premi-panel/paypal/{id}/note', [PremiPanelController::class, 'savePaypalNote'])
    ->name('premi.panel.paypal.note');
    Route::post('/premi-panel/amazon/bulk-pay', [PremiPanelController::class, 'bulkPayAmazon'])
    ->name('premi.panel.amazon.bulk.pay');
    Route::post('/premi-panel/amazon/import-csv', [PremiPanelController::class, 'importAmazonCsv'])
    ->name('premi.panel.amazon.import.csv');
    Route::get('/premi-panel/download-export/{filename}', [PremiPanelController::class, 'downloadExport'])
    ->name('premi.panel.download.export');
    Route::get('/premi-panel/paypal/export-missing-email', [PremiPanelController::class, 'exportPaypalMissingEmail'])
    ->name('premi.panel.paypal.export.missing.email');

    // ============================================
    // RECRUITMENT
    // ============================================
    Route::get('/recruitment', [RecruitmentController::class, 'index'])->name('recruitment.index');

    Route::get('/recruitment/daily', [RecruitmentController::class, 'daily'])->name('recruitment.daily');
    Route::get('/recruitment/costs', [RecruitmentController::class, 'costs'])->name('recruitment.costs');
    Route::get('/recruitment/activity', [RecruitmentController::class, 'activity'])->name('recruitment.activity');
    Route::get('/recruitment/stats', [RecruitmentController::class, 'stats'])->name('recruitment.stats');
    Route::get('/recruitment/latest-registrations', [RecruitmentController::class, 'latestRegistrations'])
    ->name('recruitment.latestRegistrations');
    Route::get('/recruitment/summary-year', [RecruitmentController::class, 'summaryYear'])
    ->name('recruitment.summaryYear');
    Route::get('/recruitment/campaigns/list', [RecruitmentController::class, 'campaignsList'])
    ->name('recruitment.campaigns.list');
    Route::post('/recruitment/campaigns/store', [RecruitmentController::class, 'storeCampaign'])
    ->name('recruitment.campaigns.store');
    Route::post('/recruitment/campaigns/update', [RecruitmentController::class, 'updateCampaign'])
    ->name('recruitment.campaigns.update');
    Route::get('/recruitment/report/export', [RecruitmentController::class, 'exportReport'])
    ->name('recruitment.report.export');
    Route::get('/recruitment/report/referrals', [RecruitmentController::class, 'reportReferrals'])
    ->name('recruitment.report.referrals');
    Route::get('/recruitment/bonus/users', [RecruitmentController::class, 'bonusUsersData'])
    ->name('recruitment.bonus.users');
    Route::post('/recruitment/bonus/assign', [RecruitmentController::class, 'assignBonus'])
    ->name('recruitment.bonus.assign');

    // ============================================
    // TICKETS
    // ============================================
    Route::get('/tickets', [\App\Http\Controllers\TicketsController::class, 'index'])->name('tickets.index');
    Route::get('/tickets/{ticketId}/detail', [\App\Http\Controllers\TicketsController::class, 'detail'])->name('tickets.detail');
    Route::post('/tickets/{ticketId}/update', [\App\Http\Controllers\TicketsController::class, 'update'])->name('tickets.update');

    // ============================================
    // REFERRAL - Invita un amico
    // ============================================
    Route::get('/referral', [ReferralController::class, 'index'])->name('referral.index');
    Route::get('/referral/{refUserId}/detail', [ReferralController::class, 'detail'])->name('referral.detail');
    Route::post('/referral/remove', [ReferralController::class, 'removeReferral'])->name('referral.remove');
    Route::post('/referral/assign-bonus', [ReferralController::class, 'assignBonus'])->name('referral.assignBonus');
    Route::post('/referral/welcome-bonus/check', [ReferralController::class, 'checkWelcomeReferralBonus'])->name('referral.welcomeBonus.check');
    Route::post('/referral/welcome-bonus/pay', [ReferralController::class, 'payWelcomeReferralBonus'])->name('referral.welcomeBonus.pay');
        Route::get('/referral/export/new', [ReferralController::class, 'exportNewInvites'])->name('referral.export.new');
    Route::get('/referral/export/all', [ReferralController::class, 'exportAllInvites'])->name('referral.export.all');
        Route::get('/referral/export/report', [ReferralController::class, 'exportBonusReport'])->name('referral.export.report');
            Route::post('/referral/recalculate-maturato', [ReferralController::class, 'recalculateMaturato'])
        ->name('referral.recalculateMaturato');

    // ============================================
    // NOTIFICHE TOPBAR
    // ============================================
    Route::get('/notifications/summary', [NotificationsController::class, 'summary'])
        ->name('notifications.summary');


    // ============================================
    // PRIMIS API proxy
    // ============================================
    Route::get('/primis/info', [PrimisController::class, 'getInfo']);
    Route::get('/primis/projects', [PrimisController::class, 'getProjects']);
    Route::get('/primis/projects/{projectName}/surveys/{surveyId}', [PrimisController::class, 'getSurvey']);
    Route::get('/primis/projects/{projectName}/surveys/{surveyId}/questions', [PrimisController::class, 'getQuestions']);
});
