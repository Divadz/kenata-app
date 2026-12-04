<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib/Session.php';
require __DIR__ . '/lib/Auth.php';
require __DIR__ . '/lib/GoogleOAuth.php';
require __DIR__ . '/lib/Mailer.php';
require __DIR__ . '/lib/WebPush.php';

// En dev (serveur intégré `php -S`) : servir les fichiers statiques existants
// (ex. /uploads/...) au lieu de router. Ignoré en prod (Apache sert directement).
if (PHP_SAPI === 'cli-server') {
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if ($reqPath !== '/' && is_file(__DIR__ . '/..' . $reqPath)) {
        return false;
    }
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function redirect_to(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function nullable_str(mixed $v, int $max): ?string
{
    $s = trim((string) $v);
    return $s === '' ? null : mb_substr($s, 0, $max);
}

function nullable_int(mixed $v): ?int
{
    if ($v === '' || $v === null) {
        return null;
    }
    return is_numeric($v) ? (int) $v : null;
}

function parse_duration(string $s): ?int
{
    $s = trim($s);
    if ($s === '') {
        return null;
    }
    if (preg_match('/^(\d{1,3}):([0-5]?\d)$/', $s, $m)) {
        return (int) $m[1] * 60 + (int) $m[2];
    }
    return ctype_digit($s) ? (int) $s : null;
}

function ensure_group(): void
{
    $stmt = db()->prepare('SELECT id FROM app_group WHERE id = ?');
    $stmt->execute([group_id()]);
    if (!$stmt->fetch()) {
        db()->prepare('INSERT INTO app_group (id, name) VALUES (?, ?)')
            ->execute([group_id(), (string) config('group.name', 'Kenata')]);
    }
}

// ---------------------------------------------------------------------------
// Authentification
// ---------------------------------------------------------------------------

function auth_google_start(): never
{
    $state = bin2hex(random_bytes(32));
    $expires = (new DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:s');
    db()->prepare('DELETE FROM oauth_states WHERE expires_at < NOW()')->execute();
    db()->prepare('INSERT INTO oauth_states (state, expires_at) VALUES (?, ?)')->execute([$state, $expires]);
    redirect_to(GoogleOAuth::authUrl($state));
}

function auth_google_callback(): never
{
    $redirect = (string) config('app.post_login_redirect', '/');

    if (isset($_GET['error'])) {
        redirect_to($redirect . '?auth_error=denied');
    }

    // Vérifie le state anti-CSRF (usage unique).
    $state = (string) ($_GET['state'] ?? '');
    $stmt = db()->prepare('SELECT expires_at FROM oauth_states WHERE state = ?');
    $stmt->execute([$state]);
    $row = $stmt->fetch();
    db()->prepare('DELETE FROM oauth_states WHERE state = ?')->execute([$state]);
    if (!$row || strtotime($row['expires_at']) < time()) {
        redirect_to($redirect . '?auth_error=state');
    }

    $code = (string) ($_GET['code'] ?? '');
    if ($code === '') {
        redirect_to($redirect . '?auth_error=code');
    }

    $tokens = GoogleOAuth::exchangeCode($code);
    $accessToken = $tokens['access_token'] ?? null;
    if (!is_string($accessToken)) {
        redirect_to($redirect . '?auth_error=token');
    }

    $info = GoogleOAuth::userinfo($accessToken);
    $email = strtolower(trim((string) ($info['email'] ?? '')));
    $verified = ($info['email_verified'] ?? false) === true || ($info['email_verified'] ?? '') === 'true';
    $sub = (string) ($info['sub'] ?? '');
    if ($email === '' || $sub === '' || !$verified) {
        redirect_to($redirect . '?auth_error=email');
    }

    $userId = upsert_user($sub, $email, isset($info['name']) ? (string) $info['name'] : null);
    resolve_membership($userId, $email);
    Session::create($userId);
    redirect_to($redirect);
}

function upsert_user(string $sub, string $email, ?string $name): string
{
    $stmt = db()->prepare('SELECT id FROM users WHERE google_sub = ?');
    $stmt->execute([$sub]);
    if ($row = $stmt->fetch()) {
        return $row['id'];
    }
    $stmt = db()->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    if ($row = $stmt->fetch()) {
        db()->prepare('UPDATE users SET google_sub = ?, name = COALESCE(name, ?) WHERE id = ?')
            ->execute([$sub, $name, $row['id']]);
        return $row['id'];
    }
    $id = uuidv4();
    db()->prepare('INSERT INTO users (id, email, google_sub, name) VALUES (?, ?, ?, ?)')
        ->execute([$id, $email, $sub, $name]);
    return $id;
}

/** Détermine l'accès : membre existant, propriétaire initial, ou invitation. */
function resolve_membership(string $userId, string $email): void
{
    $stmt = db()->prepare('SELECT id FROM memberships WHERE group_id = ? AND user_id = ?');
    $stmt->execute([group_id(), $userId]);
    if ($stmt->fetch()) {
        return;
    }

    ensure_group();

    // Propriétaire initial : uniquement si le groupe n'a encore aucun membre.
    $stmt = db()->prepare('SELECT COUNT(*) AS c FROM memberships WHERE group_id = ?');
    $stmt->execute([group_id()]);
    $count = (int) $stmt->fetch()['c'];
    $ownerEmail = strtolower(trim((string) config('owner_email', '')));
    if ($count === 0 && $ownerEmail !== '' && $email === $ownerEmail) {
        db()->prepare('INSERT INTO memberships (id, group_id, user_id, role) VALUES (?, ?, ?, ?)')
            ->execute([uuidv4(), group_id(), $userId, 'owner']);
        return;
    }

    // Invitation en attente pour cet email ?
    $stmt = db()->prepare('SELECT id, role FROM invitations WHERE group_id = ? AND LOWER(email) = ?');
    $stmt->execute([group_id(), $email]);
    if ($inv = $stmt->fetch()) {
        db()->prepare('INSERT INTO memberships (id, group_id, user_id, role) VALUES (?, ?, ?, ?)')
            ->execute([uuidv4(), group_id(), $userId, $inv['role']]);
        db()->prepare('DELETE FROM invitations WHERE id = ?')->execute([$inv['id']]);
        return;
    }
    // Sinon : aucun accès (l'utilisateur existe mais n'est pas membre).
}

/**
 * Connexion DEV locale — contourne Google pour tester en local.
 * Sécurité : ne répond QUE si `dev.login_email` est défini dans la config ET
 * que la requête vient de localhost. En prod, cette clé est absente → 404.
 */
function auth_dev_login(): never
{
    $email = strtolower(trim((string) config('dev.login_email', '')));
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($email === '' || !preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host)) {
        json_response(['error' => 'not_found'], 404);
    }
    $userId = upsert_user('dev-' . md5($email), $email, 'Dev');
    resolve_membership($userId, $email);
    Session::create($userId);
    redirect_to((string) config('app.post_login_redirect', '/'));
}

/** Compteurs pour le guide de démarrage. */
function stats(): never
{
    Auth::requireMember();
    $count = function (string $table): int {
        $st = db()->prepare("SELECT COUNT(*) AS c FROM $table WHERE group_id = ?");
        $st->execute([group_id()]);
        return (int) $st->fetch()['c'];
    };
    json_response([
        'songs'      => $count('songs'),
        'setlists'   => $count('setlists'),
        'concerts'   => $count('concerts'),
        'gear_items' => $count('gear_items'),
        'members'    => $count('memberships'),
    ]);
}

function auth_me(): never
{
    $user = Auth::user();
    if ($user === null) {
        json_response(['user' => null, 'member' => null]);
    }
    $def = db()->prepare('SELECT concert_section_order FROM app_group WHERE id = ?');
    $def->execute([group_id()]);
    $defRow = $def->fetch();
    $mine = db()->prepare('SELECT concert_section_order FROM memberships WHERE group_id = ? AND user_id = ?');
    $mine->execute([group_id(), $user['id']]);
    $mineRow = $mine->fetch();
    $decode = fn ($v) => $v !== null && $v !== false ? json_decode($v, true) : null;

    json_response([
        'user'   => ['email' => $user['email'], 'name' => $user['name']],
        'member' => Auth::member(),
        'csrf'   => Auth::csrfToken(),
        'section_order' => [
            'default' => $defRow ? $decode($defRow['concert_section_order']) : null,
            'mine'    => $mineRow ? $decode($mineRow['concert_section_order']) : null,
        ],
    ]);
}

function group_section_order_update(): never
{
    $m = Auth::requireMember();
    if ($m['role'] !== 'owner') {
        json_response(['error' => 'forbidden'], 403);
    }
    Auth::enforceCsrf();
    ensure_group();
    $order = read_json()['order'] ?? null;
    db()->prepare('UPDATE app_group SET concert_section_order = ? WHERE id = ?')
        ->execute([is_array($order) ? json_encode(array_values($order)) : null, group_id()]);
    json_response(['ok' => true]);
}

function me_section_order_update(): never
{
    $u = Auth::user();
    if ($u === null) {
        json_response(['error' => 'unauthorized'], 401);
    }
    Auth::requireMember();
    Auth::enforceCsrf();
    $order = read_json()['order'] ?? null;
    db()->prepare('UPDATE memberships SET concert_section_order = ? WHERE group_id = ? AND user_id = ?')
        ->execute([is_array($order) ? json_encode(array_values($order)) : null, group_id(), $u['id']]);
    json_response(['ok' => true]);
}

function auth_logout(): never
{
    if (Session::currentUserId() !== null) {
        Auth::enforceCsrf();
    }
    Session::destroy();
    json_response(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Groupe
// ---------------------------------------------------------------------------

function group_get(): never
{
    Auth::requireMember();
    ensure_group();
    $stmt = db()->prepare('SELECT id, name, default_tuning, logo, color_primary, onboarding_pct FROM app_group WHERE id = ?');
    $stmt->execute([group_id()]);
    json_response($stmt->fetch() ?: ['id' => group_id(), 'name' => config('group.name')]);
}

function group_update(): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();
    ensure_group();
    $b = read_json();
    $name = nullable_str($b['name'] ?? '', 255);
    if ($name === null) {
        json_response(['error' => 'name_required'], 422);
    }
    db()->prepare('UPDATE app_group SET name = ?, default_tuning = ?, color_primary = ? WHERE id = ?')
        ->execute([$name, nullable_str($b['default_tuning'] ?? '', 64), nullable_str($b['color_primary'] ?? '', 16), group_id()]);
    json_response(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Membres & invitations
// ---------------------------------------------------------------------------

function members_list(): never
{
    Auth::requireOwner();
    $stmt = db()->prepare(
        'SELECT m.user_id, u.email, u.name, m.role, m.profile_name
         FROM memberships m JOIN users u ON u.id = m.user_id
         WHERE m.group_id = ? ORDER BY m.joined_at'
    );
    $stmt->execute([group_id()]);
    $out = array_map(fn ($r) => [
        'uid'     => $r['user_id'],
        'email'   => $r['email'],
        'role'    => $r['role'],
        'profile' => ['name' => $r['profile_name'] ?? $r['name']],
    ], $stmt->fetchAll());
    json_response($out);
}

function members_invite(): never
{
    $actor = Auth::requireOwner();
    Auth::enforceCsrf();
    $b = read_json();
    $email = strtolower(trim((string) ($b['email'] ?? '')));
    $role = ($b['role'] ?? 'member') === 'admin' ? 'admin' : 'member';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_response(['error' => 'invalid_email'], 422);
    }
    db()->prepare(
        'INSERT INTO invitations (id, group_id, email, role, invited_by) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE role = VALUES(role)'
    )->execute([uuidv4(), group_id(), $email, $role, $actor['user_id']]);
    json_response(['ok' => true]);
}

function members_update(string $uid): never
{
    $actor = Auth::requireOwner();
    Auth::enforceCsrf();
    $b = read_json();
    $newRole = $b['role'] ?? '';
    if (!in_array($newRole, ['owner', 'admin', 'member'], true)) {
        json_response(['error' => 'invalid_role'], 422);
    }
    $stmt = db()->prepare('SELECT role FROM memberships WHERE group_id = ? AND user_id = ?');
    $stmt->execute([group_id(), $uid]);
    $target = $stmt->fetch();
    if (!$target) {
        json_response(['error' => 'not_found'], 404);
    }
    // Protection du rôle owner : seul un owner peut toucher un owner ou en créer un.
    if (($target['role'] === 'owner' || $newRole === 'owner') && $actor['role'] !== 'owner') {
        json_response(['error' => 'forbidden'], 403);
    }
    db()->prepare('UPDATE memberships SET role = ? WHERE group_id = ? AND user_id = ?')
        ->execute([$newRole, group_id(), $uid]);
    json_response(['ok' => true]);
}

function members_remove(string $uid): never
{
    $actor = Auth::requireOwner();
    Auth::enforceCsrf();
    if ($uid === $actor['user_id']) {
        json_response(['error' => 'cannot_remove_self'], 400);
    }
    $stmt = db()->prepare('SELECT role FROM memberships WHERE group_id = ? AND user_id = ?');
    $stmt->execute([group_id(), $uid]);
    $target = $stmt->fetch();
    if (!$target) {
        json_response(['error' => 'not_found'], 404);
    }
    if ($target['role'] === 'owner' && $actor['role'] !== 'owner') {
        json_response(['error' => 'forbidden'], 403);
    }
    db()->prepare('DELETE FROM memberships WHERE group_id = ? AND user_id = ?')->execute([group_id(), $uid]);
    json_response(['ok' => true]);
}

function invitations_list(): never
{
    Auth::requireOwner();
    $stmt = db()->prepare('SELECT id, email, role FROM invitations WHERE group_id = ? ORDER BY created_at');
    $stmt->execute([group_id()]);
    json_response($stmt->fetchAll());
}

function invitations_remove(string $id): never
{
    Auth::requireOwner();
    Auth::enforceCsrf();
    db()->prepare('DELETE FROM invitations WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Répertoire
// ---------------------------------------------------------------------------

const SONG_COLUMNS = [
    'title', 'artist', 'album', 'duration_sec', 'type',
    'mastery', 'tuning', 'music_key', 'bpm', 'cover', 'roles', 'watch',
];

function sanitize_song(array $b): array
{
    $out = [];
    if (array_key_exists('title', $b)) {
        $out['title'] = mb_substr(trim((string) $b['title']), 0, 255);
    }
    if (array_key_exists('artist', $b)) {
        $out['artist'] = nullable_str($b['artist'], 255);
    }
    if (array_key_exists('album', $b)) {
        $out['album'] = nullable_str($b['album'], 255);
    }
    if (array_key_exists('duration_sec', $b)) {
        $out['duration_sec'] = nullable_int($b['duration_sec']);
    }
    if (array_key_exists('type', $b)) {
        $out['type'] = $b['type'] === 'compo' ? 'compo' : 'reprise';
    }
    if (array_key_exists('mastery', $b)) {
        $out['mastery'] = max(0, min(5, (int) $b['mastery']));
    }
    if (array_key_exists('tuning', $b)) {
        $out['tuning'] = nullable_str($b['tuning'], 64);
    }
    if (array_key_exists('music_key', $b)) {
        $out['music_key'] = nullable_str($b['music_key'], 64);
    }
    if (array_key_exists('bpm', $b)) {
        $out['bpm'] = nullable_int($b['bpm']);
    }
    if (array_key_exists('cover', $b)) {
        $out['cover'] = nullable_str($b['cover'], 1024);
    }
    if (array_key_exists('roles', $b)) {
        $out['roles'] = ($s = trim((string) $b['roles'])) === '' ? null : $s;
    }
    if (array_key_exists('watch', $b)) {
        $out['watch'] = ($s = trim((string) $b['watch'])) === '' ? null : $s;
    }
    return $out;
}

function song_insert(array $fields): string
{
    $fields['type'] ??= 'reprise';
    $fields['mastery'] ??= 0;
    $id = uuidv4();
    $cols = array_keys($fields);
    $place = array_map(fn ($c) => ':' . $c, $cols);
    $sql = 'INSERT INTO songs (id, group_id, ' . implode(', ', $cols) . ')
            VALUES (:id, :group_id, ' . implode(', ', $place) . ')';
    $stmt = db()->prepare($sql);
    $stmt->execute(['id' => $id, 'group_id' => group_id()] + $fields);
    return $id;
}

function songs_list(): never
{
    Auth::requireMember();
    $stmt = db()->prepare('SELECT id, ' . implode(', ', SONG_COLUMNS) . ' FROM songs WHERE group_id = ? ORDER BY title');
    $stmt->execute([group_id()]);
    json_response($stmt->fetchAll());
}

function songs_create(): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $fields = sanitize_song(read_json());
    if (empty($fields['title'])) {
        json_response(['error' => 'title_required'], 422);
    }
    json_response(['id' => song_insert($fields)], 201);
}

function songs_update(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $fields = sanitize_song(read_json());
    if (!$fields) {
        json_response(['ok' => true]);
    }
    $set = implode(', ', array_map(fn ($c) => "$c = :$c", array_keys($fields)));
    $stmt = db()->prepare("UPDATE songs SET $set, updated_at = NOW() WHERE id = :id AND group_id = :group_id");
    $stmt->execute($fields + ['id' => $id, 'group_id' => group_id()]);
    json_response(['ok' => true]);
}

function songs_delete(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    db()->prepare('DELETE FROM songs WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Métadonnées de morceaux (fournisseurs externes : Deezer + GetSongBPM)
// ---------------------------------------------------------------------------

/** Tonalités acceptées (miroir de src/features/repertoire/constants.ts). */
const MUSIC_KEYS = [
    'A', 'Am', 'A#', 'A#m', 'Bb', 'Bbm',
    'B', 'Bm',
    'C', 'Cm', 'C#', 'C#m', 'Db', 'Dbm',
    'D', 'Dm', 'D#', 'D#m', 'Eb', 'Ebm',
    'E', 'Em',
    'F', 'Fm', 'F#', 'F#m', 'Gb', 'Gbm',
    'G', 'Gm', 'G#', 'G#m', 'Ab', 'Abm',
];

/** GET JSON via cURL. Renvoie le tableau décodé ou null. */
function http_get_json(string $url): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'kenata-app/1.0',
    ]);
    $out = curl_exec($ch);
    curl_close($ch);
    if (!is_string($out)) {
        return null;
    }
    $data = json_decode($out, true);
    return is_array($data) ? $data : null;
}

/** Normalise une tonalité GetSongBPM vers la notation du répertoire (C, Cm, C#, Db…). */
function normalize_music_key(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $s = str_replace(['♯', '♭'], ['#', 'b'], trim($raw));
    if ($s === '') {
        return null;
    }
    $minor = str_ends_with($s, 'm') || (bool) preg_match('/min/i', $s);
    if (!preg_match('/^([A-Ga-g])([#b]?)/', $s, $m)) {
        return null;
    }
    $candidate = strtoupper($m[1]) . $m[2] . ($minor ? 'm' : '');
    return in_array($candidate, MUSIC_KEYS, true) ? $candidate : null;
}

/**
 * Recherche de candidats via Deezer (titre, artiste, album, pochette, durée).
 * Permet de choisir la bonne version avant l'import.
 */
function metadata_search(): never
{
    Auth::requireMember();
    $title  = trim((string) ($_GET['title'] ?? ''));
    $artist = trim((string) ($_GET['artist'] ?? ''));
    if ($title === '') {
        json_response(['error' => 'title_required'], 422);
    }

    $safe = fn (string $v): string => str_replace('"', '', $v);
    $q = $artist !== ''
        ? 'artist:"' . $safe($artist) . '" track:"' . $safe($title) . '"'
        : 'track:"' . $safe($title) . '"';
    $data = http_get_json('https://api.deezer.com/search?limit=8&q=' . rawurlencode($q));

    // Repli en recherche libre si l'avancée ne donne rien.
    if (empty($data['data'])) {
        $data = http_get_json('https://api.deezer.com/search?limit=8&q=' . rawurlencode(trim("$title $artist")));
    }

    $out = [];
    foreach (($data['data'] ?? []) as $t) {
        $out[] = [
            'title'        => (string) ($t['title'] ?? ''),
            'artist'       => (string) ($t['artist']['name'] ?? ''),
            'album'        => (string) ($t['album']['title'] ?? ''),
            'cover'        => (string) ($t['album']['cover_medium'] ?? ''),
            'duration_sec' => (int) ($t['duration'] ?? 0),
        ];
    }
    json_response($out);
}

/**
 * Tonalité + tempo via GetSongBPM pour un couple (titre, artiste).
 * Nécessite une clé API (config `getsongbpm.api_key`).
 */
function metadata_audio(): never
{
    Auth::requireMember();
    $key = (string) config('getsongbpm.api_key', '');
    if ($key === '') {
        json_response(['configured' => false, 'bpm' => null, 'music_key' => null, 'key_raw' => null]);
    }
    $title  = trim((string) ($_GET['title'] ?? ''));
    $artist = trim((string) ($_GET['artist'] ?? ''));
    if ($title === '') {
        json_response(['error' => 'title_required'], 422);
    }

    $lookup = 'song:' . $title . ($artist !== '' ? ' artist:' . $artist : '');
    $data = http_get_json(
        'https://api.getsong.co/search/?api_key=' . rawurlencode($key)
        . '&type=both&lookup=' . rawurlencode($lookup)
    );

    $first = $data['search'][0] ?? null;
    $tempo = null;
    $keyOf = null;
    if (is_array($first)) {
        $tempo = $first['tempo'] ?? null;
        $keyOf = $first['key_of'] ?? null;
        // La recherche n'inclut pas toujours tempo/tonalité : on récupère le détail.
        if (($tempo === null || $keyOf === null) && !empty($first['id'])) {
            $detail = http_get_json(
                'https://api.getsong.co/song/?api_key=' . rawurlencode($key)
                . '&id=' . rawurlencode((string) $first['id'])
            );
            $song = $detail['song'] ?? null;
            if (is_array($song)) {
                $tempo ??= $song['tempo'] ?? null;
                $keyOf ??= $song['key_of'] ?? null;
            }
        }
    }

    json_response([
        'configured' => true,
        'bpm'        => is_numeric($tempo) ? (int) $tempo : null,
        'music_key'  => normalize_music_key(is_string($keyOf) ? $keyOf : null),
        'key_raw'    => is_string($keyOf) && trim($keyOf) !== '' ? trim($keyOf) : null,
    ]);
}

function songs_import(): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $text = (string) (read_json()['text'] ?? '');
    $added = 0;
    $skipped = 0;
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parts = array_map('trim', explode(';', $line));
        [$title, $artist, $tuning, $mastery, $album, $duration, $bpm, $key] = array_pad($parts, 8, '');
        if ($title === '') {
            $skipped++;
            continue;
        }
        song_insert(sanitize_song([
            'title'        => $title,
            'artist'       => $artist,
            'tuning'       => $tuning,
            'mastery'      => (int) $mastery,
            'album'        => $album,
            'duration_sec' => parse_duration($duration),
            'bpm'          => $bpm,
            'music_key'    => $key,
            'type'         => 'reprise',
        ]));
        $added++;
    }
    json_response(['added' => $added, 'skipped' => $skipped]);
}

// ---------------------------------------------------------------------------
// Setlists
// ---------------------------------------------------------------------------

function require_setlist(string $id): array
{
    $stmt = db()->prepare(
        'SELECT id, name, target_duration_min, share_token FROM setlists WHERE id = ? AND group_id = ?'
    );
    $stmt->execute([$id, group_id()]);
    $row = $stmt->fetch();
    if (!$row) {
        json_response(['error' => 'not_found'], 404);
    }
    return $row;
}

/** Éléments d'une setlist enrichis des données morceau (pour l'affichage). */
function setlist_items_with_songs(string $setlistId): array
{
    $stmt = db()->prepare(
        'SELECT i.id, i.position, i.type, i.song_id, i.label, i.est_duration_sec,
                i.souffleur_text, i.souffleur_mood,
                so.title AS song_title, so.artist AS song_artist, so.duration_sec AS song_duration,
                so.tuning AS song_tuning, so.music_key AS song_key, so.bpm AS song_bpm
         FROM setlist_items i
         LEFT JOIN songs so ON so.id = i.song_id
         WHERE i.setlist_id = ?
         ORDER BY i.position'
    );
    $stmt->execute([$setlistId]);
    return $stmt->fetchAll();
}

function setlists_list(): never
{
    Auth::requireMember();
    $stmt = db()->prepare(
        "SELECT s.id, s.name, s.target_duration_min, s.share_token,
            (SELECT COUNT(*) FROM setlist_items i WHERE i.setlist_id = s.id) AS item_count,
            (SELECT COALESCE(SUM(CASE WHEN i.type = 'song' THEN so.duration_sec ELSE i.est_duration_sec END), 0)
               FROM setlist_items i LEFT JOIN songs so ON so.id = i.song_id
               WHERE i.setlist_id = s.id) AS total_sec
         FROM setlists s WHERE s.group_id = ? ORDER BY s.updated_at DESC"
    );
    $stmt->execute([group_id()]);
    json_response($stmt->fetchAll());
}

function setlists_create(): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $b = read_json();
    $name = nullable_str($b['name'] ?? '', 255);
    if ($name === null) {
        json_response(['error' => 'name_required'], 422);
    }
    $id = uuidv4();
    db()->prepare('INSERT INTO setlists (id, group_id, name, target_duration_min) VALUES (?, ?, ?, ?)')
        ->execute([$id, group_id(), $name, nullable_int($b['target_duration_min'] ?? null)]);
    json_response(['id' => $id], 201);
}

function setlist_get(string $id): never
{
    Auth::requireMember();
    $sl = require_setlist($id);
    $sl['items'] = setlist_items_with_songs($id);
    json_response($sl);
}

function setlist_update(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    require_setlist($id);
    $b = read_json();
    $fields = [];
    $params = [];
    if (array_key_exists('name', $b)) {
        $name = nullable_str($b['name'], 255);
        if ($name === null) {
            json_response(['error' => 'name_required'], 422);
        }
        $fields[] = 'name = ?';
        $params[] = $name;
    }
    if (array_key_exists('target_duration_min', $b)) {
        $fields[] = 'target_duration_min = ?';
        $params[] = nullable_int($b['target_duration_min']);
    }
    if ($fields) {
        $params[] = $id;
        db()->prepare('UPDATE setlists SET ' . implode(', ', $fields) . ', updated_at = NOW() WHERE id = ?')
            ->execute($params);
    }
    json_response(['ok' => true]);
}

function setlist_delete(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    db()->prepare('DELETE FROM setlists WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

function setlist_duplicate(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $sl = require_setlist($id);
    $new = uuidv4();
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO setlists (id, group_id, name, target_duration_min) VALUES (?, ?, ?, ?)')
            ->execute([$new, group_id(), trim(($sl['name'] ?? '') . ' (copie)'), $sl['target_duration_min']]);
        // Copie des éléments dans l'ordre (sans le lien de partage).
        $src = $pdo->prepare(
            'SELECT position, type, song_id, label, est_duration_sec, souffleur_text, souffleur_mood
             FROM setlist_items WHERE setlist_id = ? ORDER BY position'
        );
        $src->execute([$id]);
        $ins = $pdo->prepare(
            'INSERT INTO setlist_items
             (id, setlist_id, position, type, song_id, label, est_duration_sec, souffleur_text, souffleur_mood)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($src->fetchAll() as $it) {
            $ins->execute([
                uuidv4(), $new, $it['position'], $it['type'], $it['song_id'],
                $it['label'], $it['est_duration_sec'], $it['souffleur_text'], $it['souffleur_mood'],
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    json_response(['id' => $new], 201);
}

function sanitize_setlist_item(array $it): array
{
    $type = in_array($it['type'] ?? '', ['song', 'free', 'souffleur'], true) ? $it['type'] : 'song';
    $out = [
        'type' => $type, 'song_id' => null, 'label' => null, 'est_duration_sec' => null,
        'souffleur_text' => null, 'souffleur_mood' => null,
    ];
    if ($type === 'song') {
        $sid = $it['song_id'] ?? null;
        $out['song_id'] = is_string($sid) && $sid !== '' ? $sid : null;
    } elseif ($type === 'free') {
        $out['label'] = nullable_str($it['label'] ?? '', 255);
        $out['est_duration_sec'] = nullable_int($it['est_duration_sec'] ?? null);
    } else {
        $txt = trim((string) ($it['souffleur_text'] ?? ''));
        $out['souffleur_text'] = $txt === '' ? null : $txt;
        $out['souffleur_mood'] = nullable_str($it['souffleur_mood'] ?? '', 32);
    }
    return $out;
}

/** Remplace tous les éléments (réordonnancement + ajout/suppression en un appel). */
function setlist_items_put(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    require_setlist($id);
    $items = read_json()['items'] ?? [];
    if (!is_array($items)) {
        $items = [];
    }
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM setlist_items WHERE setlist_id = ?')->execute([$id]);
        $ins = $pdo->prepare(
            'INSERT INTO setlist_items
             (id, setlist_id, position, type, song_id, label, est_duration_sec, souffleur_text, souffleur_mood)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $pos = 0;
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $s = sanitize_setlist_item($it);
            $ins->execute([
                uuidv4(), $id, $pos++, $s['type'], $s['song_id'],
                $s['label'], $s['est_duration_sec'], $s['souffleur_text'], $s['souffleur_mood'],
            ]);
        }
        $pdo->prepare('UPDATE setlists SET updated_at = NOW() WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    json_response(['ok' => true]);
}

function setlist_share_create(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    require_setlist($id);
    $token = bin2hex(random_bytes(16));
    db()->prepare('UPDATE setlists SET share_token = ? WHERE id = ? AND group_id = ?')
        ->execute([$token, $id, group_id()]);
    json_response(['token' => $token]);
}

function setlist_share_delete(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    db()->prepare('UPDATE setlists SET share_token = NULL WHERE id = ? AND group_id = ?')
        ->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

/** Accès PUBLIC en lecture seule via token (aucune authentification). */
function share_get(string $token): never
{
    $stmt = db()->prepare('SELECT id, name, target_duration_min FROM setlists WHERE share_token = ?');
    $stmt->execute([$token]);
    $sl = $stmt->fetch();
    if (!$sl) {
        json_response(['error' => 'not_found'], 404);
    }
    json_response([
        'name' => $sl['name'],
        'target_duration_min' => $sl['target_duration_min'],
        'items' => setlist_items_with_songs($sl['id']),
    ]);
}

// ---------------------------------------------------------------------------
// Concerts
// ---------------------------------------------------------------------------

const CONCERT_JSON = ['contacts', 'ticket_links', 'roadmap', 'gear_checklist'];
const CONCERT_STRS = [
    'venue_name' => 255, 'poster_url' => 1024, 'tech_sheet_url' => 1024, 'address' => 512,
    'maps_url' => 1024, 'parking' => 512, 'greenroom' => 512, 'catering' => 512,
    'fee' => 255, 'lodging' => 512, 'contract_signer' => 255, 'sets_info' => 255,
];

function require_concert(string $id): array
{
    $stmt = db()->prepare('SELECT * FROM concerts WHERE id = ? AND group_id = ?');
    $stmt->execute([$id, group_id()]);
    $row = $stmt->fetch();
    if (!$row) {
        json_response(['error' => 'not_found'], 404);
    }
    return $row;
}

/** Décode les colonnes JSON et normalise les types pour la sortie. */
function present_concert(array $row): array
{
    foreach (CONCERT_JSON as $j) {
        $row[$j] = isset($row[$j]) && $row[$j] !== null ? json_decode($row[$j], true) : null;
    }
    // Les contacts sont des références : on résout les fiches à jour du répertoire.
    $row['contacts'] = resolve_concert_contacts($row['contacts']);
    $row['on_site'] = (bool) $row['on_site'];
    $row['poster_is_link'] = (bool) $row['poster_is_link'];
    $row['fee_guso'] = (bool) $row['fee_guso'];
    $row['merch'] = (bool) $row['merch'];
    $row['is_option'] = (bool) $row['is_option'];
    $row['paid'] = (bool) $row['paid'];
    $row['invoice_sent'] = !empty($row['invoice_sent_at']);
    $row['guso_sound_fee'] = $row['guso_sound_fee'] !== null ? (float) $row['guso_sound_fee'] : null;
    $row['target_duration_min'] = $row['target_duration_min'] !== null ? (int) $row['target_duration_min'] : null;
    return $row;
}

function sanitize_concert(array $b): array
{
    $out = [];
    foreach (CONCERT_STRS as $k => $max) {
        if (array_key_exists($k, $b)) {
            $out[$k] = nullable_str($b[$k], $max);
        }
    }
    if (array_key_exists('date', $b)) {
        $d = trim((string) ($b['date'] ?? ''));
        $out['date'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
    }
    if (array_key_exists('start_time', $b)) {
        $s = trim((string) ($b['start_time'] ?? ''));
        $out['start_time'] = preg_match('/^\d{2}:\d{2}$/', $s) ? $s : null;
    }
    if (array_key_exists('arrival_time', $b)) {
        $s = trim((string) ($b['arrival_time'] ?? ''));
        $out['arrival_time'] = preg_match('/^\d{2}:\d{2}$/', $s) ? $s : null;
    }
    if (array_key_exists('target_duration_min', $b)) {
        $out['target_duration_min'] = nullable_int($b['target_duration_min']);
    }
    if (array_key_exists('on_site', $b)) {
        $out['on_site'] = !empty($b['on_site']) ? 1 : 0;
    }
    if (array_key_exists('poster_is_link', $b)) {
        $out['poster_is_link'] = !empty($b['poster_is_link']) ? 1 : 0;
    }
    if (array_key_exists('fee_guso', $b)) {
        $out['fee_guso'] = !empty($b['fee_guso']) ? 1 : 0;
    }
    if (array_key_exists('merch', $b)) {
        $out['merch'] = !empty($b['merch']) ? 1 : 0;
    }
    if (array_key_exists('is_option', $b)) {
        $out['is_option'] = !empty($b['is_option']) ? 1 : 0;
    }
    if (array_key_exists('paid', $b)) {
        $out['paid'] = !empty($b['paid']) ? 1 : 0;
    }
    if (array_key_exists('paid_date', $b)) {
        $d = trim((string) ($b['paid_date'] ?? ''));
        $out['paid_date'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
    }
    if (array_key_exists('contract_signed_at', $b)) {
        $d = trim((string) ($b['contract_signed_at'] ?? ''));
        $out['contract_signed_at'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
    }
    if (array_key_exists('guso_sound_fee', $b)) {
        $v = trim(str_replace(',', '.', (string) ($b['guso_sound_fee'] ?? '')));
        $out['guso_sound_fee'] = is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : null;
    }
    if (array_key_exists('visibility', $b)) {
        $out['visibility'] = ($b['visibility'] ?? '') === 'public' ? 'public' : 'private';
    }
    if (array_key_exists('notes', $b)) {
        $n = trim((string) ($b['notes'] ?? ''));
        $out['notes'] = $n === '' ? null : $n;
    }
    if (array_key_exists('contacts', $b)) {
        $out['contacts'] = sanitize_concert_contacts($b['contacts']);
    }
    foreach (CONCERT_JSON as $j) {
        if ($j === 'contacts') {
            continue; // traité ci-dessus (références vers le répertoire)
        }
        if (array_key_exists($j, $b)) {
            $out[$j] = $b[$j] === null ? null : json_encode($b[$j], JSON_UNESCAPED_UNICODE);
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Répertoire de contacts (source de vérité unique, partagée Concerts + Booking)
// ---------------------------------------------------------------------------

const CONTACT_STRS = ['name' => 255, 'phone' => 64, 'email' => 255, 'notes' => 512];

function present_contact(array $r): array
{
    return [
        'id'    => $r['id'],
        'name'  => $r['name'],
        'phone' => $r['phone'],
        'email' => $r['email'],
        'notes' => $r['notes'] ?? null,
    ];
}

/** Résout des contact_id en fiches [id => {id,name,phone,email}] (une requête). */
function resolve_contact_ids(array $ids): array
{
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare("SELECT id, name, phone, email FROM contacts WHERE group_id = ? AND id IN ($ph)");
    $stmt->execute(array_merge([group_id()], $ids));
    $map = [];
    foreach ($stmt->fetchAll() as $c) {
        $map[$c['id']] = $c;
    }
    return $map;
}

/** Enrichit les rôles d'un objet contacts (déjà décodé) avec les fiches à jour. */
function resolve_concert_contacts(mixed $cs, ?array $map = null): mixed
{
    if (!is_array($cs)) {
        return $cs;
    }
    if ($map === null) {
        $ids = [];
        foreach (['org', 'sound', 'light'] as $role) {
            if (!empty($cs[$role]['contact_id'])) {
                $ids[] = $cs[$role]['contact_id'];
            }
        }
        $map = resolve_contact_ids($ids);
    }
    foreach (['org', 'sound', 'light'] as $role) {
        $cid = $cs[$role]['contact_id'] ?? null;
        if ($cid && isset($map[$cid])) {
            $cs[$role] = [
                'contact_id' => $cid,
                'name'       => $map[$cid]['name'],
                'phone'      => $map[$cid]['phone'],
                'email'      => $map[$cid]['email'],
            ];
        } elseif ($cid) {
            $cs[$role] = ['contact_id' => $cid]; // fiche supprimée : résolue vide
        }
    }
    return $cs;
}

/** Ne conserve que les références (contact_id validés) + l'adresse contrat. */
function sanitize_concert_contacts(mixed $cs): ?string
{
    if (!is_array($cs)) {
        return null;
    }
    $out = [];
    foreach (['org', 'sound', 'light'] as $role) {
        $cid = (is_array($cs[$role] ?? null) && !empty($cs[$role]['contact_id']))
            ? (string) $cs[$role]['contact_id'] : null;
        if ($cid !== null) {
            $chk = db()->prepare('SELECT id FROM contacts WHERE id = ? AND group_id = ?');
            $chk->execute([$cid, group_id()]);
            if ($chk->fetch()) {
                $out[$role] = ['contact_id' => $cid];
            }
        }
    }
    $addr = trim((string) ($cs['contract_address'] ?? ''));
    if ($addr !== '') {
        $out['contract_address'] = mb_substr($addr, 0, 2000);
    }
    return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : null;
}

function contacts_list(): never
{
    Auth::requireMember();
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $stmt = db()->prepare('SELECT * FROM contacts WHERE group_id = ? AND name LIKE ? ORDER BY name LIMIT 50');
        $stmt->execute([group_id(), '%' . $q . '%']);
    } else {
        $stmt = db()->prepare('SELECT * FROM contacts WHERE group_id = ? ORDER BY name');
        $stmt->execute([group_id()]);
    }
    json_response(array_map('present_contact', $stmt->fetchAll()));
}

function contact_create(): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $b = read_json();
    $name = nullable_str($b['name'] ?? '', 255);
    if ($name === null) {
        json_response(['error' => 'name_required'], 422);
    }
    $id = uuidv4();
    db()->prepare('INSERT INTO contacts (id, group_id, name, phone, email, notes) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([
            $id, group_id(), $name,
            nullable_str($b['phone'] ?? '', 64),
            nullable_str($b['email'] ?? '', 255),
            nullable_str($b['notes'] ?? '', 512),
        ]);
    json_response(present_contact([
        'id' => $id, 'name' => $name,
        'phone' => nullable_str($b['phone'] ?? '', 64),
        'email' => nullable_str($b['email'] ?? '', 255),
        'notes' => nullable_str($b['notes'] ?? '', 512),
    ]), 201);
}

function contact_update(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $chk = db()->prepare('SELECT id FROM contacts WHERE id = ? AND group_id = ?');
    $chk->execute([$id, group_id()]);
    if (!$chk->fetch()) {
        json_response(['error' => 'not_found'], 404);
    }
    $b = read_json();
    $fields = [];
    foreach (CONTACT_STRS as $k => $max) {
        if (array_key_exists($k, $b)) {
            $fields[$k] = nullable_str($b[$k], $max);
        }
    }
    // Le nom ne peut pas être vidé.
    if (array_key_exists('name', $fields) && $fields['name'] === null) {
        unset($fields['name']);
    }
    if ($fields) {
        $set = implode(', ', array_map(fn ($c) => "$c = :$c", array_keys($fields)));
        db()->prepare("UPDATE contacts SET $set, updated_at = NOW() WHERE id = :id AND group_id = :gid")
            ->execute($fields + ['id' => $id, 'gid' => group_id()]);
    }
    json_response(['ok' => true]);
}

function contact_delete(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    db()->prepare('DELETE FROM contacts WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    // Dé-référence les leads ; les concerts (JSON) résolvent une fiche absente en vide.
    db()->prepare('UPDATE booking_leads SET contact_id = NULL WHERE contact_id = ? AND group_id = ?')
        ->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

function concerts_list(): never
{
    Auth::requireMember();
    $stmt = db()->prepare(
        "SELECT c.id, c.date, c.start_time, c.arrival_time, c.venue_name, c.visibility, c.is_option, c.merch,
            c.paid, c.paid_date, c.invoice_sent_at, c.fee, c.fee_guso, c.target_duration_min, c.setlist_id, c.address, c.contacts, c.notes,
            s.name AS setlist_name,
            (SELECT COALESCE(SUM(CASE WHEN i.type = 'song' THEN so.duration_sec ELSE i.est_duration_sec END), 0)
               FROM setlist_items i LEFT JOIN songs so ON so.id = i.song_id
               WHERE i.setlist_id = c.setlist_id) AS setlist_sec
         FROM concerts c LEFT JOIN setlists s ON s.id = c.setlist_id
         WHERE c.group_id = ? ORDER BY c.date IS NULL, c.date"
    );
    $stmt->execute([group_id()]);
    $rows = array_map(function ($r) {
        $r['merch'] = (bool) $r['merch'];
        $r['fee_guso'] = (bool) $r['fee_guso'];
        $r['is_option'] = (bool) $r['is_option'];
        $r['paid'] = (bool) $r['paid'];
        $r['invoice_sent'] = !empty($r['invoice_sent_at']);
        unset($r['invoice_sent_at']);
        $r['contacts'] = $r['contacts'] ? json_decode($r['contacts'], true) : null;
        return $r;
    }, $stmt->fetchAll());
    // Résolution des contacts en une seule requête (tous les concerts d'un coup).
    $ids = [];
    foreach ($rows as $r) {
        foreach (['org', 'sound', 'light'] as $role) {
            if (!empty($r['contacts'][$role]['contact_id'])) {
                $ids[] = $r['contacts'][$role]['contact_id'];
            }
        }
    }
    $map = resolve_contact_ids($ids);
    foreach ($rows as &$r) {
        $r['contacts'] = resolve_concert_contacts($r['contacts'], $map);
    }
    unset($r);
    json_response($rows);
}

function concerts_create(): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $b = read_json();
    $id = uuidv4();
    $date = null;
    if (isset($b['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $b['date'])) {
        $date = $b['date'];
    }
    // Snapshot du matos coché par défaut à la création (figé pour ce concert).
    $stmt = db()->prepare('SELECT id FROM gear_items WHERE group_id = ? AND default_checked = 1');
    $stmt->execute([group_id()]);
    $defaults = array_column($stmt->fetchAll(), 'id');
    // Durée cible par défaut : 02h00 (120 min).
    db()->prepare('INSERT INTO concerts (id, group_id, date, venue_name, target_duration_min, gear_checklist) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, group_id(), $date, nullable_str($b['venue_name'] ?? '', 255), 120, json_encode($defaults)]);
    json_response(['id' => $id], 201);
}

function concert_get(string $id): never
{
    Auth::requireMember();
    $row = present_concert(require_concert($id));
    if ($row['setlist_id']) {
        $stmt = db()->prepare(
            "SELECT s.name,
                (SELECT COALESCE(SUM(CASE WHEN i.type = 'song' THEN so.duration_sec ELSE i.est_duration_sec END), 0)
                   FROM setlist_items i LEFT JOIN songs so ON so.id = i.song_id WHERE i.setlist_id = s.id) AS sec
             FROM setlists s WHERE s.id = ?"
        );
        $stmt->execute([$row['setlist_id']]);
        $sl = $stmt->fetch();
        $row['setlist_name'] = $sl['name'] ?? null;
        $row['setlist_sec'] = $sl ? (int) $sl['sec'] : 0;
    }
    json_response($row);
}

function concert_update(string $id): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    $current = require_concert($id);
    $b = read_json();
    $fields = sanitize_concert($b);
    if (!in_array($member['role'], ['owner', 'admin'], true)) {
        $fields = protect_contract_fields($fields, $current);
    }
    // Un setlist_id fourni doit appartenir au groupe, sinon on le met à null.
    if (array_key_exists('setlist_id', $b)) {
        $sid = $b['setlist_id'];
        if (is_string($sid) && $sid !== '') {
            $chk = db()->prepare('SELECT id FROM setlists WHERE id = ? AND group_id = ?');
            $chk->execute([$sid, group_id()]);
            $fields['setlist_id'] = $chk->fetch() ? $sid : null;
        } else {
            $fields['setlist_id'] = null;
        }
    }
    if ($fields) {
        $set = implode(', ', array_map(fn ($c) => "$c = :$c", array_keys($fields)));
        $stmt = db()->prepare("UPDATE concerts SET $set, updated_at = NOW() WHERE id = :id AND group_id = :gid");
        $stmt->execute($fields + ['id' => $id, 'gid' => group_id()]);
    }
    json_response(['ok' => true]);
}

/** Champs du contrat : modifiables par owner et admins seulement (les membres les lisent). */
function protect_contract_fields(array $fields, array $current): array
{
    foreach (['contract_signer', 'sets_info', 'guso_sound_fee', 'contract_signed_at'] as $k) {
        unset($fields[$k]);
    }
    if (array_key_exists('contacts', $fields)) {
        $old = $current['contacts'] ? json_decode((string) $current['contacts'], true) : [];
        $new = $fields['contacts'] !== null ? json_decode((string) $fields['contacts'], true) : [];
        $new = is_array($new) ? $new : [];
        unset($new['contract_address']);
        if (!empty($old['contract_address'])) {
            $new['contract_address'] = $old['contract_address'];
        }
        $fields['contacts'] = $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null;
    }
    return $fields;
}

function concert_delete(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    db()->prepare('DELETE FROM concerts WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

function concert_duplicate(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $row = require_concert($id);
    $new = uuidv4();
    db()->prepare(
        'INSERT INTO concerts
         (id, group_id, date, start_time, arrival_time, venue_name, poster_url, poster_is_link, target_duration_min, on_site, setlist_id,
          tech_sheet_url, address, maps_url, parking, greenroom, catering, fee, fee_guso, lodging,
          visibility, merch, notes, contacts, ticket_links, roadmap, gear_checklist, is_option)
         VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $new, group_id(), $row['start_time'], $row['arrival_time'], trim(($row['venue_name'] ?? '') . ' (copie)'),
        $row['poster_url'], $row['poster_is_link'], $row['target_duration_min'], $row['on_site'], $row['setlist_id'],
        $row['tech_sheet_url'], $row['address'], $row['maps_url'], $row['parking'], $row['greenroom'],
        $row['catering'], $row['fee'], $row['fee_guso'], $row['lodging'], $row['visibility'], $row['merch'], $row['notes'],
        $row['contacts'], $row['ticket_links'], $row['roadmap'], $row['gear_checklist'], $row['is_option'],
    ]);
    json_response(['id' => $new], 201);
}

/** Upload de l'affiche (image) — enregistrée dans /uploads, renvoie son URL. */
function concert_poster_upload(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    require_concert($id);

    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        json_response(['error' => 'no_file'], 422);
    }
    $f = $_FILES['file'];
    if ($f['size'] > 5 * 1024 * 1024) {
        json_response(['error' => 'too_large'], 422);
    }
    $info = @getimagesize($f['tmp_name']);
    if ($info === false) {
        json_response(['error' => 'not_image'], 422);
    }
    $ext = match ($info[2]) {
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
        default        => null,
    };
    if ($ext === null) {
        json_response(['error' => 'unsupported'], 422);
    }

    $dir = __DIR__ . '/../uploads';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    // Interdit l'exécution de scripts dans le dossier d'upload.
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        file_put_contents($ht, "<FilesMatch \"\\.(php|phtml|phar|cgi|pl)$\">\nRequire all denied\n</FilesMatch>\n");
    }

    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        json_response(['error' => 'save_failed'], 500);
    }
    $url = '/uploads/' . $name;
    db()->prepare('UPDATE concerts SET poster_url = ?, poster_is_link = 0, updated_at = NOW() WHERE id = ? AND group_id = ?')
        ->execute([$url, $id, group_id()]);
    json_response(['url' => $url]);
}

// ---------------------------------------------------------------------------
// Inventaire matos
// ---------------------------------------------------------------------------

function gear_items_list(): never
{
    Auth::requireMember();
    $stmt = db()->prepare('SELECT id, label, default_checked FROM gear_items WHERE group_id = ? ORDER BY label');
    $stmt->execute([group_id()]);
    $rows = array_map(function ($r) {
        $r['default_checked'] = (bool) $r['default_checked'];
        return $r;
    }, $stmt->fetchAll());
    json_response($rows);
}

function gear_items_create(): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $b = read_json();
    $label = nullable_str($b['label'] ?? '', 255);
    if ($label === null) {
        json_response(['error' => 'label_required'], 422);
    }
    $id = uuidv4();
    db()->prepare('INSERT INTO gear_items (id, group_id, label, default_checked) VALUES (?, ?, ?, ?)')
        ->execute([$id, group_id(), $label, !empty($b['default_checked']) ? 1 : 0]);
    json_response(['id' => $id], 201);
}

function gear_item_update(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $b = read_json();
    $fields = [];
    $params = [];
    if (array_key_exists('label', $b)) {
        $label = nullable_str($b['label'], 255);
        if ($label === null) {
            json_response(['error' => 'label_required'], 422);
        }
        $fields[] = 'label = ?';
        $params[] = $label;
    }
    if (array_key_exists('default_checked', $b)) {
        $fields[] = 'default_checked = ?';
        $params[] = !empty($b['default_checked']) ? 1 : 0;
    }
    if ($fields) {
        $params[] = $id;
        $params[] = group_id();
        db()->prepare('UPDATE gear_items SET ' . implode(', ', $fields) . ' WHERE id = ? AND group_id = ?')
            ->execute($params);
    }
    json_response(['ok' => true]);
}

function gear_item_delete(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    db()->prepare('DELETE FROM gear_items WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Booking / CRM de démarchage (Lot 4)
// ---------------------------------------------------------------------------

const LEAD_STAGES = ['a_contacter', 'contacte', 'relance', 'en_discussion', 'confirme', 'refuse'];
const EXCHANGE_TYPES = ['appel', 'mail', 'sms', 'autre'];
const LEAD_STRS = [
    'name' => 255, 'city' => 255, 'type' => 120, 'contact_name' => 255,
    'link' => 1024, 'email' => 255, 'phone' => 64, 'est_fee' => 255,
    'source' => 255, 'next_relance_note' => 255,
];

function sanitize_exchange(mixed $e): ?array
{
    if (!is_array($e)) {
        return null;
    }
    $text = trim((string) ($e['text'] ?? ''));
    if ($text === '') {
        return null;
    }
    $date = trim((string) ($e['date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-d');
    }
    $type = in_array($e['type'] ?? '', EXCHANGE_TYPES, true) ? $e['type'] : 'autre';
    return ['date' => $date, 'type' => $type, 'text' => mb_substr($text, 0, 2000)];
}

function sanitize_lead(array $b): array
{
    $out = [];
    foreach (LEAD_STRS as $k => $max) {
        if (array_key_exists($k, $b)) {
            $out[$k] = nullable_str($b[$k], $max);
        }
    }
    if (array_key_exists('stage', $b)) {
        $out['stage'] = in_array($b['stage'] ?? '', LEAD_STAGES, true) ? $b['stage'] : 'a_contacter';
    }
    if (array_key_exists('position', $b)) {
        $out['position'] = (int) ($b['position'] ?? 0);
    }
    if (array_key_exists('capacity', $b)) {
        $out['capacity'] = nullable_int($b['capacity']);
    }
    if (array_key_exists('contact_id', $b)) {
        $cid = trim((string) ($b['contact_id'] ?? ''));
        if ($cid !== '') {
            $chk = db()->prepare('SELECT id FROM contacts WHERE id = ? AND group_id = ?');
            $chk->execute([$cid, group_id()]);
            $out['contact_id'] = $chk->fetch() ? $cid : null;
        } else {
            $out['contact_id'] = null;
        }
    }
    if (array_key_exists('next_relance_date', $b)) {
        $d = trim((string) ($b['next_relance_date'] ?? ''));
        $out['next_relance_date'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
    }
    if (array_key_exists('notes', $b)) {
        $n = trim((string) ($b['notes'] ?? ''));
        $out['notes'] = $n === '' ? null : $n;
    }
    if (array_key_exists('exchanges', $b)) {
        $ex = is_array($b['exchanges'])
            ? array_values(array_filter(array_map('sanitize_exchange', $b['exchanges'])))
            : [];
        $out['exchanges'] = json_encode($ex, JSON_UNESCAPED_UNICODE);
    }
    return $out;
}

function present_lead(array $r): array
{
    $r['exchanges'] = isset($r['exchanges']) && $r['exchanges'] !== null ? json_decode($r['exchanges'], true) : [];
    $r['capacity'] = $r['capacity'] !== null ? (int) $r['capacity'] : null;
    $r['position'] = (int) $r['position'];
    // Contact référencé : on affiche les infos à jour du répertoire.
    if (!empty($r['contact_id'])) {
        $map = resolve_contact_ids([$r['contact_id']]);
        if (isset($map[$r['contact_id']])) {
            $c = $map[$r['contact_id']];
            $r['contact_name'] = $c['name'];
            $r['phone'] = $c['phone'];
            $r['email'] = $c['email'];
        }
    }
    return $r;
}

function require_lead(string $id): array
{
    $stmt = db()->prepare('SELECT * FROM booking_leads WHERE id = ? AND group_id = ?');
    $stmt->execute([$id, group_id()]);
    $row = $stmt->fetch();
    if (!$row) {
        json_response(['error' => 'not_found'], 404);
    }
    return $row;
}

function booking_list(): never
{
    Auth::requireMember();
    // Board = tout sauf « refuse » ; ?archived=1 => uniquement les refusées.
    $archived = ($_GET['archived'] ?? '') === '1';
    $op = $archived ? '=' : '<>';
    $stmt = db()->prepare(
        "SELECT * FROM booking_leads WHERE group_id = ? AND stage $op 'refuse' ORDER BY position, updated_at DESC"
    );
    $stmt->execute([group_id()]);
    json_response(array_map('present_lead', $stmt->fetchAll()));
}

function booking_create(): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $fields = sanitize_lead(read_json());
    if (empty($fields['name'])) {
        json_response(['error' => 'name_required'], 422);
    }
    $stage = $fields['stage'] ?? 'a_contacter';
    $fields['stage'] = $stage;
    // Position en fin de colonne cible.
    $pos = db()->prepare('SELECT COALESCE(MAX(position) + 1, 0) FROM booking_leads WHERE group_id = ? AND stage = ?');
    $pos->execute([group_id(), $stage]);
    $fields['position'] = (int) $pos->fetchColumn();
    $fields['id'] = uuidv4();
    $fields['group_id'] = group_id();
    $cols = array_keys($fields);
    $sql = 'INSERT INTO booking_leads (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')';
    db()->prepare($sql)->execute($fields);
    json_response(['id' => $fields['id']], 201);
}

function booking_get(string $id): never
{
    Auth::requireMember();
    json_response(present_lead(require_lead($id)));
}

function booking_update(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    require_lead($id);
    $fields = sanitize_lead(read_json());
    if (!$fields) {
        json_response(['ok' => true]);
    }
    $set = implode(', ', array_map(fn ($c) => "$c = :$c", array_keys($fields)));
    $stmt = db()->prepare("UPDATE booking_leads SET $set, updated_at = NOW() WHERE id = :id AND group_id = :group_id");
    $stmt->execute($fields + ['id' => $id, 'group_id' => group_id()]);
    json_response(['ok' => true]);
}

function booking_delete(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    db()->prepare('DELETE FROM booking_leads WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

/** Transforme une piste en concert (pré-remplissage) et lie les deux. Idempotent. */
function booking_confirm(string $id): never
{
    Auth::requireMember();
    Auth::enforceCsrf();
    $lead = require_lead($id);
    if (!empty($lead['concert_id'])) {
        json_response(['id' => $lead['concert_id'], 'existing' => true]);
    }
    $newId = uuidv4();
    $g = db()->prepare('SELECT id FROM gear_items WHERE group_id = ? AND default_checked = 1');
    $g->execute([group_id()]);
    $gearJson = json_encode(array_column($g->fetchAll(), 'id'));

    // Contact référencé : on lie le même contact comme organisateur du concert.
    $contacts = !empty($lead['contact_id'])
        ? json_encode(['org' => ['contact_id' => $lead['contact_id']]], JSON_UNESCAPED_UNICODE)
        : null;

    $notes = $lead['notes'];
    $extra = [];
    if (!empty($lead['capacity'])) {
        $extra[] = 'Jauge : ' . $lead['capacity'];
    }
    if (!empty($lead['source'])) {
        $extra[] = 'Source : ' . $lead['source'];
    }
    if ($extra) {
        $notes = trim(($notes ? $notes . "\n" : '') . implode(' · ', $extra));
    }

    db()->prepare(
        'INSERT INTO concerts (id, group_id, venue_name, address, fee, target_duration_min, notes, contacts, gear_checklist)
         VALUES (?, ?, ?, ?, ?, 120, ?, ?, ?)'
    )->execute([$newId, group_id(), $lead['name'], $lead['city'], $lead['est_fee'], $notes, $contacts, $gearJson]);

    db()->prepare('UPDATE booking_leads SET concert_id = ?, stage = ?, updated_at = NOW() WHERE id = ? AND group_id = ?')
        ->execute([$newId, 'confirme', $id, group_id()]);

    json_response(['id' => $newId], 201);
}

// ---------------------------------------------------------------------------
// Propositions de morceaux (vote Pour/Bof/Contre, discussion, ajout au répertoire)
// ---------------------------------------------------------------------------

const PROPOSAL_STATUSES = ['open', 'added', 'dismissed'];
const PROPOSAL_VOTES = ['pour', 'bof', 'contre'];

/** URL http(s) uniquement (sinon null) : bloque javascript:, data:… dans les href/src. */
function nullable_http_url(mixed $v, int $max): ?string
{
    $s = nullable_str($v, $max);
    return $s !== null && preg_match('#^https?://[^\s]+$#i', $s) ? $s : null;
}

function sanitize_proposal(array $b): array
{
    $out = [];
    if (array_key_exists('title', $b)) {
        $out['title'] = mb_substr(trim((string) $b['title']), 0, 255);
    }
    foreach (['artist' => 255, 'album' => 255, 'music_key' => 64] as $k => $max) {
        if (array_key_exists($k, $b)) {
            $out[$k] = nullable_str($b[$k], $max);
        }
    }
    foreach (['duration_sec', 'bpm'] as $k) {
        if (array_key_exists($k, $b)) {
            $out[$k] = nullable_int($b[$k]);
        }
    }
    foreach (['cover', 'listen_url'] as $k) {
        if (array_key_exists($k, $b)) {
            $out[$k] = nullable_http_url($b[$k], 1024);
        }
    }
    if (array_key_exists('pitch', $b)) {
        $p = mb_substr(trim((string) $b['pitch']), 0, 4000);
        $out['pitch'] = $p === '' ? null : $p;
    }
    return $out;
}

/** Noms affichables des utilisateurs du groupe (profil, sinon compte Google, sinon email). */
function member_names(): array
{
    $stmt = db()->prepare(
        'SELECT u.id, COALESCE(m.profile_name, u.name, u.email) AS name
         FROM users u JOIN memberships m ON m.user_id = u.id AND m.group_id = ?'
    );
    $stmt->execute([group_id()]);
    return array_column($stmt->fetchAll(), 'name', 'id');
}

function require_proposal(string $id): array
{
    $stmt = db()->prepare('SELECT * FROM song_proposals WHERE id = ? AND group_id = ?');
    $stmt->execute([$id, group_id()]);
    $row = $stmt->fetch();
    if (!$row) {
        json_response(['error' => 'not_found'], 404);
    }
    return $row;
}

/** Auteur de la proposition ou owner/admin. */
function require_proposal_editor(array $prop, array $member): void
{
    if ($prop['proposed_by'] !== $member['user_id'] && !in_array($member['role'], ['owner', 'admin'], true)) {
        json_response(['error' => 'forbidden'], 403);
    }
}

/** Enrichit des lignes de propositions : votes nominatifs, nb de commentaires, noms. */
function present_proposals(array $rows): array
{
    if (!$rows) {
        return [];
    }
    $names = member_names();
    $ids = array_column($rows, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));

    $votes = [];
    $v = db()->prepare("SELECT proposal_id, user_id, vote FROM song_proposal_votes WHERE proposal_id IN ($in) ORDER BY updated_at");
    $v->execute($ids);
    foreach ($v->fetchAll() as $r) {
        $votes[$r['proposal_id']][] = [
            'user_id' => $r['user_id'],
            'name'    => $names[$r['user_id']] ?? 'Ancien membre',
            'vote'    => $r['vote'],
        ];
    }
    $c = db()->prepare("SELECT proposal_id, COUNT(*) AS n FROM song_proposal_comments WHERE proposal_id IN ($in) GROUP BY proposal_id");
    $c->execute($ids);
    $counts = array_column($c->fetchAll(), 'n', 'proposal_id');

    return array_map(function (array $r) use ($names, $votes, $counts) {
        unset($r['group_id']);
        $r['duration_sec'] = $r['duration_sec'] !== null ? (int) $r['duration_sec'] : null;
        $r['bpm'] = $r['bpm'] !== null ? (int) $r['bpm'] : null;
        // « Ajoutée » est DÉDUIT de la présence au répertoire : supprimer le morceau
        // (song_id passe à NULL via la clé étrangère) remet la proposition en cours.
        $r['status'] = $r['song_id'] ? 'added' : ($r['status'] === 'dismissed' ? 'dismissed' : 'open');
        $r['proposed_by_name'] = $r['proposed_by'] ? ($names[$r['proposed_by']] ?? 'Ancien membre') : null;
        $r['decided_by_name'] = $r['decided_by'] ? ($names[$r['decided_by']] ?? 'Ancien membre') : null;
        if ($r['status'] === 'open') {
            // Décision périmée (morceau retiré du répertoire) : on ne l'affiche plus.
            $r['decided_by_name'] = null;
            $r['decided_at'] = null;
        }
        $r['votes'] = $votes[$r['id']] ?? [];
        $r['comment_count'] = (int) ($counts[$r['id']] ?? 0);
        return $r;
    }, $rows);
}

function proposals_list(): never
{
    Auth::requireMember();
    $status = in_array($_GET['status'] ?? '', PROPOSAL_STATUSES, true) ? $_GET['status'] : 'open';
    // Le statut effectif se lit sur song_id (cf. present_proposals) : un morceau
    // retiré du répertoire fait repasser sa proposition en « en cours ».
    $where = [
        'added'     => 'song_id IS NOT NULL',
        'dismissed' => "song_id IS NULL AND status = 'dismissed'",
        'open'      => "song_id IS NULL AND status <> 'dismissed'",
    ];
    $order = $status === 'open' ? 'created_at DESC' : 'decided_at DESC, created_at DESC';
    $stmt = db()->prepare("SELECT * FROM song_proposals WHERE group_id = ? AND {$where[$status]} ORDER BY $order");
    $stmt->execute([group_id()]);
    $rows = present_proposals($stmt->fetchAll());

    // Compteurs par statut pour les onglets, sur les mêmes critères.
    $counts = [];
    foreach ($where as $key => $cond) {
        $cnt = db()->prepare("SELECT COUNT(*) FROM song_proposals WHERE group_id = ? AND $cond");
        $cnt->execute([group_id()]);
        $counts[$key] = (int) $cnt->fetchColumn();
    }
    json_response(['items' => $rows, 'counts' => $counts]);
}

function proposal_get(string $id): never
{
    Auth::requireMember();
    $prop = present_proposals([require_proposal($id)])[0];
    $names = member_names();
    $stmt = db()->prepare('SELECT id, user_id, body, created_at FROM song_proposal_comments WHERE proposal_id = ? ORDER BY created_at, id');
    $stmt->execute([$id]);
    $prop['comments'] = array_map(fn ($c) => $c + [
        'name' => $c['user_id'] ? ($names[$c['user_id']] ?? 'Ancien membre') : 'Ancien membre',
    ], $stmt->fetchAll());
    json_response($prop);
}

function proposals_create(): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    $fields = sanitize_proposal(read_json());
    if (empty($fields['title'])) {
        json_response(['error' => 'title_required'], 422);
    }
    $fields['id'] = uuidv4();
    $fields['group_id'] = group_id();
    $fields['proposed_by'] = $member['user_id'];
    $cols = array_keys($fields);
    $sql = 'INSERT INTO song_proposals (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')';
    db()->prepare($sql)->execute($fields);
    // Le proposeur vote « Pour » d'office (modifiable ensuite).
    db()->prepare('INSERT INTO song_proposal_votes (proposal_id, user_id, vote) VALUES (?, ?, ?)')
        ->execute([$fields['id'], $member['user_id'], 'pour']);
    json_response(['id' => $fields['id']], 201);
}

function proposal_update(string $id): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    require_proposal_editor(require_proposal($id), $member);
    $fields = sanitize_proposal(read_json());
    if (array_key_exists('title', $fields) && $fields['title'] === '') {
        json_response(['error' => 'title_required'], 422);
    }
    if (!$fields) {
        json_response(['ok' => true]);
    }
    $set = implode(', ', array_map(fn ($c) => "$c = :$c", array_keys($fields)));
    $stmt = db()->prepare("UPDATE song_proposals SET $set, updated_at = NOW() WHERE id = :id AND group_id = :group_id");
    $stmt->execute($fields + ['id' => $id, 'group_id' => group_id()]);
    json_response(['ok' => true]);
}

function proposal_delete(string $id): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    require_proposal_editor(require_proposal($id), $member);
    db()->prepare('DELETE FROM song_proposals WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

/** Vote du membre courant ; vote = null retire le vote. */
function proposal_vote(string $id): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    require_proposal($id);
    $vote = read_json()['vote'] ?? null;
    if ($vote === null) {
        db()->prepare('DELETE FROM song_proposal_votes WHERE proposal_id = ? AND user_id = ?')
            ->execute([$id, $member['user_id']]);
    } elseif (in_array($vote, PROPOSAL_VOTES, true)) {
        db()->prepare(
            'INSERT INTO song_proposal_votes (proposal_id, user_id, vote) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE vote = VALUES(vote), updated_at = NOW()'
        )->execute([$id, $member['user_id'], $vote]);
    } else {
        json_response(['error' => 'invalid_vote'], 422);
    }
    json_response(['ok' => true]);
}

function proposal_comment_create(string $id): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    require_proposal($id);
    $body = mb_substr(trim((string) (read_json()['body'] ?? '')), 0, 2000);
    if ($body === '') {
        json_response(['error' => 'body_required'], 422);
    }
    $cid = uuidv4();
    db()->prepare('INSERT INTO song_proposal_comments (id, proposal_id, user_id, body) VALUES (?, ?, ?, ?)')
        ->execute([$cid, $id, $member['user_id'], $body]);
    json_response(['id' => $cid], 201);
}

/** Suppression d'un commentaire : son auteur ou owner/admin. */
function proposal_comment_delete(string $id, string $cid): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    require_proposal($id);
    $stmt = db()->prepare('SELECT user_id FROM song_proposal_comments WHERE id = ? AND proposal_id = ?');
    $stmt->execute([$cid, $id]);
    $c = $stmt->fetch();
    if (!$c) {
        json_response(['error' => 'not_found'], 404);
    }
    if ($c['user_id'] !== $member['user_id'] && !in_array($member['role'], ['owner', 'admin'], true)) {
        json_response(['error' => 'forbidden'], 403);
    }
    db()->prepare('DELETE FROM song_proposal_comments WHERE id = ?')->execute([$cid]);
    json_response(['ok' => true]);
}

/** Écarter (archive) ou remettre en cours une proposition. Tout membre. */
function proposal_status(string $id): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    $prop = require_proposal($id);
    $status = read_json()['status'] ?? '';
    if (!in_array($status, ['open', 'dismissed'], true)) {
        json_response(['error' => 'invalid_status'], 422);
    }
    // Tant que le morceau est au répertoire, le statut en découle : on refuse
    // plutôt que de laisser croire à un changement sans effet.
    if ($prop['song_id']) {
        json_response(['error' => 'still_in_repertoire'], 409);
    }
    $decided = $status === 'dismissed';
    db()->prepare(
        'UPDATE song_proposals SET status = ?, decided_by = ?, decided_at = ' . ($decided ? 'NOW()' : 'NULL') . ',
         updated_at = NOW() WHERE id = ? AND group_id = ?'
    )->execute([$status, $decided ? $member['user_id'] : null, $id, group_id()]);
    json_response(['ok' => true]);
}

/**
 * Ajoute la proposition au répertoire (tout membre). Idempotent ; si un morceau
 * de même titre + artiste existe déjà, on le lie au lieu de créer un doublon.
 */
function proposal_add_to_repertoire(string $id): never
{
    $member = Auth::requireMember();
    Auth::enforceCsrf();
    $prop = require_proposal($id);
    if ($prop['song_id']) {
        json_response(['song_id' => $prop['song_id'], 'existing' => true]);
    }
    $dup = db()->prepare('SELECT id FROM songs WHERE group_id = ? AND title = ? AND COALESCE(artist, \'\') = ? LIMIT 1');
    $dup->execute([group_id(), $prop['title'], $prop['artist'] ?? '']);
    $songId = $dup->fetchColumn() ?: null;
    $existing = $songId !== null;
    if (!$existing) {
        $songId = song_insert(array_filter([
            'title'        => $prop['title'],
            'artist'       => $prop['artist'],
            'album'        => $prop['album'],
            'duration_sec' => $prop['duration_sec'],
            'music_key'    => $prop['music_key'],
            'bpm'          => $prop['bpm'],
            'cover'        => $prop['cover'],
            'type'         => 'reprise',
            'mastery'      => 0,
        ], fn ($v) => $v !== null));
    }
    db()->prepare(
        'UPDATE song_proposals SET status = ?, song_id = ?, decided_by = ?, decided_at = NOW(), updated_at = NOW()
         WHERE id = ? AND group_id = ?'
    )->execute(['added', $songId, $member['user_id'], $id, group_id()]);
    json_response(['song_id' => $songId, 'existing' => $existing], $existing ? 200 : 201);
}

// ---------------------------------------------------------------------------
// Facturation (association) — paramètres émetteur + génération de factures PDF
// ---------------------------------------------------------------------------

const BILLING_FIELDS = [
    'name', 'legal_form', 'address_footer', 'siret', 'naf', 'email', 'phone', 'website',
    'tva_mention', 'bank_name', 'account_holder', 'iban', 'bic', 'payment_terms', 'email_signature', 'prefix',
];

function billing_load(): array
{
    $st = db()->prepare('SELECT invoice_settings FROM app_group WHERE id = ?');
    $st->execute([group_id()]);
    $row = $st->fetch();
    $s = $row && $row['invoice_settings'] ? json_decode($row['invoice_settings'], true) : [];
    return is_array($s) ? $s : [];
}

function billing_get(): never
{
    Auth::requireAdmin();
    json_response(billing_load() ?: (object) []);
}

function billing_update(): never
{
    Auth::requireOwner();
    Auth::enforceCsrf();
    $b = read_json();
    $out = billing_load();
    foreach (BILLING_FIELDS as $k) {
        if (array_key_exists($k, $b)) {
            $out[$k] = is_string($b[$k]) ? trim($b[$k]) : $b[$k];
        }
    }
    // Compteur de numérotation (entiers) : « la prochaine facture sera next_year-next_seq ».
    foreach (['next_year', 'next_seq'] as $k) {
        if (array_key_exists($k, $b)) {
            $out[$k] = max(0, (int) $b[$k]);
        }
    }
    db()->prepare('UPDATE app_group SET invoice_settings = ? WHERE id = ?')
        ->execute([json_encode($out, JSON_UNESCAPED_UNICODE), group_id()]);
    json_response(['ok' => true]);
}

function present_invoice(array $r): array
{
    return [
        'id' => $r['id'],
        'number' => $r['number'],
        'year' => (int) $r['year'],
        'seq' => (int) $r['seq'],
        'concert_id' => $r['concert_id'],
        'issue_date' => $r['issue_date'],
        'due_date' => $r['due_date'],
        'service_date' => $r['service_date'],
        'client_block' => $r['client_block'],
        'object_label' => $r['object_label'],
        'designation' => $r['designation'],
        'qty' => (float) $r['qty'],
        'unit_price' => (float) $r['unit_price'],
        'amount' => (float) $r['amount'],
        'currency' => $r['currency'],
        'notes' => $r['notes'],
        'share_token' => $r['share_token'],
        'imported' => (bool) $r['imported'],
        'created_at' => $r['created_at'],
    ];
}

const INVOICE_COLS = 'id, number, year, seq, concert_id, issue_date, due_date, service_date, client_block, object_label, designation, qty, unit_price, amount, currency, notes, share_token, imported, created_at';

function invoices_list(): never
{
    Auth::requireMember();
    $concertId = trim((string) ($_GET['concert_id'] ?? ''));
    if ($concertId !== '') {
        $st = db()->prepare('SELECT ' . INVOICE_COLS . ' FROM invoices WHERE group_id = ? AND concert_id = ? ORDER BY year DESC, seq DESC');
        $st->execute([group_id(), $concertId]);
    } else {
        $st = db()->prepare('SELECT ' . INVOICE_COLS . ' FROM invoices WHERE group_id = ? ORDER BY year DESC, seq DESC');
        $st->execute([group_id()]);
    }
    json_response(array_map('present_invoice', $st->fetchAll()));
}

function invoice_create(): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();
    require_once __DIR__ . '/lib/Invoice.php';
    $b = read_json();

    $issuer = billing_load();
    if (empty($issuer['name'])) {
        json_response(['error' => 'billing_not_configured'], 422);
    }

    $dateRe = '/^\d{4}-\d{2}-\d{2}$/';
    $sd = trim((string) ($b['service_date'] ?? ''));
    $service = preg_match($dateRe, $sd) ? $sd : null;
    // Date de facture = date fournie (par convention, la date du concert), sinon aujourd'hui.
    $idt = trim((string) ($b['issue_date'] ?? ''));
    $issueDate = preg_match($dateRe, $idt) ? $idt : ($service ?? date('Y-m-d'));
    // L'année de numérotation suit la date de facture.
    $year = (int) substr($issueDate, 0, 4);
    $dd = trim((string) ($b['due_date'] ?? ''));
    $dueDate = preg_match($dateRe, $dd) ? $dd : $issueDate;
    $client = trim((string) ($b['client_block'] ?? ''));
    $object = trim((string) ($b['object_label'] ?? '')) ?: null;
    $designation = trim((string) ($b['designation'] ?? '')) ?: 'Prestation';
    $qty = round((float) ($b['qty'] ?? 1), 2);
    $unit = round((float) ($b['unit_price'] ?? 0), 2);
    // Le montant est calculé à partir de qté × prix unitaire.
    $amount = round($qty * $unit, 2);
    $notes = trim((string) ($b['notes'] ?? '')) ?: null;

    $concertId = null;
    if (!empty($b['concert_id'])) {
        $chk = db()->prepare('SELECT id, fee_guso FROM concerts WHERE id = ? AND group_id = ?');
        $chk->execute([$b['concert_id'], group_id()]);
        $crow = $chk->fetch();
        if ($crow) {
            // Pas de facture pour un concert réglé au GUSO.
            if ((int) $crow['fee_guso'] === 1) {
                json_response(['error' => 'guso_no_invoice'], 422);
            }
            $concertId = (string) $b['concert_id'];
        }
    }

    // Le bloc client (Adresse contrat) est obligatoire.
    if ($client === '') {
        json_response(['error' => 'client_required'], 422);
    }

    // Plancher issu du compteur configuré (utile pour initialiser la prod).
    $storedYear = (int) ($issuer['next_year'] ?? 0);
    $storedNext = (int) ($issuer['next_seq'] ?? 0);
    $floor = ($storedYear === $year && $storedNext > 0) ? $storedNext : 1;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT COALESCE(MAX(seq), 0) AS mx FROM invoices WHERE group_id = ? AND year = ? FOR UPDATE');
        $q->execute([group_id(), $year]);
        $seq = max($floor, (int) $q->fetch()['mx'] + 1);
        $prefix = trim((string) ($issuer['prefix'] ?? ''));
        $number = $prefix . $year . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);

        $inv = [
            'number' => $number, 'issue_date' => $issueDate, 'due_date' => $dueDate,
            'service_date' => $service, 'client_block' => $client, 'object_label' => $object,
            'designation' => $designation, 'qty' => $qty, 'unit_price' => $unit,
            'amount' => $amount, 'currency' => 'EUR', 'notes' => $notes,
        ];
        $pdf = invoice_pdf_bytes($inv, $issuer);

        $id = uuidv4();
        // Jeton de partage créé par défaut (lien public révocable).
        $shareToken = bin2hex(random_bytes(16));
        $ins = $pdo->prepare(
            'INSERT INTO invoices (id, group_id, number, year, seq, concert_id, issue_date, due_date, service_date, client_block, object_label, designation, qty, unit_price, amount, currency, notes, issuer_snapshot, pdf_data, share_token)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $id, group_id(), $number, $year, $seq, $concertId, $issueDate, $dueDate, $service,
            $client, $object, $designation, $qty, $unit, $amount, 'EUR', $notes,
            json_encode($issuer, JSON_UNESCAPED_UNICODE), $pdf, $shareToken,
        ]);

        // Avance le compteur stocké : la prochaine facture sera year-(seq+1).
        $issuer['next_year'] = $year;
        $issuer['next_seq'] = $seq + 1;
        $pdo->prepare('UPDATE app_group SET invoice_settings = ? WHERE id = ?')
            ->execute([json_encode($issuer, JSON_UNESCAPED_UNICODE), group_id()]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    json_response(['id' => $id, 'number' => $number], 201);
}

function invoice_pdf(string $id): never
{
    Auth::requireMember();
    $st = db()->prepare('SELECT number, pdf_data FROM invoices WHERE id = ? AND group_id = ?');
    $st->execute([$id, group_id()]);
    $row = $st->fetch();
    if (!$row || $row['pdf_data'] === null) {
        json_response(['error' => 'not_found'], 404);
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="facture-' . $row['number'] . '.pdf"');
    header('Content-Length: ' . strlen($row['pdf_data']));
    echo $row['pdf_data'];
    exit;
}

/** PDF accessible publiquement via un jeton de partage non devinable (pas d'auth). */
function invoice_share_pdf(string $token): never
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Facture introuvable.';
        exit;
    }
    $st = db()->prepare('SELECT number, pdf_data FROM invoices WHERE share_token = ?');
    $st->execute([$token]);
    $row = $st->fetch();
    if (!$row || $row['pdf_data'] === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Facture introuvable ou lien révoqué.';
        exit;
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="facture-' . $row['number'] . '.pdf"');
    header('Content-Length: ' . strlen($row['pdf_data']));
    echo $row['pdf_data'];
    exit;
}

/** Régénère (défaut) ou révoque le jeton de partage d'une facture — owner. */
function invoice_share_set(string $id): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();
    $chk = db()->prepare('SELECT id FROM invoices WHERE id = ? AND group_id = ?');
    $chk->execute([$id, group_id()]);
    if (!$chk->fetch()) {
        json_response(['error' => 'not_found'], 404);
    }
    $b = read_json();
    if (($b['action'] ?? '') === 'revoke') {
        db()->prepare('UPDATE invoices SET share_token = NULL WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
        json_response(['share_token' => null]);
    }
    $t = bin2hex(random_bytes(16));
    db()->prepare('UPDATE invoices SET share_token = ? WHERE id = ? AND group_id = ?')->execute([$t, $id, group_id()]);
    json_response(['share_token' => $t]);
}

/** Importe un PDF de facture existante (ancien système) et flague le concert. */
function invoice_import(): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();

    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        json_response(['error' => 'no_file'], 422);
    }
    $data = file_get_contents($_FILES['file']['tmp_name']);
    if ($data === false || strncmp($data, '%PDF', 4) !== 0) {
        json_response(['error' => 'not_pdf'], 422);
    }
    if (strlen($data) > 6 * 1024 * 1024) {
        json_response(['error' => 'too_large'], 422);
    }

    $number = trim((string) ($_POST['number'] ?? ''));
    if ($number === '') {
        json_response(['error' => 'number_required'], 422);
    }
    $amount = round((float) str_replace(',', '.', (string) ($_POST['amount'] ?? '0')), 2);
    $issue = trim((string) ($_POST['issue_date'] ?? ''));
    $issueDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $issue) ? $issue : date('Y-m-d');

    $concertId = null;
    if (!empty($_POST['concert_id'])) {
        $chk = db()->prepare('SELECT id FROM concerts WHERE id = ? AND group_id = ?');
        $chk->execute([$_POST['concert_id'], group_id()]);
        if ($chk->fetch()) {
            $concertId = (string) $_POST['concert_id'];
        }
    }

    // Année depuis le numéro (format …AAAA-NNN) sinon depuis la date. seq = NULL
    // (les factures importées ne participent pas à la numérotation générée).
    $year = (int) substr($issueDate, 0, 4);
    if (preg_match('/(\d{4})-\d{1,4}$/', $number, $m)) {
        $year = (int) $m[1];
    }

    $id = uuidv4();
    $shareToken = bin2hex(random_bytes(16));
    try {
        db()->prepare(
            'INSERT INTO invoices (id, group_id, number, year, seq, concert_id, issue_date, amount, currency, pdf_data, share_token, imported)
             VALUES (?, ?, ?, ?, NULL, ?, ?, ?, "EUR", ?, ?, 1)'
        )->execute([$id, group_id(), $number, $year, $concertId, $issueDate, $amount, $data, $shareToken]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            json_response(['error' => 'number_exists'], 409);
        }
        throw $e;
    }

    if ($concertId) {
        db()->prepare('UPDATE concerts SET invoice_sent_at = NOW() WHERE id = ? AND group_id = ?')
            ->execute([$concertId, group_id()]);
    }
    json_response(['id' => $id, 'number' => $number], 201);
}

/** Envoie la facture par mail (PDF en pièce jointe) et flague le concert. */
function invoice_send(string $id): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();
    require_once __DIR__ . '/lib/Mailer.php';
    $b = read_json();

    $to = trim((string) ($b['to'] ?? ''));
    $subject = trim((string) ($b['subject'] ?? ''));
    $bodyText = (string) ($b['body'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        json_response(['error' => 'invalid_recipient'], 422);
    }
    if ($subject === '' || trim($bodyText) === '') {
        json_response(['error' => 'empty_message'], 422);
    }

    $st = db()->prepare('SELECT number, concert_id, pdf_data FROM invoices WHERE id = ? AND group_id = ?');
    $st->execute([$id, group_id()]);
    $inv = $st->fetch();
    if (!$inv || $inv['pdf_data'] === null) {
        json_response(['error' => 'not_found'], 404);
    }

    // Corps HTML depuis le texte (liens cliquables + sauts de ligne).
    $html = preg_replace(
        '#(https?://[^\s<]+)#',
        '<a href="$1">$1</a>',
        nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'))
    );

    [$ok, $err] = Mailer::send($to, $subject, $html, $bodyText, [[
        'name' => 'Facture_' . $inv['number'] . '.pdf',
        'type' => 'application/pdf',
        'data' => $inv['pdf_data'],
    ]]);
    if (!$ok) {
        json_response(['error' => 'send_failed', 'detail' => $err], 502);
    }

    // Flag « facture envoyée » sur le concert lié.
    if (!empty($inv['concert_id'])) {
        db()->prepare('UPDATE concerts SET invoice_sent_at = NOW() WHERE id = ? AND group_id = ?')
            ->execute([$inv['concert_id'], group_id()]);
    }
    json_response(['ok' => true]);
}

function invoice_delete(string $id): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT year, seq, imported FROM invoices WHERE id = ? AND group_id = ? FOR UPDATE');
        $st->execute([$id, group_id()]);
        $row = $st->fetch();
        if (!$row) {
            $pdo->rollBack();
            json_response(['error' => 'not_found'], 404);
        }
        // Facture générée : seule la dernière de l'année est supprimable (continuité).
        // Facture importée (seq NULL) : toujours supprimable, sans toucher au compteur.
        if (!$row['imported']) {
            $mx = $pdo->prepare('SELECT COALESCE(MAX(seq), 0) AS mx FROM invoices WHERE group_id = ? AND year = ?');
            $mx->execute([group_id(), (int) $row['year']]);
            if ((int) $row['seq'] !== (int) $mx->fetch()['mx']) {
                $pdo->rollBack();
                json_response(['error' => 'not_last_invoice'], 409);
            }
            $pdo->prepare('DELETE FROM invoices WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
            // Recule le compteur pour réutiliser ce numéro.
            $issuer = billing_load();
            if ((int) ($issuer['next_year'] ?? 0) === (int) $row['year']) {
                $issuer['next_seq'] = (int) $row['seq'];
                $pdo->prepare('UPDATE app_group SET invoice_settings = ? WHERE id = ?')
                    ->execute([json_encode($issuer, JSON_UNESCAPED_UNICODE), group_id()]);
            }
        } else {
            $pdo->prepare('DELETE FROM invoices WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    json_response(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Notifications push (Lot 6)
// ---------------------------------------------------------------------------

function push_vapid_key(): never
{
    Auth::requireMember();
    json_response(['key' => (string) config('vapid.public', '')]);
}

function push_subscribe(): never
{
    $m = Auth::requireMember();
    Auth::enforceCsrf();
    $b = read_json();
    $endpoint = (string) ($b['endpoint'] ?? '');
    $keys = is_array($b['keys'] ?? null) ? $b['keys'] : [];
    $p256dh = (string) ($keys['p256dh'] ?? '');
    $auth = (string) ($keys['auth'] ?? '');
    if ($endpoint === '' || $p256dh === '' || $auth === '') {
        json_response(['error' => 'invalid'], 422);
    }
    $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    db()->prepare(
        'INSERT INTO push_subscriptions (id, user_id, endpoint, endpoint_hash, p256dh, auth, ua)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth), ua = VALUES(ua)'
    )->execute([uuidv4(), $m['user_id'], $endpoint, hash('sha256', $endpoint), $p256dh, $auth, $ua]);
    json_response(['ok' => true]);
}

function push_unsubscribe(): never
{
    $m = Auth::requireMember();
    Auth::enforceCsrf();
    $endpoint = (string) (read_json()['endpoint'] ?? '');
    if ($endpoint !== '') {
        db()->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash = ? AND user_id = ?')
            ->execute([hash('sha256', $endpoint), $m['user_id']]);
    }
    json_response(['ok' => true]);
}

/** Envoie une notif de test aux appareils d'un membre — owner uniquement. */
function push_test(): never
{
    $m = Auth::requireMember();
    if ($m['role'] !== 'owner') {
        json_response(['error' => 'forbidden'], 403);
    }
    Auth::enforceCsrf();
    $uid = (string) (read_json()['user_id'] ?? '');
    if ($uid === '') {
        json_response(['error' => 'invalid'], 422);
    }
    $stmt = db()->prepare('SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?');
    $stmt->execute([$uid]);
    $subs = $stmt->fetchAll();
    $sent = 0;
    $errors = [];
    foreach ($subs as $s) {
        [$st] = WebPush::send($s['endpoint'], $s['p256dh'], $s['auth'], [
            'title' => 'Kenata — test 🤘',
            'body'  => 'Si tu vois ceci, les notifications fonctionnent !',
            'url'   => '/',
        ]);
        if ($st === 201 || $st === 200) {
            $sent++;
        } elseif ($st === 404 || $st === 410) {
            db()->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([$s['id']]);
            $errors[] = 'expiré';
        } else {
            $errors[] = "HTTP $st";
        }
    }
    json_response(['sent' => $sent, 'devices' => count($subs), 'errors' => $errors]);
}

// ---------------------------------------------------------------------------
// Devis & contrats — modèles Google Docs, génération dans le Drive du groupe
// ---------------------------------------------------------------------------

const DOC_SETTINGS_STRS = [
    'folder_url', 'tpl_devis_url', 'tpl_prive_url', 'tpl_petit_url', 'tpl_grand_url', 'rider_url', 'rider_version',
    'representative', 'representative_title', 'sign_city', 'court', 'listen_url',
    'mail_devis_subject', 'mail_devis_body', 'mail_contrat_subject', 'mail_contrat_body',
];
const DOC_SETTINGS_TAGS = ['tags_sono_orga', 'tags_sound_engineer', 'tags_outdoor'];

function doc_settings_load(): array
{
    $st = db()->prepare('SELECT doc_settings FROM app_group WHERE id = ?');
    $st->execute([group_id()]);
    $row = $st->fetch();
    $s = $row && $row['doc_settings'] ? json_decode($row['doc_settings'], true) : [];
    return is_array($s) ? $s : [];
}

function doc_settings_get(): never
{
    Auth::requireAdmin();
    require_once __DIR__ . '/lib/GoogleDrive.php';
    json_response(doc_settings_load() + ['drive_configured' => GoogleDrive::configured()]);
}

function doc_settings_update(): never
{
    Auth::requireOwner();
    Auth::enforceCsrf();
    $b = read_json();
    $out = doc_settings_load();
    foreach (DOC_SETTINGS_STRS as $k) {
        if (array_key_exists($k, $b)) {
            $out[$k] = mb_substr(trim((string) ($b[$k] ?? '')), 0, str_ends_with($k, '_body') ? 8000 : 1024);
        }
    }
    foreach (DOC_SETTINGS_TAGS as $k) {
        if (array_key_exists($k, $b)) {
            $ids = array_values(array_filter(array_map('strval', (array) $b[$k])));
            if ($ids) {
                // Ne garde que des tags matos du groupe.
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $st = db()->prepare("SELECT id FROM gear_items WHERE group_id = ? AND id IN ($ph)");
                $st->execute(array_merge([group_id()], $ids));
                $ids = array_column($st->fetchAll(), 'id');
            }
            $out[$k] = $ids;
        }
    }
    db()->prepare('UPDATE app_group SET doc_settings = ? WHERE id = ?')
        ->execute([json_encode($out, JSON_UNESCAPED_UNICODE), group_id()]);
    json_response(['ok' => true]);
}

/** Erreur Google Drive → réponse JSON lisible par l'interface. */
function drive_fail(GoogleDriveError $e): never
{
    error_log('[kenata-drive] ' . $e->getMessage() . ' ' . $e->detail);
    json_response(['error' => $e->getMessage(), 'detail' => $e->detail], 502);
}

/** Décrit un lien Drive (Réglages) : nom, type, chemin, état. Sert aussi pour un lien pas encore enregistré. */
function drive_info(): never
{
    Auth::requireOwner();
    require_once __DIR__ . '/lib/GoogleDrive.php';
    if (!GoogleDrive::configured()) {
        json_response(['error' => 'drive_not_configured'], 422);
    }
    $id = GoogleDrive::idFromUrl((string) ($_GET['url'] ?? ''));
    if (!$id) {
        json_response(['error' => 'invalid_link'], 422);
    }
    try {
        $m = GoogleDrive::meta($id, 'id,name,mimeType,webViewLink,trashed,modifiedTime,parents,capabilities(canAddChildren,canCopy)');
    } catch (GoogleDriveError $e) {
        json_response(['error' => $e->getMessage() === 'drive_not_found' ? 'not_found' : 'drive_error', 'detail' => $e->detail], $e->getMessage() === 'drive_not_found' ? 404 : 502);
    }
    json_response([
        'id' => $m['id'] ?? $id,
        'name' => (string) ($m['name'] ?? ''),
        'mime' => (string) ($m['mimeType'] ?? ''),
        'url' => (string) ($m['webViewLink'] ?? ''),
        'trashed' => !empty($m['trashed']),
        'modified' => (string) ($m['modifiedTime'] ?? ''),
        'path' => GoogleDrive::path((array) ($m['parents'] ?? [])),
        'parent' => (string) ($m['parents'][0] ?? ''),
        'can_add' => !empty($m['capabilities']['canAddChildren']),
        'can_copy' => !empty($m['capabilities']['canCopy']),
    ]);
}

/** Explorateur du Drive du groupe (Réglages) : contenu d'un dossier ou recherche par nom. */
function drive_browse(): never
{
    Auth::requireOwner();
    require_once __DIR__ . '/lib/GoogleDrive.php';
    if (!GoogleDrive::configured()) {
        json_response(['error' => 'drive_not_configured'], 422);
    }
    $folder = (string) ($_GET['folder'] ?? 'root');
    if (!preg_match('/^(root|shared|[A-Za-z0-9_-]{10,})$/', $folder)) {
        $folder = 'root';
    }
    $search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
    try {
        $items = GoogleDrive::listFiles($folder, $search);
        if ($search !== '') {
            $trail = [['id' => 'search', 'name' => "Recherche « $search »"]];
        } elseif ($folder === 'root') {
            $trail = [['id' => 'root', 'name' => 'Mon Drive']];
        } elseif ($folder === 'shared') {
            $trail = [['id' => 'shared', 'name' => 'Partagés avec moi']];
        } else {
            $trail = GoogleDrive::trail($folder);
        }
    } catch (GoogleDriveError $e) {
        drive_fail($e);
    }
    json_response(['trail' => $trail, 'items' => $items]);
}

function present_document(array $r): array
{
    return [
        'id' => $r['id'],
        'concert_id' => $r['concert_id'],
        'kind' => $r['kind'],
        'contract_type' => $r['contract_type'],
        'name' => $r['name'],
        'gdoc_url' => $r['gdoc_url'],
        'amount' => $r['amount'] !== null ? (float) $r['amount'] : null,
        'sent_at' => $r['sent_at'],
        'sent_to' => $r['sent_to'],
        'created_at' => $r['created_at'],
    ];
}

function require_document(string $id): array
{
    $st = db()->prepare('SELECT * FROM concert_documents WHERE id = ? AND group_id = ?');
    $st->execute([$id, group_id()]);
    $row = $st->fetch();
    if (!$row) {
        json_response(['error' => 'not_found'], 404);
    }
    return $row;
}

function concert_documents_list(string $concertId): never
{
    Auth::requireMember();
    require_concert($concertId);
    $st = db()->prepare('SELECT * FROM concert_documents WHERE concert_id = ? AND group_id = ? ORDER BY created_at DESC');
    $st->execute([$concertId, group_id()]);
    json_response(array_map('present_document', $st->fetchAll()));
}

/** Contexte de génération (variables, conditions, avertissements) pour un concert. */
function document_context(array $concert, array $opts): array
{
    require_once __DIR__ . '/lib/Documents.php';
    $g = db()->prepare('SELECT name FROM app_group WHERE id = ?');
    $g->execute([group_id()]);
    $groupName = (string) ($g->fetchColumn() ?: config('group.name', 'Kenata'));
    return Documents::context(present_concert($concert), doc_settings_load(), billing_load(), $groupName, $opts, date('Y-m-d'));
}

function document_kind_input(array $b): array
{
    $kind = in_array($b['kind'] ?? '', Documents::KINDS, true) ? $b['kind'] : null;
    $type = array_key_exists((string) ($b['contract_type'] ?? ''), Documents::CONTRACT_TYPES) ? $b['contract_type'] : null;
    if ($kind === null || ($kind === 'contrat' && $type === null)) {
        json_response(['error' => 'invalid_kind'], 422);
    }
    return [$kind, $kind === 'contrat' ? $type : null];
}

/** Aperçu des valeurs avant génération (rien n'est créé). */
function concert_document_preview(string $concertId): never
{
    Auth::requireAdmin();
    require_once __DIR__ . '/lib/Documents.php';
    $concert = require_concert($concertId);
    $b = $_GET;
    document_kind_input($b);
    $ctx = document_context($concert, ['amount' => $b['amount'] ?? null, 'sur_facture' => !empty($b['sur_facture'])]);
    json_response($ctx);
}

function concert_document_create(string $concertId): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();
    require_once __DIR__ . '/lib/Documents.php';
    require_once __DIR__ . '/lib/GoogleDrive.php';
    $concert = require_concert($concertId);
    $b = read_json();
    [$kind, $type] = document_kind_input($b);

    $s = doc_settings_load();
    $folder = GoogleDrive::idFromUrl($s['folder_url'] ?? '');
    $tpl = GoogleDrive::idFromUrl($s[$kind === 'devis' ? 'tpl_devis_url' : "tpl_{$type}_url"] ?? '');
    if (!GoogleDrive::configured()) {
        json_response(['error' => 'drive_not_configured'], 422);
    }
    if (!$folder || !$tpl) {
        json_response(['error' => 'documents_not_configured'], 422);
    }

    $ctx = document_context($concert, ['amount' => $b['amount'] ?? null, 'sur_facture' => !empty($b['sur_facture'])]);
    $venue = trim(preg_replace('#[\\\\/:*?"<>|]+#', ' ', (string) ($concert['venue_name'] ?? ''))) ?: 'Concert';
    $prefix = $concert['date'] ? str_replace('-', '', (string) $concert['date']) : date('Ymd');
    $name = $prefix . ' - ' . ($kind === 'devis' ? 'Devis ' : '') . $venue;

    try {
        $res = Documents::generate($tpl, $folder, $name, $ctx['vars'], $ctx['flags']);
    } catch (GoogleDriveError $e) {
        drive_fail($e);
    }
    $id = uuidv4();
    $amount = $ctx['vars']['cachet.montant'] !== '' ? Documents::parseAmount($ctx['vars']['cachet.montant']) : null;
    db()->prepare('INSERT INTO concert_documents (id, group_id, concert_id, kind, contract_type, name, gdoc_id, gdoc_url, amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$id, group_id(), $concertId, $kind, $type, $name, $res['id'], $res['url'], $amount]);
    json_response([
        'id' => $id, 'name' => $name, 'gdoc_url' => $res['url'],
        'warnings' => array_values(array_unique(array_merge($ctx['warnings'], $res['warnings']))),
    ], 201);
}

function document_pdf(string $id): never
{
    Auth::requireMember();
    require_once __DIR__ . '/lib/GoogleDrive.php';
    $doc = require_document($id);
    try {
        $pdf = GoogleDrive::exportPdf($doc['gdoc_id']);
    } catch (GoogleDriveError $e) {
        drive_fail($e);
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . str_replace('"', '', $doc['name']) . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

/** Envoie le document (PDF à jour) par mail, avec le rider si demandé ; copie le PDF dans le Drive. */
function document_send(string $id): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();
    require_once __DIR__ . '/lib/GoogleDrive.php';
    require_once __DIR__ . '/lib/Mailer.php';
    $doc = require_document($id);
    $b = read_json();
    $to = trim((string) ($b['to'] ?? ''));
    $subject = trim((string) ($b['subject'] ?? ''));
    $bodyText = (string) ($b['body'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        json_response(['error' => 'invalid_recipient'], 422);
    }
    if ($subject === '' || trim($bodyText) === '') {
        json_response(['error' => 'empty_message'], 422);
    }
    $s = doc_settings_load();
    try {
        $pdf = GoogleDrive::exportPdf($doc['gdoc_id']);
        $attachments = [['name' => $doc['name'] . '.pdf', 'type' => 'application/pdf', 'data' => $pdf]];
        if (!empty($b['attach_rider'])) {
            $riderId = GoogleDrive::idFromUrl($s['rider_url'] ?? '');
            if (!$riderId) {
                json_response(['error' => 'rider_not_configured'], 422);
            }
            $meta = GoogleDrive::meta($riderId, 'name,mimeType');
            $isPdf = ($meta['mimeType'] ?? '') === 'application/pdf';
            $rider = $isPdf ? GoogleDrive::download($riderId) : GoogleDrive::exportPdf($riderId);
            $rname = (string) ($meta['name'] ?? 'Rider');
            $attachments[] = ['name' => str_ends_with(strtolower($rname), '.pdf') ? $rname : $rname . '.pdf', 'type' => 'application/pdf', 'data' => $rider];
        }
    } catch (GoogleDriveError $e) {
        drive_fail($e);
    }

    $html = preg_replace('#(https?://[^\s<]+)#', '<a href="$1">$1</a>', nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8')));
    [$ok, $err] = Mailer::send($to, $subject, $html, $bodyText, $attachments);
    if (!$ok) {
        json_response(['error' => 'send_failed', 'detail' => $err], 502);
    }
    db()->prepare('UPDATE concert_documents SET sent_at = NOW(), sent_to = ? WHERE id = ? AND group_id = ?')
        ->execute([$to, $id, group_id()]);

    // Copie du PDF envoyé dans le dossier du Drive (comme les contrats déjà archivés).
    $folder = GoogleDrive::idFromUrl($s['folder_url'] ?? '');
    $saved = true;
    if ($folder) {
        try {
            $pid = GoogleDrive::savePdf($doc['name'] . '.pdf', $pdf, $folder, $doc['pdf_file_id'] ?: null);
            db()->prepare('UPDATE concert_documents SET pdf_file_id = ? WHERE id = ?')->execute([$pid, $id]);
        } catch (GoogleDriveError $e) {
            $saved = false;
            error_log('[kenata-drive] savePdf ' . $e->getMessage() . ' ' . $e->detail);
        }
    }
    json_response(['ok' => true, 'pdf_saved' => $saved]);
}

/** Retire le document : Google Doc (et PDF) mis à la corbeille du Drive, ligne supprimée. */
function document_delete(string $id): never
{
    Auth::requireAdmin();
    Auth::enforceCsrf();
    require_once __DIR__ . '/lib/GoogleDrive.php';
    $doc = require_document($id);
    foreach (array_filter([$doc['gdoc_id'], $doc['pdf_file_id']]) as $fid) {
        try {
            GoogleDrive::trash($fid);
        } catch (GoogleDriveError $e) {
            if ($e->getMessage() !== 'drive_not_found') {
                drive_fail($e);
            }
        }
    }
    db()->prepare('DELETE FROM concert_documents WHERE id = ? AND group_id = ?')->execute([$id, group_id()]);
    json_response(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Routage
// ---------------------------------------------------------------------------

$method = $_SERVER['REQUEST_METHOD'];
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$uri = rawurldecode($uri);
if (str_starts_with($uri, '/api')) {
    $uri = substr($uri, 4);
}
$uri = '/' . trim($uri, '/');

$routes = [
    ['GET',    '#^/auth/google$#',              'auth_google_start'],
    ['GET',    '#^/auth/google/callback$#',     'auth_google_callback'],
    ['GET',    '#^/auth/dev-login$#',           'auth_dev_login'],
    ['GET',    '#^/auth/me$#',                  'auth_me'],
    ['GET',    '#^/stats$#',                    'stats'],
    ['POST',   '#^/auth/logout$#',              'auth_logout'],
    ['PATCH',  '#^/group/section-order$#',      'group_section_order_update'],
    ['PATCH',  '#^/me/section-order$#',         'me_section_order_update'],

    ['GET',    '#^/group$#',                    'group_get'],
    ['PATCH',  '#^/group$#',                    'group_update'],

    ['GET',    '#^/members$#',                  'members_list'],
    ['POST',   '#^/members/invite$#',           'members_invite'],
    ['PATCH',  '#^/members/([^/]+)$#',          'members_update'],
    ['DELETE', '#^/members/([^/]+)$#',          'members_remove'],
    ['GET',    '#^/invitations$#',              'invitations_list'],
    ['DELETE', '#^/invitations/([^/]+)$#',      'invitations_remove'],

    ['GET',    '#^/songs$#',                    'songs_list'],
    ['POST',   '#^/songs$#',                    'songs_create'],
    ['POST',   '#^/songs/import$#',             'songs_import'],
    ['PATCH',  '#^/songs/([^/]+)$#',            'songs_update'],
    ['DELETE', '#^/songs/([^/]+)$#',            'songs_delete'],

    ['GET',    '#^/metadata/search$#',          'metadata_search'],
    ['GET',    '#^/metadata/audio$#',           'metadata_audio'],

    ['GET',    '#^/setlists$#',                 'setlists_list'],
    ['POST',   '#^/setlists$#',                 'setlists_create'],
    ['GET',    '#^/setlists/([^/]+)$#',         'setlist_get'],
    ['PATCH',  '#^/setlists/([^/]+)$#',         'setlist_update'],
    ['DELETE', '#^/setlists/([^/]+)$#',         'setlist_delete'],
    ['POST',   '#^/setlists/([^/]+)/duplicate$#', 'setlist_duplicate'],
    ['PUT',    '#^/setlists/([^/]+)/items$#',   'setlist_items_put'],
    ['POST',   '#^/setlists/([^/]+)/share$#',   'setlist_share_create'],
    ['DELETE', '#^/setlists/([^/]+)/share$#',   'setlist_share_delete'],

    ['GET',    '#^/share/([^/]+)$#',            'share_get'],

    ['GET',    '#^/billing$#',                  'billing_get'],
    ['PATCH',  '#^/billing$#',                  'billing_update'],
    ['GET',    '#^/invoices/share/([^/]+)/pdf$#', 'invoice_share_pdf'],
    ['GET',    '#^/invoices$#',                 'invoices_list'],
    ['POST',   '#^/invoices$#',                 'invoice_create'],
    ['POST',   '#^/invoices/import$#',          'invoice_import'],
    ['GET',    '#^/invoices/([^/]+)/pdf$#',     'invoice_pdf'],
    ['POST',   '#^/invoices/([^/]+)/share$#',   'invoice_share_set'],
    ['POST',   '#^/invoices/([^/]+)/send$#',    'invoice_send'],
    ['DELETE', '#^/invoices/([^/]+)$#',         'invoice_delete'],

    ['GET',    '#^/documents/settings$#',       'doc_settings_get'],
    ['PATCH',  '#^/documents/settings$#',       'doc_settings_update'],
    ['GET',    '#^/documents/drive-info$#',     'drive_info'],
    ['GET',    '#^/documents/drive-browse$#',   'drive_browse'],
    ['GET',    '#^/documents/([^/]+)/pdf$#',    'document_pdf'],
    ['POST',   '#^/documents/([^/]+)/send$#',   'document_send'],
    ['DELETE', '#^/documents/([^/]+)$#',        'document_delete'],
    ['GET',    '#^/concerts/([^/]+)/documents$#', 'concert_documents_list'],
    ['GET',    '#^/concerts/([^/]+)/documents/preview$#', 'concert_document_preview'],
    ['POST',   '#^/concerts/([^/]+)/documents$#', 'concert_document_create'],

    ['GET',    '#^/contacts$#',                 'contacts_list'],
    ['POST',   '#^/contacts$#',                 'contact_create'],
    ['PATCH',  '#^/contacts/([^/]+)$#',         'contact_update'],
    ['DELETE', '#^/contacts/([^/]+)$#',         'contact_delete'],

    ['GET',    '#^/concerts$#',                 'concerts_list'],
    ['POST',   '#^/concerts$#',                 'concerts_create'],
    ['GET',    '#^/concerts/([^/]+)$#',         'concert_get'],
    ['PATCH',  '#^/concerts/([^/]+)$#',         'concert_update'],
    ['DELETE', '#^/concerts/([^/]+)$#',         'concert_delete'],
    ['POST',   '#^/concerts/([^/]+)/duplicate$#', 'concert_duplicate'],
    ['POST',   '#^/concerts/([^/]+)/poster$#',  'concert_poster_upload'],

    ['GET',    '#^/gear-items$#',               'gear_items_list'],
    ['POST',   '#^/gear-items$#',               'gear_items_create'],
    ['PATCH',  '#^/gear-items/([^/]+)$#',       'gear_item_update'],
    ['DELETE', '#^/gear-items/([^/]+)$#',       'gear_item_delete'],

    ['GET',    '#^/booking$#',                  'booking_list'],
    ['POST',   '#^/booking$#',                  'booking_create'],
    ['GET',    '#^/booking/([^/]+)$#',          'booking_get'],
    ['PATCH',  '#^/booking/([^/]+)$#',          'booking_update'],
    ['DELETE', '#^/booking/([^/]+)$#',          'booking_delete'],
    ['POST',   '#^/booking/([^/]+)/confirm$#',  'booking_confirm'],

    ['GET',    '#^/proposals$#',                'proposals_list'],
    ['POST',   '#^/proposals$#',                'proposals_create'],
    ['GET',    '#^/proposals/([^/]+)$#',        'proposal_get'],
    ['PATCH',  '#^/proposals/([^/]+)$#',        'proposal_update'],
    ['DELETE', '#^/proposals/([^/]+)$#',        'proposal_delete'],
    ['PUT',    '#^/proposals/([^/]+)/vote$#',   'proposal_vote'],
    ['POST',   '#^/proposals/([^/]+)/status$#', 'proposal_status'],
    ['POST',   '#^/proposals/([^/]+)/add$#',    'proposal_add_to_repertoire'],
    ['POST',   '#^/proposals/([^/]+)/comments$#', 'proposal_comment_create'],
    ['DELETE', '#^/proposals/([^/]+)/comments/([^/]+)$#', 'proposal_comment_delete'],

    ['GET',    '#^/push/vapid-public-key$#',    'push_vapid_key'],
    ['POST',   '#^/push/subscribe$#',           'push_subscribe'],
    ['POST',   '#^/push/unsubscribe$#',         'push_unsubscribe'],
    ['POST',   '#^/push/test$#',                'push_test'],
];

try {
    foreach ($routes as [$m, $re, $fn]) {
        if ($m === $method && preg_match($re, $uri, $args)) {
            array_shift($args);
            $fn(...$args);
        }
    }
    json_response(['error' => 'not_found'], 404);
} catch (Throwable $e) {
    error_log('[kenata-api] ' . $e->getMessage());
    json_response(['error' => 'server_error'], 500);
}
