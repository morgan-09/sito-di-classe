<?php
if (!defined('ABSPATH')) exit;

/* ---------- Collegamento con Telegram ---------- */

function sc_tg($metodo, $dati = array(), $attesa = 6) {
    $token = get_option('sc_tg_token', '');
    if ($token === '') return null;
    $x = wp_remote_post('https://api.telegram.org/bot' . $token . '/' . $metodo, array('timeout' => $attesa, 'headers' => array('Content-Type' => 'application/json'), 'body' => wp_json_encode((object) $dati)));
    if (is_wp_error($x)) return null;
    $d = json_decode(wp_remote_retrieve_body($x), true);
    if (isset($d['parameters']['migrate_to_chat_id'], $dati['chat_id']) && (string) $dati['chat_id'] === get_option('sc_tg_gruppo')) {
        sc_tg_nuovo_gruppo((string) $dati['chat_id'], (string) $d['parameters']['migrate_to_chat_id']);
        $dati['chat_id'] = get_option('sc_tg_gruppo');
        return sc_tg($metodo, $dati, $attesa);
    }
    return is_array($d) ? $d : null;
}

/* Attivando i topic Telegram cambia il numero del gruppo */
function sc_tg_nuovo_gruppo($vecchio, $nuovo) {
    $g = (array) get_option('sc_tg_gruppi', array());
    $g[$nuovo] = isset($g[$vecchio]) ? $g[$vecchio] : 'Gruppo';
    unset($g[$vecchio]);
    update_option('sc_tg_gruppi', $g, false);
    if (get_option('sc_tg_gruppo') === $vecchio) update_option('sc_tg_gruppo', $nuovo);
}

/* Emoji salvate come codice: vanno bene anche nei database che non le supportano */
function sc_cod_emoji($t) { return wp_encode_emoji((string) $t); }
function sc_dec_emoji($t) { return preg_replace_callback('/&#x([0-9a-f]{4,6});/i', function ($m) { return mb_chr(hexdec($m[1]), 'UTF-8'); }, (string) $t); }

function sc_tg_manda($chat, $testo) {
    return sc_tg('sendMessage', array('chat_id' => $chat, 'text' => $testo, 'link_preview_options' => array('is_disabled' => true)));
}

/* Topic del gruppo dove finisce ogni commento, 0 se non attivo */
function sc_topic() {
    $t = get_option('sc_topic', array());
    return sc_tg_pronto() && is_array($t) && !empty($t['id']) && $t['gruppo'] === get_option('sc_tg_gruppo') ? (int) $t['id'] : 0;
}

function sc_tg_pronto() { return get_option('sc_tg_token', '') !== '' && get_option('sc_tg_bot', '') !== '' && get_option('sc_tg_gruppo', '') !== ''; }

/* Legge i messaggi arrivati al bot: codici di accesso e gruppi in cui e stato aggiunto */
function sc_tg_leggi() {
    if (get_option('sc_tg_webhook', '') !== '' && !sc_webhook_fermo()) return true;
    if (get_transient('sc_tg_occupato')) return true;
    set_transient('sc_tg_occupato', 1, 15);
    $r = sc_tg('getUpdates', array('offset' => (int) get_option('sc_tg_offset', 0), 'timeout' => 0, 'allowed_updates' => array('message', 'my_chat_member', 'callback_query')));
    if ($r && !empty($r['ok'])) foreach ($r['result'] as $u) {
        update_option('sc_tg_offset', (int) $u['update_id'] + 1, false);
        sc_tg_elabora($u);
    }
    delete_transient('sc_tg_occupato');
    return $r && !empty($r['ok']);
}

/* Un messaggio arrivato al bot, letto dal sito o consegnato da Telegram */
function sc_tg_elabora($u) {
        if (isset($u['callback_query']) && is_array($u['callback_query'])) { sc_cena_tocco($u['callback_query']); return; }
        $m = isset($u['message']) ? $u['message'] : (isset($u['my_chat_member']) ? $u['my_chat_member'] : null);
        if (!is_array($m) || empty($m['chat']['id']) || empty($m['chat']['type'])) return;
        $c = $m['chat'];
        if ($c['type'] === 'group' || $c['type'] === 'supergroup') {
            $g = (array) get_option('sc_tg_gruppi', array());
            $g[(string) $c['id']] = sc_cod_emoji(sanitize_text_field($c['title']));
            if (isset($m['migrate_to_chat_id'])) {
                sc_tg_nuovo_gruppo((string) $c['id'], (string) $m['migrate_to_chat_id']);
                return;
            }
            update_option('sc_tg_gruppi', $g, false);
            /* Si propone un topic scrivendoci /commenti: poi lo conferma l'amministratore dal sito */
            if (!empty($m['is_topic_message']) && isset($m['message_thread_id'], $m['text']) && preg_match('~^/commenti(@\w+)?\s*$~', $m['text']))
                update_option('sc_topic_visto', array('gruppo' => (string) $c['id'], 'id' => (int) $m['message_thread_id']), false);
            if ((string) $c['id'] === get_option('sc_tg_gruppo') && isset($m['text']) && sc_chiede_guida($m['text'])) sc_guida_gruppo($m);
        } elseif ($c['type'] === 'private' && isset($m['text']) && preg_match('~^/start ([a-f0-9]{32})$~', $m['text'], $x) && get_transient('sc_cod_' . $x[1]) === 'attesa') {
            $f = $m['from'];
            set_transient('sc_cod_' . $x[1], array('id' => (string) $f['id'], 'nome' => sc_cod_emoji(trim($f['first_name'] . ' ' . (isset($f['last_name']) ? $f['last_name'] : '')))), 1800);
        } elseif ($c['type'] === 'private' && isset($m['text']) && !empty($m['from']['id']) && get_option('sc_tg_webhook', '') !== '') sc_guida_privata($m['from']);
}

/* ---------- Il bot risponde: Telegram consegna i messaggi al sito (webhook) ---------- */

add_action('rest_api_init', function () {
    register_rest_route('sito-di-classe/v1', '/telegram', array('methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => function ($q) {
        $k = get_option('sc_tg_webhook', '');
        if ($k === '' || !hash_equals($k, (string) $q->get_header('x_telegram_bot_api_secret_token'))) return new WP_REST_Response(null, 403);
        $u = $q->get_json_params();
        $n = is_array($u) && isset($u['update_id']) ? (int) $u['update_id'] : 0;
        /* Telegram ripete la consegna se la risposta si perde */
        if ($n && !get_transient('sc_upd_' . $n)) {
            set_transient('sc_upd_' . $n, 1, HOUR_IN_SECONDS);
            update_option('sc_tg_offset', max($n + 1, (int) get_option('sc_tg_offset', 0)), false);
            sc_tg_elabora($u);
        }
        return new WP_REST_Response(array('ok' => true), 200);
    }));
});

function sc_webhook_accendi() {
    $k = bin2hex(random_bytes(24));
    update_option('sc_tg_webhook', $k, false);
    $r = sc_tg('setWebhook', array('url' => set_url_scheme(rest_url('sito-di-classe/v1/telegram'), 'https'), 'secret_token' => $k, 'max_connections' => 5, 'allowed_updates' => array('message', 'my_chat_member', 'callback_query')));
    if (!$r || empty($r['ok'])) { delete_option('sc_tg_webhook'); return false; }
    update_option('sc_tg_webhook_v', '2', false);
    sc_tg('setMyCommands', array('commands' => array(array('command' => 'accesso', 'description' => 'Come entrare nel sito della classe'))));
    return true;
}
/* Dopo un aggiornamento che aggiunge i pulsanti, ripete il collegamento una volta */
add_action('admin_init', function () {
    if (!wp_doing_ajax() && current_user_can('manage_options') && get_option('sc_tg_webhook', '') !== '' && get_option('sc_tg_webhook_v') !== '2') {
        update_option('sc_tg_webhook_v', '2', false);
        sc_webhook_accendi();
    }
});
function sc_webhook_spegni() { delete_option('sc_tg_webhook'); sc_tg('deleteWebhook'); }

/* Se Telegram non riesce a consegnare, si torna alla lettura di prima: gli accessi non devono fermarsi */
function sc_webhook_fermo() {
    if (get_transient('sc_webhook_ok')) return false;
    $r = sc_tg('getWebhookInfo');
    if (!$r || empty($r['ok'])) return false;
    $i = $r['result'];
    if (empty($i['url']) || (!empty($i['pending_update_count']) && !empty($i['last_error_date']) && $i['last_error_date'] > time() - 600)) {
        sc_webhook_spegni();
        update_option('sc_webhook_errore', isset($i['last_error_message']) ? sanitize_text_field($i['last_error_message']) : 'collegamento assente', false);
        return true;
    }
    set_transient('sc_webhook_ok', 1, 8);
    return false;
}

/* /accesso, /guida, /aiuto, oppure il bot nominato in un messaggio */
function sc_chiede_guida($t) {
    $b = preg_quote(get_option('sc_tg_bot', ''), '~');
    return $b !== '' && (preg_match('~^/(accesso|guida|aiuto|help)(@' . $b . ')?(\\s|$)~i', $t) || ($t[0] !== '/' && preg_match('~@' . $b . '\\b~i', $t)));
}

function sc_guida_gruppo($m) {
    if (get_transient('sc_guida_freno')) return;
    set_transient('sc_guida_freno', 1, 5);
    $d = array('chat_id' => (string) $m['chat']['id'],
        'text' => "🔑 Come entrare nel sito\n\n1️⃣ Tocca il pulsante qui sotto\n2️⃣ Tocca \"Avvia\"\n3️⃣ Tocca \"Entra nel sito\"\n\nFatto! Niente password.",
        'reply_parameters' => array('message_id' => (int) $m['message_id'], 'allow_sending_without_reply' => true),
        'reply_markup' => array('inline_keyboard' => array(array(array('text' => '🔑 Fammi entrare', 'url' => 'https://t.me/' . get_option('sc_tg_bot') . '?start=entra')))));
    if (!empty($m['is_topic_message']) && isset($m['message_thread_id'])) $d['message_thread_id'] = (int) $m['message_thread_id'];
    sc_tg('sendMessage', $d);
}

function sc_guida_privata($f) {
    $id = (string) $f['id'];
    if (get_transient('sc_guida_' . $id)) return;
    set_transient('sc_guida_' . $id, 1, 3);
    if (!sc_tg_nel_gruppo($id)) { sc_tg_manda($id, 'Non ti trovo nel gruppo della classe: chiedi a chi lo gestisce di aggiungerti, poi riscrivimi.'); return; }
    $nome = trim((isset($f['first_name']) ? $f['first_name'] : '') . ' ' . (isset($f['last_name']) ? $f['last_name'] : ''));
    sc_tg('sendMessage', array('chat_id' => $id, 'text' => "Ciao! Tocca qui sotto e sei dentro 👇\n\nIl pulsante è solo tuo: non inoltrarlo.", 'link_preview_options' => array('is_disabled' => true),
        'reply_markup' => array('inline_keyboard' => array(array(array('text' => 'Entra nel sito', 'url' => sc_link_personale(sc_url_foto(), $id, $nome)))))));
}

function sc_tg_nel_gruppo($id) {
    $r = sc_tg('getChatMember', array('chat_id' => get_option('sc_tg_gruppo'), 'user_id' => (int) $id));
    if (!$r || empty($r['ok'])) return false;
    $s = $r['result']['status'];
    return in_array($s, array('creator', 'administrator', 'member'), true) || ($s === 'restricted' && !empty($r['result']['is_member']));
}

/* ---------- Chi puo vedere e commentare ---------- */

function sc_membro() {
    $u = wp_get_current_user();
    return $u->exists() && (current_user_can('manage_options') || strpos($u->user_login, 'tg_') === 0);
}
function sc_privato() { return sc_tg_pronto() && get_option('sc_privato', '1') === '1'; }
function sc_chiuso() { return sc_privato() && !sc_membro(); }

add_filter('auth_cookie_expiration', function ($s, $id) { $u = get_userdata($id); return $u && strpos($u->user_login, 'tg_') === 0 ? YEAR_IN_SECONDS : $s; }, 10, 2);
add_filter('show_admin_bar', function ($m) { $u = wp_get_current_user(); return strpos((string) $u->user_login, 'tg_') === 0 ? false : $m; });
add_action('admin_init', function () {
    $u = wp_get_current_user();
    if (!wp_doing_ajax() && strpos((string) $u->user_login, 'tg_') === 0) { wp_safe_redirect(home_url('/')); exit; }
});

/* ---------- Accesso: il codice nasce nel browser e viene confermato dal bot ---------- */

function sc_codice_login() {
    if (!sc_tg_pronto()) wp_send_json_error();
    $cod = bin2hex(random_bytes(16));
    set_transient('sc_cod_' . $cod, 'attesa', 1800);
    setcookie('sc_accesso', $cod, array('expires' => time() + 1800, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'));
    wp_send_json_success('https://t.me/' . get_option('sc_tg_bot') . '?start=' . $cod);
}
add_action('wp_ajax_nopriv_sc_codice', 'sc_codice_login');
add_action('wp_ajax_sc_codice', 'sc_codice_login');

/* Fa entrare il compagno con questo numero Telegram, creando l'utente la prima volta. Mai un amministratore. */
function sc_entra($tg, $nome) {
    $id = sc_utente($tg, $nome);
    if ($id) wp_set_auth_cookie($id, true, is_ssl());
    return $id;
}

/* Utente del sito per un numero Telegram, creato se manca */
function sc_utente($tg, $nome) {
    $login = 'tg_' . $tg;
    $u = get_user_by('login', $login);
    if ($u && user_can($u, 'manage_options')) return 0;
    $nome = sc_cod_emoji(mb_substr(sanitize_text_field(sc_dec_emoji($nome)), 0, 40));
    if ($u) { $id = $u->ID; if ($nome !== '' && $nome !== $u->display_name) wp_update_user(array('ID' => $id, 'display_name' => $nome)); }
    else $id = wp_insert_user(array('user_login' => $login, 'user_pass' => wp_generate_password(40), 'user_nicename' => 'compagno-' . wp_generate_password(8, false), 'nickname' => $nome, 'display_name' => $nome, 'role' => 'subscriber'));
    return is_wp_error($id) ? 0 : (int) $id;
}

/* Link personale nei messaggi privati: vale 3 giorni e, dopo il primo uso, altri 10 minuti */
function sc_link_personale($url, $chat, $nome = '') {
    if ($nome === '' && !get_user_by('login', 'tg_' . $chat)) return $url;
    $t = bin2hex(random_bytes(16));
    set_transient('sc_ent_' . md5($t), array('id' => (string) $chat, 'nome' => sc_cod_emoji($nome), 'usato' => 0), 3 * DAY_IN_SECONDS);
    return add_query_arg('sc_ent', $t, $url);
}
add_action('template_redirect', function () {
    if (!isset($_GET['sc_ent'])) return;
    $t = is_string($_GET['sc_ent']) ? $_GET['sc_ent'] : '';
    nocache_headers();
    if (!sc_membro() && preg_match('/^[a-f0-9]{32}$/', $t)) {
        $k = 'sc_ent_' . md5($t);
        $d = get_transient($k);
        if (is_array($d) && sc_tg_nel_gruppo($d['id'])) {
            if (!$d['usato']) set_transient($k, array('usato' => 1) + $d, 10 * MINUTE_IN_SECONDS);
            $id = sc_entra($d['id'], isset($d['nome']) ? $d['nome'] : '');
            if ($id) update_user_meta($id, 'sc_tg_chat', $d['id']);
        }
    }
    wp_safe_redirect(remove_query_arg('sc_ent'));
    exit;
}, 1);

/* Le pagine cambiano da persona a persona: niente copie salvate */
add_action('template_redirect', function () {
    if (is_admin() || !sc_tg_pronto()) return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
}, 2);

/* Se la pagina mostra "Accedi" ma l'accesso c'e gia, era una copia vecchia: la ricarica */
function sc_sono_dentro() {
    nocache_headers();
    if (sc_membro()) wp_send_json_success(true);
    $cod = isset($_COOKIE['sc_accesso']) && is_string($_COOKIE['sc_accesso']) ? $_COOKIE['sc_accesso'] : '';
    $aperto = preg_match('/^[a-f0-9]{32}$/', $cod) && get_transient('sc_cod_' . $cod) !== false;
    wp_send_json_success($aperto ? 'https://t.me/' . get_option('sc_tg_bot') . '?start=' . $cod : false);
}
add_action('wp_ajax_sc_sono', 'sc_sono_dentro');
add_action('wp_ajax_nopriv_sc_sono', 'sc_sono_dentro');

function sc_verifica_login() {
    $cod = isset($_COOKIE['sc_accesso']) && is_string($_COOKIE['sc_accesso']) ? $_COOKIE['sc_accesso'] : '';
    if (!preg_match('/^[a-f0-9]{32}$/', $cod)) wp_send_json_error('scaduto');
    $s = get_transient('sc_cod_' . $cod);
    if ($s === 'attesa') { sc_tg_leggi(); wp_cache_delete('sc_cod_' . $cod, 'transient'); $s = get_transient('sc_cod_' . $cod); }
    if ($s === false) wp_send_json_error('scaduto');
    if (!is_array($s)) wp_send_json_success('attesa');
    /* Resta valido 10 minuti per lo stesso browser: se la pagina si chiude ora, la conferma non si perde */
    $gia = !empty($s['fatto']);
    set_transient('sc_cod_' . $cod, array('fatto' => 1) + $s, 600);
    if (!sc_tg_nel_gruppo($s['id'])) {
        delete_transient('sc_cod_' . $cod);
        sc_tg_manda($s['id'], 'Non ti trovo nel gruppo della classe: chiedi a chi lo gestisce di aggiungerti, poi riprova dal sito.');
        wp_send_json_error('fuori');
    }
    if (current_user_can('manage_options')) $id = get_current_user_id();
    else {
        $id = sc_entra($s['id'], $s['nome']);
        if (!$id) wp_send_json_error('errore');
    }
    update_user_meta($id, 'sc_tg_chat', $s['id']);
    if (!$gia) sc_tg_manda($s['id'], 'Accesso riuscito: torna al sito. Ti avviserò qui quando qualcuno risponde ai tuoi commenti o scrive sotto le stesse foto.');
    wp_send_json_success('ok');
}
add_action('wp_ajax_nopriv_sc_verifica', 'sc_verifica_login');
add_action('wp_ajax_sc_verifica', 'sc_verifica_login');

function sc_riquadro_accesso($testo) {
    return '<div class="sc-accesso" data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '"><p>' . esc_html($testo) . '</p><button type="button" class="sc-entra">Accedi con Telegram</button><p class="sc-esito" role="status"></p></div>' . sc_script_accesso();
}

function sc_script_accesso() {
    static $gia = false;
    if ($gia) return '';
    $gia = true;
    return <<<'HTML'
<script>
(function(){
var m={scaduto:'Tempo scaduto: riprova.',fuori:'Non risulti nel gruppo Telegram della classe.',errore:'Qualcosa non ha funzionato: riprova.'};
function api(x,a){var f=new FormData();f.append('action',a);return fetch(x.dataset.ajax,{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json()})}
function aspetta(x,url){var b=x.querySelector('.sc-entra'),st=x.querySelector('.sc-esito'),inizio=Date.now(),occupato=false,timer;
function fine(t){clearInterval(timer);document.removeEventListener('visibilitychange',prova);st.textContent=t;b.disabled=false;b.hidden=false}
b.hidden=true;st.textContent='';
var a=document.createElement('a');a.href=url;a.target='_blank';a.rel='noopener';a.className='sc-tasto';a.textContent='Apri Telegram';
var s=document.createElement('span');s.textContent='Tocca Avvia nella chat del bot, poi torna qui: entri da solo.';s.style.cssText='display:block;margin-top:14px';st.append(a,s);
function prova(){if(occupato||document.hidden)return;if(Date.now()-inizio>1740000){fine(m.scaduto);return}occupato=true;
api(x,'sc_verifica').then(function(r){if(!r.success)fine(m[r.data]||m.errore);else if(r.data==='ok'){clearInterval(timer);st.textContent='Accesso riuscito…';location.reload()}}).catch(function(){}).then(function(){occupato=false})}
timer=setInterval(prova,2500);document.addEventListener('visibilitychange',prova);prova()}
document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('.sc-entra');if(!b)return;var x=b.closest('.sc-accesso');b.disabled=true;
api(x,'sc_codice').then(function(r){if(!r.success)throw 0;aspetta(x,r.data)}).catch(function(){x.querySelector('.sc-esito').textContent=m.errore;b.disabled=false})});
/* Alla riapertura: se l'accesso c'e gia ricarica, se era rimasto a meta lo riprende */
var x=document.querySelector('.sc-home .sc-accesso');
if(x)api(x,'sc_sono').then(function(r){var u=new URL(location.href);if(r.data===true){if(!u.searchParams.has('agg')){u.searchParams.set('agg',Date.now());location.replace(u)}}else if(typeof r.data==='string'&&!x.querySelector('.sc-entra').disabled)aspetta(x,r.data)}).catch(function(){});
})();
</script>
HTML;
}

/* ---------- Commenti e "mi piace" ---------- */

function sc_tab($t) { global $wpdb; return $wpdb->prefix . 'sc_' . $t; }

add_action('init', function () {
    if (get_option('sc_db') === '2') return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    dbDelta('CREATE TABLE ' . sc_tab('commenti') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  foto varchar(190) NOT NULL,
  utente bigint(20) unsigned NOT NULL,
  risposta_a bigint(20) unsigned NOT NULL DEFAULT 0,
  testo text NOT NULL,
  creato datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY foto (foto)
) $c;");
    dbDelta('CREATE TABLE ' . sc_tab('piace') . " (
  foto varchar(190) NOT NULL,
  utente bigint(20) unsigned NOT NULL,
  tipo varchar(10) NOT NULL DEFAULT 'cuore',
  PRIMARY KEY  (foto,utente)
) $c;");
    if ($wpdb->get_var('SHOW COLUMNS FROM ' . sc_tab('piace') . " LIKE 'tipo'")) update_option('sc_db', '2');
});

/* "cartella/file" valido, oppure errore */
function sc_foto_richiesta() {
    if (!sc_membro() || !check_ajax_referer('sc_foto', 'n', false)) wp_send_json_error('accesso', 403);
    $f = isset($_POST['f']) && is_string($_POST['f']) ? wp_unslash($_POST['f']) : '';
    $p = explode('/', $f, 2);
    if (count($p) !== 2 || strlen($f) > 190 || !in_array($p[0], sc_album_elenco(), true) || !in_array($p[1], sc_album_foto($p[0]), true)) wp_send_json_error('foto', 400);
    return $f;
}

function sc_reazioni() { return array('cuore' => array('❤️', 'Mi piace'), 'risata' => array('😂', 'Fa ridere'), 'sorpresa' => array('😮', 'Non ci credo'), 'nostalgia' => array('🥹', 'Che nostalgia'), 'fuoco' => array('🔥', 'Mitica'), 'vomito' => array('🤮', 'Che schifo')); }

/* Chi si puo taggare: chi ha fatto l'accesso almeno una volta */
function sc_membri() {
    $r = array();
    $viste = array();
    $u = array_merge(get_users(array('role' => 'administrator')), get_users(array('search' => 'tg_*', 'search_columns' => array('user_login'))));
    foreach ($u as $x) {
        $k = (string) get_user_meta($x->ID, 'sc_tg_chat', true);
        if ($k === '' || isset($viste[$k])) continue;
        $viste[$k] = 1;
        $r[(int) $x->ID] = sc_nome_utente($x->ID);
    }
    asort($r, SORT_NATURAL | SORT_FLAG_CASE);
    return $r;
}

/* Nel database un tag e @[id], cosi segue il nome se cambia */
function sc_tag_in_nomi($t) { return preg_replace_callback('/@\[(\d+)\]/', function ($m) { return '@' . sc_nome_utente((int) $m[1]); }, $t); }
function sc_tag_nomi($t) {
    $r = array();
    if (preg_match_all('/@\[(\d+)\]/', $t, $m)) foreach ($m[1] as $id) $r[$id] = sc_nome_utente((int) $id);
    return (object) $r;
}

function sc_nome_utente($id) { $u = get_userdata($id); return $u ? sc_dec_emoji($u->display_name) : 'Ex utente'; }

function sc_stato_foto($f) {
    global $wpdb;
    $io = get_current_user_id();
    $c = array();
    foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM ' . sc_tab('commenti') . ' WHERE foto=%s ORDER BY id', $f)) as $r)
        $c[] = array('id' => (int) $r->id, 'nome' => sc_nome_utente($r->utente), 'padre' => (int) $r->risposta_a, 'testo' => sc_dec_emoji($r->testo), 'tag' => sc_tag_nomi($r->testo), 'data' => get_date_from_gmt($r->creato, 'j/n/Y H:i'), 'mio' => (int) $r->utente === $io || current_user_can('manage_options'));
    $chi = array();
    $mia = '';
    foreach ($wpdb->get_results($wpdb->prepare('SELECT utente, tipo FROM ' . sc_tab('piace') . ' WHERE foto=%s', $f)) as $r) {
        $chi[$r->tipo][] = sc_nome_utente($r->utente);
        if ((int) $r->utente === $io) $mia = $r->tipo;
    }
    return array('commenti' => $c, 'reazioni' => (object) $chi, 'mia' => $mia);
}

add_action('wp_ajax_sc_stato', function () { wp_send_json_success(sc_stato_foto(sc_foto_richiesta())); });

add_action('wp_ajax_sc_piace', function () {
    global $wpdb;
    $f = sc_foto_richiesta();
    $t = isset($_POST['t']) && is_string($_POST['t']) ? $_POST['t'] : 'cuore';
    if (!isset(sc_reazioni()[$t])) wp_send_json_error('reazione', 400);
    $d = array('foto' => $f, 'utente' => get_current_user_id());
    /* Stessa reazione: la toglie. Un'altra: la sostituisce. */
    if (!$wpdb->delete(sc_tab('piace'), $d + array('tipo' => $t), array('%s', '%d', '%s'))) $wpdb->replace(sc_tab('piace'), $d + array('tipo' => $t), array('%s', '%d', '%s'));
    if (sc_topic() && !sc_riservato(strtok($f, '/'))) {
        $k = 'sc_codar_' . $d['utente'];
        $coda = get_transient($k);
        $coda = is_array($coda) ? $coda : array();
        $coda[$f] = 1;
        set_transient($k, $coda, HOUR_IN_SECONDS);
    }
    wp_send_json_success(sc_stato_foto($f));
});

add_action('wp_ajax_sc_elimina', function () {
    global $wpdb;
    $f = sc_foto_richiesta();
    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sc_tab('commenti') . ' WHERE id=%d AND foto=%s', $id, $f));
    if (!$r || ((int) $r->utente !== get_current_user_id() && !current_user_can('manage_options'))) wp_send_json_error('permesso', 403);
    $wpdb->delete(sc_tab('commenti'), array('id' => $id), array('%d'));
    $wpdb->update(sc_tab('commenti'), array('risposta_a' => (int) $r->risposta_a), array('risposta_a' => $id), array('%d'), array('%d'));
    wp_send_json_success(sc_stato_foto($f));
});

add_action('wp_ajax_sc_commenta', function () {
    global $wpdb;
    $f = sc_foto_richiesta();
    $io = get_current_user_id();
    $testo = mb_substr(trim(sanitize_textarea_field(isset($_POST['testo']) && is_string($_POST['testo']) ? wp_unslash($_POST['testo']) : '')), 0, 1000);
    if ($testo === '') wp_send_json_error('vuoto', 400);
    $testo = str_replace('@[', '@ [', $testo);
    $taggati = array();
    $membri = sc_membri();
    $chiesti = isset($_POST['tag']) && is_string($_POST['tag']) ? array_slice(array_unique(array_map('intval', explode(',', $_POST['tag']))), 0, 20) : array();
    $chiesti = array_filter($chiesti, function ($i) use ($membri) { return isset($membri[$i]); });
    usort($chiesti, function ($a, $b) use ($membri) { return mb_strlen($membri[$b]) - mb_strlen($membri[$a]); });
    foreach ($chiesti as $i) {
        $testo = preg_replace('/@' . preg_quote($membri[$i], '/') . '(?![\p{L}\p{N}])/u', '@[' . $i . ']', $testo, 1, $q);
        if ($q) $taggati[] = $i;
    }
    $padre = isset($_POST['padre']) ? (int) $_POST['padre'] : 0;
    $pr = $padre ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sc_tab('commenti') . ' WHERE id=%d AND foto=%s', $padre, $f)) : null;
    $radice = $pr ? ((int) $pr->risposta_a ? (int) $pr->risposta_a : (int) $pr->id) : 0;
    /* Stesso commento reinviato perche la risposta non era arrivata: non lo pubblica due volte */
    if ($wpdb->get_var($wpdb->prepare('SELECT id FROM ' . sc_tab('commenti') . ' WHERE foto=%s AND utente=%d AND risposta_a=%d AND testo=%s AND creato > %s LIMIT 1', $f, $io, $radice, sc_cod_emoji($testo), gmdate('Y-m-d H:i:s', time() - 600)))) wp_send_json_success(sc_stato_foto($f));
    if (get_transient('sc_freno_' . $io)) wp_send_json_error('piano', 429);
    set_transient('sc_freno_' . $io, 1, 3);
    if (!$wpdb->insert(sc_tab('commenti'), array('foto' => $f, 'utente' => $io, 'risposta_a' => $radice, 'testo' => sc_cod_emoji($testo), 'creato' => current_time('mysql', true)), array('%s', '%d', '%d', '%s', '%s'))) wp_send_json_error('errore', 500);

    /* Album riservato: nessun avviso, ne nel gruppo ne in privato */
    if (sc_riservato(strtok($f, '/'))) wp_send_json_success(sc_stato_foto($f));

    /* Chi avvisare: chi ha gia commentato la foto, piu gli amministratori collegati */
    $ids = array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT DISTINCT utente FROM ' . sc_tab('commenti') . ' WHERE foto=%s', $f)));
    $ids = array_unique(array_merge($ids, $taggati, array_map('intval', get_users(array('role' => 'administrator', 'fields' => 'ID')))));
    $mia = (string) get_user_meta($io, 'sc_tg_chat', true);
    $chat = array();
    foreach ($ids as $id) {
        if ($id === $io) continue;
        $k = (string) get_user_meta($id, 'sc_tg_chat', true);
        if ($k !== '' && $k !== $mia) {
            $tipo = in_array($id, $taggati, true) ? 2 : ($pr && $id === (int) $pr->utente ? 1 : 0);
            if ($tipo === 0 && sc_topic()) continue; /* i commenti generici li mostra gia il topic */
            $chat[$k] = max($tipo, isset($chat[$k]) ? $chat[$k] : 0);
        }
    }
    /* Le notifiche partono con una seconda richiesta: il commento non aspetta Telegram */
    if ($chat || sc_topic()) {
        $coda = get_transient('sc_coda_' . $io);
        $coda = is_array($coda) ? $coda : array();
        $coda[] = array('foto' => $f, 'testo' => sc_cod_emoji($testo), 'chat' => $chat, 'a' => $pr ? (int) $pr->utente : 0);
        set_transient('sc_coda_' . $io, $coda, HOUR_IN_SECONDS);
    }
    wp_send_json_success(sc_stato_foto($f));
});

/* Reazioni nel topic: un messaggio per persona e album, che si aggiorna per mezz'ora invece di ripetersi */
function sc_avvisa_reazioni($io, $nome) {
    global $wpdb;
    $coda = get_transient('sc_codar_' . $io);
    delete_transient('sc_codar_' . $io);
    $topic = sc_topic();
    if (!$topic || !is_array($coda)) return;
    $album = array();
    foreach (array_keys($coda) as $f) $album[strtok($f, '/')][] = $f;
    $tutte = sc_reazioni();
    $gruppo = get_option('sc_tg_gruppo');
    foreach ($album as $c => $foto) {
        if (sc_riservato($c)) continue;
        $k = 'sc_reaz_' . $io . '_' . md5($c);
        $m = get_transient($k);
        if (!is_array($m) || $m['topic'] !== $topic || $m['da'] < time() - 30 * MINUTE_IN_SECONDS) $m = array('id' => 0, 'da' => time(), 'topic' => $topic, 'foto' => array());
        foreach ($foto as $f) {
            $tipo = $wpdb->get_var($wpdb->prepare('SELECT tipo FROM ' . sc_tab('piace') . ' WHERE foto=%s AND utente=%d', $f, $io));
            unset($m['foto'][$f]);
            if ($tipo && isset($tutte[$tipo])) $m['foto'][$f] = $tipo;
        }
        $n = count($m['foto']);
        if (!$n) {
            if ($m['id']) sc_tg('deleteMessage', array('chat_id' => $gruppo, 'message_id' => $m['id']));
            delete_transient($k);
            continue;
        }
        $somma = array_count_values($m['foto']);
        arsort($somma);
        $faccine = array();
        foreach ($somma as $t => $q) $faccine[] = $tutte[$t][0] . ($n > 1 ? ' ' . $q : '');
        $titolo = sc_album_titolo($c);
        $dati = array('chat_id' => $gruppo, 'link_preview_options' => array('is_disabled' => true),
            'text' => $n === 1 ? $faccine[0] . ' ' . $nome . " ha reagito a una foto\n📷 " . $titolo : $nome . ' ha reagito a ' . $n . " foto\n📷 " . $titolo . "\n" . implode('   ', $faccine),
            'reply_markup' => array('inline_keyboard' => array(array($n === 1 ? array('text' => 'Vedi la foto', 'url' => sc_link_foto(key($m['foto']))) : array('text' => "Vedi l'album", 'url' => add_query_arg('foto', rawurlencode($c), sc_url_foto()))))));
        $r = $m['id'] ? sc_tg('editMessageText', $dati + array('message_id' => $m['id'])) : null;
        $uguale = $r && empty($r['ok']) && isset($r['description']) && strpos($r['description'], 'not modified') !== false;
        /* Se Telegram non risponde alla modifica non si manda un doppione */
        if (!$m['id'] || ($r && empty($r['ok']) && !$uguale)) {
            $r = sc_tg('sendMessage', $dati + array('message_thread_id' => $topic, 'disable_notification' => get_option('sc_topic_muto', '1') === '1'));
            $m['id'] = $r && !empty($r['ok']) && isset($r['result']['message_id']) ? (int) $r['result']['message_id'] : 0;
        }
        set_transient($k, $m, HOUR_IN_SECONDS);
    }
}

add_action('wp_ajax_sc_avvisa', function () {
    if (!sc_membro() || !check_ajax_referer('sc_foto', 'n', false)) wp_send_json_error('accesso', 403);
    ignore_user_abort(true);
    $io = get_current_user_id();
    $coda = get_transient('sc_coda_' . $io);
    delete_transient('sc_coda_' . $io);
    $nome = sc_nome_utente($io);
    $frase = array("💬 $nome ha commentato una foto di ", "💬 $nome ha risposto al tuo commento su una foto di ", "👉 $nome ti ha taggato in una foto di ");
    sc_avvisa_reazioni($io, $nome);
    if (is_array($coda)) foreach ($coda as $c) {
        if (sc_riservato(strtok($c['foto'], '/'))) continue;
        $testo = mb_substr(sc_tag_in_nomi(sc_dec_emoji($c['testo'])), 0, 300);
        $t = sc_topic();
        if ($t) {
            $a = $c['a'] === $io ? '' : ($c['a'] ? ' risponde a ' . sc_nome_utente($c['a']) : '');
            sc_tg('sendMessage', array('chat_id' => get_option('sc_tg_gruppo'), 'message_thread_id' => $t, 'disable_notification' => get_option('sc_topic_muto', '1') === '1',
                'text' => '💬 ' . $nome . $a . "\n📷 " . sc_album_titolo(strtok($c['foto'], '/')) . "\n\n" . $testo, 'link_preview_options' => array('is_disabled' => true),
                'reply_markup' => array('inline_keyboard' => array(array(array('text' => 'Vedi la foto', 'url' => sc_link_foto($c['foto'])))))));
        }
        foreach ($c['chat'] as $k => $tipo) sc_tg('sendMessage', array('chat_id' => $k, 'text' => $frase[$tipo] . sc_album_titolo(strtok($c['foto'], '/')) . ":\n\n" . $testo, 'link_preview_options' => array('is_disabled' => true),
            'reply_markup' => array('inline_keyboard' => array(array(array('text' => 'Vedi la foto', 'url' => sc_link_personale(sc_link_foto($c['foto']), $k)))))));
    }
    wp_send_json_success();
});

function sc_link_foto($f) {
    $p = explode('/', $f, 2);
    return add_query_arg(array('foto' => rawurlencode($p[0]), 'n' => rawurlencode($p[1])), sc_url_foto());
}

/* Segnali sulle miniature: reazioni a sinistra, commenti a destra */
function sc_segnali($cartella) {
    global $wpdb;
    $r = array();
    foreach (sc_conteggi($cartella) as $f => $q) $r[$f]['c'] = $q;
    $tutte = sc_reazioni();
    foreach ($wpdb->get_results($wpdb->prepare('SELECT foto, tipo, COUNT(*) q FROM ' . sc_tab('piace') . ' WHERE foto LIKE %s GROUP BY foto, tipo ORDER BY q DESC, tipo', $wpdb->esc_like($cartella . '/') . '%')) as $x)
        if (isset($tutte[$x->tipo])) $r[$x->foto]['r'][$tutte[$x->tipo][0]] = (int) $x->q;
    return array_map(function ($s) {
        $h = '';
        if (!empty($s['r'])) { $n = array_sum($s['r']); $h .= '<span class="sc-bolla sc-bolla-r">' . implode('', array_slice(array_keys($s['r']), 0, 3)) . ($n > 1 ? ' ' . $n : '') . '</span>'; }
        if (!empty($s['c'])) $h .= '<span class="sc-bolla sc-bolla-c">💬 ' . $s['c'] . '</span>';
        return $h;
    }, $r);
}

/* Numero di commenti per ogni foto di un album */
function sc_conteggi($cartella) {
    global $wpdb;
    $r = array();
    foreach ($wpdb->get_results($wpdb->prepare('SELECT foto, COUNT(*) q FROM ' . sc_tab('commenti') . ' WHERE foto LIKE %s GROUP BY foto', $wpdb->esc_like($cartella . '/') . '%')) as $x) $r[$x->foto] = (int) $x->q;
    return $r;
}

/* Riepilogo serale nel gruppo, solo se ci sono commenti nuovi */
add_action('init', function () {
    if (sc_tg_pronto() && !wp_next_scheduled('sc_riepilogo')) {
        $t = new DateTime('today 20:00', wp_timezone());
        if ($t->getTimestamp() <= time()) $t->modify('+1 day');
        wp_schedule_event($t->getTimestamp(), 'daily', 'sc_riepilogo');
    }
});
add_action('sc_riepilogo', function () {
    global $wpdb;
    if (!sc_tg_pronto() || sc_topic() || get_option('sc_riassunto', '1') !== '1') return;
    $da = (int) get_option('sc_ultimo', 0);
    $r = $wpdb->get_results($wpdb->prepare('SELECT id, foto FROM ' . sc_tab('commenti') . ' WHERE id > %d AND creato > %s', $da, gmdate('Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS)));
    if (!$r) return;
    $a = array();
    foreach ($r as $x) { $da = max($da, (int) $x->id); if (sc_riservato(strtok($x->foto, '/'))) continue; $t = sc_album_titolo(strtok($x->foto, '/')); $a[$t] = (isset($a[$t]) ? $a[$t] : 0) + 1; $da = max($da, (int) $x->id); }
    if (!$a) return;
    arsort($a);
    $righe = '';
    foreach ($a as $t => $q) $righe .= "\n• $t: $q";
    $pag = get_page_by_path('foto');
    $e = sc_tg_manda(get_option('sc_tg_gruppo'), "📸 Nuovi commenti sul sito della classe:\n" . $righe . "\n\n" . ($pag ? get_permalink($pag) : home_url('/')));
    if ($e && !empty($e['ok'])) update_option('sc_ultimo', $da, false);
});
register_deactivation_hook(__DIR__ . '/album-classe.php', function () { wp_clear_scheduled_hook('sc_riepilogo'); });

/* ---------- Impostazioni ---------- */

function sc_tg_impostazioni() {
    $azione = esc_url(admin_url('admin-post.php'));
    $bot = get_option('sc_tg_bot', '');
    $gr = (array) get_option('sc_tg_gruppi', array());
    $sc = get_option('sc_tg_gruppo', '');
    $e = isset($_GET['tg']) && is_string($_GET['tg']) ? $_GET['tg'] : '';
    $msg = array('token' => 'Token non valido: ricopialo da BotFather.', 'rete' => 'Il sito non riesce a contattare Telegram. Dimmelo: useremo un\'altra strada.', 'ok' => 'Salvato.', 'risposte' => 'Risposte attive: prova a scrivere /accesso@' . $bot . ' nel gruppo.', 'norisposte' => 'Telegram non ha accettato il collegamento: mandami questa schermata.', 'topic' => 'Topic collegato: il bot ci ha appena scritto un messaggio di prova.', 'notopic' => 'Non trovo il topic: scrivi /commenti@' . $bot . ' dentro il topic (non in Generale) e riprova.', 'nopost' => 'Trovato il topic, ma il bot non riesce a scriverci: controlla che non sia chiuso.', 'prova' => 'Prova inviata: guarda la chat con il bot.', 'inviato' => 'Messaggio inviato nel gruppo.', 'nochat' => 'Prima collega le tue notifiche al punto 3.', 'testo' => 'Scrivi un messaggio (massimo 3500 caratteri).', 'errore' => 'Telegram ha rifiutato il messaggio: controlla che il bot sia ancora nel gruppo e possa scrivere.', 'vuoto' => 'Nessun gruppo trovato: scrivi nel gruppo /start@' . $bot . ' e poi riprova.'); ?>
<hr><h2 id="sc-telegram">Telegram: accesso, commenti e notifiche</h2>
<?php if (isset($msg[$e])) echo '<div class="notice inline notice-' . (in_array($e, array('ok', 'prova', 'inviato', 'topic', 'risposte'), true) ? 'success' : 'error') . '"><p>' . esc_html($msg[$e]) . '</p></div>'; ?>
<form method="post" action="<?php echo $azione; ?>"><input type="hidden" name="action" value="sc_tg_token"><?php wp_nonce_field('sc_tg'); ?>
<p><strong>1. Bot</strong>: <?php echo $bot ? 'collegato a @' . esc_html($bot) : 'non collegato'; ?></p>
<p><label for="sc_token">Token di BotFather</label><br><input type="password" id="sc_token" name="token" autocomplete="off" style="width:100%;max-width:420px;font-size:16px" placeholder="<?php echo $bot ? 'già salvato, scrivi solo per cambiarlo' : ''; ?>"></p>
<?php submit_button('Collega il bot', 'secondary', 'collega', false); ?></form>
<?php if ($bot) { ?>
<form method="post" action="<?php echo $azione; ?>" style="margin-top:18px"><input type="hidden" name="action" value="sc_tg_cerca"><?php wp_nonce_field('sc_tg'); ?>
<p><strong>2. Gruppo</strong>: <?php echo $sc !== '' ? esc_html(sc_dec_emoji(isset($gr[$sc]) ? $gr[$sc] : $sc)) : 'non scelto'; ?></p><?php submit_button('Cerca i gruppi del bot', 'secondary', 'cerca', false); ?></form>
<form method="post" action="<?php echo $azione; ?>" style="margin-top:18px"><input type="hidden" name="action" value="sc_tg_scelte"><?php wp_nonce_field('sc_tg'); ?>
<?php foreach ($gr as $id => $t) echo '<p><label><input type="radio" name="gruppo" value="' . esc_attr($id) . '"' . checked((string) $id, $sc, false) . '> ' . esc_html(sc_dec_emoji($t)) . '</label></p>'; ?>
<p><label><input type="checkbox" name="privato" value="1" <?php checked(get_option('sc_privato', '1'), '1'); ?>> Album visibili solo a chi ha fatto l'accesso</label></p>
<p><label><input type="checkbox" name="riassunto" value="1" <?php checked(get_option('sc_riassunto', '1'), '1'); ?>> Riepilogo dei nuovi commenti nel gruppo, la sera</label></p>
<h4>Risposte del bot</h4>
<?php if (get_option('sc_tg_webhook', '') !== '') { ?><p><strong>Attive</strong>: chi scrive <code>/accesso@<?php echo esc_html($bot); ?></code> nel gruppo riceve la guida con il pulsante per entrare.</p>
<p><button class="button" name="risposte" value="spegni">Spegni le risposte</button></p>
<?php } else { ?><p>Il bot può spiegare come entrare a chi scrive <code>/accesso@<?php echo esc_html($bot); ?></code>.</p>
<?php if (get_option('sc_webhook_errore')) echo '<p>Si erano spente da sole: Telegram non raggiungeva il sito (' . esc_html(get_option('sc_webhook_errore')) . ').</p>'; ?>
<p><button class="button" name="risposte" value="accendi">Attiva le risposte</button></p><?php } ?>
<h4 id="sc-topic">Topic dei commenti</h4>
<?php if (sc_topic()) { ?><p><strong>Attivo</strong>: commenti e reazioni vengono scritti nel topic. In privato arrivano solo tag e risposte, e il riepilogo serale è spento.</p>
<p><label><input type="checkbox" name="muto" value="1" <?php checked(get_option('sc_topic_muto', '1'), '1'); ?>> Senza suono</label></p>
<p><label><input type="checkbox" name="via_topic" value="1"> Smetti di scrivere nel topic</label></p>
<?php } else { ?><p>Per avere ogni commento in un topic del gruppo: crea il topic, scrivici <code>/commenti@<?php echo esc_html($bot); ?></code>, poi tocca qui.</p>
<p><button class="button" name="topic" value="cerca">Collega il topic</button></p><?php } ?>
<?php submit_button('Salva le scelte', 'primary', 'salva', false); ?></form>
<?php if (sc_tg_pronto()) { echo '<h3>3. Le tue notifiche</h3>' . (get_user_meta(get_current_user_id(), 'sc_tg_chat', true) ? '<p>Collegate: ricevi un messaggio per ogni nuovo commento.</p>' : sc_riquadro_accesso('Collega il tuo Telegram per ricevere un messaggio a ogni commento.')); sc_tg_annuncio(); sc_protezione_impostazioni(); } }
}

function sc_tg_admin($azione, $f) {
    add_action('admin_post_' . $azione, function () use ($f) {
        if (!current_user_can('manage_options')) wp_die('Non consentito');
        check_admin_referer('sc_tg');
        wp_safe_redirect(admin_url('options-general.php?page=sito-di-classe&tg=' . $f() . '#sc-telegram'));
        exit;
    });
}
sc_tg_admin('sc_tg_token', function () {
    $t = isset($_POST['token']) && is_string($_POST['token']) ? trim(wp_unslash($_POST['token'])) : '';
    if (!preg_match('/^\d+:[\w-]{30,}$/', $t)) return 'token';
    $prima = get_option('sc_tg_token', '');
    update_option('sc_tg_token', $t, false);
    $r = sc_tg('getMe');
    if (!$r || empty($r['ok'])) { update_option('sc_tg_token', $prima, false); return $r ? 'token' : 'rete'; }
    if (get_option('sc_tg_bot') !== $r['result']['username']) foreach (array('sc_tg_offset', 'sc_tg_gruppi', 'sc_tg_gruppo') as $o) delete_option($o);
    update_option('sc_tg_bot', $r['result']['username']);
    sc_webhook_spegni();
    return 'ok';
});
sc_tg_admin('sc_tg_cerca', function () {
    if (!sc_tg_leggi()) return 'rete';
    return get_option('sc_tg_gruppi') ? 'ok' : 'vuoto';
});
sc_tg_admin('sc_tg_scelte', function () {
    $g = isset($_POST['gruppo']) && is_string($_POST['gruppo']) ? $_POST['gruppo'] : '';
    if (isset(((array) get_option('sc_tg_gruppi', array()))[$g])) update_option('sc_tg_gruppo', $g);
    update_option('sc_privato', isset($_POST['privato']) ? '1' : '0');
    if (!isset($_POST['privato']) && get_option('sc_chiave', '') !== '') sc_togli_blocco();
    if (isset($_POST['risposte'])) {
        if ($_POST['risposte'] === 'spegni') { sc_webhook_spegni(); return 'ok'; }
        delete_option('sc_webhook_errore');
        return sc_webhook_accendi() ? 'risposte' : 'norisposte';
    }
    if (sc_topic()) {
        update_option('sc_topic_muto', isset($_POST['muto']) ? '1' : '0');
        if (isset($_POST['via_topic'])) delete_option('sc_topic');
    } elseif (isset($_POST['topic'])) {
        if (!sc_tg_leggi()) return 'rete';
        $t = get_option('sc_topic_visto', array());
        if (!is_array($t) || empty($t['id']) || $t['gruppo'] !== get_option('sc_tg_gruppo')) return 'notopic';
        $r = sc_tg('sendMessage', array('chat_id' => $t['gruppo'], 'message_thread_id' => $t['id'], 'disable_notification' => true, 'text' => '💬 Da adesso i commenti alle foto arrivano qui. Se non vuoi il contatore, silenzia questo topic.'));
        if (!$r || empty($r['ok'])) return 'nopost';
        update_option('sc_topic', $t);
        return 'topic';
    }
    update_option('sc_riassunto', isset($_POST['riassunto']) ? '1' : '0');
    return 'ok';
});

/* ---------- Messaggio nel gruppo a nome del bot ---------- */

function sc_tg_annuncio() {
    $t = sc_dec_emoji(get_option('sc_annuncio', ''));
    if ($t === '') $t = "Ragazzi, il sito della classe è tornato! 📸\n\nCi sono le foto delle gite, delle feste e dei concerti, i vecchi video e un guestbook da firmare.\n\nPer vedere le foto: toccate \"Accedi con Telegram\", poi \"Avvia\", e tornate sul sito. Potete anche commentarle.\n\nChi comincia?"; ?>
<h3>4. Scrivi nel gruppo come bot</h3>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sc_tg_annuncia"><?php wp_nonce_field('sc_tg'); ?>
<p><label for="sc_annuncio">Messaggio</label> (sotto comparirà il pulsante "Apri il sito")</p>
<textarea id="sc_annuncio" name="testo" rows="11" maxlength="3500" style="width:100%;max-width:640px;font-size:16px"><?php echo esc_textarea($t); ?></textarea>
<p><button class="button button-secondary" name="dove" value="me">Prova: mandalo solo a me</button></p>
<p><button class="button button-primary" name="dove" value="gruppo" onclick="return confirm('Lo mando a tutto il gruppo?')">Manda nel gruppo</button></p></form>
<?php }

sc_tg_admin('sc_tg_annuncia', function () {
    $t = trim(sanitize_textarea_field(isset($_POST['testo']) && is_string($_POST['testo']) ? wp_unslash($_POST['testo']) : ''));
    if ($t === '' || mb_strlen($t) > 3500) return 'testo';
    update_option('sc_annuncio', sc_cod_emoji($t), false);
    $gruppo = isset($_POST['dove']) && $_POST['dove'] === 'gruppo';
    $chat = $gruppo ? get_option('sc_tg_gruppo', '') : (string) get_user_meta(get_current_user_id(), 'sc_tg_chat', true);
    if ($chat === '') return 'nochat';
    $r = sc_tg('sendMessage', array('chat_id' => $chat, 'text' => $t, 'reply_markup' => array('inline_keyboard' => array(array(array('text' => 'Apri il sito', 'url' => home_url('/')))))));
    if (!$r) return 'rete';
    return empty($r['ok']) ? 'errore' : ($gruppo ? 'inviato' : 'prova');
});
