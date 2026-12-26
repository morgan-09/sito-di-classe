(function(){
var v=document.querySelector('.sc-visore'),l=[].slice.call(document.querySelectorAll('.sc-miniature a')),g=v.querySelector('.sc-grande'),n=0,x=null,padre=0,giro=0,q=function(s){return v.querySelector(s)},soc=v.dataset.ajax;
if(!v.showModal)return;
function m(i){n=(i+l.length)%l.length;g.src=l[n].href;g.alt=l[n].querySelector('img').alt;q('.sc-conta').textContent=(n+1)+' / '+l.length;if(soc){rispondi(0);q('.sc-lista-commenti').textContent='';q('.sc-num').textContent='';reazioni({},'');api('sc_stato')}}
function apri(i){m(i);if(!v.open)v.showModal()}
l.forEach(function(a,i){a.addEventListener('click',function(e){e.preventDefault();e.stopPropagation();apri(i)})});
q('.sc-x').onclick=function(){v.close()};q('.sc-prec').onclick=function(){m(n-1)};q('.sc-succ').onclick=function(){m(n+1)};
var palco=q('.sc-palco');
palco.addEventListener('click',function(e){if(e.target===palco)v.close()});
v.addEventListener('keydown',function(e){if(/TEXTAREA|INPUT/.test(e.target.tagName))return;if(e.key==='ArrowLeft')m(n-1);if(e.key==='ArrowRight')m(n+1)});
palco.addEventListener('touchstart',function(e){x=e.touches.length===1?e.touches[0].clientX:null},{passive:true});
palco.addEventListener('touchend',function(e){if(x===null)return;var d=e.changedTouches[0].clientX-x;x=null;if(Math.abs(d)>50)m(d<0?n+1:n-1)});
if(!soc)return;
function el(t,c,s){var e=document.createElement(t);if(c)e.className=c;if(s)e.textContent=s;return e}
function api(a,d){var k=++giro,i=n,f=new FormData();f.append('action',a);f.append('n',v.dataset.n);f.append('f',l[i].dataset.f);for(var y in d||{})f.append(y,d[y]);
var st=new AbortController(),tm=setTimeout(function(){st.abort()},20000);
return fetch(soc,{method:'POST',body:f,credentials:'same-origin',signal:st.signal}).then(function(r){return r.json()}).finally(function(){clearTimeout(tm)}).then(function(r){if(!r.success)throw r.data;badge(i,r.data);if(k===giro)disegna(r.data)})
.catch(function(e){if(k===giro)avviso(e==='piano'?'Aspetta qualche secondo e riprova.':e==='accesso'?'Sessione scaduta: ricarica la pagina.':a==='sc_commenta'?'Il sito non risponde. Riprova: non verrà pubblicato due volte.':'Non riesco a collegarmi: riprova.');if(a==='sc_commenta')throw e})}
function avviso(t){q('.sc-nota').textContent=t}
function badge(i,d){l[i].querySelectorAll('.sc-bolla').forEach(function(b){b.remove()});var e=[],n=0;v.querySelectorAll('.sc-reazioni button').forEach(function(b){var q=(d.reazioni[b.dataset.t]||[]).length;if(q){n+=q;e.push([q,b.dataset.e])}});
e.sort(function(a,b){return b[0]-a[0]});if(n)l[i].append(el('span','sc-bolla sc-bolla-r',e.slice(0,3).map(function(x){return x[1]}).join('')+(n>1?' '+n:'')));if(d.commenti.length)l[i].append(el('span','sc-bolla sc-bolla-c','💬 '+d.commenti.length))}
var attesaAvviso;
function avvisa(){clearTimeout(attesaAvviso);attesaAvviso=0;var f=new FormData();f.append('action','sc_avvisa');f.append('n',v.dataset.n);fetch(soc,{method:'POST',body:f,credentials:'same-origin',keepalive:true}).catch(function(){})}
function avvisaTraPoco(){clearTimeout(attesaAvviso);attesaAvviso=setTimeout(avvisa,5000)}
document.addEventListener('visibilitychange',function(){if(document.hidden&&attesaAvviso)avvisa()});
function rispondi(id,nome){padre=id;q('.sc-a').textContent=id?'Rispondi a '+nome+'  ×':'';q('.sc-a').hidden=!id;if(id)q('textarea').focus()}
function reazioni(r,mia){var chi=[];v.querySelectorAll('.sc-reazioni button').forEach(function(b){var n=r[b.dataset.t]||[];b.setAttribute('aria-pressed',b.dataset.t===mia);b.querySelector('b').textContent=n.length||'';if(n.length)chi.push(b.dataset.e+' '+n.join(', '))});q('.sc-chi').textContent=chi.join('   ')}
function disegna(d){avviso('');reazioni(d.reazioni,d.mia);q('.sc-num').textContent=d.commenti.length||'';
var li=q('.sc-lista-commenti');li.textContent='';if(!d.commenti.length)li.append(el('p','sc-vuoto','Nessun commento: scrivi il primo.'));
function corpo(o){var p=el('p'),r=/@\[(\d+)\]/g,i=0,k;while((k=r.exec(o.testo))){p.append(o.testo.slice(i,k.index),el('span','sc-tag','@'+(o.tag[k[1]]||'?')));i=r.lastIndex}p.append(o.testo.slice(i));return p}
function riga(o,sotto){var r=el('div','sc-commento'+(sotto?' sc-sotto':'')),t=el('div','sc-corpo');r.append(el('span','sc-tondo',(o.nome.trim()[0]||'?').toUpperCase()),t);t.append(el('strong','',o.nome),corpo(o));
var a=el('div','sc-azioni'),b=el('button','','Rispondi');a.append(el('time','',o.data),b);b.type='button';b.onclick=function(){rispondi(o.id,o.nome)};
if(o.mio){var z=el('button','','Elimina');z.type='button';z.onclick=function(){if(z.dataset.si)api('sc_elimina',{id:o.id});else{z.dataset.si=1;z.textContent='Tocca ancora per eliminare'}};a.append(z)}t.append(a);li.append(r)}
d.commenti.forEach(function(o){if(o.padre)return;riga(o);d.commenti.forEach(function(p){if(p.padre===o.id)riga(p,true)})})}
v.querySelectorAll('.sc-reazioni button').forEach(function(b){b.onclick=function(){api('sc_piace',{t:b.dataset.t}).then(avvisaTraPoco)}});
q('.sc-apri-commenti').onclick=function(){var a=v.classList.toggle('sc-con-commenti');this.setAttribute('aria-expanded',a)};
q('.sc-a').onclick=function(){rispondi(0)};
var campo=q('textarea'),sug=q('.sc-suggeriti'),membri=JSON.parse(v.dataset.membri||'[]'),scelti=[];
function norma(t){return t.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase()}
function suggerisci(){var fin=campo.selectionStart,k=/(^|\s)@([^\s@]{0,30})$/.exec(campo.value.slice(0,fin));sug.textContent='';sug.hidden=true;if(!k)return;var c=norma(k[2]);
var t=membri.filter(function(u){return norma(u[1]).split(/\s+/).some(function(w){return w.indexOf(c)===0})});
if(!t.length&&c==='')sug.append(el('span','sc-vuoto','Ancora nessuno da taggare: serve almeno un accesso al sito.'));
t.forEach(function(u){var b=el('button','',u[1]);b.type='button';b.onpointerdown=function(e){e.preventDefault()};b.onclick=function(){var da=fin-k[2].length-1,s='@'+u[1]+' ';campo.value=campo.value.slice(0,da)+s+campo.value.slice(fin);campo.focus();campo.setSelectionRange(da+s.length,da+s.length);scelti.push(u[0]);sug.hidden=true};sug.append(b)});sug.hidden=!sug.childNodes.length}
function alza(){campo.style.height='46px';campo.style.height=Math.min(campo.scrollHeight+2,130)+'px'}
campo.addEventListener('input',alza);campo.addEventListener('input',suggerisci);campo.addEventListener('click',suggerisci);
var vv=window.visualViewport;
function adatta(){if(!v.open)return;var su=vv.height<window.innerHeight*.8&&document.activeElement===campo;v.classList.toggle('sc-tastiera',su);v.style.height=su?vv.height+'px':'';v.style.top=su?vv.offsetTop+'px':''}
if(vv){vv.addEventListener('resize',adatta);vv.addEventListener('scroll',adatta);campo.addEventListener('blur',function(){setTimeout(adatta,100)})}
v.addEventListener('close',function(){v.classList.remove('sc-tastiera');v.style.height=v.style.top=''});
q('form').onsubmit=function(e){e.preventDefault();var t=q('textarea'),b=q('form button[type=submit]');if(!t.value.trim())return;b.disabled=true;b.textContent='Invio…';avviso('');api('sc_commenta',{testo:t.value,padre:padre,tag:scelti.join(',')}).then(function(){t.value='';scelti=[];sug.hidden=true;rispondi(0);alza();avvisa()}).catch(function(){}).then(function(){b.disabled=false;b.textContent='Invia'})};
var voluta=v.dataset.apri;if(voluta)l.forEach(function(a,i){if(a.dataset.f===voluta){v.classList.add('sc-con-commenti');q('.sc-apri-commenti').setAttribute('aria-expanded',true);apri(i)}});
})();
