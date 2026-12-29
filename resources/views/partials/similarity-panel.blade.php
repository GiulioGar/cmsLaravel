{{-- Controlla duplicati: riempito da public/js/similarity.js dopo il click su #btnSimilarity --}}
<section id="simPanel" class="sm-panel" hidden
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
                <h2 class="sm-title">Controlla duplicati</h2>
                <p class="sm-sub" id="simSub"></p>
            </div>
            <div class="sm-hero-actions">
                <button type="button" class="sm-btn sm-btn-ghost" id="simCsv" hidden>Scarica Excel (.csv)</button>
                <button type="button" class="sm-btn sm-btn-ghost" id="simClose">Chiudi</button>
            </div>
        </div>
        <div id="simKpis" class="sm-kpis"></div>
    </div>
    <div id="simBody" class="sm-body" aria-live="polite"></div>
</section>
