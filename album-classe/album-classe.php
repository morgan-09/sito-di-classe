<?php
/**
 * Plugin Name: Album di classe
 * Description: Mostra come album le cartelle di foto gia presenti in _OLD/photos, usando le miniature delle cartelle con _t finale. Non modifica e non cancella le foto.
 * Version: 5.1
 * Update URI: https://github.com/morgan-09/sito-di-classe
 */
if (!defined('ABSPATH')) exit;
require_once __DIR__ . "/extra.php";
require_once __DIR__ . "/telegram.php";
require_once __DIR__ . "/cene.php";
require_once __DIR__ . "/protezione.php";
require_once __DIR__ . "/miniature.php";
require_once __DIR__ . "/riservati.php";
require_once __DIR__ . "/home.php";
require_once __DIR__ . "/aggiorna.php";

/* Cartella delle foto, rispetto alla radice del sito */
if (!defined('SC_ALBUM_CARTELLA')) define('SC_ALBUM_CARTELLA', '_OLD/photos');

function sc_album_base() { return rtrim(ABSPATH, '/') . '/' . trim(SC_ALBUM_CARTELLA, '/'); }

function sc_album_url($cartella, $file) {
    $parti = array_merge(explode('/', trim(SC_ALBUM_CARTELLA, '/')), array($cartella, $file));
    return site_url('/' . implode('/', array_map('rawurlencode', $parti)));
}

function sc_album_foto($cartella) {
    $lista = @scandir(sc_album_base() . '/' . $cartella);
    if (!$lista) return array();
    $foto = array();
    foreach ($lista as $f) if ($f[0] !== '.' && preg_match('/\.(jpe?g|png|gif|webp)$/i', $f)) $foto[] = $f;
    natcasesort($foto);
    return array_values($foto);
}

/* Album = ogni cartella con foto, escluse le _t che hanno la cartella principale */
function sc_album_elenco() {
    $via = array_map('strval', (array) get_option('sc_nascosti', array()));
    $mio = sc_proprietario();
    return array_values(array_filter(sc_album_tutti(), function ($c) use ($via, $mio) { return !in_array(md5($c), $via, true) && ($mio || !sc_riservato($c)); }));
}

function sc_album_tutti() {
    static $album = null;
    if ($album !== null) return $album;
    $album = array();
    $voci = @scandir(sc_album_base());
    if (!$voci) return $album;
    foreach ($voci as $v) {
        if ($v[0] === '.' || !is_dir(sc_album_base() . '/' . $v)) continue;
        if (preg_match('/^(.+)_t$/i', $v, $m) && is_dir(sc_album_base() . '/' . $m[1])) continue;
        if (sc_album_foto($v)) $album[] = $v;
    }
    return $album;
}

function sc_album_anno($c) {
    return preg_match('/\D(\d{2})$/', $c, $m) ? 2000 + (int) $m[1] : (preg_match('/((?:19|20)\d{2})$/', $c, $m) ? (int) $m[1] : 0);
}

/* Titoli e ordine del vecchio sito, dal piu recente */
function sc_album_noto($c) {
    $noti = array(
        'pasquetta0?8' => 'Pasquetta 2008',
        '(primo|1)maggio0?7' => 'Concerto del Primo maggio 2007',
        'piero(pelu)?(06)?' => 'Piero Pelù, 22 settembre 2006',
        'messico' => 'Messico',
        'ligabue(06)?' => 'Ligabue, 6 agosto 2006',
        'grecia' => 'Grecia',
        '(100|cento)giorni' => '100 giorni',
        'veglione(itc)?(05)?' => 'Veglione I.T.C. 2005',
        '(musei)?(vaticani)?' => 'Musei Vaticani',
        'roccaraso' => 'Roccaraso',
        '(isole)?(tremiti)?' => 'Isole Tremiti',
        'colle(dell)?(orso)?' => 'Colle dell\'Orso',
        'campomarino' => 'Campomarino',
        'arena' => 'Arena',
    );
    $n = preg_replace('/^foto|[^a-z0-9]/', '', strtolower($c));
    $i = 0;
    if ($n !== '') foreach ($noti as $re => $t) { if (preg_match('/^' . $re . '$/', $n)) return array($i, $t); $i++; }
    return array(999, '');
}

/* pasquetta08 -> Pasquetta 2008, 100giorni -> 100 giorni */
function sc_album_titolo($c, $titoli = array()) {
    if (isset($titoli[$c])) return $titoli[$c];
    $noto = sc_album_noto($c);
    if ($noto[1] !== '') return $noto[1];
    $anno = sc_album_anno($c);
    $n = $anno ? preg_replace('/\d+$/', '', $c) : $c;
    $n = str_ireplace('primomaggio', 'primo maggio', $n);
    $n = preg_replace('/^(\d+)(\D)/', '$1 $2', str_replace(array('_', '-'), ' ', $n));
    return ucfirst(trim($n)) . ($anno ? ' ' . $anno : '');
}

/* "messico=Viaggio in Messico, piero=Da Piero" */
function sc_album_leggi_titoli($s) {
    $r = array();
    foreach (explode(',', $s) as $x) {
        $p = explode('=', $x, 2);
        if (count($p) === 2) $r[trim($p[0])] = trim($p[1]);
    }
    return $r;
}

/* "Piero Pelù, 22 settembre 2006": giorno e mese restano sulla stessa riga */
function sc_nome_album($t) { return preg_replace('/, (\d{1,2}) /u', ', $1&nbsp;', esc_html($t)); }

function sc_album_avviso() {
    return current_user_can('manage_options')
        ? '<p>Nessun album trovato. Cartella cercata: <code>' . esc_html(sc_album_base()) . '</code></p>'
        : '<p>Album in arrivo.</p>';
}

/* Indirizzo della pagina con le foto: quella indicata, se esiste, altrimenti quella pubblicata che contiene [sc_galleria] */
function sc_url_foto($scelta = '') {
    foreach (array_unique(array_filter(array($scelta, 'foto', 'album'))) as $slug) {
        $p = get_page_by_path($slug);
        if ($p && $p->post_status === 'publish' && has_shortcode($p->post_content, 'sc_galleria')) return get_permalink($p);
    }
    foreach (get_pages() as $p) if (has_shortcode($p->post_content, 'sc_galleria')) return get_permalink($p);
    return home_url('/foto/');
}

/* I vecchi link /album/?foto=... portano alla pagina giusta */
add_action('template_redirect', function () {
    if (!is_404() || !isset($_GET['foto']) || !is_string($_GET['foto'])) return;
    $arg = array('foto' => rawurlencode(wp_unslash($_GET['foto'])));
    if (isset($_GET['n']) && is_string($_GET['n'])) $arg['n'] = rawurlencode(wp_unslash($_GET['n']));
    $u = sc_url_foto();
    if (untrailingslashit((string) wp_parse_url($u, PHP_URL_PATH)) === untrailingslashit((string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH))) return;
    wp_safe_redirect(add_query_arg($arg, $u));
    exit;
}, 0);

/* [sc_album]  opzioni: solo="a,b" escludi="c" titoli="a=Titolo" pagina="foto" mostra="3" (0 = tutti) */
function sc_album_griglia($a) {
    $a = shortcode_atts(array('solo' => '', 'escludi' => '', 'titoli' => '', 'pagina' => '', 'mostra' => 0), $a);
    $album = sc_album_elenco();
    $lista = function ($s) { return array_filter(array_map('trim', explode(',', $s)), 'strlen'); };
    if ($a['solo'] !== '') $album = array_values(array_intersect($lista($a['solo']), $album));
    else usort($album, function ($x, $y) { $nx = sc_album_noto($x); $ny = sc_album_noto($y); if ($nx[0] !== $ny[0]) return $nx[0] - $ny[0]; $d = sc_album_anno($y) - sc_album_anno($x); return $d ? $d : strnatcasecmp($x, $y); });
    $album = array_diff($album, $lista($a['escludi']));
    if (!$album) return sc_album_avviso();
    $titoli = sc_album_leggi_titoli($a['titoli']);
    $base = sc_url_foto($a['pagina']);
    $h = sc_cena_richiamo() . (sc_chiuso() ? sc_riquadro_accesso('Per vedere le foto entra con il tuo Telegram: basta essere nel gruppo della classe.') : '') . '<div class="sc-griglia">';
    $totale = count($album);
    if ((int) $a['mostra'] > 0) $album = array_slice($album, 0, (int) $a['mostra']);
    foreach ($album as $c) {
        $foto = sc_album_foto($c);
        $t = sc_album_titolo($c, $titoli);
        $h .= '<a class="sc-card sc-card-link" href="' . esc_url(add_query_arg('foto', rawurlencode($c), $base)) . '">'
            . (sc_chiuso() ? '<figure class="sc-foto sc-lucchetto" aria-label="Visibile dopo l’accesso"></figure>' : '<figure class="sc-foto"><img loading="lazy" alt="" src="' . esc_url(sc_mini_url($c, $foto[0])) . '"></figure>')
            . '<h3>' . sc_nome_album($t) . '</h3><p class="sc-data">' . count($foto) . ' foto' . (sc_riservato($c) ? '<span class="sc-solo">Solo per te</span>' : '') . '</p></a>';
    }
    return $h . '</div>' . ($totale > count($album) ? '<a class="sc-tasto sc-tutti" href="' . esc_url($base) . '">Guarda tutti i ' . $totale . ' album</a>' : '');
}
/* In home bastano i primi tre: per vederli tutti c'è il link */
add_shortcode('sc_album', function ($a) { return sc_album_griglia((is_array($a) ? $a : array()) + array('mostra' => 3)); });

/* [sc_galleria]  da mettere nella pagina "album": elenco, oppure le foto dell'album scelto */
function sc_album_galleria($a) {
    $a = is_array($a) ? $a : array();
    $titoli = sc_album_leggi_titoli(isset($a['titoli']) ? $a['titoli'] : '');
    $c = isset($_GET['foto']) && is_string($_GET['foto']) ? wp_unslash($_GET['foto']) : '';
    $h = '<div class="sc-home sc-pagina alignfull"><div class="sc-sezione">';
    if (sc_chiuso()) return $h . '<h1>Le foto della classe</h1><p class="sc-motto">Riservate a chi c’era.</p>' . sc_riquadro_accesso('Entra con il tuo Telegram: basta essere nel gruppo della classe.') . '</div></div>';
    if (!in_array($c, sc_album_elenco(), true)) {
        return $h . '<h1>Tutti gli album</h1><p class="sc-motto">Scegli un ricordo.</p>' . sc_album_griglia($a) . '</div></div>';
    }
    $foto = sc_album_foto($c);
    $conti = sc_membro() ? sc_segnali($c) : array();
    $t = sc_album_titolo($c, $titoli);
    $h .= '<p class="sc-link"><a href="' . esc_url(get_permalink()) . '">← Tutti gli album</a></p><h1 class="sc-nome-album">' . sc_nome_album($t) . '</h1><p class="sc-motto sc-conto">' . count($foto) . ' foto' . (sc_riservato($c) ? '<span class="sc-solo">Solo per te</span>' : '') . '</p><div class="sc-miniature">';
    foreach ($foto as $i => $f) {
        $h .= '<a data-f="' . esc_attr($c . '/' . $f) . '" href="' . esc_url(sc_album_url($c, $f)) . '"><img loading="lazy" alt="' . esc_attr($t . ', foto ' . ($i + 1)) . '" src="' . esc_url(sc_mini_url($c, $f)) . '">' . (isset($conti[$c . '/' . $f]) ? $conti[$c . '/' . $f] : '') . '</a>';
    }
    $invito = sc_tg_pronto() && !sc_membro() ? sc_riquadro_accesso('Vuoi commentare? Entra con il tuo Telegram.') : '';
    return $h . '</div>' . $invito . '</div></div>' . sc_album_visore($c, $t);
}
add_shortcode('sc_galleria', 'sc_album_galleria');

function sc_elenco_tag() {
    $r = array();
    foreach (sc_membri() as $id => $nome) if ($id !== get_current_user_id()) $r[] = array($id, $nome);
    return $r;
}

function sc_tasti_reazione() {
    $h = '';
    foreach (sc_reazioni() as $k => $r) $h .= '<button type="button" data-t="' . $k . '" data-e="' . $r[0] . '" title="' . esc_attr($r[1]) . '" aria-label="' . esc_attr($r[1]) . '" aria-pressed="false">' . $r[0] . '<b></b></button>';
    return $h;
}

function sc_album_visore($c, $t) {
    $soc = sc_membro();
    $n = isset($_GET['n']) && is_string($_GET['n']) ? wp_unslash($_GET['n']) : '';
    $h = '<dialog class="sc-visore" aria-label="Foto ingrandita"' . ($soc ? ' data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '" data-n="' . esc_attr(wp_create_nonce('sc_foto')) . '"' . ($n !== '' ? ' data-apri="' . esc_attr($c . '/' . $n) . '"' : '') . ' data-membri="' . esc_attr(wp_json_encode(sc_riservato($c) ? array() : sc_elenco_tag())) . '"' : '') . '>'
        . '<button type="button" class="sc-x" aria-label="Chiudi"><svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4l16 16M20 4L4 20"/></svg></button>'
        . '<div class="sc-palco"><img class="sc-grande" alt=""><span class="sc-aiuto sc-via">Allarga con due dita o tocca due volte</span></div>'
        . '<div class="sc-lato"><div class="sc-testa"><h2' . (mb_strlen($t) > 11 ? ' class="sc-lungo"' : '') . '>' . esc_html($t) . '</h2><div class="sc-giro">'
        . '<button type="button" class="sc-prec" aria-label="Foto precedente"><svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true"><path d="M13 3l-7 7 7 7"/></svg></button><span class="sc-conta"></span>'
        . '<button type="button" class="sc-succ" aria-label="Foto successiva"><svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true"><path d="M7 3l7 7-7 7"/></svg></button></div></div>';
    if ($soc) $h .= '<div class="sc-barra"><div class="sc-reazioni" role="group" aria-label="Reazioni">' . sc_tasti_reazione() . '</div></div><p class="sc-chi"></p>'
        . '<div class="sc-commenti"><div class="sc-lista-commenti"></div><div class="sc-scrivi"><p class="sc-nota" role="status"></p><button type="button" class="sc-a" hidden></button>'
        . '<div class="sc-suggeriti" role="group" aria-label="Chi vuoi taggare?" hidden></div><form><textarea rows="1" maxlength="1000" aria-label="Scrivi un commento" placeholder="Commenta… (@ per taggare)"></textarea><button type="submit">Invia</button></form></div></div>';
    $h .= '</div>';
    return $h . '</dialog><script defer src="' . esc_url(add_query_arg('v', sc_versione(), plugins_url('visore.js', __FILE__))) . '"></script>';
}

/* Barlow Semi Condensed (licenza OFL) sta nel plugin: nessuna richiesta a Google Fonts.
   Due misure dello stesso carattere: SC Testo per leggere, SC Etichette per le scritte in maiuscolo, che a parità di corpo sembrerebbero più grandi */
function sc_caratteri() {
    $h = '';
    foreach (array('SC Testo' => '109%', 'SC Etichette' => '93%') as $nome => $misura) foreach (array(400, 500) as $w) $h .= "@font-face{font-family:'$nome';font-weight:$w;font-display:swap;size-adjust:$misura;src:url(" . esc_url(plugins_url("barlow-$w.woff2", __FILE__)) . ") format('woff2')}";
    return $h . "@font-face{font-family:'SC Album';font-weight:800;font-display:swap;src:url(" . esc_url(plugins_url('barlow-800.woff2', __FILE__)) . ") format('woff2')}";
}

add_action('wp_head', function () { echo '<style id="sc-stile">' . sc_caratteri() . file_get_contents(__DIR__ . '/stile.css') . '</style>'; }, 99);

/* Svuota le aree widget del pie di pagina solo nel sito visibile: nel pannello restano com'erano */
add_filter('sidebars_widgets', function ($aree) {
    if (is_admin() || !is_array($aree)) return $aree;
    foreach ($aree as $id => $w) if (strpos((string) $id, 'ct-footer-sidebar') === 0) $aree[$id] = array();
    return $aree;
});

/* Il nome del sito in alto usa lo stesso carattere dei titoli del tema */
add_action('wp_footer', function () { ?>
<script>
(function(){var t=document.querySelectorAll('#header .site-title, #header .site-title a, #offcanvas .mobile-menu a');if(!t.length)return;
var h=document.createElement('h2');h.style.cssText='position:absolute;visibility:hidden';h.textContent='a';document.body.appendChild(h);
var s=getComputedStyle(h),f=s.fontFamily,w=s.fontWeight;h.remove();
t.forEach(function(e){e.style.setProperty('font-family',f,'important');e.style.setProperty('font-weight',w,'important')});})();
</script>
<?php }, 99);
