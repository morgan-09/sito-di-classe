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
if ($e === 'rete') echo '<div class="notice inline notice-error"><p>Non trovo gli aggiornamenti su GitHub: riprova tra qualche minuto.</p></div>';
$file = plugin_basename(__DIR__ . '/album-classe.php');
$t = get_site_transient('update_plugins');
$n = isset($t->response[$file]) ? $t->response[$file] : null;
if ($n && version_compare($n->new_version, sc_versione(), '>')) echo '<p>Pronta la versione <strong>' . esc_html($n->new_version) . '</strong>.</p><p><a class="button button-primary" href="' . esc_url(wp_nonce_url(self_admin_url('update.php?action=upgrade-plugin&plugin=' . rawurlencode($file)), 'upgrade-plugin_' . $file)) . '">Aggiorna adesso</a></p>'; ?>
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
