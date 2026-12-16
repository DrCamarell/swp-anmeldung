<?php
/* Roles ("Rollen") of a registration: several per person, backend only, no effect on price or ticket type.
   Some follow from the registration itself (items, ticket type, answer to the judge question), others are set by hand (_swpa_roles). */

defined('ABSPATH') || exit;

const SWPA_ROLES = [
    'kari_maybe' => 'KaRi möglich',
    'kari'       => 'KaRi bestätigt',
    'instructor' => 'Instruktor*in',
    'orga'       => 'Orga',
    'helper'     => 'Helfer*in',
    'visitor'    => 'Besucher*in',
    'tournament' => 'Turnier',
    'workshop'   => 'Workshop',
];

/** Roles that only follow from the booked items and cannot be set by hand. */
const SWPA_ROLES_AUTO_ONLY = ['tournament', 'workshop'];

/** Roles that can be set by hand: key => label. */
function swpa_roles_manual(): array {
    return array_diff_key(SWPA_ROLES, array_flip(SWPA_ROLES_AUTO_ONLY));
}

/** Answer to the judge question if it is not a "no", else ''. The question is recognised by its text (Kampfrichten, KaRi, judge). */
function swpa_reg_judge_answer(array $cfg, array $reg): string {
    foreach ($cfg['questions'] ?? [] as $q) {
        if (!preg_match('/kampfricht|\bkaris?\b|\bjudg|\breferee/iu', ($q['de'] ?? '') . ' ' . ($q['en'] ?? ''))) {
            continue;
        }
        $answer = (string) ($reg['data']['answers'][$q['key']] ?? '');
        foreach ($q['options'] ?? [] as $o) {
            if ($answer !== '' && $o['key'] === $answer && !preg_match('/^\s*(nein|no)\b/iu', (string) $o['de'])) {
                return (string) $o['de'];
            }
        }
    }
    return '';
}

/** Roles that follow from the registration (list of keys). */
function swpa_reg_roles_auto(array $cfg, array $reg): array {
    $on = [];
    if (swpa_reg_judge_answer($cfg, $reg) !== '') {
        $on['kari_maybe'] = true;
    }
    // ticket type "helper / judge": a confirmed judge is not a helper as well unless that is set by hand
    if (in_array($reg['type'], ['instructor', 'orga'], true) || ($reg['type'] === 'helper' && !in_array('kari', $reg['roles'], true))) {
        $on[$reg['type']] = true;
    }
    foreach ($reg['data']['items'] ?? [] as $k) {
        $it = swpa_item($cfg, $k);
        if (!$it) {
            continue;
        }
        if (in_array($it['group'], ['tournament', 'workshop'], true)) {
            $on[$it['group']] = true;
        } elseif ($it['group'] === 'other' && preg_match('/besuch|zuschau|spectator|visitor/iu', $it['de'] . ' ' . ($it['en'] ?? ''))) {
            $on['visitor'] = true;
        }
    }
    return array_keys($on);
}

/** All roles, automatic and set by hand, in the order of SWPA_ROLES. A confirmed judge is no longer listed as a possible one. */
function swpa_reg_roles(array $cfg, array $reg): array {
    $all = array_merge(swpa_reg_roles_auto($cfg, $reg), $reg['roles']);
    if (in_array('kari', $all, true)) {
        $all = array_diff($all, ['kari_maybe']);
    }
    return array_values(array_intersect(array_keys(SWPA_ROLES), $all));
}

function swpa_reg_set_roles(int $id, array $roles): void {
    update_post_meta($id, '_swpa_roles', array_values(array_intersect(array_keys(swpa_roles_manual()), $roles)));
}

function swpa_role_labels(array $roles): string {
    return implode(', ', array_map(fn($k) => SWPA_ROLES[$k], $roles));
}

/** Role badges for the ticket list. */
function swpa_role_badges(array $cfg, array $reg, array $roles): string {
    $out = '';
    foreach ($roles as $k) {
        $title = $k === 'kari_maybe' ? swpa_reg_judge_answer($cfg, $reg) : '';
        $out .= '<span class="swpa-role swpa-role-' . esc_attr($k) . '"' . ($title !== '' ? ' title="' . esc_attr('Antwort: ' . $title) . '"' : '') . '>'
            . esc_html(SWPA_ROLES[$k]) . '</span> ';
    }
    return $out;
}
