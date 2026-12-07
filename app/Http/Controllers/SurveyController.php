<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\PanelControl;
use App\Models\PanelControlCost;
use App\Services\MulticountryService;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB; // se usi query builder



class SurveyController extends Controller
{
    /** @var array Cache per richiesta: costi panel esterni per (prj|sur_id). */
    private $externalCostsCache = [];

    /**
     * Righe di t_panel_control_costs per una ricerca (una query per riga, condivisa
     * tra colonna Panel e colonna Costo).
     */
    private function externalPanelCosts($prj, $surId)
    {
        $key = $prj . '|' . $surId;
        if (!isset($this->externalCostsCache[$key])) {
            $this->externalCostsCache[$key] = PanelControlCost::where('prj', $prj)
                ->where('sur_id', $surId)
                ->get();
        }
        return $this->externalCostsCache[$key];
    }

    /** Attributi per un tooltip HTML (partial survey-tooltip), stile unico sv-tip. */
    private function tipAttrs(string $html): string
    {
        return ' data-bs-toggle="tooltip" data-bs-html="true" data-bs-custom-class="sv-tip"'
            . ' data-bs-placement="top" data-bs-title="' . e($html) . '"';
    }

    /** Attributi per un tooltip di solo testo, stessa grafica. */
    private function textTipAttrs(string $text): string
    {
        return ' data-bs-toggle="tooltip" data-bs-custom-class="sv-tip sv-tip--text"'
            . ' data-bs-placement="top" data-bs-title="' . e($text) . '"';
    }

    /**
     * Colonna Field: giorni di field (trascorsi su previsti, oppure durata se la
     * ricerca e' chiusa) con barra di avanzamento; tutti i dettagli nel tooltip.
     */
    private function renderFieldDays($row): string
    {
        $closed = (int) ($row->stato ?? 0) === 1;
        $today  = Carbon::today();
        $start  = !empty($row->sur_date) ? Carbon::parse($row->sur_date)->startOfDay() : null;
        $end    = !empty($row->end_field) ? Carbon::parse($row->end_field)->startOfDay() : null;

        $fmtDate = function ($d) {
            return $d ? ucfirst($d->copy()->locale('it')->isoFormat('ddd D MMM YYYY')) : 'N.D.';
        };
        $days = function ($n) {
            return $n . ($n === 1 ? ' giorno' : ' giorni');
        };

        $planned = ($start && $end) ? max(1, $start->diffInDays($end, false) + 1) : null;
        $rows = [['Inizio field', $fmtDate($start)], ['Fine field', $fmtDate($end)]];
        $notes = [];
        $number = 'N.D.';
        $of = null;
        $pct = null;

        if ($closed) {
            $tone = 'slate';
            $title = 'Ricerca chiusa';
            $subtitle = 'Field concluso';
            if ($planned !== null) {
                $number = $planned;
                $pct = 100;
                $rows[] = ['Durata field', $days($planned)];
            } else {
                $subtitle = 'Durata non disponibile';
            }
        } else {
            $elapsed   = $start ? $start->diffInDays($today, false) + 1 : null;
            $remaining = $end ? $today->diffInDays($end, false) : null;

            if ($elapsed !== null && $elapsed < 1) {
                $tone = 'blue';
                $title = 'Field non ancora iniziato';
                $subtitle = 'Parte tra ' . $days(1 - $elapsed);
                $number = 0;
                $pct = 0;
                $elapsed = 0;
            } elseif ($remaining === null) {
                $tone = 'slate';
                $title = 'Fine field non impostata';
                $subtitle = 'Impostala da Modifica ricerca';
            } elseif ($remaining < 0) {
                $tone = 'red';
                $title = 'Field scaduto';
                $subtitle = 'Oltre la fine da ' . $days(-$remaining);
            } elseif ($remaining === 0) {
                $tone = 'amber';
                $title = 'Field in scadenza';
                $subtitle = 'Scade oggi';
            } elseif ($remaining <= 2) {
                $tone = 'amber';
                $title = 'Field in scadenza';
                $subtitle = $remaining === 1 ? 'Scade domani' : 'Scade tra ' . $days($remaining);
            } else {
                $tone = 'green';
                $title = 'Field in corso';
                $subtitle = 'Scade tra ' . $days($remaining);
            }

            if ($elapsed !== null) {
                $number = $elapsed;
                $rows[] = ['Giorni trascorsi', $days($elapsed)];
            }
            if ($planned !== null) {
                $of = $planned;
                $rows[] = ['Durata prevista', $days($planned)];
                if ($elapsed !== null && $pct === null) {
                    $pct = (int) min(100, round($elapsed / $planned * 100));
                }
            }
            if ($remaining !== null && $remaining >= 0) {
                $rows[] = ['Giorni rimanenti', $days($remaining), $tone === 'green' ? null : $tone];
            } elseif ($remaining !== null) {
                $rows[] = ['Oltre la fine', $days(-$remaining), 'red'];
            }
            if ($pct !== null) {
                $rows[] = ['Avanzamento', $pct . '%'];
            }
        }

        // Barra a 10 segmenti nel tooltip: solo classi, perche' il sanitizer
        // di Bootstrap toglie gli attributi style.
        $steps = '';
        if ($pct !== null) {
            $on = (int) round($pct / 10);
            $steps = '<div class="sv-tip-steps sv-tip-steps--' . $tone . '">'
                . str_repeat('<span class="on"></span>', $on)
                . str_repeat('<span></span>', 10 - $on) . '</div>';
        }

        $tip = view('partials.survey-tooltip', [
            'icon'     => $closed ? 'fas fa-flag-checkered' : 'far fa-calendar',
            'tone'     => $tone,
            'title'    => $title,
            'subtitle' => $subtitle,
            'rows'     => $rows,
            'slot'     => $steps,
            'notes'    => $notes,
        ])->render();

        $unit = is_int($number) ? '<span class="sv-field-of">' . ($of !== null ? '/ ' . $of . ' gg' : 'gg') . '</span>' : '';
        $bar = $pct !== null
            ? '<span class="sv-field-bar"><span class="sv-field-fill" style="width:' . $pct . '%"></span></span>'
            : '<span class="sv-field-bar sv-field-bar--empty"></span>';

        return '<span class="sv-field sv-field--' . $tone . '"' . $this->tipAttrs($tip) . '>'
            . '<span class="sv-field-top"><span class="sv-field-num">' . e($number) . '</span>' . $unit . '</span>'
            . $bar . '</span>';
    }

    /**
     * Mostra la view con la tabella DataTables.
     */
    public function index()
    {
        // Ritorna semplicemente la vista surveys.blade.php
        return view('surveys');
    }

    /**
     * Fornisce i dati a DataTables in formato JSON.
     */
    public function getData(Request $request)
    {
            $query = PanelControl::select([
                't_panel_control.sur_id',
                't_panel_control.prj',
                't_panel_control.description',
                't_panel_control.panel',
                't_panel_control.complete',
                't_panel_control.complete_ext',
                't_panel_control.red_panel',
                't_panel_control.red_surv',
                't_panel_control.end_field',
                't_panel_control.sur_date',
                't_panel_control.giorni_rimanenti',
                't_panel_control.costo',
                't_panel_control.bytes',
                't_panel_control.stato',
                't_panel_control.id',
                't_panel_control.paese',
                't_surveys.status as primis_status' // 👈 NUOVO
            ])
            ->leftJoin('t_surveys', function($join) {
                $join->on('t_surveys.sid', '=', 't_panel_control.sur_id')
                    ->on('t_surveys.prj_name', '=', 't_panel_control.prj');
            });

        // Ordinamento: prima ricerche con stato=0, poi stato=1, poi le altre
       // ->orderByRaw("CASE WHEN stato = 0 THEN 0 WHEN stato = 1 THEN 1 ELSE 2 END ASC")
        // Quindi, all’interno di ogni gruppo, ordina per ID decrescente
        //->orderBy('id', 'desc');

        return DataTables::of($query)

                // 2. Forza l’ordinamento con la callback `->order(...)`
                ->order(function($q) {
                    // QUI imponi l'ordine che desideri
                    $q->orderByRaw("CASE WHEN stato = 0 THEN 0 WHEN stato = 1 THEN 1 ELSE 2 END")
                      ->orderBy('id', 'desc');
                })

            // Nome ricerca: una riga, troncato; il nome intero e' nel tooltip
            ->editColumn('description', function($row) {
                $d = (string) $row->description;
                $html = '<span class="sv-desc"' . $this->textTipAttrs($d) . '>' . e($d) . '</span>';

                $multi = MulticountryService::parse($row->paese);
                if ($multi === null) {
                    return $html;
                }

                $countries = array_column($multi['countries'], 'name');
                $multiTip = view('partials.survey-tooltip', [
                    'icon'  => 'fas fa-earth-europe',
                    'tone'  => 'blue',
                    'title' => 'Ricerca multicountry',
                    'subtitle' => count($countries) . ' paesi',
                    'list'  => $countries,
                ])->render();

                return '<span class="sv-multi-wrap"><span class="sv-multi"' . $this->tipAttrs($multiTip) . '>'
                    . '<i class="fas fa-earth-europe"></i> ' . count($multi['countries']) . '</span>' . $html . '</span>';
            })

            // Se vuoi convertire i valori di "panel" in stringhe
            ->editColumn('panel', function($row) {
                $label = 'N.D.';
                $class = 'sv-panel-icon--slate';
                $icon  = 'fas fa-question-circle';

                switch ((int)$row->panel) {
                    case 1:
                        $label = 'Panel Interactive';
                        $class = 'sv-panel-icon--white';
                        $icon  = 'sails'; // logo Interactive (2 vele)
                        break;

                    case 0:
                        $label = 'Panel Esterno';
                        $class = 'sv-panel-icon--slate';
                        $icon  = 'fas fa-globe';
                        break;

                    case 2:
                        $label = 'Da Lista';
                        $class = 'sv-panel-icon--violet';
                        $icon  = 'fas fa-list';
                        break;

                    default:
                        $label = 'N.D.';
                        $class = 'sv-panel-icon--slate';
                        $icon  = 'fas fa-question-circle';
                        break;
                }

                // Panel realmente registrati: tipo preimpostato (Interactive/Lista) +
                // panel esterni presenti in t_panel_control_costs. Con 2+ panel si mostra
                // l'icona "multi-panel", con l'elenco nel tooltip.
                $names = [];
                if ((int) $row->panel === 1) {
                    $names[] = 'Interactive';
                } elseif ((int) $row->panel === 2) {
                    $names[] = 'Da Lista';
                }
                foreach ($this->externalPanelCosts($row->prj, $row->sur_id) as $cost) {
                    $names[] = MulticountryService::splitCostKey($cost->panel_name)[0];
                }
                $names = array_values(array_unique($names));

                if (count($names) >= 2) {
                    $html = view('partials.survey-tooltip', [
                        'icon'     => 'fas fa-users',
                        'tone'     => 'blue',
                        'title'    => 'Panel utilizzati',
                        'subtitle' => count($names) . ' panel sulla ricerca',
                        'list'     => $names,
                    ])->render();

                    return '<span class="sv-panel-icon sv-panel-icon--multi"' . $this->tipAttrs($html) . '>
                                <i class="fas fa-users"></i><span class="sv-panel-count">' . count($names) . '</span>
                            </span>';
                }

                // Un solo panel: stesso tooltip. Titolo = tipo, sotto i nomi dei
                // panel esterni noti (se ce ne sono).
                $tipTone = [1 => 'green', 2 => 'violet'];
                $single = view('partials.survey-tooltip', [
                    'icon'     => $icon === 'sails' ? 'fas fa-user-check' : $icon,
                    'tone'     => $tipTone[(int) $row->panel] ?? 'slate',
                    'title'    => $label,
                    'subtitle' => 'Tipo panel della ricerca',
                    'list'     => ((int) $row->panel === 0) ? $names : [],
                ])->render();
                return '<span class="sv-panel-icon ' . $class . '"' . $this->tipAttrs($single) . '>
                            ' . ($icon === 'sails'
                                ? '<img src="' . asset('img/icons/logo-interactive-sails.png') . '" alt="Interactive" class="sv-panel-sails">'
                                : '<i class="' . $icon . '"></i>') . '
                        </span>';
            })

                // IR della ricerca in colonna; nel tooltip anche l'IR del panel
                // Interactive, quando la ricerca usa quel panel e il dato c'e'.
                ->editColumn('red_surv', function($row) {
                    $fmtIr = function ($v) {
                        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',') . '%';
                    };
                    $level = function ($v) {
                        if ($v >= 25) return ['good', 'green', 'Buona'];
                        if ($v >= 12) return ['mid', 'amber', 'Media'];
                        return ['bad', 'red', 'Bassa'];
                    };

                    $surv  = is_numeric($row->red_surv) ? (float) $row->red_surv : null;
                    $panel = ((int) $row->panel === 1 && is_numeric($row->red_panel)) ? (float) $row->red_panel : null;

                    $rows = [];
                    if ($surv !== null) {
                        $l = $level($surv);
                        $rows[] = ['IR ricerca', $fmtIr($surv) . ' · ' . $l[2], $l[1]];
                    } else {
                        $rows[] = ['IR ricerca', 'N.D.'];
                    }
                    if ($panel !== null) {
                        $l = $level($panel);
                        $rows[] = ['IR panel Interactive', $fmtIr($panel) . ' · ' . $l[2], $l[1]];
                    }

                    $tip = view('partials.survey-tooltip', [
                        'icon'     => 'fas fa-bullseye',
                        'tone'     => $surv !== null ? $level($surv)[1] : 'slate',
                        'title'    => 'Incidenza (IR)',
                        'subtitle' => $panel !== null ? 'Ricerca e panel Interactive' : 'Penetrazione sulla ricerca',
                        'rows'     => $rows,
                        'notes'    => ['Buona da 25% · media 12–25% · bassa sotto 12%'],
                    ])->render();

                    if ($surv === null) {
                        return '<span class="sv-badge sv-ir sv-ir--na"' . $this->tipAttrs($tip) . '>N.D.</span>';
                    }

                    return '<span class="sv-badge sv-ir sv-ir--' . $level($surv)[0] . '"' . $this->tipAttrs($tip) . '>'
                        . e($fmtIr($surv))
                        . ($panel !== null ? '<span class="sv-ir-dot" aria-label="Dettaglio IR panel nel tooltip"></span>' : '')
                        . '</span>';
                })
                ->editColumn('complete', function($row) {
                    $val = is_numeric($row->complete) ? (int)$row->complete : 0;
                    return "<span class=\"sv-num\">{$val}</span>";
                })

                    ->editColumn('costo', function($row) {

                        // Costo Interactive: unico valore gia' presente su t_panel_control,
                        // calcolato altrove come (bytes/1000) * completi panel Interactive.
                        $interactiveCost = is_numeric($row->costo) ? (float) $row->costo : null;

                        // Costi panel esterni: una riga per (prj, sur_id, panel_name) in
                        // t_panel_control_costs (vedi Azione Rapida Costi di FieldControl).
                        // Qui sommiamo solo i costo_totale gia' fissati: il CPI da solo
                        // richiederebbe i completi live per-panel (lettura .sre), troppo
                        // costoso da ricalcolare per ogni riga di una lista paginata.
                        $externalCosts = MulticountryService::activeCosts($this->externalPanelCosts($row->prj, $row->sur_id));

                        $bytes = (is_numeric($row->bytes) && $row->bytes > 0) ? (float) $row->bytes : null;

                        // Nessun dato di costo (ne' Interactive ne' panel esterni): N.D.,
                        // con tooltip solo se ci sono i bytes da mostrare.
                        if ($interactiveCost === null && $externalCosts->isEmpty()) {
                            if ($bytes === null) {
                                return '<span class="sv-badge sv-ir sv-ir--na">N.D.</span>';
                            }
                            $tip = view('partials.survey-cost-tooltip', [
                                'rows' => [], 'total' => 0, 'bytes' => $bytes, 'hasPartial' => false,
                                'hasEstimated' => false, 'hasExternal' => false, 'completeExt' => 0,
                            ])->render();
                            return '<span class="sv-badge sv-ir sv-ir--na"' . $this->tipAttrs($tip) . '>N.D.</span>';
                        }

                        $tooltipRows = [];
                        $total = $interactiveCost ?? 0;
                        $hasPartial = false;

                        if ($interactiveCost !== null) {
                            $tooltipRows[] = [
                                'label' => 'Interactive',
                                'cpi'   => $bytes !== null ? round($bytes / 1000, 2) : null,
                                'value' => $interactiveCost,
                            ];
                        }

                        // Con UN SOLO panel esterno le complete esterne dell'intera ricerca
                        // (t_panel_control.complete_ext) sono quelle di quel panel: si puo'
                        // ricavare il valore mancante (totale = CPI x complete, oppure
                        // CPI = totale / complete) senza leggere i .sre. Con 2+ panel esterni
                        // non c'e' il dato per singolo panel: resta "Da calcolare".
                        $completeExt = is_numeric($row->complete_ext) ? (float) $row->complete_ext : 0.0;
                        // (un costo per singolo paese non copre tutte le complete esterne)
                        $canDerive   = ($externalCosts->count() === 1 && $completeExt > 0
                            && MulticountryService::splitCostKey($externalCosts->first()->panel_name)[1] === null);
                        $hasEstimated = false;

                        foreach ($externalCosts as $cost) {
                            $cpi = $cost->cpi !== null ? (float) $cost->cpi : null;
                            $value = $cost->costo_totale !== null ? (float) $cost->costo_totale : null;
                            $cpiEstimated = false;
                            $valueEstimated = false;

                            if ($value === null && $cpi !== null && $canDerive) {
                                $value = round($cpi * $completeExt, 2);
                                $valueEstimated = true;
                            } elseif ($cpi === null && $value !== null && $canDerive) {
                                $cpi = round($value / $completeExt, 2);
                                $cpiEstimated = true;
                            }

                            if ($value !== null) {
                                $total += $value;
                                if ($valueEstimated) {
                                    $hasEstimated = true;
                                }
                            } elseif ($cpi !== null) {
                                $hasPartial = true;
                            }

                            $tooltipRows[] = [
                                'label'           => MulticountryService::costLabel($cost->panel_name),
                                'cpi'             => $cpi,
                                'value'           => $value,
                                'cpi_estimated'   => $cpiEstimated,
                                'value_estimated' => $valueEstimated,
                            ];
                        }

                        $tooltipHtml = view('partials.survey-cost-tooltip', [
                            'rows'         => $tooltipRows,
                            'total'        => $total,
                            'bytes'        => $bytes,
                            'hasPartial'   => $hasPartial,
                            'hasEstimated' => $hasEstimated,
                            'hasExternal'  => $externalCosts->isNotEmpty(),
                            'completeExt'  => (int) $completeExt,
                        ])->render();

                        // In colonna solo l'importo: stime e valori mancanti si vedono nel tooltip
                        $txt = number_format($total, 2, ',', '.');

                        return '<span class="sv-cost-trigger"' . $this->tipAttrs($tooltipHtml) . '>
                                    <span class="sv-num">' . $txt . '</span><span class="sv-muted ms-1">€</span>
                                </span>';
                    })

                ->editColumn('primis_status', function($row) {

                    $status = $row->primis_status;
                    $make = function ($cls, $icon, $title) {
                        return '<span class="sv-status sv-status--' . $cls . '"' . $this->textTipAttrs('Primis: ' . $title) . '>'
                            . '<i class="fas ' . $icon . '"></i></span>';
                    };

                    if ($status === null) {
                        return $make('na', 'fa-minus-circle', 'non presente');
                    }
                    if ((int) $status === 2) {
                        return $make('green', 'fa-play-circle', 'aperta');
                    }
                    if ((int) $status === 0 || (int) $status === 1) {
                        return $make('yellow', 'fa-pencil-ruler', 'in progettazione');
                    }
                    if ((int) $status >= 3) {
                        return $make('red', 'fa-stop-circle', 'chiusa');
                    }

                    return $make('na', 'fa-minus-circle', 'non presente');
                })

            // Indicatore di stato accanto a sur_id
            ->editColumn('sur_id', function($row) {
                // 1) Ricaviamo il codice (sur_id) e lo “escapiamo” per sicurezza
                $codice = e($row->sur_id);

                // 2) Indicatore di stato: verde se live (stato=0), grigio se offline
                $live = (int) $row->stato === 0;
                $dot = '<span class="sv-state-dot sv-state-dot--' . ($live ? 'live' : 'off') . '"'
                    . ' role="img" aria-label="' . ($live ? 'Ricerca live' : 'Ricerca offline') . '"></span>';

                // 3) Creiamo l’URL dove passiamo prj e sid
                //    Ad esempio: /fieldControl?prj=XXX&sid=YYY
                $url = url('fieldControl') . '?' . http_build_query([
                    'prj' => $row->prj,
                    'sid' => $row->sur_id,
                ]);

                // 4) Costruiamo il link con un effetto hover (class bootstrap o stile personalizzato)
                //    Mettiamo "title" per un tooltip, e un eventuale classe per hover
                $link = "<a href=\"{$url}\" class=\"link-sur-id\" title=\"Vai a FieldControl\">{$dot}{$codice}</a>";

                return $link;
            })
            // Colonna Field: giorni di field con barra di avanzamento, dettaglio nel tooltip
            ->editColumn('giorni_rimanenti', function($row) {
                return $this->renderFieldDays($row);
            })

            // Pulsante Modifica
                ->addColumn('campo_edit', function($row) {
                    return '<button class="btn btn-edit" data-id="'.$row->id.'" title="Modifica">
                                <i class="fas fa-pen"></i>
                            </button>';
                })
            // Ricordiamoci di abilitare i campi HTML
            ->rawColumns(['sur_id', 'description', 'panel', 'complete', 'red_surv', 'costo', 'giorni_rimanenti', 'campo_edit', 'primis_status'])
            ->setRowClass(function ($row) {
             return ((int)$row->stato === 0) ? 'sv-row-active' : '';
                    })
            ->make(true);
    }

            public function edit($id)
            {
                $survey = PanelControl::findOrFail($id);

                // normalizza end_field per input type="date"
                $endField = null;
                if (!empty($survey->end_field)) {
                    $endField = \Carbon\Carbon::parse($survey->end_field)->format('Y-m-d');
                }

                return response()->json([
                    'id'          => $survey->id,
                    'sur_id'      => $survey->sur_id,
                    'panel'       => $survey->panel,
                    'tipologia'   => $survey->tipologia,
                    'sex_target'  => $survey->sex_target,
                    'age1_target' => $survey->age1_target,
                    'age2_target' => $survey->age2_target,

                    // QUI: interviste in modale = goal (colonna goal in t_panel_control)
                    'goal'        => $survey->goal,

                    'description' => $survey->description,
                    'stato'       => $survey->stato,
                    'end_field'   => $endField,
                    'prj'          => $survey->prj,
                    'multicountry' => MulticountryService::parse($survey->paese),
                ]);
            }


        public function update(Request $request, $id, MulticountryService $multicountry)
            {
                // 1. Trova il record
                $survey = PanelControl::findOrFail($id);

                // 2. Regole di validazione per i campi interessati
                //    Adegua "in:1,2,3" se usi codici diversi per "sex_target".
                //    Stessa cosa per panel (0,1,2) e stato (0,1).
                $request->validate([
                    'sur_id'       => 'required|string|max:50',
                    'panel'        => 'in:0,1,2',       // 0=Interactive, 1=Esterno, 2=Lista (esempio)
                    'sex_target'   => 'in:1,2,3',       // 1=Uomo, 2=Donna, 3=Uomo/Donna
                    'age1_target'  => 'nullable|integer|min:0|max:120',
                    'age2_target'  => 'nullable|integer|min:0|max:120',
                    'goal'     => 'nullable|integer|min:0',
                    'end_field'    => 'nullable|date',  // Se ricevi solo "YYYY-MM-DD"
                    'description'  => 'nullable|string',
                    'stato'        => 'in:0,1',         // 0=Aperto, 1=Chiuso
                ]);

                // 3. Assegna i valori
                $survey->sur_id       = $request->input('sur_id');
                // Coerenza: tipologia diversa da CAWI => panel sempre Target (2)
                $panelValue = $request->input('panel');
                if (!empty($survey->tipologia) && $survey->tipologia !== 'CAWI') {
                    $panelValue = '2';
                }

                $survey->panel        = $panelValue;
                $survey->sex_target   = $request->input('sex_target');
                $survey->age1_target  = $request->input('age1_target');
                $survey->age2_target  = $request->input('age2_target');
                $survey->goal         = $request->input('goal');

                // Multicountry: configurazione in "paese", obiettivo = somma dei paesi
                if ($request->boolean('multicountry')) {
                    $config = $this->buildMulticountry($request, $multicountry);
                    $survey->paese = $config['paese'];
                    $survey->goal  = $config['goal'];
                } elseif (MulticountryService::isMulticountry($survey->paese)) {
                    $survey->paese = 'Italia';
                }

                $survey->description  = $request->input('description');
                $survey->stato        = $request->input('stato'); // 0=Aperto, 1=Chiuso

                // Gestione end_field
                // Se nel form arriva una stringa "2014-02-16" (senza ora),
                // possiamo aggiungere manualmente "00:00:00", se la colonna è datetime:
                $endFieldValue = $request->input('end_field'); // Esempio "2025-02-17"
                if (!empty($endFieldValue)) {
                    // Se vuoi forzare l'ora a 00:00:00
                    // (usa Carbon per sicurezza)
                    $survey->end_field = \Carbon\Carbon::parse($endFieldValue)
                                        ->format('Y-m-d 00:00:00');
                } else {
                    // Se non viene passato nulla, lo rendiamo null (o lasciamo il valore esistente)
                    $survey->end_field = null;
                }

                // 4. Salva
                $survey->save();

                // 5. Risposta JSON per AJAX
                return response()->json(['success' => true]);
            }


            public function store(Request $request, MulticountryService $multicountry)
            {
                // Coerenza: se la tipologia non e' CAWI il panel e' sempre Target (2),
                // anche se la richiesta dice altro (la UI lo blocca, qui lo si garantisce).
                if ($request->filled('tipologia') && $request->input('tipologia') !== 'CAWI') {
                    $request->merge(['panel' => '2']);
                }

                // 1. Preleva il valore di "panel"
                $panelVal = $request->input('panel');

                // 2. Crea un array di regole "base" (sempre valide)
                $rules = [
                    'sid'          => 'required|string|max:50',
                    'prj'          => 'required|string|max:50',
                    'cliente'      => 'required|string|max:100',
                    'tipologia'    => 'required|string|max:10',
                    'panel'        => 'required|in:0,1,2',
                    'goal'         => 'required|integer|min:0',   // interviste => "complete"
                    'end_date'     => 'nullable|date',
                    'descrizione'  => 'required|string|max:255',
                    'paese'        => 'required|string|max:50',
                    'sex_target'   => 'nullable|in:1,2,3',        // di default nullable
                    'age1_target'  => 'nullable|integer|min:0',
                    'age2_target'  => 'nullable|integer|min:0',
                ];

                // 3. Se panel=1 (Millebytes), i campi "ir, loi, point, argomento, sex_target" diventano obbligatori
                if ($panelVal == '1') {
                    $rules['ir']         = 'required|integer|min:0';
                    $rules['loi']        = 'required|integer|min:0';
                    $rules['point']      = 'required|integer|min:0';
                    $rules['argomento']  = 'required|string|max:255';
                    $rules['sex_target'] = 'required|in:1,2,3';  // se vuoi che genere sia obbligatorio
                }
                else {
                    // Se panel ≠ 1, questi campi possono essere semplicemente "nullable"
                    $rules['ir']         = 'nullable|integer|min:0';
                    $rules['loi']        = 'nullable|integer|min:0';
                    $rules['point']      = 'nullable|integer|min:0';
                    $rules['argomento']  = 'nullable|string|max:255';
                    // sex_target è già "nullable|in:1,2,3" di default
                }

                // Multicountry: paese e obiettivo derivano dalle righe per paese
                if ($request->boolean('multicountry')) {
                    $rules['goal']  = 'nullable';
                    $rules['paese'] = 'nullable';
                }

                // 4. Valida l'input in base alle regole finali
                $validated = $request->validate($rules);

                if ($request->boolean('multicountry')) {
                    $config = $this->buildMulticountry($request, $multicountry);
                    $validated['paese'] = $config['paese'];
                    $validated['goal']  = $config['goal'];
                }


                DB::transaction(function () use ($validated) {

                    // =========================
                    // 1) Salvataggio t_panel_control
                    // =========================
                    $survey = new PanelControl();
                    $survey->sur_id      = $validated['sid'];
                    $survey->prj         = $validated['prj'];
                    $survey->cliente     = $validated['cliente'];
                    $survey->tipologia   = $validated['tipologia'];
                    $survey->panel       = $validated['panel'];

                    $survey->goal        = $validated['goal'];
                    $survey->end_field   = $validated['end_date'] ?? null;

                    $survey->description = $validated['descrizione'];
                    $survey->paese       = $validated['paese'];
                    $survey->sur_date    = \Carbon\Carbon::now();
                    $survey->stato       = 0;

                    $survey->sex_target  = $validated['sex_target'] ?? null;
                    $survey->age1_target = $validated['age1_target'] ?? null;
                    $survey->age2_target = $validated['age2_target'] ?? null;

                    // Salva anche i bytes su t_panel_control
                    $survey->bytes       = isset($validated['point']) ? (int) $validated['point'] : 0;

                    $survey->save();

                    // =========================
                    // 2) Salvataggio t_surveys_env (solo panel==1)
                    // =========================
                    if ((string)$validated['panel'] === '1') {

                        // Mappa: name => value
                        $envRows = [
                            'survey_object'       => $validated['argomento'],
                            'prize_complete'      => $validated['point'],
                            'length_of_interview' => $validated['loi'],
                        ];

                        foreach ($envRows as $name => $value) {
                            DB::table('t_surveys_env')->updateOrInsert(
                                [
                                    'prj_name' => $validated['prj'],
                                    'sid'      => $validated['sid'],
                                    'name'     => $name,
                                ],
                                [
                                    'value' => $value,
                                    'store' => 0,
                                ]
                            );
                        }
                    }
                });

                return response()->json(['success' => true]);
            }



            /**
             * AJAX: variabili e valori utilizzabili per dividere i paesi (sola lettura).
             */
            public function detectMulticountry(Request $request, MulticountryService $multicountry)
            {
                $request->validate([
                    'prj'      => ['required', 'regex:/^[A-Za-z0-9_\-]+$/'],
                    'sid'      => ['required', 'regex:/^[A-Za-z0-9_\-]+$/'],
                    'variable' => 'nullable|string|max:30',
                ]);

                @set_time_limit(300);

                return response()->json($multicountry->detect(
                    $request->input('prj'),
                    $request->input('sid'),
                    $request->input('variable')
                ));
            }

            private function buildMulticountry(Request $request, MulticountryService $multicountry): array
            {
                try {
                    return $multicountry->build(
                        $request->input('mc_variable'),
                        array_values((array) $request->input('mc_countries', []))
                    );
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(['multicountry' => $e->getMessage()]);
                }
            }

            public function getAvailableSurIds()
            {
                // Elenco di sur_id già presenti in t_panel_control
                // (cioè i sid che abbiamo già associato a un progetto)
                $usedSurIds = DB::table('t_panel_control')->pluck('sur_id')->toArray();

                // Seleziona i record da t_surveys:
                // - colonna "sid"
                // - where status=2
                // - excluding i sid presenti in $usedSurIds
                // - ordina in modo decrescente (descending) per sid
                $available = DB::table('t_surveys')
                    ->select('sid')
                    ->where('status', 2)
                    ->whereNotIn('sid', $usedSurIds)
                     ->orderByRaw("
                CASE
                    WHEN sid REGEXP '^R[0-9]+' THEN 1
                    ELSE 0
                END DESC
            ")
            ->orderByRaw("
                CASE
                    WHEN sid REGEXP '^R[0-9]+' THEN CAST(SUBSTRING(sid, 2) AS UNSIGNED)
                    ELSE NULL
                END DESC
            ")
            ->orderBy('sid', 'desc')
                    ->get();

                return response()->json($available);
            }

            public function getPrjInfo(Request $request)
                {
                    $sid = $request->input('sid'); // recupera ?sid=...
                    // Leggi la colonna prj_name (o come si chiama) dalla tabella t_surveys
                    $row = DB::table('t_surveys')
                        ->select('prj_name')      // Se il campo si chiama in modo diverso, adegua
                        ->where('sid', $sid)
                        ->first();

                    // Se trovi il record, restituisci prj_name in JSON
                    if ($row) {
                        return response()->json(['prj_name' => $row->prj_name]);
                    } else {
                        // Se non trovato, restituisci un oggetto vuoto o errore
                        return response()->json(['prj_name' => null], 404);
                    }
                }

                public function getClientByPrj(Request $request)
                    {
                        $prj = $request->input('prj');

                        // Se usi QueryBuilder
                        $record = DB::table('t_panel_control')
                            ->select('cliente')
                            ->where('prj', trim($prj))
                            ->first();

                        if ($record && !empty($record->cliente)) {
                            // Restituisci il cliente trovato
                            return response()->json(['cliente' => $record->cliente]);
                        }

                        // Altrimenti, se non trovato o vuoto, restituisci stringa vuota
                        return response()->json(['cliente' => '']);
                    }



}
