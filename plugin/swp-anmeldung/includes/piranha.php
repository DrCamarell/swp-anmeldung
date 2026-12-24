<?php
/* Backend: export of participants and judges as .xlsx for the tournament software Piranha.
   Piranha participant import: one row per entry, columns Anzeigename, Verein, Nation (ISO 3166 alpha-2), HEMA-Ratings-ID (digits),
   Kategorie (= weapon) and Wettbewerb (= competition); rows of the same person are merged there by name + club.
   Piranha judge import: Name, DDHF (ja/nein), Stufe (Bronze/Silber/Gold, required with DDHF), andere Lizenz, Verein, E-Mail.
   Weapon/competition names, nation codes and judge licences are asked on the export page and stored per event. */

defined('ABSPATH') || exit;

add_action('admin_menu', function () {
    add_submenu_page('swpa', 'Piranha-Export', 'Piranha-Export', SWPA_CAP, 'swpa-piranha', 'swpa_piranha_page');
}, 20);

const SWPA_PIRANHA_LEVELS = ['' => 'keine DDHF-Lizenz', 'Bronze' => 'DDHF Bronze', 'Silber' => 'DDHF Silber', 'Gold' => 'DDHF Gold'];

/** Common nationality entries (lower case, DE/EN, also 3-letter codes) => ISO 3166 alpha-2. */
const SWPA_PIRANHA_NATIONS = [
    'DE' => ['deutsch', 'deutschland', 'german', 'germany', 'ger', 'deu', 'brd'],
    'AT' => ['österreich', 'österreichisch', 'oesterreich', 'austria', 'austrian', 'aut'],
    'CH' => ['schweiz', 'schweizerisch', 'switzerland', 'swiss', 'sui', 'che'],
    'PL' => ['polen', 'polnisch', 'poland', 'polish', 'pol'],
    'CZ' => ['tschechien', 'tschechisch', 'czechia', 'czech', 'czech republic', 'cze'],
    'SK' => ['slowakei', 'slowakisch', 'slovakia', 'slovak', 'svk'],
    'HU' => ['ungarn', 'ungarisch', 'hungary', 'hungarian', 'hun'],
    'FR' => ['frankreich', 'französisch', 'france', 'french', 'fra'],
    'IT' => ['italien', 'italienisch', 'italy', 'italian', 'ita'],
    'ES' => ['spanien', 'spanisch', 'spain', 'spanish', 'esp'],
    'PT' => ['portugal', 'portugiesisch', 'portuguese', 'por'],
    'NL' => ['niederlande', 'niederländisch', 'holland', 'netherlands', 'dutch', 'ned', 'nld'],
    'BE' => ['belgien', 'belgisch', 'belgium', 'belgian', 'bel'],
    'LU' => ['luxemburg', 'luxemburgisch', 'luxembourg', 'lux'],
    'DK' => ['dänemark', 'dänisch', 'denmark', 'danish', 'den', 'dnk'],
    'SE' => ['schweden', 'schwedisch', 'sweden', 'swedish', 'swe'],
    'NO' => ['norwegen', 'norwegisch', 'norway', 'norwegian', 'nor'],
    'FI' => ['finnland', 'finnisch', 'finland', 'finnish', 'fin'],
    'GB' => ['großbritannien', 'britisch', 'united kingdom', 'uk', 'great britain', 'british', 'england', 'english', 'schottland', 'scotland', 'scottish', 'wales', 'gbr'],
    'IE' => ['irland', 'irisch', 'ireland', 'irish', 'irl'],
    'UA' => ['ukraine', 'ukrainisch', 'ukrainian', 'ukr'],
    'LT' => ['litauen', 'litauisch', 'lithuania', 'lithuanian', 'ltu'],
    'LV' => ['lettland', 'lettisch', 'latvia', 'latvian', 'lat', 'lva'],
    'EE' => ['estland', 'estnisch', 'estonia', 'estonian', 'est'],
    'SI' => ['slowenien', 'slowenisch', 'slovenia', 'slovenian', 'slo', 'svn'],
    'HR' => ['kroatien', 'kroatisch', 'croatia', 'croatian', 'cro', 'hrv'],
    'RO' => ['rumänien', 'rumänisch', 'romania', 'romanian', 'rou'],
    'GR' => ['griechenland', 'griechisch', 'greece', 'greek', 'gre', 'grc'],
    'US' => ['usa', 'vereinigte staaten', 'united states', 'american', 'amerikanisch'],
    'CA' => ['kanada', 'kanadisch', 'canada', 'canadian', 'can'],
];

/* ---------- pure helpers ---------- */

/** Proposal for weapon and competition from an item label: "Rapier Damen+" => [Rapier, Damen+], "Spada – Begleitwaffen (…)" => [Spada, Begleitwaffen]. */
function swpa_piranha_split_label(string $label): array {
    $l = trim(preg_replace('/\s*\([^)]*\)\s*/u', ' ', $label));
    $parts = preg_split('/\s+[–—-]\s+/u', $l, 2);
    if (count($parts) === 2) {
        return [trim($parts[0]), trim($parts[1])];
    }
    $words = preg_split('/\s+/u', $l);
    if (count($words) < 2) {
        return [$l, ''];
    }
    $comp = array_pop($words);
    return [implode(' ', $words), $comp];
}

/** ISO code proposal for a nationality entry ('' = unknown). */
function swpa_piranha_guess_nation(string $value): string {
    $v = mb_strtolower(trim($value));
    if ($v === '') {
        return '';
    }
    foreach (SWPA_PIRANHA_NATIONS as $code => $names) {
        if ($v === strtolower($code) || in_array($v, $names, true)) {
            return $code;
        }
    }
    return '';
}

/** HEMA Ratings ID as digits only (also from a profile link), '' if there is none. */
function swpa_piranha_hr_id(string $value): string {
    $v = trim($value);
    // plain number, "#1234", "ID 1234" or a profile link (…/fighters/details/1234/)
    if (preg_match('/^(?:#|id:?)?\s*(\d{1,12})$/i', $v, $m) || (stripos($v, 'hemaratings') !== false && preg_match('/(\d{1,12})\D*$/', $v, $m))) {
        return $m[1];
    }
    return '';
}

/** Stored export settings of an event: items (key => on, weapon, comp), nations (entry => code), paid_only, email. */
function swpa_piranha_settings(array $cfg): array {
    $s = get_option('swpa_piranha_' . $cfg['id'], []);
    return is_array($s) ? $s + ['items' => [], 'nations' => [], 'paid_only' => false, 'with_cancelled' => false, 'judges' => 'kari', 'email' => false]
                        : ['items' => [], 'nations' => [], 'paid_only' => false, 'with_cancelled' => false, 'judges' => 'kari', 'email' => false];
}

/** Item settings with proposals for items not yet stored. */
function swpa_piranha_item_settings(array $cfg, array $s): array {
    $out = [];
    foreach ($cfg['items'] as $it) {
        if ($it['group'] !== 'tournament') {
            continue;
        }
        [$w, $c] = swpa_piranha_split_label($it['de']);
        $st = $s['items'][$it['key']] ?? null;
        $out[$it['key']] = is_array($st) ? $st + ['on' => true, 'weapon' => $w, 'comp' => $c] : ['on' => true, 'weapon' => $w, 'comp' => $c];
    }
    return $out;
}

/** Registrations considered for the export (not cancelled unless wanted, only paid if wanted), sorted by name. */
function swpa_piranha_regs(array $cfg, array $s): array {
    $out = [];
    foreach (swpa_reg_ids($cfg['id']) as $id) {
        $r = swpa_reg_get($id);
        if (!$r || ($r['status'] === 'cancelled' && empty($s['with_cancelled'])) || (!empty($s['paid_only']) && !$r['paid'])) {
            continue;
        }
        $out[] = $r;
    }
    usort($out, fn($a, $b) => strcasecmp(($a['data']['last'] ?? '') . ' ' . ($a['data']['first'] ?? ''), ($b['data']['last'] ?? '') . ' ' . ($b['data']['first'] ?? '')));
    return $out;
}

function swpa_piranha_name(array $r): string {
    return mb_substr(trim(preg_replace('/\s+/u', ' ', ($r['data']['first'] ?? '') . ' ' . ($r['data']['last'] ?? ''))), 0, 100);
}

/** Distinct nationality entries of the registrations: lower-case entry => [shown entry, count]. */
function swpa_piranha_nationalities(array $regs): array {
    $out = [];
    foreach ($regs as $r) {
        $n = trim((string) ($r['data']['nationality'] ?? ''));
        if ($n === '') {
            continue;
        }
        $k = mb_strtolower($n);
        $out[$k] = [$out[$k][0] ?? $n, ($out[$k][1] ?? 0) + 1];
    }
    ksort($out);
    return $out;
}

function swpa_piranha_nation(array $s, string $value): string {
    $k = mb_strtolower(trim($value));
    if ($k === '') {
        return '';
    }
    return array_key_exists($k, $s['nations']) ? (string) $s['nations'][$k] : swpa_piranha_guess_nation($value);
}

/** Rows of the participant sheet (without header): one per registration and tournament. */
function swpa_piranha_fighter_rows(array $cfg, array $s): array {
    $items = swpa_piranha_item_settings($cfg, $s);
    $rows = [];
    foreach (swpa_piranha_regs($cfg, $s) as $r) {
        $d = $r['data'];
        foreach ($cfg['items'] as $it) {    // order of the event's items
            $st = $items[$it['key']] ?? null;
            if (!$st || empty($st['on']) || !in_array($it['key'], $d['items'] ?? [], true)) {
                continue;
            }
            $rows[] = [swpa_piranha_name($r), mb_substr(trim((string) ($d['club'] ?? '')), 0, 100), swpa_piranha_nation($s, (string) ($d['nationality'] ?? '')),
                       swpa_piranha_hr_id((string) ($d['hr_id'] ?? '')), (string) $st['weapon'], (string) $st['comp']];
        }
    }
    return $rows;
}

/** Judges for the export: 'kari' = confirmed only, 'all' = confirmed and possible. */
function swpa_piranha_judges(array $cfg, array $s): array {
    $want = ($s['judges'] ?? 'kari') === 'all' ? ['kari', 'kari_maybe'] : ['kari'];
    return array_values(array_filter(swpa_piranha_regs($cfg, array_merge($s, ['paid_only' => false, 'with_cancelled' => false])), fn($r) => array_intersect($want, swpa_reg_roles($cfg, $r))));
}

/** Stored licence of a judge: level ('' / Bronze / Silber / Gold), other licence, include. */
function swpa_piranha_judge_lic(int $id): array {
    $l = get_post_meta($id, '_swpa_piranha_lic', true);
    return (is_array($l) ? $l : []) + ['level' => '', 'other' => '', 'on' => true];
}

function swpa_piranha_judge_rows(array $cfg, array $s): array {
    $rows = [];
    foreach (swpa_piranha_judges($cfg, $s) as $r) {
        $l = swpa_piranha_judge_lic($r['id']);
        if (empty($l['on'])) {
            continue;
        }
        $level = isset(SWPA_PIRANHA_LEVELS[$l['level']]) ? $l['level'] : '';
        $rows[] = [swpa_piranha_name($r), $level !== '' ? 'ja' : 'nein', $level, (string) $l['other'],
                   mb_substr(trim((string) ($r['data']['club'] ?? '')), 0, 100), !empty($s['email']) ? swpa_reg_participant_email($r) : ''];   // gifts: never the giver's address
    }
    return $rows;
}

/* ---------- xlsx writer (one sheet, text cells only, no library needed) ---------- */

function swpa_xlsx(string $sheet, array $rows): string {
    $x = fn($v) => htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $col = function (int $i): string {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    };
    $data = '';
    foreach (array_values($rows) as $r => $row) {
        $data .= '<row r="' . ($r + 1) . '">';
        foreach (array_values($row) as $c => $v) {
            if ((string) $v !== '') {   // inline strings: never evaluated as formulas
                $data .= '<c r="' . $col($c) . ($r + 1) . '" t="inlineStr"' . ($r === 0 ? ' s="1"' : '') . '><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
            }
        }
        $data .= '</row>';
    }
    $widths = '';
    $n = max(array_map('count', $rows ?: [[]]));
    for ($c = 0; $c < $n; $c++) {
        $w = 10;
        foreach ($rows as $row) {
            $w = max($w, min(60, mb_strlen((string) ($row[$c] ?? '')) + 2));
        }
        $widths .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
    }
    $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook ' . $ns . ' xmlns:r="' . $rel . '"><sheets><sheet name="'
            . $x(mb_substr($sheet, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet ' . $ns . '>'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '</styleSheet>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet ' . $ns . '>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . ($widths !== '' ? '<cols>' . $widths . '</cols>' : '') . '<sheetData>' . $data . '</sheetData></worksheet>',
    ];
    return swpa_zip($files);
}

/** Minimal ZIP archive (deflate), so no ZipArchive extension is needed. */
function swpa_zip(array $files): string {
    $out = '';
    $dir = '';
    [$time, $date] = [0, (2026 - 1980) << 9 | 1 << 5 | 1];
    foreach ($files as $name => $content) {
        $crc = crc32($content);
        $comp = gzdeflate($content, 6);
        $head = pack('vvvvvVVVv', 20, 0x0800, 8, $time, $date, $crc, strlen($comp), strlen($content), strlen($name));
        $dir .= "PK\x01\x02" . pack('v', 20) . $head . pack('vvvvVV', 0, 0, 0, 0, 0, strlen($out)) . $name;
        $out .= "PK\x03\x04" . $head . pack('v', 0) . $name . $comp;
    }
    return $out . $dir . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($dir), strlen($out), 0);
}

/* ---------- page ---------- */

function swpa_piranha_page(): void {
    swpa_admin_check();
    $cfg = swpa_admin_event();
    echo '<div class="wrap swpa-admin swpa-piranha"><h1>Piranha-Export</h1>';
    if (!$cfg) {
        echo '<p>Noch kein Event angelegt.</p></div>';
        return;
    }
    swpa_admin_notice();
    swpa_admin_event_select($cfg, 'swpa-piranha');
    $s = swpa_piranha_settings($cfg);
    $items = swpa_piranha_item_settings($cfg, $s);
    $regs = swpa_piranha_regs($cfg, $s);
    $count = [];
    foreach ($regs as $r) {
        foreach ($r['data']['items'] ?? [] as $k) {
            $count[$k] = ($count[$k] ?? 0) + 1;
        }
    }
    $post = esc_url(admin_url('admin-post.php'));

    // participants
    echo '<h2>Teilnehmende</h2><p>Excel-Datei (.xlsx) für den Teilnehmenden-Import in Piranha: eine Zeile je Person und Turnier '
        . '(Spalten Anzeigename, Verein, Nation, HEMA-Ratings-ID, Kategorie, Wettbewerb). Piranha fasst die Zeilen einer Person zusammen. '
        . 'Bitte die Namen so eintragen, wie die Waffengattungen und Wettbewerbe in Piranha angelegt sind. Die Angaben werden für das Event gespeichert.</p>';
    echo '<form method="post" action="' . $post . '" class="swpa-piranha-fighters">' . wp_nonce_field('swpa_piranha', '_wpnonce', true, false)
        . '<input type="hidden" name="action" value="swpa_piranha"><input type="hidden" name="what" value="fighters"><input type="hidden" name="event" value="' . (int) $cfg['id'] . '">';
    if (!$items) {
        echo '<p><em>Das Event hat keine Turniere.</em></p>';
    } else {
        echo '<table class="widefat striped swpa-piranha-items" style="max-width:1100px"><thead><tr><th>Export</th><th>Turnier in der Anmeldung</th><th>Anmeldungen</th>'
            . '<th>Kategorie (Waffengattung) in Piranha</th><th>Wettbewerb in Piranha</th></tr></thead><tbody>';
        foreach ($cfg['items'] as $it) {
            if (!isset($items[$it['key']])) {
                continue;
            }
            $st = $items[$it['key']];
            $k = esc_attr($it['key']);
            echo '<tr data-key="' . $k . '"><td><input type="checkbox" name="items[' . $k . '][on]" value="1"' . checked(!empty($st['on']), true, false) . '></td>'
                . '<td>' . esc_html(swpa_admin_item_label($cfg, $it)) . '</td><td>' . (int) ($count[$it['key']] ?? 0) . '</td>'
                . '<td><input type="text" name="items[' . $k . '][weapon]" value="' . esc_attr($st['weapon']) . '" maxlength="100"></td>'
                . '<td><input type="text" name="items[' . $k . '][comp]" value="' . esc_attr($st['comp']) . '" maxlength="100"></td></tr>';
        }
        echo '</tbody></table>';
    }
    $nats = swpa_piranha_nationalities(array_filter($regs, fn($r) => array_intersect(array_keys($items), $r['data']['items'] ?? [])));
    echo '<h3>Nation</h3><p>Piranha erwartet einen Ländercode mit zwei Buchstaben (ISO 3166, z.&nbsp;B. DE, AT, PL). '
        . 'Hier die Angaben aus dem Formular zuordnen; leer = ohne Nation exportieren.</p>';
    if (!$nats) {
        echo '<p><em>Keine Nationalitäten angegeben.</em></p>';
    } else {
        echo '<table class="widefat striped swpa-piranha-nations" style="max-width:600px"><thead><tr><th>Angabe im Formular</th><th>Anzahl</th><th>Code</th></tr></thead><tbody>';
        foreach ($nats as $k => [$label, $n]) {
            $code = array_key_exists($k, $s['nations']) ? (string) $s['nations'][$k] : swpa_piranha_guess_nation($label);
            echo '<tr><td>' . esc_html($label) . '</td><td>' . (int) $n . '</td><td><input type="text" name="nations[' . esc_attr($k) . ']" value="' . esc_attr($code)
                . '" maxlength="2" size="3" pattern="[A-Za-z]{2}" style="text-transform:uppercase"' . ($code === '' ? ' class="swpa-missing"' : '') . '></td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<p><label><input type="checkbox" name="paid_only" value="1"' . checked(!empty($s['paid_only']), true, false) . '> nur bezahlte Anmeldungen</label> &nbsp; '
        . '<label><input type="checkbox" name="with_cancelled" value="1"' . checked(!empty($s['with_cancelled']), true, false) . '> auch stornierte</label></p>';
    echo '<p><button class="button button-primary" name="do" value="download">Teilnehmende als Excel herunterladen</button> '
        . '<button class="button" name="do" value="save">Nur speichern</button></p></form>';

    // judges
    $judges = swpa_piranha_judges($cfg, $s);
    echo '<hr><h2>Kampfrichter*innen</h2><p>Excel-Datei (.xlsx) für den Kampfrichter-Import in Piranha (Spalten Name, DDHF (ja/nein), Stufe, andere Lizenz, Verein, E-Mail). '
        . 'Wer dabei ist, steuert die Rolle „KaRi bestätigt“ bzw. „KaRi möglich“ in der Übersicht. Die Lizenz kommt nicht aus dem Formular: bitte hier eintragen.</p>';
    echo '<form method="post" action="' . $post . '" class="swpa-piranha-judges">' . wp_nonce_field('swpa_piranha', '_wpnonce', true, false)
        . '<input type="hidden" name="action" value="swpa_piranha"><input type="hidden" name="what" value="judges"><input type="hidden" name="event" value="' . (int) $cfg['id'] . '">';
    echo '<p><label>Wer: <select name="judges" onchange="this.form.querySelector(\'[name=do]\').value=\'save\';this.form.submit()">'
        . '<option value="kari"' . selected($s['judges'], 'kari', false) . '>nur „KaRi bestätigt“</option>'
        . '<option value="all"' . selected($s['judges'], 'all', false) . '>„KaRi bestätigt“ und „KaRi möglich“</option></select></label> &nbsp; '
        . '<label><input type="checkbox" name="email" value="1"' . checked(!empty($s['email']), true, false) . '> E-Mail-Adresse mit exportieren</label></p>';
    if (!$judges) {
        echo '<p><em>Keine Kampfrichter*innen mit dieser Rolle. Rolle „KaRi bestätigt“ in der Übersicht setzen (auch als Sammelaktion).</em></p>';
    } else {
        echo '<table class="widefat striped swpa-piranha-judgelist" style="max-width:1100px"><thead><tr><th>Export</th><th>Name</th><th>Verein</th><th>Rolle</th>'
            . '<th>Antwort im Formular</th><th>DDHF-Lizenz</th><th>andere Lizenz</th></tr></thead><tbody>';
        foreach ($judges as $r) {
            $l = swpa_piranha_judge_lic($r['id']);
            $id = (int) $r['id'];
            echo '<tr data-id="' . $id . '"><td><input type="hidden" name="lic[' . $id . '][seen]" value="1"><input type="checkbox" name="lic[' . $id . '][on]" value="1"' . checked(!empty($l['on']), true, false) . '></td>'
                . '<td><a href="' . esc_url(swpa_admin_url('swpa-edit', ['id' => $id])) . '">' . esc_html(swpa_piranha_name($r)) . '</a></td>'
                . '<td>' . esc_html($r['data']['club'] ?? '') . '</td><td>' . esc_html(swpa_role_labels(array_intersect(swpa_reg_roles($cfg, $r), ['kari', 'kari_maybe']))) . '</td>'
                . '<td>' . esc_html(swpa_reg_judge_answer($cfg, $r)) . '</td><td><select name="lic[' . $id . '][level]">';
            foreach (SWPA_PIRANHA_LEVELS as $k => $lab) {
                echo '<option value="' . esc_attr($k) . '"' . selected($l['level'], $k, false) . '>' . esc_html($lab) . '</option>';
            }
            echo '</select></td><td><input type="text" name="lic[' . $id . '][other]" value="' . esc_attr($l['other']) . '" maxlength="100" placeholder="z. B. ÖFHF Stufe B"></td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<input type="hidden" name="do" value="download"><p><button class="button button-primary" onclick="this.form.querySelector(\'input[name=do]\').value=\'download\'">Kampfrichter*innen als Excel herunterladen</button> '
        . '<button class="button" onclick="this.form.querySelector(\'input[name=do]\').value=\'save\'">Nur speichern</button></p></form>';
    echo '<p class="description">Die Dateien enthalten personenbezogene Daten: nur für die Turniersoftware verwenden und danach löschen.</p></div>';
}

add_action('admin_post_swpa_piranha', function () {
    swpa_admin_check();
    check_admin_referer('swpa_piranha');
    $cfg = swpa_event_cfg((int) ($_POST['event'] ?? 0));
    if (!$cfg) {
        wp_die('Event nicht gefunden.');
    }
    $s = swpa_piranha_settings($cfg);
    $txt = fn($v) => mb_substr(sanitize_text_field(wp_unslash((string) $v)), 0, 100);
    $what = ($_POST['what'] ?? '') === 'judges' ? 'judges' : 'fighters';
    if ($what === 'fighters') {
        $raw = (array) ($_POST['items'] ?? []);
        foreach ($cfg['items'] as $it) {
            if ($it['group'] === 'tournament') {
                $v = (array) ($raw[$it['key']] ?? []);
                $s['items'][$it['key']] = ['on' => !empty($v['on']), 'weapon' => $txt($v['weapon'] ?? ''), 'comp' => $txt($v['comp'] ?? '')];
            }
        }
        foreach ((array) ($_POST['nations'] ?? []) as $k => $v) {
            $code = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $v));
            $s['nations'][mb_strtolower(sanitize_text_field(wp_unslash((string) $k)))] = strlen($code) === 2 ? $code : '';
        }
        $s['paid_only'] = !empty($_POST['paid_only']);
        $s['with_cancelled'] = !empty($_POST['with_cancelled']);
    } else {
        $s['judges'] = ($_POST['judges'] ?? '') === 'all' ? 'all' : 'kari';
        $s['email'] = !empty($_POST['email']);
        foreach ((array) ($_POST['lic'] ?? []) as $id => $v) {
            $id = (int) $id;
            $r = swpa_reg_get($id);
            if (!$r || (int) $r['event'] !== (int) $cfg['id'] || empty($v['seen'])) {
                continue;
            }
            $level = (string) ($v['level'] ?? '');
            update_post_meta($id, '_swpa_piranha_lic', ['level' => isset(SWPA_PIRANHA_LEVELS[$level]) ? $level : '', 'other' => $txt($v['other'] ?? ''), 'on' => !empty($v['on'])]);
        }
    }
    update_option('swpa_piranha_' . $cfg['id'], $s, false);
    if (($_POST['do'] ?? '') !== 'download') {
        wp_safe_redirect(swpa_admin_url('swpa-piranha', ['event' => $cfg['id'], 'swpa_msg' => 'Gespeichert.']));
        exit;
    }
    if ($what === 'fighters') {
        $rows = array_merge([['Anzeigename', 'Verein', 'Nation', 'HEMA-Ratings-ID', 'Kategorie', 'Wettbewerb']], swpa_piranha_fighter_rows($cfg, $s));
        [$sheet, $file] = ['Teilnehmende', 'piranha-teilnehmende'];
    } else {
        $rows = array_merge([['Name', 'DDHF (ja/nein)', 'Stufe', 'andere Lizenz', 'Verein', 'E-Mail']], swpa_piranha_judge_rows($cfg, $s));
        [$sheet, $file] = ['Kampfrichter', 'piranha-kampfrichter'];
    }
    $xlsx = swpa_xlsx($sheet, $rows);
    nocache_headers();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '-' . sanitize_file_name($cfg['slug'] ?: (string) $cfg['id']) . '-' . wp_date('Ymd-Hi') . '.xlsx"');
    header('Content-Length: ' . strlen($xlsx));
    echo $xlsx; // phpcs:ignore WordPress.Security.EscapeOutput -- binary xlsx
    exit;
});
