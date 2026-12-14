<?php

namespace App\Http\Controllers;

use App\Services\PrimisLanguagesService;

class PrimisSettingsController extends Controller
{
    public function index(PrimisLanguagesService $languages)
    {
        $locales = $languages->languages();

        return view('primisSettings', [
            'locales' => $locales,
            'scripts' => $languages->scriptSummary($locales['languages']),
        ]);
    }
}
