<?php
/**
 * AJAX user lookup for the command palette (username, email, exact numeric id).
 *
 * Require the same enabled and access checks as the footer, plus a CSRF token.
 */
require_once dirname(__DIR__, 5).'/users/init.php';

header('Content-Type: application/json');

$fail = static function ($code = 403) {
    http_response_code($code);
    echo json_encode(['state' => false, 'results' => []]);
    exit;
};

if (!function_exists('CmdPalette_shouldRender') || !CmdPalette_shouldRender()) {
    $fail();
}
if (!Token::check(Input::get('token'))) {
    $fail();
}

// Input::get has encoded the query once. Older sites may store either form.
$input = Input::get('q');
$encoded = is_string($input) ? trim($input) : '';
$q = htmlspecialchars_decode($encoded, ENT_QUOTES);
$numeric = ctype_digit($q);
if (!$numeric && mb_strlen($q) < 2) {
    echo json_encode(['state' => true, 'results' => []]);
    exit;
}

$filters = [];
$params = [];
if ($numeric) {
    $filters[] = 'u.id = ?';
    $params[] = (int) $q;
}
if (mb_strlen($q) >= 2) {
    foreach (array_unique([$q, $encoded]) as $term) {
        // A percent or underscore in a name should match that character literally.
        $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $filters[] = "u.username LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!'";
        $params[] = $like;
        $params[] = $like;
    }
}
$order = 'u.username ASC';
if ($numeric) {
    $order = '(u.id = ?) DESC, '.$order;
    $params[] = (int) $q;
}
$sql = 'SELECT u.id, u.username, u.email FROM users u
        WHERE '.implode(' OR ', $filters).' ORDER BY '.$order.' LIMIT 10';

$rows = $db->query($sql, $params);
if ($db->error()) {
    $fail(500);
}

$results = [];
foreach ($rows->results() as $row) {
    $username = htmlspecialchars_decode((string) $row->username, ENT_QUOTES);
    $email = htmlspecialchars_decode((string) ($row->email ?? ''), ENT_QUOTES);
    $labelEmail = $email;
    if (mb_strlen($labelEmail) > 24) {
        $labelEmail = mb_substr($labelEmail, 0, 21).'…';
    }

    $results[] = [
        'id' => (int) $row->id,
        'username' => $username,
        'label' => $username.' · #'.$row->id.' · '.$labelEmail,
    ];
}

echo json_encode(['state' => true, 'results' => $results]);
