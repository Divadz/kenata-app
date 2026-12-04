<?php
declare(strict_types=1);

/**
 * Accès Google Drive + Google Docs (compte du groupe), en PHP natif (curl).
 * Config : gdrive.client_id, gdrive.client_secret, gdrive.refresh_token
 * (à défaut, google.client_id / google.client_secret de la connexion).
 */
final class GoogleDrive
{
    private static ?string $token = null;

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '' && (string) config('gdrive.refresh_token', '') !== '';
    }

    private static function clientId(): string
    {
        return (string) (config('gdrive.client_id') ?: config('google.client_id', ''));
    }

    private static function clientSecret(): string
    {
        return (string) (config('gdrive.client_secret') ?: config('google.client_secret', ''));
    }

    /** Extrait l'identifiant d'un fichier ou dossier Drive depuis un lien (ou l'id brut). */
    public static function idFromUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (preg_match('#/(?:d|folders)/([A-Za-z0-9_-]{10,})#', $url, $m)) {
            return $m[1];
        }
        if (preg_match('#[?&]id=([A-Za-z0-9_-]{10,})#', $url, $m)) {
            return $m[1];
        }
        return preg_match('#^[A-Za-z0-9_-]{10,}$#', $url) ? $url : null;
    }

    private static function accessToken(): string
    {
        if (self::$token !== null) {
            return self::$token;
        }
        if (!self::configured()) {
            throw new GoogleDriveError('drive_not_configured');
        }
        [$code, $body] = self::raw('POST', 'https://oauth2.googleapis.com/token', [
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query([
            'client_id' => self::clientId(),
            'client_secret' => self::clientSecret(),
            'refresh_token' => (string) config('gdrive.refresh_token'),
            'grant_type' => 'refresh_token',
        ]));
        $j = json_decode($body, true);
        if ($code !== 200 || empty($j['access_token'])) {
            throw new GoogleDriveError('drive_auth_failed', (string) ($j['error'] ?? "HTTP $code"));
        }
        return self::$token = (string) $j['access_token'];
    }

    /** @return array{0:int,1:string} */
    private static function raw(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            throw new GoogleDriveError('drive_unreachable', $err);
        }
        return [$code, (string) $res];
    }

    /** Appel authentifié ; renvoie le corps brut (succès 2xx) ou lève une erreur. */
    private static function call(string $method, string $url, mixed $json = null, string $contentType = 'application/json', ?string $rawBody = null): string
    {
        $headers = ['Authorization: Bearer ' . self::accessToken()];
        $body = $rawBody;
        if ($json !== null) {
            $body = json_encode($json, JSON_UNESCAPED_UNICODE);
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: ' . $contentType;
        }
        [$code, $res] = self::raw($method, $url, $headers, $body);
        if ($code < 200 || $code >= 300) {
            $j = json_decode($res, true);
            $msg = (string) ($j['error']['message'] ?? "HTTP $code");
            throw new GoogleDriveError($code === 404 ? 'drive_not_found' : 'drive_error', $msg);
        }
        return $res;
    }

    private static function json(string $method, string $url, mixed $json = null): array
    {
        $r = json_decode(self::call($method, $url, $json), true);
        return is_array($r) ? $r : [];
    }

    public static function meta(string $id, string $fields = 'id,name,mimeType,webViewLink,trashed'): array
    {
        return self::json('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($id) . '?fields=' . rawurlencode($fields));
    }

    /**
     * Chemin lisible des dossiers parents (« Mon Drive › Contrats › Modèles »).
     * Un dossier parent inaccessible (fichier partagé) est noté « Partagé avec moi ».
     * @param string[] $parents
     * @return string[]
     */
    public static function path(array $parents): array
    {
        if (!$parents) {
            return ['Partagés avec moi'];
        }
        return array_column(self::trail((string) $parents[0]), 'name');
    }

    private static ?string $rootId = null;

    /** Identifiant du « Mon Drive » du compte. */
    public static function rootId(): string
    {
        return self::$rootId ??= (string) (self::meta('root', 'id')['id'] ?? '');
    }

    /** Fil d'Ariane d'un dossier, de la racine au dossier lui-même : [[id, nom], …]. */
    public static function trail(string $folderId): array
    {
        $root = self::rootId();
        $out = [];
        $pid = $folderId;
        for ($i = 0; $pid && $i < 12; $i++) {
            if ($pid === $root || $pid === 'root') {
                array_unshift($out, ['id' => 'root', 'name' => 'Mon Drive']);
                return $out;
            }
            try {
                $m = self::meta($pid, 'id,name,parents');
            } catch (GoogleDriveError $e) {
                break; // parent non visible : élément partagé
            }
            array_unshift($out, ['id' => (string) $m['id'], 'name' => (string) ($m['name'] ?? '?')]);
            $pid = $m['parents'][0] ?? null;
        }
        array_unshift($out, ['id' => 'shared', 'name' => 'Partagés avec moi']);
        return $out;
    }

    /**
     * Liste des fichiers : contenu d'un dossier ('root', 'shared' ou id), ou recherche par nom.
     * @return array<int,array{id:string,name:string,mime:string,modified:string}>
     */
    public static function listFiles(string $folder, string $search = ''): array
    {
        $esc = static fn (string $v): string => addcslashes($v, "\\'");
        if ($search !== '') {
            $q = "name contains '" . $esc($search) . "' and trashed = false";
        } elseif ($folder === 'shared') {
            $q = 'sharedWithMe = true and trashed = false';
        } else {
            $q = "'" . $esc($folder) . "' in parents and trashed = false";
        }
        $out = [];
        $token = null;
        do {
            $url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query(array_filter([
                'q' => $q,
                'pageSize' => 200,
                'orderBy' => 'folder,name_natural',
                'fields' => 'nextPageToken,files(id,name,mimeType,modifiedTime)',
                'pageToken' => $token,
            ]));
            $r = self::json('GET', $url);
            foreach ($r['files'] ?? [] as $f) {
                $out[] = ['id' => (string) $f['id'], 'name' => (string) $f['name'], 'mime' => (string) $f['mimeType'], 'modified' => (string) ($f['modifiedTime'] ?? '')];
            }
            $token = $r['nextPageToken'] ?? null;
        } while ($token && count($out) < 600 && $search === '');
        return $out;
    }

    /** Copie un fichier (modèle) dans un dossier ; renvoie id + lien. */
    public static function copy(string $id, string $name, string $folderId): array
    {
        return self::json(
            'POST',
            'https://www.googleapis.com/drive/v3/files/' . rawurlencode($id) . '/copy?fields=id,name,webViewLink',
            ['name' => $name, 'parents' => [$folderId]]
        );
    }

    public static function trash(string $id): void
    {
        self::call('PATCH', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($id) . '?fields=id', ['trashed' => true]);
    }

    public static function exportPdf(string $id): string
    {
        return self::call('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($id) . '/export?mimeType=application%2Fpdf');
    }

    public static function download(string $id): string
    {
        return self::call('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($id) . '?alt=media');
    }

    /** Dépose (ou remplace si $existingId) un PDF dans un dossier ; renvoie son id. */
    public static function savePdf(string $name, string $data, string $folderId, ?string $existingId = null): string
    {
        if ($existingId) {
            try {
                self::call('PATCH', 'https://www.googleapis.com/upload/drive/v3/files/' . rawurlencode($existingId) . '?uploadType=media&fields=id', null, 'application/pdf', $data);
                return $existingId;
            } catch (GoogleDriveError $e) {
                if ($e->getMessage() !== 'drive_not_found') {
                    throw $e;
                }
            }
        }
        $b = 'kenata' . bin2hex(random_bytes(8));
        $body = "--$b\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
            . json_encode(['name' => $name, 'parents' => [$folderId]], JSON_UNESCAPED_UNICODE)
            . "\r\n--$b\r\nContent-Type: application/pdf\r\n\r\n" . $data . "\r\n--$b--\r\n";
        $r = json_decode(self::call(
            'POST',
            'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id',
            null,
            'multipart/related; boundary=' . $b,
            $body
        ), true);
        return (string) ($r['id'] ?? '');
    }

    /** Paragraphes de premier niveau du corps : [[start, end, texte], …]. */
    public static function paragraphs(string $docId): array
    {
        $d = self::json('GET', 'https://docs.googleapis.com/v1/documents/' . rawurlencode($docId)
            . '?fields=' . rawurlencode('body(content(startIndex,endIndex,paragraph(elements(textRun(content))),table(tableRows(tableCells(content(paragraph(elements(textRun(content)))))))))'));
        $out = [];
        foreach ($d['body']['content'] ?? [] as $el) {
            if (isset($el['paragraph'])) {
                $txt = '';
                foreach ($el['paragraph']['elements'] ?? [] as $pe) {
                    $txt .= $pe['textRun']['content'] ?? '';
                }
                $out[] = [(int) ($el['startIndex'] ?? 0), (int) $el['endIndex'], $txt, false];
            } elseif (isset($el['table'])) {
                // Texte des cellules : utile seulement pour repérer les variables restantes.
                $txt = '';
                foreach ($el['table']['tableRows'] ?? [] as $row) {
                    foreach ($row['tableCells'] ?? [] as $cell) {
                        foreach ($cell['content'] ?? [] as $ce) {
                            foreach ($ce['paragraph']['elements'] ?? [] as $pe) {
                                $txt .= $pe['textRun']['content'] ?? '';
                            }
                        }
                    }
                }
                $out[] = [(int) ($el['startIndex'] ?? 0), (int) $el['endIndex'], $txt, true];
            }
        }
        return $out;
    }

    public static function batchUpdate(string $docId, array $requests): void
    {
        if (!$requests) {
            return;
        }
        self::json('POST', 'https://docs.googleapis.com/v1/documents/' . rawurlencode($docId) . ':batchUpdate', ['requests' => $requests]);
    }
}

final class GoogleDriveError extends RuntimeException
{
    public function __construct(string $code, public readonly string $detail = '')
    {
        parent::__construct($code);
    }
}
