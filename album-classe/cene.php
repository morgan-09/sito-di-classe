<?php
if (!defined('ABSPATH')) exit;

/* ---------- Dati ---------- */

add_action('init', function () {
    if (get_option('sc_db_cene') === '1') return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    dbDelta('CREATE TABLE ' . sc_tab('cene') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  titolo varchar(190) NOT NULL,
  posto varchar(190) NOT NULL DEFAULT '',
  note text NOT NULL,
  proposte text NOT NULL,
  quando varchar(16) NOT NULL DEFAULT '',
  autore bigint(20) unsigned NOT NULL,
  creata datetime NOT NULL,
  messaggio bigint(20) unsigned NOT NULL DEFAULT 0,
  stato varchar(10) NOT NULL DEFAULT 'attiva',
  PRIMARY KEY  (id)
) $c;");
    dbDelta('CREATE TABLE ' . sc_tab('presenze') . " (
  cena bigint(20) unsigned NOT NULL,
  utente bigint(20) unsigned NOT NULL,
  risposta varchar(10) NOT NULL,
  ospiti tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (cena,utente)
) $c;");
    dbDelta('CREATE TABLE ' . sc_tab('voti') . " (
  cena bigint(20) unsigned NOT NULL,
  utente bigint(20) unsigned NOT NULL,
  giorno varchar(16) NOT NULL,
  PRIMARY KEY  (cena,utente,giorno)
) $c;");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(sc_tab('voti'))))) update_option('sc_db_cene', '1');
});

function sc_risposte() { return array('si' => array('✅', 'Ci sono'), 'forse' => array('🤔', 'Forse'), 'no' => array('❌', 'Non posso')); }

/* La stessa persona puo avere l'accesso da amministratore e quello Telegram: vale come una sola */
function sc_utente_unico($chat, $altrimenti = 0) {
    if ($chat !== '') foreach (get_users(array('role' => 'administrator', 'fields' => 'ID')) as $id) if ((string) get_user_meta($id, 'sc_tg_chat', true) === (string) $chat) return (int) $id;
    return (int) $altrimenti;
}
function sc_io() { $id = get_current_user_id(); return sc_utente_unico((string) get_user_meta($id, 'sc_tg_chat', true), $id); }

function sc_cena($id) { global $wpdb; return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sc_tab('cene') . ' WHERE id=%d', $id)); }
function sc_cena_proposte($c) { $p = json_decode($c->proposte, true); return is_array($p) ? $p : array(); }
function sc_cena_mia($c) { return (int) $c->autore === sc_io() || current_user_can('manage_options'); }

/* Le ore sono sempre quelle italiane, qualunque sia il fuso impostato nel sito */
function sc_ora($q) { return DateTime::createFromFormat('Y-m-d H:i', $q, new DateTimeZone('Europe/Rome')); }
function sc_quando_leggi($v) {
    $v = is_string($v) ? str_replace('T', ' ', substr(trim($v), 0, 16)) : '';
    $d = $v === '' ? false : sc_ora($v);
    return $d && $d->format('Y-m-d H:i') === $v ? $v : '';
}
function sc_quando_testo($q, $breve = false) {
    $d = sc_ora($q);
    if (!$d) return '';
    $g = array('domenica', 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato');
    $m = array('gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre');
    $gg = $g[(int) $d->format('w')];
    $mm = $m[(int) $d->format('n') - 1];
    $anno = $d->format('Y') === (new DateTime('now', $d->getTimezone()))->format('Y') ? '' : ' ' . $d->format('Y');
    return $breve ? mb_substr($gg, 0, 3) . ' ' . $d->format('j') . ' ' . mb_substr($mm, 0, 3) . ', ' . $d->format('H:i') : $gg . ' ' . $d->format('j') . ' ' . $mm . $anno . ', ore ' . $d->format('H:i');
}
function sc_cena_passata($c) {
    $q = $c->quando !== '' ? $c->quando : (sc_cena_proposte($c) ? max(sc_cena_proposte($c)) : '');
    $d = sc_ora($q);
    return !$d || $d->getTimestamp() < time() - 6 * HOUR_IN_SECONDS;
}

/* Nomi divisi per risposta, con gli ospiti */
function sc_cena_presenze($id) {
    global $wpdb;
    $r = array('si' => array(), 'forse' => array(), 'no' => array());
    $n = 0;
    foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM ' . sc_tab('presenze') . ' WHERE cena=%d', $id)) as $x) {
        if (!isset($r[$x->risposta])) continue;
        $o = $x->risposta === 'no' ? 0 : (int) $x->ospiti;
        $r[$x->risposta][(int) $x->utente] = sc_nome_utente($x->utente) . ($o ? ' +' . $o : '');
        if ($x->risposta === 'si') $n += 1 + $o;
    }
    return array($r, $n);
}
function sc_cena_voti($id) {
    global $wpdb;
    $r = array();
    foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM ' . sc_tab('voti') . ' WHERE cena=%d', $id)) as $x) $r[$x->giorno][(int) $x->utente] = sc_nome_utente($x->utente);
    return $r;
}

function sc_cena_rispondi($id, $u, $risposta, $ospiti = null) {
    global $wpdb;
    if ($ospiti === null) $ospiti = (int) $wpdb->get_var($wpdb->prepare('SELECT ospiti FROM ' . sc_tab('presenze') . ' WHERE cena=%d AND utente=%d', $id, $u));
    $wpdb->replace(sc_tab('presenze'), array('cena' => $id, 'utente' => $u, 'risposta' => $risposta, 'ospiti' => $risposta === 'no' ? 0 : max(0, min(9, $ospiti))), array('%d', '%d', '%s', '%d'));
}

/* ---------- Messaggio nel gruppo ---------- */

function sc_url_cene() {
    $p = get_page_by_path('cene');
    return $p && $p->post_status === 'publish' ? get_permalink($p) : home_url('/cene/');
}

function sc_cena_messaggio($c) {
    $id = (int) $c->id;
    $t = '🍕 ' . sc_dec_emoji($c->titolo) . "\n";
    $tasti = array();
    $vivo = get_option('sc_tg_webhook', '') !== '';
    if ($c->stato === 'annullata') return array($t . "\n🚫 Annullata", array());
    if ($c->quando !== '') $t .= '📅 ' . sc_quando_testo($c->quando) . "\n";
    if ($c->posto !== '') $t .= '📍 ' . sc_dec_emoji($c->posto) . "\n";
    if ($c->note !== '') $t .= '📝 ' . sc_dec_emoji($c->note) . "\n";
    if ($c->quando === '') {
        $v = sc_cena_voti($id);
        $t .= "\nQuando potete? Votate tutte le date che vi vanno bene.\n";
        foreach (sc_cena_proposte($c) as $i => $q) {
            $chi = isset($v[$q]) ? $v[$q] : array();
            $t .= "\n📅 " . sc_quando_testo($q) . ': ' . count($chi) . ($chi ? "\n     " . implode(', ', $chi) : '');
            if ($vivo) $tasti[] = array(array('text' => sc_quando_testo($q, true) . ' · ' . count($chi), 'callback_data' => 'v:' . $id . ':' . $i));
        }
    } else {
        list($p, $n) = sc_cena_presenze($id);
        foreach (sc_risposte() as $k => $r) if ($p[$k]) $t .= "\n" . $r[0] . ' ' . ($k === 'si' ? $n : count($p[$k])) . ': ' . implode(', ', $p[$k]);
        if ($vivo && !sc_cena_passata($c)) {
            $riga = array();
            foreach (sc_risposte() as $k => $r) $riga[] = array('text' => $r[0] . ' ' . $r[1], 'callback_data' => 'c:' . $id . ':' . $k);
            $tasti[] = $riga;
        }
    }
    $tasti[] = array(array('text' => $vivo ? 'Apri sul sito' : 'Rispondi sul sito', 'url' => sc_url_cene()));
    return array(mb_substr($t, 0, 4000), $tasti);
}

/* Nuovo messaggio con notifica: per una cena nuova o quando cambia qualcosa di importante */
function sc_cena_annuncia($id) {
    global $wpdb;
    $c = sc_cena($id);
    if (!$c || !sc_tg_pronto()) return;
    if ((int) $c->messaggio) sc_tg('deleteMessage', array('chat_id' => get_option('sc_tg_gruppo'), 'message_id' => (int) $c->messaggio));
    list($t, $k) = sc_cena_messaggio($c);
    $r = sc_tg('sendMessage', array('chat_id' => get_option('sc_tg_gruppo'), 'text' => $t, 'link_preview_options' => array('is_disabled' => true), 'reply_markup' => array('inline_keyboard' => $k)));
    $wpdb->update(sc_tab('cene'), array('messaggio' => $r && !empty($r['ok']) && isset($r['result']['message_id']) ? (int) $r['result']['message_id'] : 0), array('id' => $id), array('%d'), array('%d'));
}
function sc_cena_ritocca($id) {
    $c = sc_cena($id);
    if (!$c || !(int) $c->messaggio || !sc_tg_pronto()) return;
    list($t, $k) = sc_cena_messaggio($c);
    sc_tg('editMessageText', array('chat_id' => get_option('sc_tg_gruppo'), 'message_id' => (int) $c->messaggio, 'text' => $t, 'link_preview_options' => array('is_disabled' => true), 'reply_markup' => array('inline_keyboard' => $k)));
}

/* Promemoria a mezzogiorno del giorno prima */
function sc_cena_programma($id) {
    $c = sc_cena($id);
    if (!$c || $c->quando === '' || $c->stato !== 'attiva') return;
    $d = sc_ora($c->quando);
    $d->modify('-1 day')->setTime(12, 0);
    if ($d->getTimestamp() > time() + 600) wp_schedule_single_event($d->getTimestamp(), 'sc_cena_ricorda', array((int) $id, $c->quando));
}
add_action('sc_cena_ricorda', function ($id, $quando) {
    $c = sc_cena($id);
    if (!$c || $c->stato !== 'attiva' || $c->quando !== $quando || !sc_tg_pronto() || sc_ora($quando)->getTimestamp() < time()) return;
    list($p, $n) = sc_cena_presenze($id);
    $oggi = sc_ora($quando)->format('Y-m-d') === (new DateTime('now', new DateTimeZone('Europe/Rome')))->format('Y-m-d');
    sc_tg('sendMessage', array('chat_id' => get_option('sc_tg_gruppo'), 'link_preview_options' => array('is_disabled' => true),
        'text' => '⏰ ' . ($oggi ? 'Oggi' : 'Domani') . ': ' . sc_dec_emoji($c->titolo) . "\n📅 " . sc_quando_testo($quando) . ($c->posto !== '' ? "\n📍 " . sc_dec_emoji($c->posto) : '') . "\n\n" . ($p['si'] ? 'Siete in ' . $n . ': ' . implode(', ', $p['si']) : 'Nessuno ha ancora confermato.') . ($p['forse'] ? "\n🤔 In forse: " . implode(', ', $p['forse']) : ''),
        'reply_markup' => array('inline_keyboard' => array(array(array('text' => 'Vedi sul sito', 'url' => sc_url_cene()))))));
}, 10, 2);

/* Un tocco sui pulsanti dentro Telegram */
function sc_cena_tocco($q) {
    $ris = function ($t, $forte = false) use ($q) { sc_tg('answerCallbackQuery', array('callback_query_id' => (string) $q['id'], 'text' => $t, 'show_alert' => $forte)); };
    if (empty($q['from']['id']) || !isset($q['data'], $q['message']['chat']['id']) || (string) $q['message']['chat']['id'] !== get_option('sc_tg_gruppo') || !preg_match('/^([cv]):(\d+):(\w+)$/', $q['data'], $m)) return;
    global $wpdb;
    $c = sc_cena((int) $m[2]);
    if (!$c || $c->stato !== 'attiva' || sc_cena_passata($c)) return $ris('Questa cena non è più aperta.');
    $f = $q['from'];
    $u = sc_utente_unico((string) $f['id']);
    if (!$u) $u = sc_utente((string) $f['id'], trim((isset($f['first_name']) ? $f['first_name'] : '') . ' ' . (isset($f['last_name']) ? $f['last_name'] : '')));
    if (!$u) return $ris('Non ci sono riuscito: prova dal sito.');
    if ($m[1] === 'c') {
        $r = sc_risposte();
        if ($c->quando === '' || !isset($r[$m[3]])) return $ris('Prima si sceglie la data.');
        sc_cena_rispondi((int) $c->id, $u, $m[3]);
        $ris($r[$m[3]][0] . ' ' . $r[$m[3]][1]);
    } else {
        $p = sc_cena_proposte($c);
        if ($c->quando !== '' || !isset($p[(int) $m[3]])) return $ris('La data è già stata scelta.');
        $d = array('cena' => (int) $c->id, 'utente' => $u, 'giorno' => $p[(int) $m[3]]);
        if ($wpdb->delete(sc_tab('voti'), $d, array('%d', '%d', '%s'))) $ris('Voto tolto');
        else { $wpdb->replace(sc_tab('voti'), $d, array('%d', '%d', '%s')); $ris('👍 ' . sc_quando_testo($d['giorno'], true)); }
    }
    sc_cena_ritocca((int) $c->id);
}

/* ---------- Azioni dalla pagina ---------- */

add_action('template_redirect', function () {
    if (!isset($_POST['sc_cena_fai']) || !is_string($_POST['sc_cena_fai'])) return;
    global $wpdb;
    $testo = function ($k, $n) { return isset($_POST[$k]) && is_string($_POST[$k]) ? sc_cod_emoji(mb_substr(trim(sanitize_textarea_field(wp_unslash($_POST[$k]))), 0, $n)) : ''; };
    $id = isset($_POST['cena']) ? (int) $_POST['cena'] : 0;
    $torna = function ($e) use (&$id) { nocache_headers(); wp_safe_redirect(add_query_arg('fatto', $e, sc_url_cene()) . ($id ? '#cena-' . $id : '#cene')); exit; };
    if (!sc_membro()) $torna('accesso');
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'sc_cene')) $torna('scaduto');
    $io = sc_io();
    $fai = $_POST['sc_cena_fai'];

    if ($fai === 'nuova') {
        $date = array();
        foreach (isset($_POST['date']) && is_array($_POST['date']) ? array_slice($_POST['date'], 0, 5) : array() as $x) {
            $q = sc_quando_leggi(is_string($x) ? wp_unslash($x) : '');
            if ($q !== '' && sc_ora($q)->getTimestamp() > time()) $date[$q] = $q;
        }
        sort($date);
        $titolo = $testo('titolo', 80);
        if ($titolo === '' || !$date) $torna('manca');
        if (get_transient('sc_cena_freno_' . $io)) $torna('piano');
        set_transient('sc_cena_freno_' . $io, 1, 20);
        $ok = $wpdb->insert(sc_tab('cene'), array('titolo' => $titolo, 'posto' => $testo('posto', 120), 'note' => $testo('note', 500), 'proposte' => wp_json_encode($date), 'quando' => count($date) === 1 ? $date[0] : '', 'autore' => $io, 'creata' => current_time('mysql', true)), array('%s', '%s', '%s', '%s', '%s', '%d', '%s'));
        if (!$ok) $torna('errore');
        $id = (int) $wpdb->insert_id;
        if (count($date) === 1) sc_cena_rispondi($id, $io, 'si', 0);
        else foreach ($date as $q) $wpdb->replace(sc_tab('voti'), array('cena' => $id, 'utente' => $io, 'giorno' => $q), array('%d', '%d', '%s'));
        sc_cena_programma($id);
        sc_cena_annuncia($id);
        $torna('nuova');
    }

    $c = sc_cena($id);
    if (!$c || $c->stato !== 'attiva') $torna('chiusa');
    if ($fai === 'risposta' && $c->quando !== '' && !sc_cena_passata($c)) {
        $r = isset($_POST['risposta']) && is_string($_POST['risposta']) ? $_POST['risposta'] : '';
        if (!isset(sc_risposte()[$r])) $torna('errore');
        sc_cena_rispondi($id, $io, $r, isset($_POST['ospiti']) ? (int) $_POST['ospiti'] : 0);
        sc_cena_ritocca($id);
        $torna('risposta');
    }
    if ($fai === 'voti' && $c->quando === '') {
        $scelti = isset($_POST['voto']) && is_array($_POST['voto']) ? array_map('intval', array_filter($_POST['voto'], 'is_scalar')) : array();
        $wpdb->delete(sc_tab('voti'), array('cena' => $id, 'utente' => $io), array('%d', '%d'));
        foreach (sc_cena_proposte($c) as $i => $q) if (in_array($i, $scelti, true)) $wpdb->replace(sc_tab('voti'), array('cena' => $id, 'utente' => $io, 'giorno' => $q), array('%d', '%d', '%s'));
        sc_cena_ritocca($id);
        $torna('voti');
    }
    if (!sc_cena_mia($c)) $torna('permesso');
    if ($fai === 'conferma' && $c->quando === '') {
        $p = sc_cena_proposte($c);
        $i = isset($_POST['scelta']) ? (int) $_POST['scelta'] : -1;
        if (!isset($p[$i])) $torna('errore');
        $wpdb->update(sc_tab('cene'), array('quando' => $p[$i]), array('id' => $id), array('%s'), array('%d'));
        /* Chi aveva votato quella data risulta gia presente */
        $v = sc_cena_voti($id);
        foreach (array_keys(isset($v[$p[$i]]) ? $v[$p[$i]] : array()) as $u) sc_cena_rispondi($id, $u, 'si', 0);
        sc_cena_programma($id);
        sc_cena_annuncia($id);
        $torna('conferma');
    }
    if ($fai === 'modifica') {
        $d = array('titolo' => $testo('titolo', 80), 'posto' => $testo('posto', 120), 'note' => $testo('note', 500));
        if ($d['titolo'] === '') $torna('manca');
        $nuova = $c->quando === '' ? '' : sc_quando_leggi(isset($_POST['quando']) && is_string($_POST['quando']) ? wp_unslash($_POST['quando']) : '');
        if ($c->quando !== '' && $nuova === '') $torna('manca');
        $d['quando'] = $nuova;
        $wpdb->update(sc_tab('cene'), $d, array('id' => $id), '%s', array('%d'));
        $grosso = $nuova !== $c->quando || $d['posto'] !== $c->posto;
        if ($nuova !== $c->quando) sc_cena_programma($id);
        if ($grosso) sc_cena_annuncia($id); else sc_cena_ritocca($id);
        $torna('modifica');
    }
    if ($fai === 'annulla') {
        $wpdb->update(sc_tab('cene'), array('stato' => 'annullata'), array('id' => $id), array('%s'), array('%d'));
        sc_cena_annuncia($id);
        $id = 0;
        $torna('annulla');
    }
    $torna('errore');
}, 3);

/* File per il calendario del telefono */
add_action('template_redirect', function () {
    if (!isset($_GET['sc_ics']) || !sc_membro()) return;
    $c = sc_cena((int) $_GET['sc_ics']);
    if (!$c || $c->quando === '' || $c->stato !== 'attiva') return;
    $d = sc_ora($c->quando)->setTimezone(new DateTimeZone('UTC'));
    $f = clone $d;
    $f->modify('+3 hours');
    $e = function ($t) { return str_replace(array('\\', ';', ',', "\r", "\n"), array('\\\\', '\;', '\,', '', '\n'), sc_dec_emoji($t)); };
    nocache_headers();
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="cena.ics"');
    echo implode("\r\n", array('BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Sito di classe//IT', 'BEGIN:VEVENT', 'UID:cena-' . (int) $c->id . '@' . wp_parse_url(home_url(), PHP_URL_HOST), 'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'DTSTART:' . $d->format('Ymd\THis\Z'), 'DTEND:' . $f->format('Ymd\THis\Z'), 'SUMMARY:' . $e($c->titolo), 'LOCATION:' . $e($c->posto), 'DESCRIPTION:' . $e($c->note), 'END:VEVENT', 'END:VCALENDAR', ''));
    exit;
}, 3);

/* ---------- Pagina [sc_cene] ---------- */

function sc_cena_form($fai, $id, $dentro, $classe = '') {
    return '<form method="post" action="' . esc_url(sc_url_cene()) . '"' . ($classe ? ' class="' . $classe . '"' : '') . '>' . wp_nonce_field('sc_cene', '_wpnonce', false, false)
        . '<input type="hidden" name="sc_cena_fai" value="' . $fai . '">' . ($id ? '<input type="hidden" name="cena" value="' . $id . '">' : '') . $dentro . '</form>';
}
function sc_cena_campi($c = null) {
    $v = function ($k) use ($c) { return $c ? esc_attr(sc_dec_emoji($c->$k)) : ''; };
    $n = $c ? $c->id : 'n';
    return '<label for="sc-t' . $n . '">Che cosa</label><input type="text" id="sc-t' . $n . '" name="titolo" maxlength="80" required placeholder="Cena dei 20 anni" value="' . $v('titolo') . '">'
        . '<label for="sc-p' . $n . '">Dove</label><input type="text" id="sc-p' . $n . '" name="posto" maxlength="120" placeholder="Si può decidere dopo" value="' . $v('posto') . '">'
        . '<label for="sc-o' . $n . '">Note</label><textarea id="sc-o' . $n . '" name="note" rows="2" maxlength="500" placeholder="Prezzo, menù, chi prenota…">' . ($c ? esc_textarea(sc_dec_emoji($c->note)) : '') . '</textarea>';
}

function sc_cena_scheda($c) {
    $id = (int) $c->id;
    $io = sc_io();
    $h = '<article class="sc-cena" id="cena-' . $id . '"><h2>' . esc_html(sc_dec_emoji($c->titolo)) . '</h2>';
    if ($c->quando !== '') $h .= '<p class="sc-cena-riga">📅 <strong>' . esc_html(sc_quando_testo($c->quando)) . '</strong></p>';
    if ($c->posto !== '') $h .= '<p class="sc-cena-riga">📍 <a target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&amp;query=' . rawurlencode(sc_dec_emoji($c->posto)) . '">' . esc_html(sc_dec_emoji($c->posto)) . '</a></p>';
    if ($c->note !== '') $h .= '<p class="sc-cena-riga">📝 ' . nl2br(esc_html(sc_dec_emoji($c->note))) . '</p>';
    if ($c->quando === '') {
        $v = sc_cena_voti($id);
        $righe = '<p>Segna tutte le date che ti vanno bene.</p>';
        foreach (sc_cena_proposte($c) as $i => $q) {
            $chi = isset($v[$q]) ? $v[$q] : array();
            $righe .= '<label class="sc-data"><input type="checkbox" name="voto[]" value="' . $i . '"' . checked(isset($chi[$io]), true, false) . '><span><strong>' . esc_html(sc_quando_testo($q)) . '</strong><br>' . (count($chi) ? count($chi) . ': ' . esc_html(implode(', ', $chi)) : 'ancora nessuno') . '</span></label>';
        }
        $h .= sc_cena_form('voti', $id, $righe . '<button type="submit" class="sc-pieno">Salva le mie date</button>');
        if (sc_cena_mia($c)) {
            $o = '';
            foreach (sc_cena_proposte($c) as $i => $q) $o .= '<option value="' . $i . '">' . esc_html(sc_quando_testo($q)) . ' (' . (isset($v[$q]) ? count($v[$q]) : 0) . ')</option>';
            $h .= '<details><summary>Scegli la data definitiva</summary>' . sc_cena_form('conferma', $id, '<label for="sc-s' . $id . '">Data</label><select id="sc-s' . $id . '" name="scelta">' . $o . '</select><p>Il gruppo viene avvisato e chi ha votato questa data risulta già presente.</p><button type="submit" class="sc-pieno">Conferma la data</button>') . '</details>';
        }
    } else {
        global $wpdb;
        list($p, $n) = sc_cena_presenze($id);
        $m = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sc_tab('presenze') . ' WHERE cena=%d AND utente=%d', $id, $io));
        $osp = '';
        for ($i = 0; $i <= 5; $i++) $osp .= '<option value="' . $i . '"' . selected($m ? (int) $m->ospiti : 0, $i, false) . '>' . ($i ? 'e porto ' . $i . ($i > 1 ? ' persone' : ' persona') : 'vengo da solo') . '</option>';
        $b = '';
        foreach (sc_risposte() as $k => $r) $b .= '<button type="submit" name="risposta" value="' . $k . '" aria-pressed="' . ($m && $m->risposta === $k ? 'true' : 'false') . '">' . $r[0] . ' ' . $r[1] . '</button>';
        $h .= sc_cena_form('risposta', $id, '<select name="ospiti" aria-label="Quanti ospiti porti">' . $osp . '</select><div class="sc-risposte">' . $b . '</div>');
        foreach (sc_risposte() as $k => $r) if ($p[$k]) $h .= '<p class="sc-cena-chi">' . $r[0] . ' <strong>' . ($k === 'si' ? $n : count($p[$k])) . '</strong> ' . esc_html(implode(', ', $p[$k])) . '</p>';
        $h .= '<p><a href="' . esc_url(add_query_arg('sc_ics', $id, sc_url_cene())) . '">Aggiungi al calendario</a></p>';
    }
    $h .= '<p class="sc-cena-autore">Proposta da ' . esc_html(sc_nome_utente($c->autore)) . '</p>';
    if (sc_cena_mia($c)) $h .= '<details><summary>Modifica o annulla</summary>' . sc_cena_form('modifica', $id, sc_cena_campi($c) . ($c->quando !== '' ? '<label for="sc-q' . $id . '">Quando</label><input type="datetime-local" id="sc-q' . $id . '" name="quando" required value="' . esc_attr(str_replace(' ', 'T', $c->quando)) . '">' : '') . '<button type="submit" class="sc-pieno">Salva</button>')
        . sc_cena_form('annulla', $id, '<button type="submit" class="sc-rosso" onclick="return confirm(\'Annullo la cena e avviso il gruppo?\')">Annulla la cena</button>') . '</details>';
    return $h . '</article>';
}

function sc_cene_divise() {
    global $wpdb;
    $r = array(array(), array());
    foreach ($wpdb->get_results('SELECT * FROM ' . sc_tab('cene') . " WHERE stato='attiva' ORDER BY id DESC LIMIT 100") as $c) $r[sc_cena_passata($c) ? 1 : 0][] = $c;
    $q = function ($c) { $p = sc_cena_proposte($c); return $c->quando !== '' ? $c->quando : ($p ? min($p) : ''); };
    usort($r[0], function ($a, $b) use ($q) { return strcmp($q($a), $q($b)); });
    $r[1] = array_filter($r[1], function ($c) { return $c->quando !== ''; });
    usort($r[1], function ($a, $b) { return strcmp($b->quando, $a->quando); });
    return $r;
}

add_shortcode('sc_cene', function () {
    $h = '<div class="sc-home sc-pagina sc-cene alignfull" id="cene"><div class="sc-sezione"><h1>Cene di classe</h1><p class="sc-motto">Chi manca, paga.</p>';
    if (!sc_tg_pronto() && !sc_membro()) return $h . '<p>In arrivo.</p></div></div>';
    if (!sc_membro()) return $h . sc_riquadro_accesso('Per vedere le cene entra con il tuo Telegram: basta essere nel gruppo della classe.') . '</div></div>';
    $avvisi = array('nuova' => 'Cena proposta: il gruppo è stato avvisato.', 'risposta' => 'Risposta salvata.', 'voti' => 'Date salvate.', 'conferma' => 'Data confermata: il gruppo è stato avvisato.', 'modifica' => 'Modifica salvata.', 'annulla' => 'Cena annullata.',
        'manca' => 'Servono un titolo e almeno una data futura.', 'piano' => 'Hai appena proposto una cena: aspetta qualche secondo.', 'scaduto' => 'La pagina era aperta da troppo tempo: riprova.', 'permesso' => 'Può farlo solo chi ha proposto la cena.', 'chiusa' => 'Questa cena non è più aperta.', 'errore' => 'Non ha funzionato: riprova.');
    $e = isset($_GET['fatto']) && is_string($_GET['fatto']) ? $_GET['fatto'] : '';
    if (isset($avvisi[$e])) $h .= '<p class="sc-avviso" role="status">' . esc_html($avvisi[$e]) . '</p>';
    list($prossime, $passate) = sc_cene_divise();
    if (!$prossime) $h .= '<p>Nessuna cena in programma. Qualcuno deve pur cominciare!</p>';
    foreach ($prossime as $c) $h .= sc_cena_scheda($c);
    $min = (new DateTime('now', new DateTimeZone('Europe/Rome')))->format('Y-m-d\TH:i');
    $date = '<label for="sc-d0">Quando</label><input type="datetime-local" id="sc-d0" name="date[]" min="' . $min . '" required>';
    $altre = '';
    for ($i = 1; $i < 5; $i++) $altre .= '<input type="datetime-local" name="date[]" min="' . $min . '" aria-label="Altra data ' . $i . '">';
    $h .= '<details class="sc-proponi"' . ($prossime ? '' : ' open') . '><summary>🍕 Proponi una cena</summary>' . sc_cena_form('nuova', 0, sc_cena_campi() . $date . '<details class="sc-altre"><summary>Aggiungi altre date da votare</summary>' . $altre . '</details><button type="submit" class="sc-pieno">Proponi al gruppo</button>') . '</details>';
    if ($passate) {
        $h .= '<h2>Le cene passate</h2>';
        foreach ($passate as $c) { list($p, $n) = sc_cena_presenze($c->id); $h .= '<p class="sc-passata"><strong>' . esc_html(sc_dec_emoji($c->titolo)) . '</strong><br>' . esc_html(sc_quando_testo($c->quando)) . ($c->posto !== '' ? ' · ' . esc_html(sc_dec_emoji($c->posto)) : '') . ($p['si'] ? '<br>In ' . $n . ': ' . esc_html(implode(', ', $p['si'])) : '') . '</p>'; }
    }
    return $h . '</div></div>';
});

/* Nella home, sopra gli album: la prossima cena, solo per chi e entrato */
function sc_cena_richiamo() {
    if (!is_front_page() || !sc_membro() || !get_page_by_path('cene')) return '';
    list($p) = sc_cene_divise();
    if (!$p) return '';
    $c = $p[0];
    return '<a class="sc-card sc-card-link sc-richiamo" href="' . esc_url(sc_url_cene()) . '"><h3>🍕 ' . esc_html(sc_dec_emoji($c->titolo)) . '</h3><p class="sc-data">' . esc_html($c->quando !== '' ? sc_quando_testo($c->quando) : 'Si vota la data') . '</p><span class="sc-apri">' . ($c->quando !== '' ? 'Ci sei?' : 'Vota') . ' →</span></a>';
}
