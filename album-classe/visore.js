(function(){
var v=document.querySelector('.sc-visore'),l=[].slice.call(document.querySelectorAll('.sc-miniature a')),g=v.querySelector('.sc-grande'),n=0,padre=0,giro=0,q=function(s){return v.querySelector(s)},soc=v.dataset.ajax;
if(!v.showModal)return;
function m(i){azzera();v.scrollTop=0;n=(i+l.length)%l.length;g.src=l[n].href;g.alt=l[n].querySelector('img').alt;q('.sc-conta').textContent=(n+1)+' / '+l.length;if(soc){rispondi(0);q('.sc-lista-commenti').textContent='';reazioni({},'');api('sc_stato')}}
g.addEventListener('load',function(){if(g.naturalWidth)v.style.setProperty('--r',g.naturalWidth/g.naturalHeight)});
function apri(i){m(i);if(!v.open)v.showModal()}
l.forEach(function(a,i){a.addEventListener('click',function(e){e.preventDefault();e.stopPropagation();apri(i)})});
q('.sc-x').onclick=function(){if(pieno())tutta(false);else v.close()};q('.sc-prec').onclick=function(){m(n-1)};q('.sc-succ').onclick=function(){m(n+1)};
var palco=q('.sc-palco');
v.addEventListener('keydown',function(e){if(/TEXTAREA|INPUT/.test(e.target.tagName))return;if(e.key==='ArrowLeft')m(n-1);if(e.key==='ArrowRight')m(n+1)});
/* Tocco: tutto schermo. Due dita o doppio tocco: ingrandisce. Un dito: sposta la foto o passa alla successiva. */
var z=1,tx=0,ty=0,dita=new Map(),inizio=null,mosso=false,ultimo=0,attesaTocco=0,aiuto=q('.sc-aiuto');
function pieno(){return v.classList.contains('sc-tutta')}
function limita(){var W=palco.clientWidth,H=palco.clientHeight,k=g.naturalWidth?Math.min(W/g.naturalWidth,H/g.naturalHeight):1,mx=Math.max(0,((g.naturalWidth||W)*k*z-W)/2),my=Math.max(0,((g.naturalHeight||H)*k*z-H)/2);tx=Math.max(-mx,Math.min(mx,tx));ty=Math.max(-my,Math.min(my,ty))}
function mostraZoom(dolce){limita();g.style.transition=dolce?'transform .2s':'none';g.style.transform=z===1?'':'translate('+tx+'px,'+ty+'px) scale('+z+')'}
function zooma(nz,cx,cy,dolce){nz=Math.max(1,Math.min(6,nz));var r=palco.getBoundingClientRect(),px=cx-r.left-r.width/2,py=cy-r.top-r.height/2;tx=px-(px-tx)*nz/z;ty=py-(py-ty)*nz/z;z=nz;if(z===1)tx=ty=0;mostraZoom(dolce)}
function azzera(){z=1;tx=ty=0;mostraZoom(false)}
var salvo=0;
function tutta(si){if(si&&!pieno())salvo=v.scrollTop;if(si&&document.activeElement&&/TEXTAREA/.test(document.activeElement.tagName))document.activeElement.blur();var era=pieno();v.classList.toggle('sc-tutta',si);if(era&&!si)v.scrollTop=salvo;azzera();if(si&&aiuto){aiuto.classList.remove('sc-via');clearTimeout(aiuto.t);aiuto.t=setTimeout(function(){aiuto.classList.add('sc-via')},2500)}}
function centro(){var a=Array.from(dita.values());return{x:(a[0].x+a[1].x)/2,y:(a[0].y+a[1].y)/2,d:Math.hypot(a[0].x-a[1].x,a[0].y-a[1].y)||1}}
palco.addEventListener('pointerdown',function(e){if(e.target.closest('button')||(e.pointerType==='mouse'&&e.button))return;try{palco.setPointerCapture(e.pointerId)}catch(_){}
dita.set(e.pointerId,{x:e.clientX,y:e.clientY});if(dita.size===1){mosso=false;inizio={x:e.clientX,y:e.clientY,t:Date.now()}}else{mosso=true;inizio=null}});
palco.addEventListener('pointermove',function(e){var d=dita.get(e.pointerId);if(!d)return;var dx=e.clientX-d.x,dy=e.clientY-d.y;
if(dita.size===2){var a=centro();d.x=e.clientX;d.y=e.clientY;var b=centro();if(!pieno())tutta(true);tx+=b.x-a.x;ty+=b.y-a.y;zooma(z*b.d/a.d,b.x,b.y);return}
d.x=e.clientX;d.y=e.clientY;if(inizio&&Math.hypot(e.clientX-inizio.x,e.clientY-inizio.y)>10)mosso=true;if(z>1&&mosso){tx+=dx;ty+=dy;mostraZoom(false)}});
function lascia(e){if(!dita.has(e.pointerId))return;dita.delete(e.pointerId);var s=inizio;if(dita.size)return;inizio=null;if(e.type==='pointercancel'||!s)return;
var dx=e.clientX-s.x,dy=e.clientY-s.y;
if(mosso){if(z===1&&Math.abs(dx)>50&&Math.abs(dx)>Math.abs(dy))m(dx<0?n+1:n-1);return}
if(Date.now()-s.t>600)return;
if(!pieno()){tutta(true);ultimo=0;return}
var ora=Date.now();clearTimeout(attesaTocco);
if(ora-ultimo<300){ultimo=0;zooma(z>1?1:2.5,e.clientX,e.clientY,true)}else{ultimo=ora;attesaTocco=setTimeout(function(){tutta(false)},310)}}
palco.addEventListener('pointerup',lascia);palco.addEventListener('pointercancel',lascia);
palco.addEventListener('wheel',function(e){if(!pieno())return;e.preventDefault();zooma(z*(e.deltaY<0?1.2:1/1.2),e.clientX,e.clientY)},{passive:false});
g.addEventListener('dragstart',function(e){e.preventDefault()});window.addEventListener('resize',function(){if(z>1)mostraZoom(false)});
v.addEventListener('cancel',function(e){if(pieno()){e.preventDefault();tutta(false)}});v.addEventListener('close',function(){clearTimeout(attesaTocco);dita.clear();tutta(false)});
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
/* 26/12/2026 19:20 -> 26/12, 19:20 se e di quest'anno */
function quando(s){var k=/^(\d\d\/\d\d)\/(\d{4}) (.+)$/.exec(s);return k?(+k[2]===new Date().getFullYear()?k[1]:k[1]+'/'+k[2])+', '+k[3]:s}
function disegna(d){avviso('');reazioni(d.reazioni,d.mia);
var li=q('.sc-lista-commenti');li.textContent='';if(!d.commenti.length)li.append(el('p','sc-vuoto','Nessun commento: scrivi il primo.'));
function corpo(o){var p=el('p'),r=/@\[(\d+)\]/g,i=0,k;while((k=r.exec(o.testo))){p.append(o.testo.slice(i,k.index),el('span','sc-tag','@'+(o.tag[k[1]]||'?')));i=r.lastIndex}p.append(o.testo.slice(i));return p}
function riga(o,sotto){var r=el('div','sc-commento'+(sotto?' sc-sotto':''));r.dataset.id=o.id;var t=el('div','sc-corpo');r.append(t);var te=el('div','sc-firma');te.append(el('strong','',o.nome),el('time','',quando(o.data)));t.append(te,corpo(o));
var a=el('div','sc-azioni'),b=el('button','','Rispondi');a.append(b);b.type='button';b.onclick=function(){rispondi(o.id,o.nome)};
if(o.mio){var z=el('button','','Elimina');z.type='button';z.onclick=function(){if(z.dataset.si)api('sc_elimina',{id:o.id});else{z.dataset.si=1;z.textContent='Tocca ancora per eliminare'}};a.append(z)}t.append(a);li.append(r)}
d.commenti.forEach(function(o){if(o.padre)return;riga(o);d.commenti.forEach(function(p){if(p.padre===o.id)riga(p,true)})})}
v.querySelectorAll('.sc-reazioni button').forEach(function(b){b.onclick=function(){api('sc_piace',{t:b.dataset.t}).then(avvisaTraPoco)}});
q('.sc-a').onclick=function(){rispondi(0)};
var campo=q('textarea'),sug=q('.sc-suggeriti'),membri=JSON.parse(v.dataset.membri||'[]'),scelti=[];
function norma(t){return t.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase()}
function suggerisci(){var fin=campo.selectionStart,k=/(^|\s)@([^\s@]{0,30})$/.exec(campo.value.slice(0,fin));sug.textContent='';sug.hidden=true;if(!k)return;var c=norma(k[2]);
var t=membri.filter(function(u){return norma(u[1]).split(/\s+/).some(function(w){return w.indexOf(c)===0})});
if(!t.length&&c==='')sug.append(el('span','sc-vuoto','Ancora nessuno da taggare: serve almeno un accesso al sito.'));
t.forEach(function(u){var b=el('button','',u[1]);b.type='button';b.onpointerdown=function(e){e.preventDefault()};b.onclick=function(){var da=fin-k[2].length-1,s='@'+u[1]+' ';campo.value=campo.value.slice(0,da)+s+campo.value.slice(fin);campo.focus();campo.setSelectionRange(da+s.length,da+s.length);scelti.push(u[0]);sug.hidden=true};sug.append(b)});sug.hidden=!sug.childNodes.length}
function alza(){campo.style.height='48px';campo.style.height=Math.min(campo.scrollHeight+2,130)+'px'}
campo.addEventListener('input',alza);campo.addEventListener('input',suggerisci);campo.addEventListener('click',suggerisci);
var vv=window.visualViewport;
function adatta(){if(!v.open)return;var su=vv.height<window.innerHeight*.8&&document.activeElement===campo,prima=v.classList.contains('sc-tastiera');v.classList.toggle('sc-tastiera',su);v.style.height=su?vv.height+'px':'';v.style.top=su?vv.offsetTop+'px':'';if(su&&!prima){if(padre)vedi(padre);else v.scrollTop=v.scrollHeight}}
function vedi(id){var r=q('.sc-commento[data-id="'+id+'"]');if(r)r.scrollIntoView({block:'center'})}
if(vv){vv.addEventListener('resize',adatta);vv.addEventListener('scroll',adatta);campo.addEventListener('blur',function(){setTimeout(adatta,100)})}
v.addEventListener('close',function(){v.classList.remove('sc-tastiera');v.style.height=v.style.top=''});
q('form').onsubmit=function(e){e.preventDefault();var t=q('textarea'),b=q('form button[type=submit]');if(!t.value.trim())return;b.disabled=true;b.textContent='Invio…';avviso('');api('sc_commenta',{testo:t.value,padre:padre,tag:scelti.join(',')}).then(function(){t.value='';scelti=[];sug.hidden=true;rispondi(0);alza();avvisa();vedi(Math.max.apply(null,Array.from(v.querySelectorAll('.sc-commento')).map(function(r){return+r.dataset.id})))}).catch(function(){}).then(function(){b.disabled=false;b.textContent='Invia'})};
var voluta=v.dataset.apri;if(voluta)l.forEach(function(a,i){if(a.dataset.f===voluta)apri(i)});
})();
