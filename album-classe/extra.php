<?php
if (!defined('ABSPATH')) exit;

/* ---------- Video ---------- */

function sc_video_id($s) {
    return preg_match('~(?:[?&]v=|youtu\.be/|/shorts/|/embed/|/live/)([\w-]{11})(?![\w-])~', $s, $m) ? $m[1] : '';
}

/* Una riga per video: link | titolo */
function sc_video_elenco() {
    $r = array();
    foreach (preg_split('/\R/', (string) get_option('sc_video', '')) as $riga) {
        $p = explode('|', $riga, 2);
        $id = sc_video_id($p[0]);
        if ($id) $r[] = array('id' => $id, 'titolo' => isset($p[1]) && trim($p[1]) !== '' ? trim($p[1]) : 'Video ' . (count($r) + 1));
    }
    return $r;
}

/* Al salvataggio tiene solo le righe valide e prova a leggere da YouTube i titoli mancanti */
function sc_video_salva($testo) {
    $out = array();
    $prova = true;
    foreach (preg_split('/\R/', sanitize_textarea_field((string) $testo)) as $riga) {
        $p = explode('|', $riga, 2);
        $id = sc_video_id($p[0]);
        if (!$id) continue;
        $url = 'https://www.youtube.com/watch?v=' . $id;
        $t = isset($p[1]) ? trim($p[1]) : '';
        if ($t === '' && $prova) {
            $x = wp_remote_get('https://www.youtube.com/oembed?format=json&url=' . rawurlencode($url), array('timeout' => 4));
            if (is_wp_error($x)) $prova = false;
            else {
                $d = json_decode(wp_remote_retrieve_body($x), true);
                if (!empty($d['title'])) $t = str_replace('|', '-', sanitize_text_field($d['title']));
            }
        }
        $out[] = $url . ($t !== '' ? ' | ' . $t : '');
    }
    return implode("\n", $out);
}

add_shortcode('sc_video', function () {
    $v = sc_video_elenco();
    $h = '<div class="sc-home sc-pagina alignfull"><div class="sc-sezione"><h1>Video</h1><p class="sc-motto">Premi play e torna indietro.</p>';
    if (!$v) return $h . '<p>' . (current_user_can('manage_options') ? 'Aggiungi i link in Impostazioni → Sito di classe.' : 'Video in arrivo.') . '</p></div></div>';
    $mini = function ($id) { return 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg'; };
    $h .= '<div class="sc-player" data-id="' . esc_attr($v[0]['id']) . '"><img alt="" src="' . esc_url($mini($v[0]['id'])) . '"><button type="button" class="sc-avvia" aria-label="Riproduci"><span aria-hidden="true">▶&#xFE0E;</span></button></div>'
        . '<p class="sc-titolo-video" aria-live="polite">' . esc_html($v[0]['titolo']) . '</p><div class="sc-video-lista">';
    foreach ($v as $i => $x) $h .= '<button type="button" aria-pressed="' . ($i ? 'false' : 'true') . '" data-id="' . esc_attr($x['id']) . '"><img loading="lazy" alt="" src="' . esc_url($mini($x['id'])) . '"><span>' . esc_html($x['titolo']) . '</span></button>';
    return $h . '</div></div></div>' . <<<'HTML'
<script>
(function(){var p=document.querySelector('.sc-player'),l=[].slice.call(document.querySelectorAll('.sc-video-lista button')),t=document.querySelector('.sc-titolo-video');
function via(id,n){var f=document.createElement('iframe');f.src='https://www.youtube-nocookie.com/embed/'+id+'?autoplay=1&playsinline=1&rel=0';f.title=n;f.allow='autoplay; encrypted-media; picture-in-picture; fullscreen';f.allowFullscreen=true;f.referrerPolicy='strict-origin-when-cross-origin';p.replaceChildren(f)}
p.querySelector('.sc-avvia').onclick=function(){via(p.dataset.id,t.textContent)};
l.forEach(function(b){b.onclick=function(){l.forEach(function(x){x.setAttribute('aria-pressed',x===b)});t.textContent=b.textContent;via(b.dataset.id,b.textContent);p.scrollIntoView({behavior:'smooth',block:'center'})}});
})();
</script>
HTML;
});

/* ---------- Guestbook: i messaggi sono normali commenti di WordPress, da approvare in Commenti ---------- */

add_action('template_redirect', function () {
    if (!isset($_POST['sc_gb']) || !is_page()) return;
    $post = get_queried_object();
    if (!has_shortcode($post->post_content, 'sc_guestbook') || post_password_required($post)) return;
    $torna = function ($esito) use ($post) { wp_safe_redirect(add_query_arg('esito', $esito, get_permalink($post)) . '#guestbook'); exit; };
    $campo = function ($k) { return isset($_POST[$k]) && is_string($_POST[$k]) ? wp_unslash($_POST[$k]) : ''; };
    if (!wp_verify_nonce($campo('sc_gb'), 'sc_guestbook')) $torna('scaduto');
    if ($campo('sito_web') !== '') $torna('ok');
    $nome = mb_substr(trim(sanitize_text_field($campo('nome'))), 0, 60);
    $testo = mb_substr(trim(sanitize_textarea_field($campo('messaggio'))), 0, 2000);
    if ($nome === '' || $testo === '') $torna('vuoto');
    /* Si pubblica subito. Aspetta solo chi non ha fatto l'accesso e scrive un link: e quasi sempre spam. */
    $attesa = !sc_membro() && preg_match('~https?:|www\.|\[url|\b[a-z0-9-]{2,}\.(com|net|org|info|ru|xyz|top|shop|online|site)\b~i', $nome . ' ' . $testo);
    add_filter('pre_comment_approved', function ($a) use ($attesa) { return $a === 'spam' || $a === 'trash' || is_wp_error($a) ? $a : ($attesa ? 0 : 1); }, 99);
    $r = wp_new_comment(wp_slash(array(
        'comment_post_ID' => $post->ID, 'comment_author' => $nome, 'comment_content' => $testo,
        'comment_author_email' => '', 'comment_author_url' => '', 'comment_type' => 'comment',
        'comment_parent' => 0, 'user_id' => get_current_user_id(),
    )), true);
    if (is_wp_error($r)) $torna('errore');
    $stato = wp_get_comment_status($r);
    if ($stato !== 'spam' && $stato !== 'trash') foreach (get_users(array('role' => 'administrator', 'fields' => 'ID')) as $id) {
        $k = (string) get_user_meta($id, 'sc_tg_chat', true);
        if ($k !== '' && (int) $id !== get_current_user_id()) sc_tg_manda($k, "✍️ $nome ha firmato il guestbook" . ($stato === 'approved' ? '' : ' (da approvare)') . ":\n\n" . mb_substr($testo, 0, 300) . "\n\n" . get_permalink($post), 4);
    }
    $torna($stato === 'approved' ? 'ok' : 'attesa');
});

add_shortcode('sc_guestbook', function () {
    $avvisi = array(
        'ok' => 'Grazie, la tua firma è qui sotto!',
        'attesa' => 'Grazie! Il messaggio comparirà dopo un controllo.',
        'vuoto' => 'Scrivi sia il nome sia il messaggio.',
        'scaduto' => 'La pagina era aperta da troppo tempo: riprova.',
        'errore' => 'Messaggio non salvato: aspetta qualche secondo e riprova. Se lo avevi già inviato, è un doppione.',
    );
    $e = isset($_GET['esito']) && is_string($_GET['esito']) ? $_GET['esito'] : '';
    $h = '<div class="sc-home sc-pagina sc-guestbook alignfull" id="guestbook"><div class="sc-sezione"><h1>Guestbook</h1><p class="sc-motto">Lascia un segno, come sul banco.</p>';
    if (isset($avvisi[$e])) $h .= '<p class="sc-avviso" role="status">' . esc_html($avvisi[$e]) . '</p>';
    $h .= '<form class="sc-modulo" method="post" action="' . esc_url(get_permalink()) . '">' . wp_nonce_field('sc_guestbook', 'sc_gb', false, false)
        . '<label for="sc-nome">Nome</label><input type="text" id="sc-nome" name="nome" maxlength="60" autocomplete="name" value="' . (sc_membro() ? esc_attr(sc_dec_emoji(wp_get_current_user()->display_name)) : '') . '" required>'
        . '<label for="sc-msg">Messaggio</label><textarea id="sc-msg" name="messaggio" rows="4" maxlength="2000" required></textarea>'
        . '<div class="sc-trappola" aria-hidden="true"><input type="text" name="sito_web" tabindex="-1" autocomplete="off"></div>'
        . '<button type="submit">Firma il guestbook</button></form>';
    $c = get_comments(array('post_id' => get_the_ID(), 'status' => 'approve', 'type' => 'comment', 'number' => 300));
    if (!$c) $h .= '<p>Ancora nessun messaggio: il primo può essere il tuo.</p>';
    foreach ($c as $x) $h .= '<div class="sc-messaggio"><strong>' . esc_html($x->comment_author) . '</strong><time>' . esc_html(get_comment_date('j F Y', $x)) . '</time><p>' . nl2br(esc_html($x->comment_content)) . '</p></div>';
    return $h . '</div></div>';
});

/* ---------- Impostazioni → Sito di classe ---------- */

add_action('admin_init', function () { register_setting('sc_classe', 'sc_video', array('type' => 'string', 'sanitize_callback' => 'sc_video_salva', 'default' => '')); });

add_action('admin_menu', function () {
    add_options_page('Sito di classe', 'Sito di classe', 'manage_options', 'sito-di-classe', function () { ?>
<div class="wrap"><h1>Sito di classe</h1>
<?php sc_aggiorna_impostazioni(); ?>
<form method="post" action="options.php"><?php settings_fields('sc_classe'); ?>
<h2><label for="sc_video">Video</label></h2>
<p>Un link YouTube per riga. Per scegliere il titolo: <code>link | Titolo</code></p>
<textarea id="sc_video" name="sc_video" rows="12" style="width:100%;font-size:16px"><?php echo esc_textarea(get_option('sc_video', '')); ?></textarea>
<?php submit_button('Salva i video'); ?></form>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sc_importa"><?php wp_nonce_field('sc_importa'); ?>
<p>Aggiunge all'elenco qui sopra i video della playlist usata nel vecchio sito. Poi togli le righe che non vuoi e salva.</p><?php submit_button('Importa dalla playlist', 'secondary'); ?></form>
<?php sc_scegli_video(); ?>
<?php if (isset($_GET['importati'])) { $n = (int) $_GET['importati'];
    echo '<div class="notice notice-' . ($n < 0 ? 'error' : 'success') . '"><p>' . ($n < 0 ? 'Il sito non riesce a leggere la playlist da YouTube: incolla i link a mano.' : 'Video aggiunti: ' . $n) . '</p></div>'; } ?>
<h2>Pagine</h2>
<?php foreach (array('video' => 'Video', 'cene' => 'Cene', 'guestbook' => 'Guestbook') as $slug => $t) { $p = get_page_by_path($slug);
    echo '<p>' . $t . ': ' . ($p ? '<a href="' . esc_url(get_permalink($p)) . '">apri la pagina</a>' : 'non ancora creata') . '</p>'; } ?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sc_pagine"><?php wp_nonce_field('sc_pagine'); submit_button('Crea le pagine mancanti e sistema il menu', 'secondary'); ?></form>
<hr><h2 id="sc-album">Album</h2>
<?php if (isset($_GET['album'])) echo '<div class="notice inline notice-success"><p>Album aggiornati.</p></div>'; ?>
<p>Togli la spunta agli album da nascondere. Le foto restano nelle cartelle e puoi rimetterli quando vuoi.</p>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sc_album_visibili"><?php wp_nonce_field('sc_album_visibili');
$visti = sc_album_elenco();
foreach (sc_album_tutti() as $c) echo '<p><label><input type="checkbox" name="visibili[]" value="' . md5($c) . '"' . checked(in_array($c, $visti, true), true, false) . '> ' . esc_html(sc_album_titolo($c)) . ' <span style="color:#646970">(' . esc_html($c) . ', ' . count(sc_album_foto($c)) . ' foto)</span></label></p>';
submit_button('Salva gli album', 'primary', 'salva_album', false); ?></form>
<?php sc_tg_impostazioni(); ?>
</div><?php });
});

add_action('admin_post_sc_pagine', function () {
    if (!current_user_can('manage_options')) wp_die('Non consentito');
    check_admin_referer('sc_pagine');
    foreach (array('video' => 'Video', 'cene' => 'Cene', 'guestbook' => 'Guestbook') as $slug => $t)
        if (!get_page_by_path($slug)) wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => $t, 'post_name' => $slug, 'comment_status' => 'closed',
            'post_content' => "<!-- wp:shortcode -->\n[sc_$slug]\n<!-- /wp:shortcode -->"));
    /* Le aggiunge anche ai menu dove c'e gia la pagina delle foto */
    $foto = url_to_postid(sc_url_foto());
    foreach ($foto ? wp_get_nav_menus() : array() as $menu) {
        $voci = array_map('intval', wp_list_pluck((array) wp_get_nav_menu_items($menu->term_id), 'object_id'));
        if (!in_array($foto, $voci, true)) continue;
        /* Home come prima voce, se non c'e gia */
        $ci = false; $vecchie = (array) wp_get_nav_menu_items($menu->term_id);
        foreach ($vecchie as $v) if (untrailingslashit($v->url) === untrailingslashit(home_url())) $ci = true;
        if (!$ci) {
            foreach ($vecchie as $v) wp_update_post(array('ID' => $v->ID, 'menu_order' => $v->menu_order + 1));
            wp_update_nav_menu_item($menu->term_id, 0, array('menu-item-title' => 'Home', 'menu-item-url' => home_url('/'), 'menu-item-type' => 'custom', 'menu-item-status' => 'publish', 'menu-item-position' => 1));
        }
        foreach (array('video', 'cene', 'guestbook') as $slug) {
            $p = get_page_by_path($slug);
            if ($p && !in_array((int) $p->ID, $voci, true)) wp_update_nav_menu_item($menu->term_id, 0, array('menu-item-object-id' => $p->ID, 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish'));
        }
    }
    wp_safe_redirect(admin_url('options-general.php?page=sito-di-classe'));
    exit;
});

/* Legge il feed pubblico della playlist (YouTube ne da al massimo 15 video) */
add_action('admin_post_sc_importa', function () {
    if (!current_user_can('manage_options')) wp_die('Non consentito');
    check_admin_referer('sc_importa');
    $n = -1;
    $x = wp_remote_get('https://www.youtube.com/feeds/videos.xml?playlist_id=PL5D24CA6300CC8DE7', array('timeout' => 10));
    if (!is_wp_error($x) && wp_remote_retrieve_response_code($x) === 200
        && preg_match_all('~<entry>.*?<yt:videoId>([\w-]{11})</yt:videoId>.*?<title>(.*?)</title>~s', wp_remote_retrieve_body($x), $m, PREG_SET_ORDER)) {
        $n = 0;
        $testo = (string) get_option('sc_video', '');
        foreach ($m as $v) {
            if (strpos($testo, $v[1]) !== false) continue;
            $testo .= "\nhttps://www.youtube.com/watch?v=" . $v[1] . ' | ' . str_replace(array('|', "\n"), array('-', ' '), html_entity_decode($v[2], ENT_QUOTES | ENT_XML1, 'UTF-8'));
            $n++;
        }
        update_option('sc_video', trim($testo));
    }
    wp_safe_redirect(admin_url('options-general.php?page=sito-di-classe&importati=' . $n));
    exit;
});

/* ---------- Scelta tra tutti i video del canale ---------- */

function sc_ajax_controllo() {
    if (!current_user_can('manage_options') || !check_ajax_referer('sc_scegli', 'n', false)) wp_send_json_error(null, 403);
}

/* Titoli di al massimo 10 video per volta */
add_action('wp_ajax_sc_titoli', function () {
    sc_ajax_controllo();
    $ids = isset($_POST['ids']) && is_string($_POST['ids']) ? explode(',', $_POST['ids']) : array();
    $r = array();
    foreach (array_slice($ids, 0, 10) as $id) {
        if (!preg_match('/^[\w-]{11}$/', $id)) continue;
        $x = wp_remote_get('https://www.youtube.com/oembed?format=json&url=' . rawurlencode('https://www.youtube.com/watch?v=' . $id), array('timeout' => 4));
        if (is_wp_error($x)) break;
        $d = json_decode(wp_remote_retrieve_body($x), true);
        if (!empty($d['title'])) $r[$id] = str_replace('|', '-', sanitize_text_field($d['title']));
    }
    wp_send_json_success((object) $r);
});

/* Riserva: gli ultimi 15 del canale dal feed pubblico */
add_action('wp_ajax_sc_ultimi', function () {
    sc_ajax_controllo();
    $x = wp_remote_get('https://www.youtube.com/feeds/videos.xml?channel_id=UCyt6dsAITxLtjrxwP8-IQDw', array('timeout' => 10));
    if (is_wp_error($x) || !preg_match_all('~<yt:videoId>([\w-]{11})</yt:videoId>~', wp_remote_retrieve_body($x), $m)) wp_send_json_error();
    wp_send_json_success(array_values(array_unique($m[1])));
});

function sc_scegli_video() { ?>
<div id="sc-scegli" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-n="<?php echo esc_attr(wp_create_nonce('sc_scegli')); ?>">
<h2>Scegli dal canale</h2>
<p>Mostra i video pubblici di @morgan090. Spunta quelli da aggiungere.</p>
<p><button type="button" class="button button-secondary" id="sc-tutti">Mostra tutti i video</button></p>
<p id="sc-stato" role="status"></p>
<div style="width:320px;max-width:100%;height:200px;display:none" id="sc-yt-box"><div id="sc-yt"></div></div>
<div id="sc-pannello" style="display:none">
<p><label for="sc-cerca">Cerca nel titolo</label><br><input type="search" id="sc-cerca" style="width:100%;max-width:420px;font-size:16px" placeholder="es. Lulù"></p>
<p><button type="button" class="button" id="sc-spunta">Spunta quelli visibili</button> <button type="button" class="button button-primary" id="sc-aggiungi">Aggiungi e salva</button></p>
<div id="sc-lista" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:14px;max-width:1000px"></div>
</div></div>
<script>
(function(){
var q=function(i){return document.getElementById(i)},box=q('sc-scegli'),stato=q('sc-stato'),area=q('sc_video'),tasto=q('sc-tutti'),fatto=false,video=[];
function dire(t){stato.textContent=t}
function norma(t){return t.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase()}
function ajax(a,d){var f=new FormData();f.append('action',a);f.append('n',box.dataset.n);for(var k in d||{})f.append(k,d[k]);
return fetch(box.dataset.ajax,{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){if(!j.success)throw 0;return j.data})}
function mostra(ids,nota){if(fatto)return;fatto=true;q('sc-yt-box').style.display='none';q('sc-pannello').style.display='';
ids.forEach(function(id){var l=document.createElement('label'),c=document.createElement('input'),i=document.createElement('img'),s=document.createElement('span');
l.style.cssText='display:block;font-size:14px;line-height:1.35';c.type='checkbox';c.style.margin='6px 6px 0 0';i.src='https://i.ytimg.com/vi/'+id+'/mqdefault.jpg';i.alt='';i.loading='lazy';i.style.cssText='display:block;width:100%;aspect-ratio:16/9;object-fit:cover;border-radius:8px';
if(area.value.indexOf(id)>=0){c.checked=true;c.disabled=true;s.textContent='(già in elenco)'}
l.append(i,c,s);q('sc-lista').append(l);video.push({id:id,t:'',l:l,c:c,s:s})});
var n=0;(function titoli(){if(n>=ids.length){dire(ids.length+' video trovati.'+nota);return}
dire('Leggo i titoli: '+n+' di '+ids.length+'…');var g=ids.slice(n,n+10);n+=10;
ajax('sc_titoli',{ids:g.join(',')}).then(function(d){video.forEach(function(v){if(d[v.id]){v.t=d[v.id];v.s.textContent=v.t+(v.c.disabled?' (già in elenco)':'')}});filtra()}).catch(function(){}).then(titoli)})()}
function riserva(){if(fatto)return;dire('Provo in un altro modo…');ajax('sc_ultimi').then(function(d){mostra(d,' Sono solo i più recenti: per gli altri incolla i link in alto.')}).catch(function(){dire('Non riesco a leggere il canale. Incolla i link in alto, uno per riga.');tasto.disabled=false})}
function filtra(){var t=norma(q('sc-cerca').value.trim());video.forEach(function(v){v.l.style.display=norma(v.t).indexOf(t)<0?'none':'block'})}
tasto.onclick=function(){tasto.disabled=true;dire('Leggo il canale…');q('sc-yt-box').style.display='';
var giri=0,pl,timer;
window.onYouTubeIframeAPIReady=function(){pl=new YT.Player('sc-yt',{width:320,height:200,playerVars:{listType:'playlist',list:'UUyt6dsAITxLtjrxwP8-IQDw'},events:{onReady:function(){pl.cuePlaylist({listType:'playlist',list:'UUyt6dsAITxLtjrxwP8-IQDw'})}}})};
timer=setInterval(function(){var l=null;try{l=pl&&pl.getPlaylist&&pl.getPlaylist()}catch(e){}
if(l&&l.length){clearInterval(timer);mostra(l.slice(),l.length>=200?' YouTube ne mostra al massimo 200.':'')}else if(++giri>30){clearInterval(timer);riserva()}},500);
if(window.YT&&YT.Player)window.onYouTubeIframeAPIReady();else{var s=document.createElement('script');s.src='https://www.youtube.com/iframe_api';s.onerror=function(){clearInterval(timer);riserva()};document.head.append(s)}};
q('sc-cerca').oninput=filtra;
q('sc-spunta').onclick=function(){video.forEach(function(v){if(!v.c.disabled&&v.l.style.display!=='none')v.c.checked=true})};
q('sc-aggiungi').onclick=function(){var r=video.filter(function(v){return v.c.checked&&!v.c.disabled}).map(function(v){return 'https://www.youtube.com/watch?v='+v.id+(v.t?' | '+v.t:'')});
if(!r.length){dire('Spunta almeno un video.');return}
area.value=(area.value.trim()+'\n'+r.join('\n')).trim();dire('Salvo…');HTMLFormElement.prototype.submit.call(area.form)};
})();
</script>
<?php }

add_action('admin_post_sc_album_visibili', function () {
    if (!current_user_can('manage_options')) wp_die('Non consentito');
    check_admin_referer('sc_album_visibili');
    $si = isset($_POST['visibili']) && is_array($_POST['visibili']) ? array_filter($_POST['visibili'], 'is_string') : array();
    update_option('sc_nascosti', array_values(array_diff(array_map('md5', sc_album_tutti()), $si)));
    wp_safe_redirect(admin_url('options-general.php?page=sito-di-classe&album=ok#sc-album'));
    exit;
});

/* ---------- Collegamenti alle pagine nel pie di pagina ---------- */

add_action('wp_footer', function () {
    $h = '<a href="' . esc_url(home_url('/')) . '"' . (is_front_page() ? ' aria-current="page"' : '') . '>Home</a>';
    foreach (array('foto', 'video', 'cene', 'guestbook') as $slug) {
        $p = get_page_by_path($slug);
        if ($p && $p->post_status === 'publish') $h .= '<a href="' . esc_url(get_permalink($p)) . '"' . (is_page($p->ID) ? ' aria-current="page"' : '') . '>' . esc_html(get_the_title($p)) . '</a>';
    }
    $pr = (int) get_option('wp_page_for_privacy_policy');
    if ($pr && get_post_status($pr) === 'publish') $h .= '<a href="' . esc_url(get_permalink($pr)) . '"' . (is_page($pr) ? ' aria-current="page"' : '') . '>Privacy</a>';
    echo '<nav class="sc-piede" aria-label="Pagine del sito">' . $h . '</nav><script>(function(){var f=document.getElementById("footer"),n=document.querySelector(".sc-piede");if(f&&n)f.prepend(n)})();</script>';
}, 5);

/* ---------- [sc_privacy telegram="nomeutente"] ---------- */

add_shortcode('sc_privacy', function ($a) {
    $a = shortcode_atts(array('telegram' => ''), $a);
    $u = ltrim(trim($a['telegram']), '@');
    $chi = preg_match('/^\w{4,32}$/', $u) ? 'a Morgan su Telegram: <a href="https://t.me/' . $u . '">@' . $u . '</a>' : 'a Morgan nel gruppo Telegram della classe';
    $sezioni = array(
        'Vuoi togliere qualcosa?' => array('Se una foto, un video o un commento non ti va, scrivi ' . $chi . '. Viene tolto, senza bisogno di spiegare perché. Puoi anche chiedere quali dati ci sono su di te, correggerli o far cancellare il tuo accesso.'),
        'Che cosa salva il sito' => array(
            'Se entri con Telegram: il nome che usi lì e il codice numerico del tuo account, che serve a riconoscerti e a mandarti le notifiche. Il numero di telefono non viene chiesto né salvato.',
            'I tuoi commenti e le tue reazioni alle foto, con la data. I commenti puoi eliminarli da solo.',
            'Le cene che proponi, le date che voti e se ci sarai, anche quando rispondi dai pulsanti in Telegram.',
            'Le firme del guestbook: nome, messaggio, data e indirizzo IP, che serve contro lo spam e non viene mostrato.' . (class_exists('Akismet') && get_option('wordpress_api_key') ? ' I messaggi vengono controllati dal servizio antispam Akismet.' : ''),
        ),
        'Chi può vedere' => array(
            sc_privato() ? 'Foto, commenti, reazioni e cene: solo chi è nel gruppo Telegram della classe e ha fatto l\'accesso.' : 'Le foto sono visibili a chi visita il sito. Commenti e reazioni solo a chi ha fatto l\'accesso.',
            'Video e guestbook: chiunque visiti il sito. Nel guestbook non scrivere dati personali tuoi o di altri.',
        ),
        'Cookie e servizi esterni' => array(
            'Il sito usa i cookie che servono a tenerti collegato: durano un anno. I pulsanti nei messaggi privati del bot fanno entrare direttamente: non inoltrarli.',
            'Accesso e notifiche passano da Telegram. ' . (sc_topic() ? 'Commenti e reazioni vengono scritti anche nel gruppo della classe; tag e risposte arrivano in privato agli interessati.' : 'Il testo dei nuovi commenti viene inviato in privato a chi segue la stessa foto.') . ' Per non ricevere più messaggi privati, blocca il bot.',
            'Le miniature dei video arrivano da YouTube, e il video parte solo quando lo tocchi. Il sito è ospitato da Altervista. Questi servizi seguono le proprie regole sulla privacy.',
        ),
        'Per quanto tempo' => array('Finché il sito resta online, o finché non chiedi di togliere i tuoi dati.'),
    );
    $h = '<div class="sc-home sc-pagina sc-privacy alignfull"><div class="sc-sezione"><h1>Privacy</h1><p class="sc-motto">In breve: questo è il sito di una classe, non vende niente e non fa pubblicità con i tuoi dati.</p>';
    foreach ($sezioni as $t => $righe) {
        $h .= '<h2>' . esc_html($t) . '</h2>';
        foreach ($righe as $r) $h .= '<p>' . $r . '</p>';
    }
    return $h . '</div></div>';
});
