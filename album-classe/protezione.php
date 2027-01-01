<?php
if (!defined('ABSPATH')) exit;

/* Blocca _OLD dal server web: i file si aprono solo a chi ha il cookie dato dopo l'accesso. Le foto non vengono toccate. */

function sc_htaccess() { return rtrim(ABSPATH, '/') . '/' . strtok(trim(SC_ALBUM_CARTELLA, '/'), '/') . '/.htaccess'; }

function sc_scrivi_blocco($chiave) {
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    $righe = $chiave === '' ? array() : array('<IfModule mod_rewrite.c>', 'RewriteEngine On', 'RewriteCond %{HTTP_COOKIE} !sc_chiave=' . $chiave, 'RewriteRule ^ - [F]', '</IfModule>', '<IfModule mod_headers.c>', 'Header set Cache-Control "private, max-age=86400"', '</IfModule>');
    return (bool) insert_with_markers(sc_htaccess(), 'Album di classe', $righe);
}

function sc_prova_foto($cookie) {
    foreach (sc_album_tutti() as $c) if (!sc_riservato($c)) return sc_prova_album($c, $cookie === '' ? '' : 'sc_chiave=' . $cookie);
    return 0;
}

function sc_prova_album($c, $cookie) {
    $f = sc_album_foto($c);
    if ($f) {
        $x = wp_remote_get(add_query_arg('prova', wp_rand(), sc_album_url($c, $f[0])), array('timeout' => 10, 'redirection' => 0, 'limit_response_size' => 2048, 'headers' => $cookie === '' ? array() : array('Cookie' => $cookie)));
        return is_wp_error($x) ? 0 : (int) wp_remote_retrieve_response_code($x);
    }
    return 0;
}

function sc_togli_blocco() { sc_scrivi_blocco(''); delete_option('sc_chiave'); }

/* Il cookie si da ai membri mentre si apre la pagina, prima che il browser chieda le foto */
function sc_cookie_chiave($v, $scade, $nome = 'sc_chiave') {
    if (!headers_sent()) setcookie($nome, $v, array('expires' => $scade, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'));
}
add_action('template_redirect', function () {
    $k = get_option('sc_chiave', '');
    if ($k !== '' && sc_membro() && (!isset($_COOKIE['sc_chiave']) || $_COOKIE['sc_chiave'] !== $k)) sc_cookie_chiave($k, time() + YEAR_IN_SECONDS);
});
add_action('wp_logout', function () {
    sc_cookie_chiave('', time() - 3600);
    if (!headers_sent()) setcookie('sc_accesso', '', array('expires' => time() - 3600, 'path' => COOKIEPATH ? COOKIEPATH : '/'));
});

function sc_protezione_impostazioni() {
    $on = get_option('sc_chiave', '') !== '';
    $msg = array('si' => 'Protezione attiva: ho provato ad aprire una foto senza accesso e il sito l\'ha rifiutata.', 'no' => 'Protezione tolta.', 'privato' => 'Prima attiva "Album visibili solo a chi ha fatto l\'accesso".', 'file' => 'Il sito non riesce a scrivere nella cartella _OLD. Non è cambiato niente.', 'inutile' => 'Il server ignora il blocco: l\'ho tolto e non è cambiato niente. Mandami questa schermata.', 'rotto' => 'Col blocco non si aprivano nemmeno le foto ai compagni: l\'ho tolto e non è cambiato niente. Mandami questa schermata.');
    $e = isset($_GET['blocco']) && is_string($_GET['blocco']) ? $_GET['blocco'] : ''; ?>
<h3 id="sc-blocco">5. Link diretti alle foto</h3>
<?php if (isset($msg[$e])) echo '<div class="notice inline notice-' . ($e === 'si' || $e === 'no' ? 'success' : 'error') . '"><p>' . esc_html($msg[$e]) . '</p></div>'; ?>
<p><?php echo $on ? '<strong>Protetti</strong>: foto e vecchie pagine in _OLD si aprono solo dopo l\'accesso.' : '<strong>Aperti</strong>: chi conosce l\'indirizzo di una foto la vede anche senza accesso.'; ?></p>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sc_blocco"><?php wp_nonce_field('sc_blocco'); ?>
<button class="button <?php echo $on ? '' : 'button-primary'; ?>" name="fai" value="<?php echo $on ? 'togli' : 'metti'; ?>"><?php echo $on ? 'Togli la protezione' : 'Proteggi le foto'; ?></button></form>
<?php }

add_action('admin_post_sc_blocco', function () {
    if (!current_user_can('manage_options')) wp_die('Non consentito');
    check_admin_referer('sc_blocco');
    $fine = function ($e) { wp_safe_redirect(admin_url('options-general.php?page=sito-di-classe&blocco=' . $e . '#sc-blocco')); exit; };
    if (!isset($_POST['fai']) || $_POST['fai'] !== 'metti') { sc_togli_blocco(); $fine('no'); }
    if (!sc_privato()) $fine('privato');
    $k = bin2hex(random_bytes(16));
    if (!sc_scrivi_blocco($k)) $fine('file');
    $con = sc_prova_foto($k);
    $senza = sc_prova_foto('');
    if ($con !== 200 && $con !== 206) { sc_togli_blocco(); $fine('rotto'); }
    if ($senza !== 403) { sc_togli_blocco(); $fine('inutile'); }
    update_option('sc_chiave', $k);
    $fine('si');
});
