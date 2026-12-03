<?php

namespace App\Services;

use RuntimeException;

/**
 * Icona scelta dallo staff per ogni target di Panelbook.
 * Salvata in un file JSON (storage/app), senza modifiche al database.
 */
class PanelbookIconService
{
    const DEFAULT_KEY = 'target';

    /** chiave => [classe Font Awesome, etichetta] */
    const ICONS = [
        'target'     => ['fa-solid fa-bullseye', 'Target'],
        'auto'       => ['fa-solid fa-car', 'Auto'],
        'elettrica'  => ['fa-solid fa-charging-station', 'Auto elettrica'],
        'moto'       => ['fa-solid fa-motorcycle', 'Moto'],
        'bici'       => ['fa-solid fa-bicycle', 'Bici'],
        'nave'       => ['fa-solid fa-ship', 'Crociera'],
        'ancora'     => ['fa-solid fa-anchor', 'Mare'],
        'aereo'      => ['fa-solid fa-plane', 'Aereo'],
        'valigia'    => ['fa-solid fa-suitcase-rolling', 'Viaggi'],
        'vacanze'    => ['fa-solid fa-umbrella-beach', 'Vacanze'],
        'cane'       => ['fa-solid fa-dog', 'Cane'],
        'gatto'      => ['fa-solid fa-cat', 'Gatto'],
        'animali'    => ['fa-solid fa-paw', 'Animali'],
        'neonato'    => ['fa-solid fa-baby', 'Neonato'],
        'bambini'    => ['fa-solid fa-children', 'Bambini'],
        'famiglia'   => ['fa-solid fa-people-roof', 'Famiglia'],
        'studio'     => ['fa-solid fa-graduation-cap', 'Studio'],
        'lavoro'     => ['fa-solid fa-briefcase', 'Lavoro'],
        'smart'      => ['fa-solid fa-house-laptop', 'Smart working'],
        'pc'         => ['fa-solid fa-laptop', 'Computer'],
        'mobile'     => ['fa-solid fa-mobile-screen', 'Smartphone'],
        'tv'         => ['fa-solid fa-tv', 'TV'],
        'giochi'     => ['fa-solid fa-gamepad', 'Videogiochi'],
        'musica'     => ['fa-solid fa-music', 'Musica'],
        'cinema'     => ['fa-solid fa-film', 'Cinema'],
        'libri'      => ['fa-solid fa-book', 'Libri'],
        'foto'       => ['fa-solid fa-camera', 'Foto'],
        'instagram'  => ['fa-brands fa-instagram', 'Instagram'],
        'social'     => ['fa-solid fa-hashtag', 'Social'],
        'like'       => ['fa-solid fa-thumbs-up', 'Follower'],
        'robot'      => ['fa-solid fa-robot', 'Robot'],
        'pulizie'    => ['fa-solid fa-broom', 'Pulizie'],
        'casa'       => ['fa-solid fa-house', 'Casa'],
        'biscotti'   => ['fa-solid fa-cookie-bite', 'Biscotti'],
        'uova'       => ['fa-solid fa-egg', 'Uova'],
        'bevande'    => ['fa-solid fa-mug-hot', 'Bevande calde'],
        'vino'       => ['fa-solid fa-wine-glass', 'Vino'],
        'birra'      => ['fa-solid fa-beer-mug-empty', 'Birra'],
        'cibo'       => ['fa-solid fa-utensils', 'Cibo'],
        'pizza'      => ['fa-solid fa-pizza-slice', 'Pizza'],
        'gelato'     => ['fa-solid fa-ice-cream', 'Gelato'],
        'frutta'     => ['fa-solid fa-apple-whole', 'Frutta'],
        'spesa'      => ['fa-solid fa-cart-shopping', 'Spesa'],
        'shopping'   => ['fa-solid fa-bag-shopping', 'Shopping'],
        'moda'       => ['fa-solid fa-shirt', 'Moda'],
        'bellezza'   => ['fa-solid fa-spa', 'Bellezza'],
        'lusso'      => ['fa-solid fa-gem', 'Lusso'],
        'fumo'       => ['fa-solid fa-smoking', 'Fumo'],
        'salute'     => ['fa-solid fa-heart-pulse', 'Salute'],
        'farmaci'    => ['fa-solid fa-pills', 'Farmaci'],
        'sport'      => ['fa-solid fa-dumbbell', 'Palestra'],
        'corsa'      => ['fa-solid fa-person-running', 'Corsa'],
        'calcio'     => ['fa-solid fa-futbol', 'Calcio'],
        'ambiente'   => ['fa-solid fa-leaf', 'Ambiente'],
        'finanza'    => ['fa-solid fa-piggy-bank', 'Risparmio'],
        'carte'      => ['fa-solid fa-credit-card', 'Pagamenti'],
    ];

    /** Set di icone in formato utile alla view. */
    public function catalog(): array
    {
        $out = [];
        foreach (self::ICONS as $key => $icon) {
            $out[] = ['key' => $key, 'class' => $icon[0], 'label' => $icon[1]];
        }

        return $out;
    }

    /** target_id => chiave icona */
    public function all(): array
    {
        $file = $this->path();
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    /** Aggiunge a ogni target la chiave e la classe dell'icona. */
    public function decorate(array $targets): array
    {
        $saved = $this->all();

        return array_map(function ($t) use ($saved) {
            $key = $saved[$t['id']] ?? self::DEFAULT_KEY;
            if (!isset(self::ICONS[$key])) {
                $key = self::DEFAULT_KEY;
            }
            $t['icon'] = $key;
            $t['iconClass'] = self::ICONS[$key][0];

            return $t;
        }, $targets);
    }

    public function save(int $targetId, string $key)
    {
        $file = $this->path();
        $lock = fopen($file . '.lock', 'c');

        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Impossibile bloccare il file delle icone.');
        }

        try {
            $data = $this->all();

            if ($key === self::DEFAULT_KEY) {
                unset($data[$targetId]);
            } else {
                $data[$targetId] = $key;
            }

            $tmp = $file . '.tmp';
            if (file_put_contents($tmp, json_encode((object) $data, JSON_PRETTY_PRINT)) === false || !rename($tmp, $file)) {
                throw new RuntimeException('Impossibile salvare il file delle icone.');
            }
            @chmod($file, 0664);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function path(): string
    {
        return storage_path('app/panelbook_target_icons.json');
    }
}
