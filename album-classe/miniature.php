<?php
if (!defined('ABSPATH')) exit;

/* Miniature nitide create dagli originali la prima volta che servono. Stanno dentro _OLD, quindi hanno la stessa protezione delle foto. Gli originali non vengono toccati. */

define('SC_MINI_LATO', 900);

function sc_mini_cartella() { return strpos(trim(SC_ALBUM_CARTELLA, '/'), '/') ? dirname(trim(SC_ALBUM_CARTELLA, '/')) . '/sc-mini' : trim(SC_ALBUM_CARTELLA, '/') . '/.sc-mini'; }

/* Se la foto cambia, cambia anche il nome della miniatura */
function sc_mini_nome($c, $f) {
    $o = sc_album_base() . '/' . $c . '/' . $f;
    return md5($c) . '/' . md5($f . '|' . @filemtime($o) . '|' . @filesize($o)) . '.jpg';
}

function sc_mini_url($c, $f) {
    if (!preg_match('/\.(jpe?g|png)$/i', $f)) return sc_album_url($c, $f);
    $n = sc_mini_cartella() . '/' . sc_mini_nome($c, $f);
    if (is_file(rtrim(ABSPATH, '/') . '/' . $n)) return site_url('/' . $n);
    return add_query_arg(array('action' => 'sc_mini', 'c' => rawurlencode($c), 'f' => rawurlencode($f)), admin_url('admin-ajax.php'));
}

function sc_mini_crea($c, $f) {
    $o = sc_album_base() . '/' . $c . '/' . $f;
    $d = rtrim(ABSPATH, '/') . '/' . sc_mini_cartella() . '/' . sc_mini_nome($c, $f);
    if (is_file($d)) return true;
    if (!wp_mkdir_p(dirname($d))) return false;
    if (!is_file(dirname($d, 2) . '/index.html')) @file_put_contents(dirname($d, 2) . '/index.html', '');
    wp_raise_memory_limit('image');
    $e = wp_get_image_editor($o);
    if (is_wp_error($e)) return false;
    $e->maybe_exif_rotate();
    $m = $e->get_size();
    if (max($m['width'], $m['height']) > SC_MINI_LATO && is_wp_error($e->resize(SC_MINI_LATO, SC_MINI_LATO))) return false;
    $e->set_quality(80);
    /* Prima un nome provvisorio: due richieste insieme non lasciano un file a meta */
    $p = dirname($d) . '/' . wp_generate_password(8, false) . '.jpg';
    $r = $e->save($p, 'image/jpeg');
    if (is_wp_error($r)) return false;
    return @rename($r['path'], $d);
}

function sc_mini_risposta() {
    $c = isset($_GET['c']) && is_string($_GET['c']) ? wp_unslash($_GET['c']) : '';
    $f = isset($_GET['f']) && is_string($_GET['f']) ? wp_unslash($_GET['f']) : '';
    nocache_headers();
    if (sc_chiuso() || !in_array($c, sc_album_elenco(), true) || !in_array($f, sc_album_foto($c), true)) { status_header(403); exit; }
    $ok = sc_mini_crea($c, $f);
    wp_safe_redirect($ok ? site_url('/' . sc_mini_cartella() . '/' . sc_mini_nome($c, $f)) : sc_album_url($c, $f));
    exit;
}
add_action('wp_ajax_sc_mini', 'sc_mini_risposta');
add_action('wp_ajax_nopriv_sc_mini', 'sc_mini_risposta');
