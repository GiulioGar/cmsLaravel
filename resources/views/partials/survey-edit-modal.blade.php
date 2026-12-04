<!-- Modale per Modifica Ricerca -->
<div class="modal fade sc-modal" id="editSurveyModal" tabindex="-1" aria-labelledby="editSurveyModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <!-- Il form punta al controller in AJAX, quindi niente action qui -->
      <form id="editSurveyForm">
        @csrf
        <!-- Spoofing PUT di Laravel -->
        <input type="hidden" name="_method" value="PUT">
        <!-- ID del record -->
        <input type="hidden" name="id" id="survey-id">

        <div class="modal-header">
          <div class="sc-header-icon"><i class="fas fa-pen-to-square"></i></div>
          <div>
            <h5 class="modal-title" id="editSurveyModalLabel">Modifica Ricerca</h5>
            <div class="sc-header-sub">Aggiorna panel, target e dettagli della ricerca</div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
        </div>

        <div class="modal-body">

          <!-- Progetto -->
          <section class="sc-section">
            <div class="sc-section-title"><i class="fas fa-link"></i> Progetto</div>

            <div class="input-group mb-3">
              <div class="input-group-prepend">
                <span class="input-group-text">Codice SID:</span>
              </div>
              <input required type="text" class="form-control" name="sur_id" id="sur_id" placeholder="">
            </div>

            <div class="input-group">
              <div class="input-group-prepend">
                <span class="input-group-text">Descrizione:</span>
              </div>
              <input type="text" class="form-control" name="description" id="descrizione" placeholder="Es. Ipsos_Pack_Test_per_BAT">
            </div>
          </section>

          <!-- Impostazioni -->
          <section class="sc-section">
            <div class="sc-section-title"><i class="fas fa-sliders-h"></i> Impostazioni</div>

            <div class="row g-3">
              <div class="col-md-6">
                <div class="input-group">
                  <div class="input-group-prepend">
                    <span class="input-group-text">Tipologia:</span>
                  </div>
                  <!-- Solo informativa (non inviata): la tipologia non si modifica da qui -->
                  <input type="text" class="form-control" id="tipologia_edit" readonly>
                </div>
              </div>

              <div class="col-md-6">
                <div class="input-group">
                  <div class="input-group-prepend">
                    <label class="input-group-text" for="panelMod">Panel:</label>
                  </div>
                  <!-- 1=Millebytes, 0=Esterno, 2=Target -->
                  <select name="panel" required class="custom-select" id="panelMod">
                    <option value="1">Millebytes</option>
                    <option value="0">Esterno</option>
                    <option value="2">Target</option>
                  </select>
                </div>
              </div>
            </div>
            <div class="sc-hint" id="editPanelLockHint" style="display:none;">
              <i class="fas fa-lock"></i> Per le ricerche CATI e CAPI il panel è sempre <strong>Target</strong>.
            </div>

            <div class="row g-3 mt-0">
              <div class="col-md-6">
                <div class="input-group">
                  <div class="input-group-prepend">
                    <label class="input-group-text" for="stato">Stato:</label>
                  </div>
                  <select name="stato" class="custom-select" id="stato">
                    <option value="0">Aperto</option>
                    <option value="1">Chiuso</option>
                  </select>
                </div>
              </div>
            </div>
          </section>

          <!-- Target -->
          <section class="sc-section">
            <div class="sc-section-title"><i class="fas fa-bullseye"></i> Target</div>

            <div class="row g-3">
              <div class="col-md-6">
                <div class="input-group">
                  <label class="input-group-text" for="sex_target">Genere:</label>
                  <!-- 1=Uomo, 2=Donna, 3=Uomo/Donna -->
                  <select required name="sex_target" class="custom-select" id="sex_target">
                    <option value="3">Uomo/Donna</option>
                    <option value="1">Uomo</option>
                    <option value="2">Donna</option>
                  </select>
                </div>
              </div>
              <div class="col-md-6">
                <div class="input-group">
                  <span class="input-group-text">Età:</span>
                  <input name="age1_target" type="number" class="form-control" id="age1_target" placeholder="età minima">
                  <input name="age2_target" type="number" class="form-control" id="age2_target" placeholder="età massima">
                </div>
              </div>
            </div>
          </section>

          <!-- Dettagli -->
          <section class="sc-section">
            <div class="sc-section-title"><i class="fas fa-clipboard-list"></i> Dettagli</div>

            <div class="row g-3">
              <div class="col-md-6">
                <div class="input-group">
                  <span class="input-group-text">Interviste:</span>
                  <input required type="number" class="form-control" name="goal" id="goal_edit" placeholder="0">
                </div>
              </div>
              <div class="col-md-6">
                <div class="input-group">
                  <span class="input-group-text">Chiusura Field:</span>
                  <input type="date" class="form-control" name="end_field" id="end_field" placeholder="AAAA-MM-GG">
                </div>
              </div>
            </div>

            @include('partials.survey-multicountry', ['mcId' => 'edit'])
          </section>

        </div> <!-- /modal-body -->

        <div class="modal-footer">
          <button type="button" class="btn btn-light sc-btn-cancel" data-bs-dismiss="modal">Annulla</button>
          <button type="submit" class="btn btn-primary sc-btn-save"><i class="fas fa-check me-1"></i> Salva</button>
        </div>
      </form>
    </div>
  </div>
</div>
