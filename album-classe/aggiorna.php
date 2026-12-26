<?php
if (!defined('ABSPATH')) exit;

/* Aggiornamenti dal repository GitHub, con il normale meccanismo dei plugin di WordPress */
define('SC_REPO', 'https://raw.githubusercontent.com/morgan-09/sito-di-classe/main/');

function sc_versione() { $d = get_file_data(__DIR__ . '/album-classe.php', array('v' => 'Version')); return $d['v']; }

function sc_ultima_versione() {
    $x = wp_remote_get(SC_REPO . 'versione.json?t=' . time(), array('timeout' => 8));
    if (is_wp_error($x) || wp_remote_retrieve_response_code($x) !== 200) return null;
    $d = json_decode(wp_remote_retrieve_body($x), true);
    return isset($d['versione']) && is_string($d['versione']) && preg_match('/^\d+(\.\d+){1,3}$/', $d['versione']) ? $d : null;
}

add_filter('update_plugins_github.com', function ($r, $dati, $file) {
    if ($file !== plugin_basename(__DIR__ . '/album-classe.php')) return $r;
    $u = sc_ultima_versione();
    return $u ? array('slug' => 'album-classe', 'version' => $u['versione'], 'url' => 'https://github.com/morgan-09/sito-di-classe', 'package' => SC_REPO . 'album-classe.zip?v=' . $u['versione']) : $r;
}, 10, 3);

function sc_aggiorna_impostazioni() {
    $e = isset($_GET['agg']) && is_string($_GET['agg']) ? $_GET['agg'] : ''; ?>
<h2 id="sc-agg">Aggiornamenti</h2>
<?php if ($e === 'ultima') echo '<div class="notice inline notice-success"><p>Hai già l\'ultima versione.</p></div>';
if ($e === 'fatto') echo '<div class="notice inline notice-success"><p>Aggiornato alla versione ' . esc_html(sc_versione()) . '.</p></div>';
if ($e === 'errore') echo '<div class="notice inline notice-error"><p>Aggiornamento non riuscito: è rimasta la versione di prima. Riprova, oppure usa la pagina Plugin.</p></div>';
if ($e === 'rete') echo '<div class="notice inline notice-error"><p>Non trovo gli aggiornamenti su GitHub: riprova tra qualche minuto.</p></div>';
$file = plugin_basename(__DIR__ . '/album-classe.php');
$t = get_site_transient('update_plugins');
$n = isset($t->response[$file]) ? $t->response[$file] : null;
if ($n && version_compare($n->new_version, sc_versione(), '>')) echo '<p>Pronta la versione <strong>' . esc_html($n->new_version) . '</strong>.</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="var b=this.querySelector(\'button\');setTimeout(function(){b.disabled=true;b.textContent=\'Aggiorno, aspetta…\'},0)"><input type="hidden" name="action" value="sc_fai_agg">' . wp_nonce_field('sc_fai_agg', '_wpnonce', true, false) . '<p><button class="button button-primary">Aggiorna adesso</button></p></form>'; ?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sc_cerca_agg"><?php wp_nonce_field('sc_cerca_agg'); ?>
<p>Versione installata: <?php echo esc_html(sc_versione()); ?></p><button class="button">Cerca aggiornamenti</button></form><hr>
<?php }

add_action('admin_post_sc_cerca_agg', function () {
    if (!current_user_can('update_plugins')) wp_die('Non consentito');
    check_admin_referer('sc_cerca_agg');
    $u = sc_ultima_versione();
    if ($u) { delete_site_transient('update_plugins'); wp_update_plugins(); }
    $e = !$u ? 'rete' : (version_compare($u['versione'], sc_versione(), '>') ? 'nuova' : 'ultima');
    wp_safe_redirect(admin_url('options-general.php?page=sito-di-classe&agg=' . $e . '#sc-agg'));
    exit;
});

/* Aggiorna senza mai spegnere il plugin: la pagina standard di WordPress lo disattiva e, se la si chiude presto, resta spento */
add_action('admin_post_sc_fai_agg', function () {
    if (!current_user_can('update_plugins')) wp_die('Non consentito');
    check_admin_referer('sc_fai_agg');
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) @set_time_limit(180);
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    $file = plugin_basename(__DIR__ . '/album-classe.php');
    wp_update_plugins();
    $up = new Plugin_Upgrader(new Automatic_Upgrader_Skin());
    $r = $up->bulk_upgrade(array($file));
    $ok = is_array($r) && !empty($r[$file]) && !is_wp_error($r[$file]);
    if (!is_plugin_active($file)) activate_plugin($file, '', false, true);
    wp_safe_redirect(admin_url('options-general.php?page=sito-di-classe&agg=' . ($ok ? 'fatto' : 'errore') . '#sc-agg'));
    exit;
});
