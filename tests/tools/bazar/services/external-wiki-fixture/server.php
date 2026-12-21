<?php

/** A remote wiki whose form and entry are hostile, for ExternalWikiContentTest. */
$row = fn (array $cells) => array_replace(array_fill(0, 16, ''), $cells);
$form = [
    'bn_id_nature' => '1',
    'bn_label_nature' => 'Remote<img src=x onerror=alert(1)>',
    'template' => [
        $row([0 => 'texte', 1 => 'bf_titre', 2 => 'Titre', 11 => '*', 12 => '*']),
        $row([0 => 'texte', 1 => 'bf_mail', 2 => 'Mail', 11 => '*', 12 => '*']),
        $row([0 => 'texte', 1 => 'bf_secret', 2 => 'Secret', 11 => '*', 12 => '*']),
        $row([0 => 'textelong', 1 => 'bf_html', 2 => 'Html', 7 => 'html', 11 => '*', 12 => '*']),
        $row([0 => 'textelong', 1 => 'bf_wiki', 2 => 'Wiki', 7 => 'wiki', 11 => '*', 12 => '*']),
        $row([0 => 'lien_internet', 1 => 'bf_lien', 2 => 'Lien', 11 => '*', 12 => '*']),
        $row([0 => 'image', 1 => 'bf_image', 2 => 'Image', 11 => '*', 12 => '*']),
        $row([0 => 'labelhtml', 1 => '', 3 => '<b>kept label</b><svg onload=alert(1)></svg>']),
        $row([0 => 'phpversion', 1 => 'bf_function']),
        ['functionName' => 'phpversion'] + $row([0 => 'old', 1 => 'bf_old']),
    ],
];
$entry = [
    'id_fiche' => 'RemoteEntry',
    'bf_titre' => 'Remote title<img src=x onerror=alert(1)>',
    'bf_mail' => 'remote@example.com',
    'bf_secret' => 'remote secret',
    'bf_html' => '<p>kept <img src="https://example.com/a.png" alt=""></p><svg onload=alert(1)></svg>',
    'bf_wiki' => '**kept bold** ""<svg on""load=alert(1)>"" <""svg onload=alert(1)>',
    'bf_lien' => 'javascript:alert(1)',
    'imagebf_image' => 'x";alert(1);".png',
    'html_data' => ' onmouseover="alert(1)"',
    'owner' => 'Someone',
    'date_creation_fiche' => '2026-12-18 10:00:00',
    'date_maj_fiche' => '2026-12-18 10:00:00',
    'statut_fiche' => '1',
];
$query = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Content-Type: application/json');
if (str_starts_with($query, 'api/forms/1/entries')) {
    echo json_encode(['RemoteEntry' => $entry, 'bad' => ['id_fiche' => 'X" onmouseover="alert(1)'] + $entry]);
} else {
    echo json_encode($form);
}
