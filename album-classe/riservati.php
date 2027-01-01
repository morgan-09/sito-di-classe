<?php
if (!defined('ABSPATH')) exit;

/* Album "Solo io": li vede solo l'amministratore, anche quando entra col suo Telegram. Per gli altri e come se non ci fossero. */

function sc_proprietario() { $io = sc_io(); return $io && user_can($io, 'manage_options'); }

function sc_riservato($c) { return in_array(md5($c), array_map('strval', (array) get_option('sc_riservati', array())), true); }

/* Cartelle da chiudere per un album: foto, vecchie miniature, miniature nuove */
function sc_riservato_cartelle($c) {
    $r = array(sc_album_base() . '/' . $c);
    foreach (array('_t', '_T') as $s) if (is_dir($r[0] . $s)) $r[] = $r[0] . $s;
    $m = rtrim(ABSPATH, '/') . '/' . sc_mini_cartella() . '/' . md5($c);
    if (wp_mkdir_p($m)) $r[] = $m;
    return array_unique($r);
}

/* Le regole di una cartella sostituiscono quelle di _OLD: qui il cookie dei compagni non basta */
function sc_riservato_blocco($c, $chiave) {
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    $ok = true;
    foreach (sc_riservato_cartelle($c) as $d) {
        $f = $d . '/.htaccess';
        if ($chiave !== '') $ok = insert_with_markers($f, 'Album riservato', array('<IfModule mod_rewrite.c>', 'RewriteEngine On', 'RewriteCond %{HTTP_COOKIE} !sc_riservato=' . $chiave, 'RewriteRule ^ - [F]', '</IfModule>')) && $ok;
        elseif (is_file($f)) {
            $t = (string) file_get_contents($f);
            $n = preg_replace('/# BEGIN Album riservato.*?# END Album riservato\s*/s', '', $t);
            if (trim($n) === '') @unlink($f); elseif ($n !== $t) @file_put_contents($f, $n);
        }
    }
    return $ok;
}

/* Scrive i blocchi e prova davvero ad aprire una foto: "ok", "file" o "server" se i link diretti non si possono chiudere */
function sc_riservati_applica() {
    $chiave = (string) get_option('sc_chiave_io', '');
    if ($chiave === '') { $chiave = bin2hex(random_bytes(16)); update_option('sc_chiave_io', $chiave); }
    $miei = array_values(array_filter(sc_album_tutti(), 'sc_riservato'));
    $ok = true;
    foreach (sc_album_tutti() as $c) $ok = sc_riservato_blocco($c, in_array($c, $miei, true) ? $chiave : '') && $ok;
    if (!$miei) return 'ok';
    $esito = 'ok';
    if (!$ok) $esito = 'file';
    else foreach ($miei as $c) {
        $con = sc_prova_album($c, 'sc_riservato=' . $chiave);
        $altri = sc_prova_album($c, 'sc_chiave=' . get_option('sc_chiave', ''));
        if (($con !== 200 && $con !== 206) || $altri !== 403) { $esito = 'server'; break; }
    }
    /* Se il blocco non funziona lo toglie: l'album resta comunque fuori dagli elenchi degli altri */
    if ($esito !== 'ok') foreach ($miei as $c) sc_riservato_blocco($c, '');
    return $esito;
}

add_action('template_redirect', function () {
    $k = (string) get_option('sc_chiave_io', '');
    if ($k === '' || !get_option('sc_riservati') || (isset($_COOKIE['sc_riservato']) && $_COOKIE['sc_riservato'] === $k)) return;
    if (is_user_logged_in() && sc_proprietario()) sc_cookie_chiave($k, time() + YEAR_IN_SECONDS, 'sc_riservato');
});
add_action('wp_logout', function () { sc_cookie_chiave('', time() - 3600, 'sc_riservato'); });

function sc_album_impostazioni() {
    $e = isset($_GET['album']) && is_string($_GET['album']) ? $_GET['album'] : '';
    $nascosti = array_map('strval', (array) get_option('sc_nascosti', array())); ?>
<hr><h2 id="sc-album">Album</h2>
<?php if ($e === 'ok') echo '<div class="notice inline notice-success"><p>Album aggiornati.</p></div>';
if ($e === 'file' || $e === 'server') echo '<div class="notice inline notice-warning"><p>Album aggiornati: quelli su "Solo io" non compaiono agli altri. Il server però non permette di chiudere i link diretti alle loro foto: chi ne ha già uno può ancora aprirlo. Mandami questa schermata.</p></div>'; ?>
<p>Scegli chi vede ogni album. Con "Solo io" lo vedi tu, sia da qui sia entrando col tuo Telegram: agli altri non compare. Le foto restano nelle cartelle.</p>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sc_album_visibili"><?php wp_nonce_field('sc_album_visibili');
    foreach (sc_album_tutti() as $c) {
        $ora = in_array(md5($c), $nascosti, true) ? 'no' : (sc_riservato($c) ? 'io' : 'tutti');
        echo '<p><label style="display:flex;gap:12px;align-items:center;justify-content:space-between;max-width:560px"><span>' . esc_html(sc_album_titolo($c)) . ' <span style="color:#646970">(' . esc_html($c) . ', ' . count(sc_album_foto($c)) . ' foto)</span></span><select name="chi[' . md5($c) . ']" style="flex:none">';
        foreach (array('tutti' => 'Tutti', 'io' => 'Solo io', 'no' => 'Nessuno') as $k => $t) echo '<option value="' . $k . '"' . selected($ora, $k, false) . '>' . $t . '</option>';
        echo '</select></label></p>';
    }
    submit_button('Salva gli album', 'primary', 'salva_album', false); ?></form>
<?php }

add_action('admin_post_sc_album_visibili', function () {
    if (!current_user_can('manage_options')) wp_die('Non consentito');
    check_admin_referer('sc_album_visibili');
    $chi = isset($_POST['chi']) && is_array($_POST['chi']) ? $_POST['chi'] : array();
    $no = array(); $io = array();
    foreach (sc_album_tutti() as $c) {
        $k = md5($c);
        /* Un album arrivato mentre la pagina era aperta resta com'era */
        $v = isset($chi[$k]) && is_string($chi[$k]) ? $chi[$k] : (in_array($k, array_map('strval', (array) get_option('sc_nascosti', array())), true) ? 'no' : (sc_riservato($c) ? 'io' : 'tutti'));
        if ($v === 'no') $no[] = $k;
        if ($v === 'io') $io[] = $k;
    }
    update_option('sc_nascosti', $no);
    update_option('sc_riservati', $io);
    wp_safe_redirect(admin_url('options-general.php?page=sito-di-classe&album=' . sc_riservati_applica() . '#sc-album'));
    exit;
});
