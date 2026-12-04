@php
    // Nazioni (valore salvato => codice ISO 3166-1 per la bandiera). L'ordine è
    // quello storico del select: Italia per prima, poi alfabetico, "Altro" in coda.
    $paesiFlag = [
        'Italia' => 'it', 'Albania' => 'al', 'Algeria' => 'dz', 'Arabia Saudita' => 'sa', 'Argentina' => 'ar',
        'Australia' => 'au', 'Austria' => 'at', 'Belgio' => 'be', 'Bielorussia' => 'by', 'Bolivia' => 'bo',
        'Bosnia ed Erzegovina' => 'ba', 'Brasile' => 'br', 'Bulgaria' => 'bg', 'Cambogia' => 'kh', 'Camerun' => 'cm',
        'Canada' => 'ca', 'Ciad' => 'td', 'Cile' => 'cl', 'Cina' => 'cn', 'Cipro' => 'cy', 'Colombia' => 'co',
        'Corea del Nord' => 'kp', 'Corea del Sud' => 'kr', "Costa d'Avorio" => 'ci', 'Costa Rica' => 'cr',
        'Croazia' => 'hr', 'Cuba' => 'cu', 'Danimarca' => 'dk', 'Ecuador' => 'ec', 'Egitto' => 'eg',
        'El Salvador' => 'sv', 'Emirati Arabi Uniti' => 'ae', 'Eritrea' => 'er', 'Estonia' => 'ee', 'Etiopia' => 'et',
        'Filippine' => 'ph', 'Finlandia' => 'fi', 'Francia' => 'fr', 'Gabon' => 'ga', 'Gambia' => 'gm',
        'Georgia' => 'ge', 'Germania' => 'de', 'Ghana' => 'gh', 'Giappone' => 'jp', 'Giordania' => 'jo',
        'Grecia' => 'gr', 'Guinea' => 'gn', 'Honduras' => 'hn', 'India' => 'in', 'Indonesia' => 'id', 'Iran' => 'ir',
        'Iraq' => 'iq', 'Irlanda' => 'ie', 'Islanda' => 'is', 'Israele' => 'il', 'Jamaica' => 'jm',
        'Kazakistan' => 'kz', 'Kenya' => 'ke', 'Kuwait' => 'kw', 'Laos' => 'la', 'Lettonia' => 'lv',
        'Libano' => 'lb', 'Libia' => 'ly', 'Lussemburgo' => 'lu', 'Madagascar' => 'mg', 'Malaysia' => 'my',
        'Mali' => 'ml', 'Malta' => 'mt', 'Marocco' => 'ma', 'Messico' => 'mx', 'Mozambico' => 'mz', 'Nepal' => 'np',
        'Norvegia' => 'no', 'Nuova Zelanda' => 'nz', 'Olanda' => 'nl', 'Pakistan' => 'pk', 'Panama' => 'pa',
        'Paraguay' => 'py', 'Perù' => 'pe', 'Polonia' => 'pl', 'Portogallo' => 'pt', 'Regno Unito' => 'gb',
        'Repubblica Ceca' => 'cz', 'Romania' => 'ro', 'Russia' => 'ru', 'Senegal' => 'sn', 'Serbia' => 'rs',
        'Singapore' => 'sg', 'Slovenia' => 'si', 'Spagna' => 'es', 'Stati Uniti' => 'us', 'Sudafrica' => 'za',
        'Svezia' => 'se', 'Svizzera' => 'ch', 'Thailandia' => 'th', 'Turchia' => 'tr', 'Ucraina' => 'ua',
        'Ungheria' => 'hu', 'Uruguay' => 'uy', 'Vietnam' => 'vn', 'Zambia' => 'zm', 'Zimbabwe' => 'zw',
    ];
@endphp
<div class="modal fade sc-modal" id="createSurveyModal" tabindex="-1" aria-labelledby="createSurveyModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <form id="createSurveyForm">
        @csrf
        <div class="modal-header">
          <div class="sc-header-icon"><i class="fas fa-folder-plus"></i></div>
          <div>
            <h5 class="modal-title" id="createSurveyModalLabel">Crea Nuovo Progetto</h5>
            <div class="sc-header-sub">Collega un SID e imposta panel, target e dettagli della ricerca</div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
        </div>

        <div class="modal-body">

          <!-- Progetto -->
          <section class="sc-section">
            <div class="sc-section-title"><i class="fas fa-link"></i> Progetto</div>

            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <div class="input-group">
                  <div class="input-group-prepend">
                    <span class="input-group-text">Codice SID:</span>
                  </div>
                  <div class="flex-grow-1">
                    <div class="search-select" data-target-select="#sid">
                      <button type="button" class="search-select-toggle">
                        <span class="search-select-label">-- Seleziona SID --</span>
                        <i class="fa-solid fa-chevron-down"></i>
                      </button>
                      <div class="search-select-dropdown" style="display:none;">
                        <div class="search-select-box">
                          <input type="text" class="search-select-input" placeholder="Cerca SID..." autocomplete="off">
                        </div>
                        <div class="search-select-options"></div>
                      </div>
                    </div>
                    <select required class="custom-select d-none" name="sid" id="sid">
                      <option value="">-- Seleziona SID --</option>
                    </select>
                  </div>
                </div>
              </div>
              <div class="col-md-6">
                <div class="input-group">
                  <div class="input-group-prepend">
                    <span class="input-group-text">Codice PRJ:</span>
                  </div>
                  <input type="text" class="form-control" name="prj" id="prj" readonly>
                </div>
              </div>
            </div>

            <div class="input-group">
              <div class="input-group-prepend">
                <span class="input-group-text">Cliente:</span>
              </div>
              <div class="flex-grow-1" id="clienteFieldWrapper">
                <!-- Qui inseriamo l'HTML (select o input) via JS -->
              </div>
            </div>
          </section>

          <!-- Impostazioni -->
          <section class="sc-section">
            <div class="sc-section-title"><i class="fas fa-sliders-h"></i> Impostazioni</div>

            <div class="row g-3">
              <div class="col-md-6">
                <div class="input-group">
                  <div class="input-group-prepend">
                    <label class="input-group-text" for="tipologia">Tipologia:</label>
                  </div>
                  <select name="tipologia" required class="custom-select" id="tipologia">
                    <option value="CAWI">CAWI</option>
                    <option value="CATI">CATI</option>
                    <option value="CAPI">CAPI</option>
                  </select>
                </div>
              </div>

              <div class="col-md-6">
                <div class="input-group">
                  <div class="input-group-prepend">
                    <label class="input-group-text" for="panel">Panel:</label>
                  </div>
                  <select name="panel" required class="custom-select" id="panel">
                    <option value="1">Millebytes</option>
                    <option value="0">Esterno</option>
                    <option value="2">Target</option>
                  </select>
                </div>
              </div>
            </div>
            <div class="sc-hint" id="panelLockHint" style="display:none;">
              <i class="fas fa-lock"></i> Per le ricerche CATI e CAPI il panel è sempre <strong>Target</strong>.
            </div>
          </section>

          <!-- Parametri ricerca e target: visibili solo con panel Millebytes -->
          <section class="sc-section" id="panelParams">
            <div class="sc-section-title"><i class="fas fa-bullseye"></i> Parametri e target</div>

            <div id="infoRicerca">
              <div class="row g-3 mb-3">
                <div class="col-md-4">
                  <div class="input-group">
                    <span class="input-group-text">IR:</span>
                    <input type="number" class="form-control" id="ir" name="ir">
                  </div>
                </div>
                <div class="col-md-4">
                  <div class="input-group">
                    <span class="input-group-text">Durata:</span>
                    <input type="number" class="form-control" id="loi" name="loi">
                  </div>
                </div>
                <div class="col-md-4">
                  <div class="input-group">
                    <span class="input-group-text">Punti:</span>
                    <input type="number" class="form-control" name="point" id="point" placeholder="Infinity">
                  </div>
                </div>
              </div>

              <div class="input-group mb-3">
                <span class="input-group-text">Argomento:</span>
                <input id="argomento" type="text" class="form-control" name="argomento">
              </div>
            </div>

            <div id="genderAge">
              <div class="row g-3">
                <div class="col-md-6">
                  <div class="input-group">
                    <label class="input-group-text" for="sex_target_create">Genere:</label>
                    <select required name="sex_target" class="custom-select" id="sex_target_create">
                      <option value="1">Uomo</option>
                      <option value="2">Donna</option>
                      <option value="3" selected>Uomo/Donna</option>
                    </select>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="input-group">
                    <span class="input-group-text">Età:</span>
                    <input name="age1_target" type="number" class="form-control" placeholder="18">
                    <input name="age2_target" type="number" class="form-control" placeholder="65">
                  </div>
                </div>
              </div>
            </div>
          </section>

          <!-- Dettagli -->
          <section class="sc-section">
            <div class="sc-section-title"><i class="fas fa-clipboard-list"></i> Dettagli</div>

            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <div class="input-group">
                  <span class="input-group-text">Interviste:</span>
                  <input required type="number" class="form-control" name="goal" placeholder="0">
                </div>
              </div>
              <div class="col-md-6">
                <div class="input-group">
                  <span class="input-group-text">Chiusura Field:</span>
                  <input type="date" class="form-control" name="end_date">
                </div>
              </div>
            </div>

            <div class="input-group mb-3">
              <span class="input-group-text">Descrizione:</span>
              <input required type="text" class="form-control" name="descrizione" placeholder="Inserire descrizione">
            </div>

            <div class="input-group" id="createSingleCountry">
              <div class="input-group-prepend">
                <span class="input-group-text">Nazione:</span>
              </div>
              <div class="flex-grow-1">
                <div class="search-select" data-target-select="#paese">
                  <button type="button" class="search-select-toggle">
                    <span class="search-select-label">Italia</span>
                    <i class="fa-solid fa-chevron-down"></i>
                  </button>
                  <div class="search-select-dropdown" style="display:none;">
                    <div class="search-select-box">
                      <input type="text" class="search-select-input" placeholder="Cerca nazione..." autocomplete="off">
                    </div>
                    <div class="search-select-options"></div>
                  </div>
                </div>
                <select required name="paese" class="custom-select d-none" id="paese">
                  @foreach ($paesiFlag as $nome => $iso)
                    <option value="{{ $nome }}" data-flag="{{ $iso }}"{{ $nome === 'Italia' ? ' selected' : '' }}>{{ $nome }}</option>
                  @endforeach
                  <option value="Altro">Altro</option>
                </select>
              </div>
            </div>

            @include('partials.survey-multicountry', ['mcId' => 'create'])
          </section>

        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light sc-btn-cancel" data-bs-dismiss="modal">Annulla</button>
          <button type="submit" class="btn btn-primary sc-btn-save"><i class="fas fa-check me-1"></i> Crea Progetto</button>
        </div>
      </form>
    </div>
  </div>
</div>
