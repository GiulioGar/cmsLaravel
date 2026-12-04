@extends('layouts.main')

@section('head')
<link rel="stylesheet" href="{{ asset('css/surveys.css') }}?v={{ @filemtime(public_path('css/surveys.css')) }}">
<link rel="stylesheet" href="{{ asset('css/search-select.css') }}?v={{ @filemtime(public_path('css/search-select.css')) }}">
<link rel="stylesheet" href="{{ asset('css/survey-modals.css') }}?v={{ @filemtime(public_path('css/survey-modals.css')) }}">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/flag-icons/7.2.3/css/flag-icons.min.css">
@endsection

@section('content')

<main class="content">

    <div class="container">
<div class="sv-page-head">
    <div class="sv-page-head-start">
        <div class="sv-page-icon"><i class="fas fa-layer-group"></i></div>
        <div>
            <h1 class="sv-title">Elenco Ricerche</h1>
            <div class="sv-subtitle">Gestione progetti, stato field e metriche principali</div>
        </div>
    </div>

    <button class="btn btn-success sv-btn" id="btnOpenCreateModal">
        <i class="fas fa-plus me-2"></i> Nuovo Progetto
    </button>
</div>

<div class="card surveys-card">
    <div class="card-body p-2 p-md-3">


        <table id="surveys-table" class="table table-sm align-middle surveys-table w-100">

            <thead>
                <tr>
                    <th class="text-start">Codice</th>
                    <th class="text-start">Ricerca</th>
                    <th class="text-center">Panel</th>
                    <th class="text-end">Complete</th>
                    <th class="text-center">IR Panel</th>
                    <th class="text-center">IR Surv</th>
                    <th class="text-center">Fine Field</th>
                    <th class="text-center">Giorni</th>
                    <th class="text-end">Costo</th>
                    <th class="text-end">Bytes</th>
                    <th class="text-center">Primis</th>
                    <th class="text-center" title="Modifica" aria-label="Modifica"><i class="fas fa-pen"></i></th>
                </tr>
            </thead>
        </table>

     </div>
</div>

</div>

</main>


{{-- Finestra Modale per Modifica --}}
@include('partials.survey-edit-modal')

<!-- /modale Nuova ricerca -->


@include('partials.survey-create-modal')

@endsection
@section('scripts')
    <!-- jQuery (necessario per DataTables) -->
    <script src="https://code.jquery.com/jquery-3.6.4.min.js"></script>
    <script src="{{ asset('js/search-select.js') }}?v={{ @filemtime(public_path('js/search-select.js')) }}"></script>
    <script src="{{ asset('js/survey-multicountry.js') }}?v={{ @filemtime(public_path('js/survey-multicountry.js')) }}"></script>

    <!-- DataTables base + Bootstrap 5 style -->
    <script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>

<script>
$(document).ready(function() {


    /********************************************************
     * 1) Inizializziamo la tabella DataTables
     ********************************************************/
    var table = $('#surveys-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ route('surveys.data') }}',
        pageLength: 30,
        lengthMenu: [30, 50, 100],
        pagingType: "simple_numbers",
        autoWidth: false,
        // order: [],
        // ordering: false,
        columns: [
            { data: 'sur_id',            name: 'sur_id',            className: 'text-start' },
            { data: 'description',       name: 'description',       className: 'text-start sv-col-wrap' },
            { data: 'panel',             name: 'panel',             className: 'text-center' },
            { data: 'complete',          name: 'complete',          className: 'text-end' },
            { data: 'red_panel',         name: 'red_panel',         className: 'text-center' },
            { data: 'red_surv',          name: 'red_surv',          className: 'text-center' },
            { data: 'end_field',         name: 'end_field',         className: 'text-center' },
            { data: 'giorni_rimanenti',  name: 'giorni_rimanenti',  className: 'text-center' },
            { data: 'costo',             name: 'costo',             className: 'text-end' },
            { data: 'bytes',             name: 'bytes',             className: 'text-end' },
           { data: 'primis_status', name: 't_surveys.status', searchable: false, orderable: false, className: 'text-center' },

            {
                data: 'campo_edit',
                name: 'campo_edit',
                orderable: false,
                searchable: false,
                className: 'text-center'
            },
        ],
            drawCallback: function() {
        initBootstrapTooltips();
          },
        language: {
            url: "https://cdn.datatables.net/plug-ins/1.13.4/i18n/it-IT.json"
        }
    });


    /********************************************************
     * Multicountry (modali Crea e Modifica)
     ********************************************************/
    var editPrj = '';

    var createMulti = SurveyMulticountry.init(document.querySelector('#createSurveyForm [data-mc]'), {
        goalInput: document.querySelector('#createSurveyForm [name="goal"]'),
        singleCountry: document.getElementById('createSingleCountry'),
        detectUrl: '{{ route('surveys.multicountry-detect') }}',
        getSurvey: function() { return { prj: $('#prj').val(), sid: $('#sid').val() }; }
    });

    var editMulti = SurveyMulticountry.init(document.querySelector('#editSurveyForm [data-mc]'), {
        goalInput: document.getElementById('goal_edit'),
        detectUrl: '{{ route('surveys.multicountry-detect') }}',
        getSurvey: function() { return { prj: editPrj, sid: $('#sur_id').val() }; }
    });

    // Mostra il messaggio di validazione del server, se presente
    function ajaxErrorMessage(xhr) {
        var errors = xhr.responseJSON && xhr.responseJSON.errors;
        if (errors) {
            return Object.keys(errors).map(function(key) { return errors[key][0]; }).join('\n');
        }
        return 'Errore di rete o validazione';
    }

    /********************************************************
     * 2) Form di Modifica (#editSurveyForm)
     ********************************************************/
    // Coerenza Tipologia -> Panel (modale Modifica): se la tipologia non e' CAWI
    // il panel e' sempre Target e non modificabile (altre opzioni disabilitate,
    // il select resta abilitato cosi' il valore viene inviato col form).
    function syncEditPanelLock(tipologia) {
        var $panel = $('#panelMod');
        var locked = !!tipologia && tipologia !== 'CAWI';

        $panel.find('option').prop('disabled', false);
        if (locked) {
            $panel.val('2');
            $panel.find('option').not('[value="2"]').prop('disabled', true);
        }

        $panel.toggleClass('is-locked', locked);
        $('#editPanelLockHint').toggle(locked);
    }

    // Scegliendo a mano Millebytes il Genere torna al default Uomo/Donna (poi modificabile).
    // Il .val() programmatico in apertura non scatta questo evento.
    $('#panelMod').on('change', function() {
        if ($(this).val() === '1') {
            $('#sex_target').val('3');
        }
    });

    // Click su bottone "Modifica"
    $('#surveys-table').on('click', '.btn-edit', function() {
        var id = $(this).data('id');

        $.ajax({
            url: '{{ route("surveys.edit", ":id") }}'.replace(':id', id),
            type: 'GET',
            success: function(response) {
                // Riempi i campi
                $('#survey-id').val(response.id);
                $('#sur_id').val(response.sur_id);
                $('#panelMod').val(response.panel);
                $('#sex_target').val(response.sex_target);
                $('#age1_target').val(response.age1_target);
                $('#age2_target').val(response.age2_target);
                editMulti.reset();
                $('#goal_edit').val(response.goal ?? 0);
                editPrj = response.prj || '';
                editMulti.load(response.multicountry);

                // end_field arriva già "YYYY-MM-DD" dal controller
                $('#end_field').val(response.end_field ?? '');
                $('#descrizione').val(response.description);
                $('#stato').val(response.stato);

                // Tipologia (solo informativa) e blocco del Panel se non e' CAWI
                $('#tipologia_edit').val(response.tipologia || '');
                syncEditPanelLock(response.tipologia);

                // Mostra la modale
                $('#editSurveyModal').modal('show');
            },
            error: function() {
                alert('Errore nel caricamento dati');
            }
        });
    });

    // Submit del form di modifica
    $('#editSurveyForm').on('submit', function(e){
        e.preventDefault();

        var id = $('#survey-id').val();
        var formData = $(this).serialize();

            $.ajax({
                url: '{{ route("surveys.update", ":id") }}'.replace(':id', id),
                type: 'POST', // ok perché usi spoofing _method=PUT
                data: formData,
                success: function(response) {
                    if (response.success) {
                        $('#editSurveyModal').modal('hide');
                        table.ajax.reload(null, false);
                    } else {
                        alert('Errore in aggiornamento');
                    }
                },
                error: function(xhr) {
                    alert(ajaxErrorMessage(xhr));
                }
            });
    });


    /********************************************************
     * 3) Bottone "Nuovo Progetto"
     ********************************************************/
    $('#btnOpenCreateModal').on('click', function() {
        // Svuota i campi
        $('#createSurveyForm')[0].reset();
        createMulti.reset();
        $('#sid').html('<option value="">-- Seleziona SID --</option>');

        $.ajax({
            url: '{{ route('surveys.available-sids') }}',
            method: 'GET',
            success: function(response) {
                response.forEach(function(item) {
                    $('#sid').append('<option value="' + item.sid + '">' + item.sid + '</option>');
                });

                var sidSelect = document.getElementById('sid');
                var sidSearch = document.querySelector('.search-select[data-target-select="#sid"]');

                if (sidSelect) {
                    sidSelect.dispatchEvent(new Event('change', { bubbles: true }));
                }

                if (sidSearch) {
                    sidSearch.dispatchEvent(new Event('search-select:refresh'));
                }

                // Nazione: dopo il reset() riallinea etichetta/bandiera del search-select
                var paeseSelect = document.getElementById('paese');
                if (paeseSelect) {
                    paeseSelect.dispatchEvent(new Event('change', { bubbles: true }));
                }

                // Tipologia/Panel/Genere tornano ai default (CAWI, Millebytes, Uomo/Donna)
                syncTipologiaPanel();
                $('#createSurveyModal').modal('show');
            },
            error: function(){
                alert('Impossibile caricare i codici SID disponibili.');
            }
        });
    });


    /********************************************************
     * 4) Form di Creazione (#createSurveyForm)
     ********************************************************/
    $('#createSurveyForm').on('submit', function(e){
        e.preventDefault();
        var formData = $(this).serialize();

        $.ajax({
            url: '{{ route('surveys.store') }}',
            type: 'POST',
            data: formData,
            success: function(response) {
                if (response.success) {
                    $('#createSurveyModal').modal('hide');

                    // Ricarica la tabella
                    table.ajax.reload(function() {
                        table.page('first');
                        table.search('').draw(false);
                    }, false);

                } else {
                    alert('Errore nella creazione del progetto');
                }
            },
            error: function(xhr) {
                alert(ajaxErrorMessage(xhr));
            }
        });
    });


    /********************************************************
     * 5) Gestione "sid" -> "prj" -> "cliente"
     ********************************************************/
    $('#sid').on('change', function() {
        var selectedSid = $(this).val();
        if (!selectedSid) {
            $('#prj').val('');
            showClienteAsInput('');
            return;
        }

        // Recupera 'prj_name'
        $.ajax({
            url: '{{ route("surveys.prj-info") }}',
            type: 'GET',
            data: { sid: selectedSid },
            success: function(resp) {
                var prjValue = resp.prj_name || '';
                $('#prj').val(prjValue);

                if (!prjValue) {
                    showClienteAsInput('');
                } else {
                    $.ajax({
                        url: '{{ route("surveys.getClientByPrj") }}',
                        type: 'GET',
                        data: { prj: prjValue },
                        success: function(rsp) {
                            if (rsp.cliente) {
                                showClienteAsSelect(rsp.cliente);
                            } else {
                                showClienteAsInput('');
                            }
                        },
                        error: function() {
                            showClienteAsInput('');
                        }
                    });
                }
            },
            error: function() {
                $('#prj').val('');
                showClienteAsInput('');
            }
        });
    });

    function showClienteAsSelect(clienteVal) {
        var html = '<select name="cliente" id="cliente" class="form-control">'
                 + '<option value="'+ clienteVal +'" selected>'+ clienteVal +'</option>'
                 + '</select>';
        $('#clienteFieldWrapper').html(html);
    }

    function showClienteAsInput(clienteVal) {
        var html = '<input type="text" name="cliente" id="cliente" class="form-control" '
                 + ' placeholder="Inserisci cliente..." value="'+ clienteVal +'" />';
        $('#clienteFieldWrapper').html(html);
    }


    /********************************************************
     * 6) Mostra/Nascondi campi IR, LOI, etc. se panel=1
     ********************************************************/
    $(document).on('change', '#panel', function() {
        var panelVal = $(this).val();
        if (panelVal === '1') {
            $('#ir, #loi, #point, #argomento').prop('required', true);
            $('#panelParams').show();
            $('#infoRicerca').show();
            $('#genderAge').show();
            // Default Millebytes: Genere = Uomo/Donna (poi modificabile a mano).
            // Selettore limitato al form di creazione: #sex_target e' della modale di modifica.
            $('#sex_target_create').val('3');
        } else {
            $('#ir, #loi, #point, #argomento').prop('required', false);
            $('#panelParams').hide();
            $('#infoRicerca').hide();
            $('#genderAge').hide();
        }
    });

    /********************************************************
     * 6b) Coerenza Tipologia -> Panel
     *     Se la tipologia non e' CAWI il panel e' sempre "Target" (2) e
     *     non e' modificabile: le altre opzioni vengono disabilitate (il
     *     select resta abilitato, quindi il valore viene inviato col form).
     ********************************************************/
    function syncTipologiaPanel() {
        var $panel  = $('#panel');
        var locked  = $('#tipologia').val() !== 'CAWI';

        if (locked) {
            $panel.val('2');
            $panel.find('option').not('[value="2"]').prop('disabled', true);
        } else {
            $panel.find('option').prop('disabled', false);
            // Tornando a CAWI si riparte dal default Millebytes
            if ($panel.val() === '2') {
                $panel.val('1');
            }
        }

        $panel.toggleClass('is-locked', locked);
        $('#panelLockHint').toggle(locked);
        $panel.trigger('change');
    }

    $(document).on('change', '#tipologia', syncTipologiaPanel);


    /********************************************************
     * 7) Calcolo punti
     ********************************************************/
$(document).on('input change', '#ir, #loi', function() {
    let valIr  = parseFloat($('#ir').val());
    let valLoi = parseFloat($('#loi').val());

    if (!valIr || !valLoi || valIr <= 0 || valLoi <= 0) {
        $('#point').val('');
        return;
    }

    const k     = 125.66;
    const alpha = 0.699;
    const beta  = 0.172;

    let points = k * Math.pow(valLoi, alpha) / Math.pow(valIr, beta);
    points = Math.round(points);

    $('#point').val(points);
});


function initBootstrapTooltips() {
    $('[data-bs-toggle="tooltip"]').each(function () {
        const existing = bootstrap.Tooltip.getInstance(this);
        if (existing) {
            existing.dispose();
        }

        new bootstrap.Tooltip(this);
    });
}

initBootstrapTooltips();

});
</script>
@endsection
