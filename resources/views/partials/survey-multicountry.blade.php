{{-- Configurazione multicountry, condivisa tra modale Crea e Modifica.
     $mcId = suffisso univoco degli id --}}
<div class="sc-mc" data-mc>
  <div class="form-check form-switch sc-mc-switch">
    <input class="form-check-input" type="checkbox" name="multicountry" value="1" id="mc_enabled_{{ $mcId }}" data-mc-toggle>
    <label class="form-check-label" for="mc_enabled_{{ $mcId }}">Ricerca multicountry</label>
  </div>

  <div class="sc-mc-body" data-mc-body style="display:none;">
    <div class="sc-mc-toolbar">
      <div class="input-group">
        <span class="input-group-text">Variabile di split:</span>
        <input type="text" class="form-control" name="mc_variable" data-mc-variable
               list="mc_variables_{{ $mcId }}" placeholder="lan" autocomplete="off" maxlength="30">
        <datalist id="mc_variables_{{ $mcId }}" data-mc-datalist></datalist>
      </div>
      <button type="button" class="btn btn-outline-primary sc-mc-detect" data-mc-detect>
        <i class="fas fa-magnifying-glass me-1"></i> Rileva e verifica
      </button>
    </div>

    <div class="sc-mc-head">
      <span>Paese</span>
      <span>Valori</span>
      <span>Obiettivo</span>
      <span>Interviste trovate</span>
      <span></span>
    </div>
    <div data-mc-rows></div>

    <div class="sc-mc-footer">
      <button type="button" class="btn btn-sm btn-light" data-mc-add><i class="fas fa-plus me-1"></i> Aggiungi paese</button>
      <span>Obiettivo totale: <strong data-mc-total>0</strong></span>
    </div>

    <div class="sc-mc-report" data-mc-report style="display:none;"></div>
    <div class="form-text">Più valori per lo stesso paese vanno separati da virgola.</div>
  </div>

  <template data-mc-template>
    <div class="sc-mc-row" data-mc-row>
      <div class="sc-mc-country">
        <span class="fi sc-mc-flag" data-mc-flag></span>
        <select class="custom-select" data-mc-field="code">
          <option value="">-- Paese --</option>
          @foreach (\App\Services\MulticountryService::COUNTRIES as $code => $country)
            <option value="{{ $code }}" data-flag="{{ $country[1] }}">{{ $country[0] }}</option>
          @endforeach
        </select>
      </div>
      <input type="text" class="form-control" data-mc-field="values" placeholder="1">
      <input type="number" min="0" class="form-control" data-mc-field="goal" placeholder="0">
      <span class="sc-mc-found" data-mc-found>—</span>
      <button type="button" class="btn btn-sm btn-light sc-mc-remove" data-mc-remove title="Rimuovi paese">
        <i class="fas fa-trash"></i>
      </button>
    </div>
  </template>
</div>
