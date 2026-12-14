<?php

namespace App\Services;

/**
 * Lingue disponibili su Primis, ricavate dai nomi dei file ResourceBundle
 * (Resources_xx.properties) nella cartella locale di Tomcat. Sola lettura:
 * il contenuto dei file non viene letto.
 */
class PrimisLanguagesService
{
    const DEFAULT_PATH = '/opt/tomcat/webapps/primis/WEB-INF/classes/com/primisoft/locale';

    // codice => [nome italiano, nome nativo, bandiera flag-icons]
    const LANGUAGES = [
        'ar' => ['Arabo', 'العربية', 'sa'],
        'bg' => ['Bulgaro', 'Български', 'bg'],
        'ca' => ['Catalano', 'Català', 'es-ct'],
        'cs' => ['Ceco', 'Čeština', 'cz'],
        'da' => ['Danese', 'Dansk', 'dk'],
        'de' => ['Tedesco', 'Deutsch', 'de'],
        'el' => ['Greco', 'Ελληνικά', 'gr'],
        'en' => ['Inglese', 'English', 'gb'],
        'es' => ['Spagnolo', 'Español', 'es'],
        'et' => ['Estone', 'Eesti', 'ee'],
        'fi' => ['Finlandese', 'Suomi', 'fi'],
        'fr' => ['Francese', 'Français', 'fr'],
        'he' => ['Ebraico', 'עברית', 'il'],
        'iw' => ['Ebraico', 'עברית', 'il'],
        'hi' => ['Hindi', 'हिन्दी', 'in'],
        'hr' => ['Croato', 'Hrvatski', 'hr'],
        'hu' => ['Ungherese', 'Magyar', 'hu'],
        'id' => ['Indonesiano', 'Bahasa Indonesia', 'id'],
        'it' => ['Italiano', 'Italiano', 'it'],
        'ja' => ['Giapponese', '日本語', 'jp'],
        'ko' => ['Coreano', '한국어', 'kr'],
        'lt' => ['Lituano', 'Lietuvių', 'lt'],
        'lv' => ['Lettone', 'Latviešu', 'lv'],
        'ms' => ['Malese', 'Bahasa Melayu', 'my'],
        'nb' => ['Norvegese', 'Norsk', 'no'],
        'nl' => ['Olandese', 'Nederlands', 'nl'],
        'no' => ['Norvegese', 'Norsk', 'no'],
        'pl' => ['Polacco', 'Polski', 'pl'],
        'pt' => ['Portoghese', 'Português', 'pt'],
        'ro' => ['Rumeno', 'Română', 'ro'],
        'ru' => ['Russo', 'Русский', 'ru'],
        'sk' => ['Slovacco', 'Slovenčina', 'sk'],
        'sl' => ['Sloveno', 'Slovenščina', 'si'],
        'sr' => ['Serbo', 'Српски', 'rs'],
        'sv' => ['Svedese', 'Svenska', 'se'],
        'th' => ['Thailandese', 'ไทย', 'th'],
        'tr' => ['Turco', 'Türkçe', 'tr'],
        'uk' => ['Ucraino', 'Українська', 'ua'],
        'vi' => ['Vietnamita', 'Tiếng Việt', 'vn'],
        'zh' => ['Cinese', '中文', 'cn'],
        // Asia centrale, Caucaso, Balcani, Medio Oriente e altre lingue probabili
        'az' => ['Azero', 'Azərbaycan', 'az'],
        'be' => ['Bielorusso', 'Беларуская', 'by'],
        'bn' => ['Bengalese', 'বাংলা', 'bd'],
        'bs' => ['Bosniaco', 'Bosanski', 'ba'],
        'fa' => ['Persiano', 'فارسی', 'ir'],
        'ga' => ['Irlandese', 'Gaeilge', 'ie'],
        'hy' => ['Armeno', 'Հայերեն', 'am'],
        'is' => ['Islandese', 'Íslenska', 'is'],
        'ka' => ['Georgiano', 'ქართული', 'ge'],
        'kk' => ['Kazako', 'Қазақша', 'kz'],
        'ky' => ['Kirghiso', 'Кыргызча', 'kg'],
        'mk' => ['Macedone', 'Македонски', 'mk'],
        'mn' => ['Mongolo', 'Монгол', 'mn'],
        'mt' => ['Maltese', 'Malti', 'mt'],
        'sq' => ['Albanese', 'Shqip', 'al'],
        'ta' => ['Tamil', 'தமிழ்', 'in'],
        'tg' => ['Tagico', 'Тоҷикӣ', 'tj'],
        'tk' => ['Turkmeno', 'Türkmençe', 'tm'],
        'ur' => ['Urdu', 'اردو', 'pk'],
        'uz' => ['Uzbeko', 'Oʻzbekcha', 'uz'],
    ];

    // sistema di scrittura => [etichetta, glifo d'esempio, da destra a sinistra]
    const SCRIPTS = [
        'latin'      => ['Latino', 'Aa', false],
        'cyrillic'   => ['Cirillico', 'Жж', false],
        'greek'      => ['Greco', 'Ωω', false],
        'arabic'     => ['Arabo', 'ع', true],
        'hebrew'     => ['Ebraico', 'א', true],
        'han'        => ['Han (ideogrammi)', '汉', false],
        'japanese'   => ['Kanji e Kana', 'あ', false],
        'hangul'     => ['Hangul', '한', false],
        'devanagari' => ['Devanagari', 'अ', false],
        'thai'       => ['Thai', 'ก', false],
        'georgian'   => ['Georgiano', 'ქ', false],
        'armenian'   => ['Armeno', 'Հհ', false],
        'bengali'    => ['Bengalese', 'অ', false],
        'tamil'      => ['Tamil', 'த', false],
    ];

    // lingue non in alfabeto latino (tutte le altre lingue note sono latine)
    const SCRIPT_BY_LANG = [
        'ar' => 'arabic', 'he' => 'hebrew', 'iw' => 'hebrew',
        'bg' => 'cyrillic', 'ru' => 'cyrillic', 'sr' => 'cyrillic', 'uk' => 'cyrillic',
        'el' => 'greek', 'zh' => 'han', 'ja' => 'japanese', 'ko' => 'hangul',
        'hi' => 'devanagari', 'th' => 'thai',
        // uzbeko, azero e turkmeno: alfabeto latino ufficiale
        'be' => 'cyrillic', 'kk' => 'cyrillic', 'ky' => 'cyrillic', 'mk' => 'cyrillic',
        'mn' => 'cyrillic', 'tg' => 'cyrillic',
        'fa' => 'arabic', 'ur' => 'arabic',
        'ka' => 'georgian', 'hy' => 'armenian', 'bn' => 'bengali', 'ta' => 'tamil',
    ];

    /**
     * Riepilogo dei sistemi di scrittura delle lingue, in ordine di frequenza.
     *
     * @return array [['key', 'label', 'glyph', 'rtl', 'count']]
     */
    public function scriptSummary(array $languages): array
    {
        $counts = [];
        foreach ($languages as $l) {
            if ($l['script']) {
                $counts[$l['script']['key']] = ($counts[$l['script']['key']] ?? 0) + 1;
            }
        }
        arsort($counts);

        $summary = [];
        foreach ($counts as $key => $count) {
            $summary[] = $this->script($key) + ['count' => $count];
        }
        return $summary;
    }

    private function script(?string $key): ?array
    {
        if (!$key || !isset(self::SCRIPTS[$key])) {
            return null;
        }
        $s = self::SCRIPTS[$key];
        return ['key' => $key, 'label' => $s[0], 'glyph' => $s[1], 'rtl' => $s[2]];
    }

    /**
     * @return array ['status' => ok|missing|unreadable|empty, 'path', 'languages' => [...], 'updated_at' => int|null]
     */
    public function languages(?string $path = null): array
    {
        $path = rtrim($path ?: (string) config('primis.locale_path', self::DEFAULT_PATH), '/\\');
        $result = ['status' => 'ok', 'path' => $path, 'languages' => [], 'updated_at' => null];

        if (!@is_dir($path)) {
            $result['status'] = $this->blockedByOpenBasedir($path) ? 'unreadable' : 'missing';
            return $result;
        }

        $files = @scandir($path);
        if ($files === false) {
            $result['status'] = 'unreadable';
            return $result;
        }

        $default = strtolower((string) config('primis.default_language', 'en'));

        foreach ($files as $file) {
            if (!preg_match('/^Resources(?:_([a-z]{2,3})(?:_([A-Za-z]{2}))?)?\.properties$/', $file, $m)) {
                continue;
            }
            $full = $path . DIRECTORY_SEPARATOR . $file;
            if (!is_file($full) || is_link($full)) {
                continue;
            }

            $isDefault = empty($m[1]);
            $lang = $isDefault ? $default : strtolower($m[1]);
            $region = !empty($m[2]) ? strtoupper($m[2]) : null;
            $known = self::LANGUAGES[$lang] ?? null;

            $flag = $region ? strtolower($region) : ($known[2] ?? null);
            $mtime = @filemtime($full) ?: null;

            $result['languages'][] = [
                'code'       => $region ? $lang . '_' . $region : $lang,
                'name'       => $known[0] ?? strtoupper($lang),
                'native'     => $known[1] ?? null,
                'flag'       => $flag,
                'script'     => $this->script($known ? (self::SCRIPT_BY_LANG[$lang] ?? 'latin') : null),
                'file'       => $file,
                'is_default' => $isDefault,
                'updated_at' => $mtime,
            ];

            if ($mtime && $mtime > (int) $result['updated_at']) {
                $result['updated_at'] = $mtime;
            }
        }

        if (!$result['languages']) {
            $result['status'] = 'empty';
            return $result;
        }

        // predefinita in testa, poi alfabetico per nome italiano
        usort($result['languages'], function ($a, $b) {
            if ($a['is_default'] !== $b['is_default']) {
                return $a['is_default'] ? -1 : 1;
            }
            return strcmp($a['name'], $b['name']) ?: strcmp($a['code'], $b['code']);
        });

        return $result;
    }

    private function blockedByOpenBasedir(string $path): bool
    {
        $basedir = (string) ini_get('open_basedir');
        if ($basedir === '') {
            return false;
        }
        $target = str_replace('\\', '/', $path);
        foreach (explode(PATH_SEPARATOR, $basedir) as $allowed) {
            $allowed = rtrim(str_replace('\\', '/', $allowed), '/');
            if ($allowed !== '' && strpos($target . '/', $allowed . '/') === 0) {
                return false;
            }
        }
        return true;
    }
}
