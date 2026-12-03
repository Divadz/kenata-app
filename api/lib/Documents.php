<?php
declare(strict_types=1);

/**
 * Devis et contrats générés depuis des modèles Google Docs.
 * Variables {{…}} remplacées, blocs [[si …]] … [[fin]] conservés ou retirés.
 */
final class Documents
{
    public const KINDS = ['devis', 'contrat'];
    public const CONTRACT_TYPES = ['prive' => 'fête privée', 'petit' => 'petit événement', 'grand' => 'grand événement'];

    private const DAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    // ------------------------------------------------------------------ format

    /** « samedi 15 août 2026 » (avec jour) ou « 15 août 2026 ». */
    public static function longDate(?string $iso, bool $withDay = true): string
    {
        if (!$iso || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m)) {
            return '';
        }
        $ts = mktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
        $d = (int) $m[3] === 1 ? '1er' : (string) (int) $m[3];
        $s = $d . ' ' . self::MONTHS[(int) $m[2] - 1] . ' ' . $m[1];
        return $withDay ? self::DAYS[(int) date('w', $ts)] . ' ' . $s : $s;
    }

    /** « 21:00 » → « 21h00 ». */
    public static function hour(?string $hm): string
    {
        return ($hm && preg_match('/^(\d{2}):(\d{2})$/', $hm, $m)) ? $m[1] . 'h' . $m[2] : '';
    }

    public static function addMinutes(?string $hm, ?int $min): string
    {
        if (!$hm || $min === null || !preg_match('/^(\d{2}):(\d{2})$/', $hm, $m)) {
            return '';
        }
        $t = ((int) $m[1] * 60 + (int) $m[2] + $min) % 1440;
        return sprintf('%02dh%02d', intdiv($t, 60), $t % 60);
    }

    public static function duration(?int $min): string
    {
        return $min ? sprintf('%dh%02d', intdiv($min, 60), $min % 60) : '';
    }

    /** Premier nombre d'un cachet saisi en texte (« 1 500 € + repas » → 1500). */
    public static function parseAmount(?string $s): float
    {
        if (!$s || !preg_match('/\d[\d\s\x{00A0}\x{202F}]*(?:[.,]\d+)?/u', $s, $m)) {
            return 0.0;
        }
        return (float) str_replace(',', '.', preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $m[0]));
    }

    /** 1500 → « 1 500 » ; 220.5 → « 220,50 ». */
    public static function money(float $v): string
    {
        $dec = abs($v - round($v)) < 0.005 ? 0 : 2;
        return number_format($v, $dec, ',', ' ');
    }

    /** Nombre entier en toutes lettres (orthographe traditionnelle). */
    public static function words(int $n): string
    {
        if ($n === 0) {
            return 'zéro';
        }
        $out = [];
        foreach ([[1000000000, 'milliard'], [1000000, 'million']] as [$div, $label]) {
            if ($n >= $div) {
                $q = intdiv($n, $div);
                $out[] = self::below1000($q, false) . ' ' . $label . ($q > 1 ? 's' : '');
                $n %= $div;
            }
        }
        if ($n >= 1000) {
            $q = intdiv($n, 1000);
            $out[] = $q === 1 ? 'mille' : self::below1000($q, false) . ' mille';
            $n %= 1000;
        }
        if ($n > 0) {
            $out[] = self::below1000($n, true);
        }
        return implode(' ', $out);
    }

    private static function below1000(int $n, bool $final): string
    {
        $units = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix',
            'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize'];
        $tens = [2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante'];
        $parts = [];
        $h = intdiv($n, 100);
        $r = $n % 100;
        if ($h > 0) {
            $parts[] = $h === 1 ? 'cent' : $units[$h] . ' cent' . ($r === 0 && $final ? 's' : '');
        }
        if ($r > 0) {
            if ($r <= 16) {
                $parts[] = $units[$r];
            } elseif ($r < 20) {
                $parts[] = 'dix-' . $units[$r - 10];
            } else {
                $t = intdiv($r, 10);
                $u = $r % 10;
                if ($t === 7 || $t === 9) {
                    $base = $t === 7 ? 'soixante' : 'quatre-vingt';
                    $rest = 10 + $u;
                    $sep = ($t === 7 && $u === 1) ? ' et ' : '-';
                    $parts[] = $base . $sep . ($rest <= 16 ? $units[$rest] : 'dix-' . $units[$rest - 10]);
                } elseif ($t === 8) {
                    $parts[] = $u === 0 ? 'quatre-vingt' . ($final ? 's' : '') : 'quatre-vingt-' . $units[$u];
                } else {
                    $parts[] = $tens[$t] . ($u === 0 ? '' : ($u === 1 ? ' et un' : '-' . $units[$u]));
                }
            }
        }
        return implode(' ', $parts);
    }

    /** 1500 → « mille cinq cents euros » ; 220.5 → « deux cent vingt euros et cinquante centimes ». */
    public static function amountWords(float $v): string
    {
        $e = (int) floor($v + 0.0001);
        $c = (int) round(($v - $e) * 100);
        $s = self::words($e) . ' euro' . ($e > 1 ? 's' : '');
        if ($c > 0) {
            $s .= ' et ' . self::words($c) . ' centime' . ($c > 1 ? 's' : '');
        }
        return $s;
    }

    // --------------------------------------------------------------- variables

    /**
     * Calcule variables et conditions à partir du concert et des réglages.
     * @return array{vars:array<string,string>, flags:array<string,mixed>, warnings:string[]}
     */
    public static function context(array $concert, array $settings, array $billing, string $groupName, array $opts, string $today): array
    {
        $gear = is_array($concert['gear_checklist'] ?? null) ? $concert['gear_checklist'] : [];
        $has = static fn (string $k): bool => (bool) array_intersect($gear, (array) ($settings[$k] ?? []));
        $soundEngineer = $has('tags_sound_engineer');
        $sono = $has('tags_sono_orga') ? 'organisateur' : 'kenata';
        $merch = !empty($concert['merch']);
        $guso = !empty($concert['fee_guso']);

        $contacts = is_array($concert['contacts'] ?? null) ? $concert['contacts'] : [];
        $orgBloc = trim((string) ($contacts['contract_address'] ?? ''));
        $signer = trim((string) ($concert['contract_signer'] ?? '')) ?: trim((string) ($contacts['org']['name'] ?? ''));

        $amount = isset($opts['amount']) && $opts['amount'] !== '' && $opts['amount'] !== null
            ? (float) str_replace(',', '.', (string) $opts['amount'])
            : self::parseAmount($concert['fee'] ?? null);

        $team = 5 + ($soundEngineer ? 1 : 0) + ($merch ? 1 : 0);
        $teamDetail = '5 musiciens sur scène'
            . ($soundEngineer ? ', 1 sonorisateur' : '')
            . ($merch ? ', 1 personne au merchandising' : '');

        // GUSO : 5 (musiciens) ou 6 avec le sonorisateur ; montant du sonorisateur facultatif.
        $gusoDetail = '';
        if ($guso && $amount > 0) {
            $soundFee = $concert['guso_sound_fee'] !== null && $concert['guso_sound_fee'] !== '' ? (float) $concert['guso_sound_fee'] : null;
            if ($soundEngineer && $soundFee !== null && $soundFee > 0 && $soundFee < $amount) {
                $gusoDetail = '5 GUSO de ' . self::money(round(($amount - $soundFee) / 5, 2)) . ' € pour les musiciens et 1 GUSO de '
                    . self::money($soundFee) . ' € pour le sonorisateur';
            } else {
                $n = $soundEngineer ? 6 : 5;
                $gusoDetail = "$n GUSO de " . self::money(round($amount / $n, 2)) . ' €';
            }
        }

        $start = $concert['start_time'] ?? null;
        $dur = isset($concert['target_duration_min']) ? (int) $concert['target_duration_min'] : null;
        $horaires = $start
            ? 'de ' . self::hour($start) . ' à ' . self::addMinutes($start, $dur ?: 0)
            : 'horaires à définir';
        if ($start && !$dur) {
            $horaires = 'à partir de ' . self::hour($start);
        }

        $plus = static fn (int $days): string => date('Y-m-d', strtotime("$today +$days days"));
        $plusMonth = date('Y-m-d', strtotime("$today +1 month"));

        $vars = [
            'groupe' => $groupName,
            'groupe.lien_ecoute' => (string) ($settings['listen_url'] ?? ''),
            'asso.nom' => (string) ($billing['name'] ?? ''),
            'asso.adresse' => trim(preg_replace('/\s*\|\s*/', ', ', (string) ($billing['address_footer'] ?? '')), ', '),
            'asso.siret' => (string) ($billing['siret'] ?? ''),
            'asso.telephone' => (string) ($billing['phone'] ?? ''),
            'asso.email' => (string) ($billing['email'] ?? ''),
            'asso.mention_tva' => (string) ($billing['tva_mention'] ?? ''),
            'asso.iban' => (string) ($billing['iban'] ?? ''),
            'asso.bic' => (string) ($billing['bic'] ?? ''),
            'asso.representant' => (string) ($settings['representative'] ?? ''),
            'asso.qualite_representant' => (string) ($settings['representative_title'] ?? ''),
            'asso.ville_signature' => (string) ($settings['sign_city'] ?? ''),
            'asso.tribunal' => (string) ($settings['court'] ?? ''),
            'rider.version' => (string) ($settings['rider_version'] ?? ''),
            'orga.bloc' => $orgBloc,
            'orga.representant' => $signer,
            'concert.lieu' => (string) ($concert['venue_name'] ?? ''),
            'concert.adresse' => (string) ($concert['address'] ?? ''),
            'concert.date' => self::longDate($concert['date'] ?? null),
            'concert.heure_arrivee' => self::hour($concert['arrival_time'] ?? null),
            'concert.heure_debut' => self::hour($start),
            'concert.heure_fin' => self::addMinutes($start, $dur),
            'concert.duree_jeu' => self::duration($dur),
            'concert.horaires' => $horaires,
            'concert.nb_sets' => (string) ($concert['sets_info'] ?? ''),
            'concert.equipe' => (string) $team,
            'concert.equipe_detail' => $teamDetail,
            'hebergement.detail' => (string) ($concert['lodging'] ?? ''),
            'cachet.montant' => $amount > 0 ? self::money($amount) : '',
            'cachet.lettres' => $amount > 0 ? self::amountWords($amount) : '',
            'guso.detail' => $gusoDetail,
            'contrat.date' => self::longDate($today, false),
            'contrat.date_limite_retour' => self::longDate($plus(15), false),
            'devis.date' => self::longDate($today, false),
            'devis.date_validite' => self::longDate($plusMonth, false),
            'devis.sur_facture' => !empty($opts['sur_facture']) ? ' sur facture' : '',
        ];
        $flags = [
            'sono' => $sono,
            'plein_air' => $has('tags_outdoor'),
            'merch' => $merch,
            'hebergement' => trim((string) ($concert['lodging'] ?? '')) !== '',
            'guso' => $guso,
            'concert.nb_sets' => trim((string) ($concert['sets_info'] ?? '')) !== '',
            'sonorisateur' => $soundEngineer,
        ];

        $w = [];
        $need = [
            'orga.bloc' => "l'adresse contrat de l'organisateur",
            'orga.representant' => 'le signataire côté organisateur',
            'concert.date' => 'la date du concert',
            'concert.lieu' => 'le lieu',
            'cachet.montant' => 'le cachet',
            'concert.adresse' => "l'adresse du concert",
            'concert.heure_arrivee' => "l'heure d'arrivée du groupe",
            'concert.heure_debut' => "l'heure de début",
        ];
        foreach ($need as $k => $label) {
            if ($vars[$k] === '') {
                $w[] = "Manque $label.";
            }
        }
        return ['vars' => $vars, 'flags' => $flags, 'warnings' => $w];
    }

    // ------------------------------------------------------------- génération

    /** Évalue « [[si non guso]] », « [[si sono = kenata]] »… ; null si ce n'est pas un marqueur. */
    public static function marker(string $text, array $flags, array &$unknown): ?array
    {
        $t = strtolower(trim(str_replace(["\u{00A0}", "\u{202F}", "\u{200B}"], [' ', ' ', ''], $text)));
        if (preg_match('/^\[\[\s*fin\s*\]\]$/u', $t)) {
            return ['fin'];
        }
        if (!preg_match('/^\[\[\s*si\s+(non\s+)?([a-z_.]+)\s*(?:=\s*([a-z_]+))?\s*\]\]$/u', $t, $m)) {
            return null;
        }
        $key = $m[2];
        if (!array_key_exists($key, $flags)) {
            $unknown[] = $key;
            $val = false;
        } else {
            $val = isset($m[3]) && $m[3] !== '' ? ((string) $flags[$key] === $m[3]) : (bool) $flags[$key];
        }
        return ['si', $m[1] !== '' ? !$val : $val];
    }

    /**
     * Copie le modèle, applique conditions et variables.
     * @return array{id:string,url:string,warnings:string[]}
     */
    public static function generate(string $templateId, string $folderId, string $name, array $vars, array $flags): array
    {
        require_once __DIR__ . '/GoogleDrive.php';
        $copy = GoogleDrive::copy($templateId, $name, $folderId);
        $docId = (string) $copy['id'];
        $warnings = [];

        // 1. Blocs conditionnels (indices : suppression de la fin vers le début).
        $paras = GoogleDrive::paragraphs($docId);
        $ranges = [];
        $stack = [];
        $unknown = [];
        foreach ($paras as [$s, $e, $txt, $isTable]) {
            if ($isTable) {
                continue;
            }
            $mk = self::marker($txt, $flags, $unknown);
            if ($mk === null) {
                continue;
            }
            if ($mk[0] === 'si') {
                $stack[] = [$s, $e, $mk[1]];
            } elseif ($stack) {
                [$os, $oe, $keep] = array_pop($stack);
                if ($keep) {
                    $ranges[] = [$os, $oe];
                    $ranges[] = [$s, $e];
                } else {
                    $ranges[] = [$os, $e];
                }
            } else {
                $ranges[] = [$s, $e]; // [[fin]] orphelin
            }
        }
        if ($stack) {
            $warnings[] = 'Un bloc [[si …]] du modèle n\'est pas fermé par [[fin]].';
        }
        foreach (array_unique($unknown) as $u) {
            $warnings[] = "Condition inconnue dans le modèle : « $u » (bloc retiré).";
        }
        // Fusion des plages imbriquées / contiguës, puis suppression décroissante.
        usort($ranges, fn ($a, $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($ranges as $r) {
            if ($merged && $r[0] <= $merged[count($merged) - 1][1]) {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $r[1]);
            } else {
                $merged[] = $r;
            }
        }
        $req = [];
        foreach (array_reverse($merged) as [$s, $e]) {
            $req[] = ['deleteContentRange' => ['range' => ['startIndex' => $s, 'endIndex' => $e]]];
        }
        GoogleDrive::batchUpdate($docId, $req);

        // 2. Variables.
        $req = [];
        foreach ($vars as $k => $v) {
            $req[] = ['replaceAllText' => [
                'containsText' => ['text' => '{{' . $k . '}}', 'matchCase' => true],
                'replaceText' => str_replace("\r", '', (string) $v),
            ]];
        }
        GoogleDrive::batchUpdate($docId, $req);

        // 3. Contrôle : variables ou balises restantes.
        $left = [];
        foreach (GoogleDrive::paragraphs($docId) as [, , $txt]) {
            if (preg_match_all('/\{\{\s*([^}]+?)\s*\}\}|\[\[[^\]]*\]\]/u', $txt, $mm)) {
                foreach ($mm[0] as $x) {
                    $left[] = $x;
                }
            }
        }
        foreach (array_unique($left) as $x) {
            $warnings[] = "Non remplacé dans le document : $x";
        }

        return ['id' => $docId, 'url' => (string) ($copy['webViewLink'] ?? "https://docs.google.com/document/d/$docId/edit"), 'warnings' => $warnings];
    }
}
