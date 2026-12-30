{{-- Duplicati: il controllo parte dal bottone in alto (fieldQuality.js) e si ripete da #btnSimilarity, i risultati li disegna public/js/similarity.js --}}
<div id="simPanel" class="sm-panel"
    data-prj="{{ $prj }}"
    data-sid="{{ $sid }}"
    data-token="{{ csrf_token() }}"
    data-check="{{ route('fieldQuality.similarityCheck') }}"
    data-answers="{{ route('fieldQuality.similarityAnswers') }}"
    data-flag="{{ route('fieldQuality.similarityFlag') }}"
    data-unflag="{{ route('fieldQuality.similarityUnflag') }}"
    data-user="{{ url('/user') }}">
    <div class="sm-hero">
        <div class="sm-hero-top">
            <div>
                <h2 class="sm-title">Ci sono interviste troppo simili?</h2>
                <p class="sm-sub" id="simSub">Confronta le risposte di ogni intervista con tutte le altre. Con migliaia di interviste servono circa 30 secondi.</p>
            </div>
            <div class="sm-hero-actions">
                <button type="button" class="sm-btn sm-btn-ghost" id="simCsv" hidden>Scarica Excel (.csv)</button>
                <button type="button" class="sm-btn sm-btn-ghost" id="btnSimilarity"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> <span>Ripeti il controllo</span></button>
                <button type="button" class="sm-btn sm-btn-ghost" id="simClose"><i class="bi bi-x-lg" aria-hidden="true"></i> Chiudi</button>
            </div>
        </div>
        <div id="simKpis" class="sm-kpis"></div>
    </div>
    <div id="simBody" class="sm-body" aria-live="polite"></div>
</div>
