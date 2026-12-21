<?php
/*
 * Payment matching, WordPress part: tables (bank transactions, allocations, import log), import of a payment source,
 * allocations and the payment state of registrations. The existing "paid" flag of a registration is set through
 * swpa_reg_set_flag() as before (sends the payment confirmation and fires swpa_order_paid).
 */

defined('ABSPATH') || exit;

const SWPA_PAY_DB_VERSION = '1';
const SWPA_PAY_MAX_UPLOAD = 5 * 1024 * 1024;
const SWPA_PAY_STATUS = [
    'auto'      => 'automatisch zugeordnet',
    'done'      => 'zugeordnet (bestätigt)',
    'review'    => 'zu prüfen',
    'unmatched' => 'nicht zuordenbar',
    'ignored'   => 'ignoriert',
];
const SWPA_PAY_CONFIDENCE = ['high' => 'hoch', 'medium' => 'mittel', 'low' => 'niedrig'];
const SWPA_PAY_KEYWORDS = "TORNEO\nSPADA\nTURNIER\nTOURNAMENT\nANMELDUNG\nREGISTRATION\nSTARTGEBUEHR\nSTARTGELD";

function swpa_pay_table(string $t): string {
    global $wpdb;
    return $wpdb->prefix . 'swpa_bank_' . $t;
}

/* ---------- tables ---------- */

function swpa_pay_install(): void {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    dbDelta('CREATE TABLE ' . swpa_pay_table('tx') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  import_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source varchar(20) NOT NULL DEFAULT 'camt',
  ref_key varchar(64) NOT NULL DEFAULT '',
  hash_key varchar(64) NOT NULL DEFAULT '',
  booking_date date DEFAULT NULL,
  value_date date DEFAULT NULL,
  amount_cents bigint(20) NOT NULL DEFAULT 0,
  name varchar(140) NOT NULL DEFAULT '',
  name2 varchar(140) NOT NULL DEFAULT '',
  iban varchar(34) NOT NULL DEFAULT '',
  purpose text,
  e2e varchar(64) NOT NULL DEFAULT '',
  bank_ref varchar(64) NOT NULL DEFAULT '',
  status varchar(16) NOT NULL DEFAULT 'review',
  confidence varchar(8) NOT NULL DEFAULT '',
  proposal longtext,
  refund_cents bigint(20) NOT NULL DEFAULT 0,
  refund_done datetime DEFAULT NULL,
  anonymized datetime DEFAULT NULL,
  created datetime NOT NULL,
  updated datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY ref_key (ref_key),
  KEY hash_key (hash_key),
  KEY status (status)
) $c;");
    dbDelta('CREATE TABLE ' . swpa_pay_table('alloc') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  tx_id bigint(20) unsigned NOT NULL,
  reg_id bigint(20) unsigned NOT NULL,
  amount_cents bigint(20) NOT NULL,
  kind varchar(10) NOT NULL DEFAULT 'auto',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY tx_id (tx_id),
  KEY reg_id (reg_id)
) $c;");
    dbDelta('CREATE TABLE ' . swpa_pay_table('import') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  file_name varchar(190) NOT NULL DEFAULT '',
  file_created varchar(32) NOT NULL DEFAULT '',
  period_from date DEFAULT NULL,
  period_to date DEFAULT NULL,
  credits int(11) NOT NULL DEFAULT 0,
  new_tx int(11) NOT NULL DEFAULT 0,
  duplicates int(11) NOT NULL DEFAULT 0,
  auto int(11) NOT NULL DEFAULT 0,
  review int(11) NOT NULL DEFAULT 0,
  unmatched int(11) NOT NULL DEFAULT 0,
  skipped int(11) NOT NULL DEFAULT 0,
  debits int(11) NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created datetime NOT NULL,
  PRIMARY KEY  (id)
) $c;");
    update_option('swpa_pay_db', SWPA_PAY_DB_VERSION, true);
}

/** Create/upgrade the tables after an update (the activation hook does not run when a ZIP is uploaded). */
add_action('init', function () {
    if (get_option('swpa_pay_db') !== SWPA_PAY_DB_VERSION) {
        swpa_pay_install();
    }
}, 5);

/* ---------- settings ---------- */

function swpa_pay_settings(): array {
    $s = get_option('swpa_pay_settings', []);
    return array_replace(['manual' => '0', 'window_days' => 30, 'keywords' => SWPA_PAY_KEYWORDS], is_array($s) ? $s : []);
}

function swpa_pay_settings_save(array $in): void {
    $s = swpa_pay_settings();
    $s['manual'] = empty($in['manual']) ? '0' : '1';
    $s['window_days'] = max(1, min(365, (int) ($in['window_days'] ?? 30)));
    $kw = array_filter(array_map(fn($k) => mb_substr(trim(sanitize_text_field($k)), 0, 40), preg_split('/[\r\n,;]+/', wp_unslash((string) ($in['keywords'] ?? '')))));
    $s['keywords'] = implode("\n", array_unique($kw));
    update_option('swpa_pay_settings', apply_filters('swpa_pay_settings_save', $s, $in), false);
}

/**
 * Words that show a payment belongs to an event (then it is kept as "nicht zuordenbar" even without a matching registration):
 * the list from the settings + the event abbreviations. Not the invoice prefix or title words: they also appear in other payments
 * to the club (membership fees), and those must not be stored.
 */
function swpa_pay_keywords(): array {
    $kw = preg_split('/\R/', (string) swpa_pay_settings()['keywords']);
    foreach (swpa_event_list() as $e) {
        $kw[] = (string) ($e['abbr'] ?? '');
    }
    return array_values(array_unique(array_filter(array_map(fn($k) => SWPA_Pay_Matcher::upper(trim($k)), $kw), fn($k) => strlen($k) >= 3)));
}

/* ---------- allocations and payment state ---------- */

/** Sum of bank allocations per registration (all or the given ids). */
function swpa_pay_alloc_sums(?array $ids = null): array {
    global $wpdb;
    $sql = 'SELECT reg_id, SUM(amount_cents) AS s FROM ' . swpa_pay_table('alloc');
    if ($ids !== null) {
        $ids = array_map('intval', $ids) ?: [0];
        $sql .= ' WHERE reg_id IN (' . implode(',', $ids) . ')';
    }
    $out = [];
    foreach ((array) $wpdb->get_results($sql . ' GROUP BY reg_id', ARRAY_A) as $row) {
        $out[(int) $row['reg_id']] = (int) $row['s'];
    }
    return $out;
}

/** Allocations of one registration with the bank transaction. */
function swpa_pay_reg_allocs(int $reg_id): array {
    global $wpdb;
    return (array) $wpdb->get_results($wpdb->prepare('SELECT a.*, t.booking_date, t.name, t.amount_cents AS tx_cents, t.refund_cents, t.refund_done FROM '
        . swpa_pay_table('alloc') . ' a LEFT JOIN ' . swpa_pay_table('tx') . ' t ON t.id = a.tx_id WHERE a.reg_id = %d ORDER BY t.booking_date, a.id', $reg_id), ARRAY_A);
}

/**
 * Payment state of a registration: key (free|open|partial|paid|cancelled), label, alloc (cents from the bank), rest (cents),
 * over (cents overpaid, to refund).
 */
function swpa_pay_state(array $reg, ?int $alloc = null): array {
    $total = (int) round((float) $reg['total'] * 100);
    $alloc = $alloc ?? (swpa_pay_alloc_sums([$reg['id']])[$reg['id']] ?? 0);
    $rest = max(0, $total - $alloc);
    if ($reg['status'] === 'cancelled') {
        $k = 'cancelled';
    } elseif ($total <= 0) {
        $k = 'free';
    } elseif ($reg['paid'] || $alloc >= $total) {
        $k = 'paid';
        $rest = 0;
    } elseif ($alloc > 0) {
        $k = 'partial';
    } else {
        $k = 'open';
    }
    $labels = ['free' => 'nichts zu zahlen', 'open' => 'offen', 'partial' => 'teilweise bezahlt', 'paid' => 'bezahlt', 'cancelled' => 'storniert'];
    $label = $labels[$k];
    if ($k === 'partial') {
        $label .= ' (Rest ' . SWPA_Pay_Matcher::eur($rest) . ')';
    }
    $state = ['key' => $k, 'label' => $label, 'alloc' => $alloc, 'rest' => $k === 'paid' || $k === 'free' || $k === 'cancelled' ? 0 : $rest,
              'over' => max(0, $alloc - $total)];
    return apply_filters('swpa_pay_state', $state, $reg);
}

/**
 * After allocations changed: tick "paid" when the bank money covers the total (mail + hook as before), untick it again
 * only if the matching had set it and the money no longer covers it.
 */
function swpa_pay_sync_reg(int $id): void {
    $reg = swpa_reg_get($id);
    if (!$reg) {
        return;
    }
    $alloc = swpa_pay_alloc_sums([$id])[$id] ?? 0;
    $total = (int) round($reg['total'] * 100);
    $GLOBALS['swpa_pay_syncing'] = true;
    if (!$reg['paid'] && $total > 0 && $alloc >= $total && $reg['status'] !== 'cancelled') {
        update_post_meta($id, '_swpa_paid_src', 'bank');
        swpa_reg_set_flag($id, 'paid', true);   // payment confirmation mail + swpa_order_paid, as when ticked by hand
    } elseif ($reg['paid'] && $alloc < $total && get_post_meta($id, '_swpa_paid_src', true) === 'bank') {
        delete_post_meta($id, '_swpa_paid_src');
        swpa_reg_set_flag($id, 'paid', false);
    }
    unset($GLOBALS['swpa_pay_syncing']);
}

/** "paid" ticked by hand or by bulk action: it is not the matching's any more (undoing allocations keeps it). */
add_action('swpa_order_paid', function ($id) {
    if (empty($GLOBALS['swpa_pay_syncing'])) {
        delete_post_meta($id, '_swpa_paid_src');
    }
});

/* ---------- transactions ---------- */

function swpa_pay_tx(int $id): ?array {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . swpa_pay_table('tx') . ' WHERE id = %d', $id), ARRAY_A);
    if (!$row) {
        return null;
    }
    $row['proposal'] = json_decode((string) $row['proposal'], true) ?: [];
    foreach (['id', 'import_id', 'amount_cents', 'refund_cents'] as $k) {
        $row[$k] = (int) $row[$k];
    }
    return $row;
}

function swpa_pay_tx_allocs(int $tx_id): array {
    global $wpdb;
    return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . swpa_pay_table('alloc') . ' WHERE tx_id = %d ORDER BY id', $tx_id), ARRAY_A);
}

/** Duplicate keys: bank reference (if the bank gives one) and a hash of date, amount, IBAN, purpose and occurrence in the file. */
function swpa_pay_keys(array $tx, int $occurrence): array {
    $salt = wp_salt('auth');
    $ref = $tx['bank_ref'] !== '' ? hash_hmac('sha256', 'R|' . ($tx['account'] ?? '') . '|' . $tx['bank_ref'], $salt) : '';
    $hash = hash_hmac('sha256', 'H|' . implode('|', [$tx['booking_date'], $tx['amount_cents'], $tx['iban'], $tx['purpose'], $occurrence]), $salt);
    return [$ref, $hash];
}

function swpa_pay_is_duplicate(string $ref, string $hash): bool {
    global $wpdb;
    $t = swpa_pay_table('tx');
    return (bool) ($ref !== ''
        ? $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE ref_key = %s OR hash_key = %s LIMIT 1", $ref, $hash))
        : $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE hash_key = %s LIMIT 1", $hash)));
}

/** Registrations as the matcher needs them (all events, also cancelled ones; amounts in cents). */
function swpa_pay_matcher_regs(): array {
    global $wpdb;
    $sums = swpa_pay_alloc_sums();
    $ibans = [];
    foreach ((array) $wpdb->get_results('SELECT a.reg_id, t.iban FROM ' . swpa_pay_table('alloc') . ' a JOIN ' . swpa_pay_table('tx')
        . " t ON t.id = a.tx_id WHERE t.iban <> ''", ARRAY_A) as $row) {
        $ibans[(int) $row['reg_id']][] = $row['iban'];
    }
    $out = [];
    foreach (get_posts(['post_type' => 'swpa_reg', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC']) as $id) {
        $r = swpa_reg_get((int) $id);
        if (!$r) {
            continue;
        }
        $old = [];
        foreach ((array) get_post_meta($id, '_swpa_invoice_history', true) as $h) {
            if (!empty($h['number'])) {
                $old[] = (string) $h['number'];
            }
        }
        $d = $r['data'];
        $out[] = ['id' => (int) $id, 'numbers' => array_filter([(string) ($r['invoice']['number'] ?? '')]), 'old_numbers' => $old,
                  'first' => (string) ($d['first'] ?? ''), 'last' => (string) ($d['last'] ?? ''), 'bill_name' => (string) ($d['bill_name'] ?? ''),
                  'club' => (string) ($d['club'] ?? ''), 'total_cents' => (int) round($r['total'] * 100), 'alloc_cents' => $sums[$id] ?? 0,
                  'paid' => $r['paid'], 'status' => $r['status'], 'payment' => (string) ($d['payment'] ?? 'transfer'), 'created' => $r['created'],
                  'ibans' => array_values(array_unique($ibans[$id] ?? [])), 'label' => swpa_pay_reg_label($r), 'test' => !empty($r['test'])];
    }
    return $out;
}

function swpa_pay_reg_label(array $r): string {
    return trim(($r['invoice']['number'] ?? '') . ' ' . ($r['data']['first'] ?? '') . ' ' . ($r['data']['last'] ?? ''));
}

function swpa_pay_matcher(): SWPA_Pay_Matcher {
    $s = swpa_pay_settings();
    return new SWPA_Pay_Matcher(swpa_pay_matcher_regs(), ['manual' => $s['manual'] === '1', 'window_days' => (int) $s['window_days'],
                                                          'keywords' => swpa_pay_keywords()]);
}

/**
 * Import the credits of a payment source: duplicates are skipped, credits without any relation to a registration are
 * not stored (only counted and listed once), the rest is stored with the proposal; safe matches are booked right away.
 * Returns the import log row + 'skipped_list' (shown once, not stored).
 */
function swpa_pay_import(SWPA_Payment_Source $src): array {
    global $wpdb;
    $now = current_time('mysql');
    $info = $src->info();
    $stats = ['file_name' => mb_substr($src->label(), 0, 190), 'file_created' => mb_substr((string) $info['created'], 0, 32),
              'period_from' => $info['from'] ?: null, 'period_to' => $info['to'] ?: null, 'credits' => 0, 'new_tx' => 0, 'duplicates' => 0,
              'auto' => 0, 'review' => 0, 'unmatched' => 0, 'skipped' => 0, 'debits' => (int) $src->skipped()['debit'],
              'user_id' => get_current_user_id(), 'created' => $now];
    $wpdb->insert(swpa_pay_table('import'), $stats);
    $import = (int) $wpdb->insert_id;
    $m = swpa_pay_matcher();
    $occ = [];
    $skipped = [];
    foreach ($src->transactions() as $tx) {
        $stats['credits']++;
        $base = implode('|', [$tx['booking_date'], $tx['amount_cents'], $tx['iban'], $tx['purpose']]);
        $occ[$base] = ($occ[$base] ?? 0) + 1;
        [$ref, $hash] = swpa_pay_keys($tx, $occ[$base]);
        if (swpa_pay_is_duplicate($ref, $hash)) {
            $stats['duplicates']++;
            continue;
        }
        $res = $m->match($tx);
        if ($res['status'] === 'skip') {
            $stats['skipped']++;
            $skipped[] = ['date' => $tx['booking_date'], 'name' => $tx['name'], 'cents' => $tx['amount_cents'], 'purpose' => mb_substr($tx['purpose'], 0, 80)];
            continue;
        }
        $wpdb->insert(swpa_pay_table('tx'), [
            'import_id' => $import, 'source' => 'camt', 'ref_key' => $ref, 'hash_key' => $hash,
            'booking_date' => $tx['booking_date'] ?: null, 'value_date' => $tx['value_date'] ?: null, 'amount_cents' => $tx['amount_cents'],
            'name' => $tx['name'], 'name2' => $tx['name2'] ?? '', 'iban' => $tx['iban'], 'purpose' => $tx['purpose'], 'e2e' => $tx['e2e'],
            'bank_ref' => $tx['bank_ref'], 'status' => $res['status'] === 'auto' ? 'review' : $res['status'], 'confidence' => $res['confidence'],
            'proposal' => wp_json_encode($res + ['note_tx' => $tx['note'] ?? '']), 'created' => $now,
        ]);
        $id = (int) $wpdb->insert_id;
        $stats['new_tx']++;
        if ($res['status'] === 'auto' && $id && swpa_pay_apply($id, $res['alloc'], $res['refund_cents'], 'auto')) {
            foreach ($res['alloc'] as [$rid, $c]) {
                $m->applied((int) $rid, (int) $c, false);
            }
            $stats['auto']++;
        } else {
            $stats[$res['status'] === 'unmatched' ? 'unmatched' : 'review']++;
        }
    }
    $wpdb->update(swpa_pay_table('import'), array_diff_key($stats, array_flip(['file_name', 'file_created', 'period_from', 'period_to', 'user_id', 'created'])), ['id' => $import]);
    return $stats + ['id' => $import, 'skipped_list' => $skipped, 'skipped_detail' => $src->skipped()];
}

/**
 * Book a transaction: allocations (reg id => cents), refund (overpayment / money for a cancelled registration).
 * kind auto|manual. Updates the paid flags of the registrations.
 */
function swpa_pay_apply(int $tx_id, array $alloc, int $refund, string $kind): bool {
    global $wpdb;
    $tx = swpa_pay_tx($tx_id);
    if (!$tx || swpa_pay_tx_allocs($tx_id)) {
        return false;
    }
    $sum = 0;
    $rows = [];
    foreach ($alloc as [$rid, $cents]) {
        $rid = (int) $rid;
        $cents = (int) $cents;
        if ($cents <= 0 || !swpa_reg_get($rid)) {
            continue;
        }
        $rows[] = [$rid, $cents];
        $sum += $cents;
    }
    if ($sum + max(0, $refund) > $tx['amount_cents'] || (!$rows && $refund <= 0)) {
        return false;
    }
    $now = current_time('mysql');
    foreach ($rows as [$rid, $cents]) {
        $wpdb->insert(swpa_pay_table('alloc'), ['tx_id' => $tx_id, 'reg_id' => $rid, 'amount_cents' => $cents, 'kind' => $kind,
                                                'user_id' => get_current_user_id(), 'created' => $now]);
    }
    $wpdb->update(swpa_pay_table('tx'), ['status' => $kind === 'auto' ? 'auto' : 'done', 'refund_cents' => max(0, $refund),
                                         'refund_done' => null, 'updated' => $now], ['id' => $tx_id]);
    foreach (array_unique(array_column($rows, 0)) as $rid) {
        swpa_pay_sync_reg($rid);
    }
    return true;
}

/** Undo the allocations of a transaction (back to "zu prüfen"). */
function swpa_pay_undo(int $tx_id): bool {
    global $wpdb;
    $tx = swpa_pay_tx($tx_id);
    if (!$tx) {
        return false;
    }
    $regs = array_map('intval', array_column(swpa_pay_tx_allocs($tx_id), 'reg_id'));
    $wpdb->delete(swpa_pay_table('alloc'), ['tx_id' => $tx_id]);
    $wpdb->update(swpa_pay_table('tx'), ['status' => 'review', 'refund_cents' => 0, 'refund_done' => null, 'updated' => current_time('mysql')], ['id' => $tx_id]);
    foreach (array_unique($regs) as $rid) {
        swpa_pay_sync_reg($rid);
    }
    return true;
}

function swpa_pay_set_status(int $tx_id, string $status): bool {
    global $wpdb;
    $tx = swpa_pay_tx($tx_id);
    if (!$tx || !in_array($status, ['ignored', 'review'], true) || swpa_pay_tx_allocs($tx_id)) {
        return false;
    }
    return (bool) $wpdb->update(swpa_pay_table('tx'), ['status' => $status, 'updated' => current_time('mysql')], ['id' => $tx_id]);
}

function swpa_pay_refund_done(int $tx_id, bool $done): bool {
    global $wpdb;
    return (bool) $wpdb->update(swpa_pay_table('tx'), ['refund_done' => $done ? current_time('mysql') : null, 'updated' => current_time('mysql')], ['id' => $tx_id]);
}

/** Refund a whole transaction without allocation (e.g. payment for a cancelled registration). */
function swpa_pay_refund_all(int $tx_id): bool {
    $tx = swpa_pay_tx($tx_id);
    return $tx && !swpa_pay_tx_allocs($tx_id) && swpa_pay_apply($tx_id, [], $tx['amount_cents'], 'manual');
}

/** Registration deleted for good: its allocations go, the transactions come back to "zu prüfen". */
add_action('before_delete_post', function ($post_id) {
    global $wpdb;
    if (get_post_type($post_id) !== 'swpa_reg' || get_option('swpa_pay_db') === false) {
        return;
    }
    $tx = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT tx_id FROM ' . swpa_pay_table('alloc') . ' WHERE reg_id = %d', $post_id));
    $wpdb->delete(swpa_pay_table('alloc'), ['reg_id' => (int) $post_id]);
    foreach ($tx as $t) {
        if (!swpa_pay_tx_allocs((int) $t)) {
            $wpdb->update(swpa_pay_table('tx'), ['status' => 'review', 'refund_cents' => 0, 'updated' => current_time('mysql')], ['id' => (int) $t]);
        }
    }
});

/** Proposal without registrations that were deleted in the meantime (with a note). */
function swpa_pay_live_proposal(array $p): array {
    $keep = array_values(array_filter((array) ($p['alloc'] ?? []), fn($a) => swpa_reg_get((int) $a[0]) !== null));
    if (count($keep) < count((array) ($p['alloc'] ?? []))) {
        $p['notes'][] = 'Eine vorgeschlagene Anmeldung wurde inzwischen gelöscht.';
    }
    $p['alloc'] = $keep;
    $p['related'] = array_values(array_filter((array) ($p['related'] ?? []), fn($id) => swpa_reg_get((int) $id) !== null));
    return $p;
}

/** Short payment state for lists and CSV (without amounts). */
function swpa_pay_state_word(array $st): string {
    $w = ['free' => 'nichts zu zahlen', 'open' => 'offen', 'partial' => 'teilweise bezahlt', 'paid' => 'bezahlt', 'cancelled' => 'storniert',
          'overdue' => 'überfällig'][$st['key']] ?? $st['key'];
    return $st['key'] === 'partial' && !empty($st['overdue']) ? $w . ', überfällig' : $w;
}

/** Counts per tab. */
function swpa_pay_counts(): array {
    global $wpdb;
    $t = swpa_pay_table('tx');
    $out = array_fill_keys(['assigned', 'review', 'unmatched', 'ignored', 'refund'], 0);
    foreach ((array) $wpdb->get_results("SELECT status, COUNT(*) AS n FROM $t GROUP BY status", ARRAY_A) as $row) {
        $k = in_array($row['status'], ['auto', 'done'], true) ? 'assigned' : $row['status'];
        if (isset($out[$k])) {
            $out[$k] += (int) $row['n'];
        }
    }
    $out['refund'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE refund_cents > 0 AND refund_done IS NULL AND status IN ('auto', 'done')");
    return $out;
}
