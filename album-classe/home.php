<?php
if (!defined('ABSPATH')) exit;

/* Home: aggiunge da sola le scorciatoie in alto e le sezioni Video e Cene, senza toccare la pagina salvata in WordPress */

function sc_pagina_url($slug) {
    $p = get_page_by_path($slug);
    return $p && $p->post_status === 'publish' ? get_permalink($p) : '';
}

function sc_home_video() {
    $u = sc_pagina_url('video');
    $v = sc_video_elenco();
    if ($u === '' || !$v) return '';
    $h = '<div class="sc-sezione sc-home-video"><h2>I video</h2><p class="sc-motto">Premi play e torna indietro.</p><div class="sc-tris">';
    foreach (array_slice($v, 0, 3) as $i => $x)
        $h .= '<a href="' . esc_url(add_query_arg('video', $x['id'], $u)) . '"><span class="sc-quadro"><img loading="lazy" alt="" src="' . esc_url('https://i.ytimg.com/vi/' . $x['id'] . '/hqdefault.jpg') . '"><span class="sc-play" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24"><path fill="currentColor" d="M8 5v14l11-7z"/></svg></span></span><span class="sc-nome">' . esc_html($x['titolo']) . '</span></a>';
    $n = count($v);
    return $h . '</div><a class="sc-tasto sc-tutti" href="' . esc_url($u) . '">' . ($n > 3 ? 'Guarda tutti i ' . $n . ' video' : 'Guarda i video') . '</a></div>';
}

function sc_home_cene() {
    $u = sc_pagina_url('cene');
    if ($u === '') return '';
    $t = 'Ci ritroviamo ancora. Date e posti li vede chi è nel gruppo della classe.';
    $b = 'Vai alle cene';
    if (sc_membro()) {
        list($p) = sc_cene_divise();
        if ($p) {
            $t = 'Prossima: ' . sc_dec_emoji($p[0]->titolo) . ', ' . ($p[0]->quando !== '' ? sc_quando_testo($p[0]->quando) : 'si vota la data') . '.';
            $b = $p[0]->quando !== '' ? 'Di’ se ci sei' : 'Vota la data';
        } else { $t = 'Nessuna in programma. Qualcuno deve pur cominciare!'; $b = 'Proponi una cena'; }
    }
    return '<div class="sc-fascia"><div><h2>Le cene</h2><p>' . esc_html($t) . '</p><a class="sc-tasto sc-tutti" href="' . esc_url($u) . '">' . $b . '</a></div></div>';
}

add_filter('render_block', function ($html, $blocco) {
    static $alto = false, $sezioni = false;
    if (($alto && $sezioni) || is_admin() || !is_front_page() || empty($blocco['blockName'])) return $html;
    if (!$alto && $blocco['blockName'] === 'core/buttons' && strpos($html, '#album') !== false) {
        $alto = true;
        $l = '';
        foreach (array('video' => 'Video', 'cene' => 'Cene') as $slug => $t) { $u = sc_pagina_url($slug); if ($u !== '') $l .= '<a href="' . esc_url($u) . '">' . $t . '</a>'; }
        return $html . ($l !== '' ? '<div class="sc-scorciatoie">' . $l . '</div>' : '');
    }
    $classe = isset($blocco['attrs']['className']) ? ' ' . $blocco['attrs']['className'] . ' ' : '';
    if (!$sezioni && $blocco['blockName'] === 'core/group' && (strpos($classe, ' sc-frase ') !== false || strpos($classe, ' sc-chiusura ') !== false)) {
        $sezioni = true;
        return sc_home_video() . sc_home_cene() . $html;
    }
    return $html;
}, 10, 2);
