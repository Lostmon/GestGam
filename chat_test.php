<?php
/* GestGam 2.3.0 — pruebas del chatbot. SOLO entorno de pruebas.
   NO se sube al servidor de producción: sin GESTGAM_TESTS=1 responde 404.
   En local: GESTGAM_TESTS=1 php -S localhost:8000
   Lee el núcleo del chatbot de index.html, ejecuta el corpus de preguntas y
   comprueba que la base de conocimiento (CHAT_COMO, CHAT_ROLES, CHAT_ROUTES,
   CHAT_SYN) es idéntica en index.html y manual.html. */
if(getenv('GESTGAM_TESTS')!=='1'){ http_response_code(404); echo 'No encontrado'; exit; }
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>GestGam · Pruebas del chatbot</title>
<style>body{font-family:system-ui,sans-serif;max-width:1000px;margin:24px auto;padding:0 16px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #ddd;padding:6px 8px;text-align:left}th{background:#f2f2f2}.ok{color:#0a7a2f}.bad{color:#b00020}.muted{color:#666}</style></head>
<body>
<h1>Pruebas del chatbot</h1>
<p id="sum" class="muted">Ejecutando…</p>
<h2>Deriva de la base de conocimiento</h2>
<p id="drift" class="muted">Comprobando…</p>
<h2>Corpus de preguntas</h2>
<table><thead><tr><th>#</th><th>Pregunta</th><th>Esperado</th><th>Obtenido</th><th>Resultado</th></tr></thead><tbody id="rows"></tbody></table>
<script>
const CORPUS=[
 {
  "q": "Quiero dar de baja a un socio",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo dar de baja a un socio",
  "route": null
 },
 {
  "q": "Com donar de baixa un soci",
  "lang": "ca",
  "kind": "answer",
  "title": "Com donar de baixa un soci",
  "route": null
 },
 {
  "q": "Quiero dar de baja a un voluntario",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo dar de baja a un voluntario",
  "route": null
 },
 {
  "q": "Com donar de baixa un voluntari",
  "lang": "ca",
  "kind": "answer",
  "title": "Com donar de baixa un voluntari",
  "route": null
 },
 {
  "q": "Quiero eliminar un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo eliminar un grupo",
  "route": null
 },
 {
  "q": "Vull eliminar un grup",
  "lang": "ca",
  "kind": "answer",
  "title": "Com eliminar un grup",
  "route": null
 },
 {
  "q": "Cómo borro una factura",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo anular una factura",
  "route": null
 },
 {
  "q": "Com esborro una factura",
  "lang": "ca",
  "kind": "answer",
  "title": "Com anul·lar una factura",
  "route": null
 },
 {
  "q": "Cómo creo una factura",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear una factura",
  "route": "c/facturas"
 },
 {
  "q": "Com creo una factura",
  "lang": "ca",
  "kind": "answer",
  "title": "Com crear una factura",
  "route": null
 },
 {
  "q": "Cómo registro un pago",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo registrar un pago",
  "route": null
 },
 {
  "q": "Com registro un pagament",
  "lang": "ca",
  "kind": "answer",
  "title": "Com registrar un pagament",
  "route": null
 },
 {
  "q": "Cómo genero una remesa",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo generar una remesa",
  "route": "c/remesas"
 },
 {
  "q": "Com genero una remesa",
  "lang": "ca",
  "kind": "answer",
  "title": "Com generar una remesa",
  "route": null
 },
 {
  "q": "Cómo consulto los vencimientos",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo consultar los vencimientos",
  "route": "tesoreria"
 },
 {
  "q": "Com consulto els venciments",
  "lang": "ca",
  "kind": "answer",
  "title": "Com consultar els venciments",
  "route": null
 },
 {
  "q": "Cómo incorporo un socio a un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo incorporar un socio a un grupo",
  "route": "c/pertenencias"
 },
 {
  "q": "Com incorporo un soci a un grup",
  "lang": "ca",
  "kind": "answer",
  "title": "Com incorporar un soci a un grup",
  "route": null
 },
 {
  "q": "Cómo doy de baja a un socio de un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo dar de baja a un socio de un grupo",
  "route": "c/pertenencias"
 },
 {
  "q": "Com dono de baixa un soci d’un grup",
  "lang": "ca",
  "kind": "answer",
  "title": "Com donar de baixa un soci d’un grup",
  "route": null
 },
 {
  "q": "Cómo consulto las asistencias de un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo consultar las asistencias de un grupo",
  "route": null
 },
 {
  "q": "Com consulto les assistències d’un grup",
  "lang": "ca",
  "kind": "answer",
  "title": "Com consultar les assistències d’un grup",
  "route": null
 },
 {
  "q": "Cómo paso lista",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo pasar lista",
  "route": null
 },
 {
  "q": "Cómo genero el fichero SEPA",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo generar el fichero SEPA de una remesa",
  "route": null
 },
 {
  "q": "Com genero el fitxer SEPA",
  "lang": "ca",
  "kind": "answer",
  "title": "Com generar el fitxer SEPA d’una remesa",
  "route": null
 },
 {
  "q": "Como creo un sozio",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo crear un socio",
  "route": null
 },
 {
  "q": "Como puedo pasar list",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo pasar lista",
  "route": null
 },
 {
  "q": "Como doy de baja a un soco",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo dar de baja a un socio",
  "route": null
 },
 {
  "q": "Com puc donar de baixa un soci",
  "lang": "ca",
  "kind": "answer",
  "title": "Com donar de baixa un soci",
  "route": null
 },
 {
  "q": "Como anulo una factura",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo anular una factura",
  "route": null
 },
 {
  "q": "Como creo una factur",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear una factura",
  "route": null
 },
 {
  "q": "Cómo añado un socio a un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo incorporar un socio a un grupo",
  "route": "c/pertenencias"
 },
 {
  "q": "Cómo meto un socio en un grupo",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo incorporar un socio a un grupo",
  "route": null
 },
 {
  "q": "Dónde veo los morosos",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo consultar los vencimientos",
  "route": null
 },
 {
  "q": "Cómo veo quién asistió al grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo consultar las asistencias de un grupo",
  "route": null
 },
 {
  "q": "Cómo cobro una factura",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo registrar un pago",
  "route": null
 },
 {
  "q": "Quién puede eliminar un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo eliminar un grupo",
  "route": null
 },
 {
  "q": "Quiero dar de baja a alguien",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo dar de baja a un socio",
  "route": null
 },
 {
  "q": "Quiero dar de baja",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo dar de baja a un socio",
  "route": null
 },
 {
  "q": "Cómo doy de baja",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo dar de baja a un socio",
  "route": null
 },
 {
  "q": "Quién puede pasar lista",
  "lang": "es",
  "kind": "answer",
  "title": "Quién puede pasar lista",
  "route": null
 },
 {
  "q": "Qui pot passar llista",
  "lang": "ca",
  "kind": "answer",
  "title": "Qui pot passar llista",
  "route": null
 },
 {
  "q": "Quién puede crear actividades",
  "lang": "es",
  "kind": "answer",
  "title": "Quién puede crear actividades y grupos",
  "route": null
 },
 {
  "q": "Quién puede ver los socios pendientes de anonimizar",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo ver los socios pendientes de anonimizar",
  "route": null
 },
 {
  "q": "hola",
  "lang": "es",
  "kind": "saludo",
  "title": null,
  "route": null
 },
 {
  "q": "bon dia",
  "lang": "ca",
  "kind": "saludo",
  "title": null,
  "route": null
 },
 {
  "q": "ayuda",
  "lang": "es",
  "kind": "ayuda",
  "title": null,
  "route": null
 },
 {
  "q": "ajuda",
  "lang": "ca",
  "kind": "ayuda",
  "title": null,
  "route": null
 },
 {
  "q": "Cómo hacer una paella",
  "lang": "es",
  "kind": "none",
  "title": null,
  "route": null
 },
 {
  "q": "Qué tiempo hace mañana",
  "lang": "es",
  "kind": "none",
  "title": null,
  "route": null
 },
 {
  "q": "Cómo reparar la impresora",
  "lang": "es",
  "kind": "none",
  "title": null,
  "route": null
 },
 {
  "q": "Com faig una truita de patates",
  "lang": "ca",
  "kind": "none",
  "title": null,
  "route": null
 },
 {
  "q": "Quién ganó el partido de ayer",
  "lang": "es",
  "kind": "choice",
  "title": null,
  "route": null
 },
 {
  "q": "Cómo veo lo que me deben",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo consultar los vencimientos",
  "route": null
 },
 {
  "q": "Dónde están mis cosas",
  "lang": "es",
  "kind": "none",
  "title": null,
  "route": null
 },
 {
  "q": "Cómo cambio el color del grupo",
  "lang": "es",
  "kind": "choice",
  "title": null,
  "route": null
 },
 {
  "q": "Cómo creo un socio",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo crear un socio",
  "route": null
 },
 {
  "q": "Cómo creo un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear un grupo",
  "route": null
 },
 {
  "q": "Cómo creo una actividad",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo crear una actividad",
  "route": null
 },
 {
  "q": "Cómo registro las horas",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo registrar horas",
  "route": null
 },
 {
  "q": "Cómo veo las estadísticas",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo ver las estadísticas",
  "route": null
 },
 {
  "q": "Cómo importo socios",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo importar socios (CSV)",
  "route": null
 },
 {
  "q": "Cómo exporto los datos de un socio",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo exportar los datos de un socio",
  "route": null
 },
 {
  "q": "Cómo configuro los ajustes",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo cambiar los ajustes",
  "route": null
 },
 {
  "q": "Cómo cambio la contraseña",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo cambiar la contraseña",
  "route": null
 },
 {
  "q": "Cómo genero las cuotas",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo generar las cuotas",
  "route": null
 },
 {
  "q": "Cómo paso lista en una actividad",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo pasar lista",
  "route": null
 },
 {
  "q": "Cómo gestiono la lista de espera",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo promover a alguien desde la lista de espera",
  "route": null
 },
 {
  "q": "Cómo veo el historial de un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Historial de pertenencia a un grupo",
  "route": null
 },
 {
  "q": "Cómo veo las plazas de un grupo",
  "lang": "es",
  "kind": "answer",
  "title": "Plazas, ocupación y grupo completo",
  "route": null
 },
 {
  "q": "Cómo justifico una subvención",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo justificar una subvención",
  "route": null
 },
 {
  "q": "Cómo creo un proyecto",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo crear un proyecto",
  "route": null
 },
 {
  "q": "Cómo creo una tarea",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear una tarea",
  "route": null
 },
 {
  "q": "Cómo envío un mensaje",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo enviar un mensaje",
  "route": null
 },
 {
  "q": "Cómo creo un acompañamiento",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear un acompañamiento",
  "route": null
 },
 {
  "q": "Cómo valido las horas",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo validar horas",
  "route": null
 },
 {
  "q": "Cómo genero un certificado",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo generar un certificado",
  "route": "certificados"
 },
 {
  "q": "Cómo veo la auditoría",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo ver la auditoría",
  "route": null
 },
 {
  "q": "Cómo hago una copia de seguridad",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo hacer una copia de seguridad",
  "route": null
 },
 {
  "q": "Cómo creo un evento",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear un evento y emitir entradas",
  "route": null
 },
 {
  "q": "Cómo publico en el portal",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo publicar en el portal público",
  "route": null
 },
 {
  "q": "Cómo añado un voluntario",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear un voluntario",
  "route": null
 },
 {
  "q": "Cómo creo un donativo",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear un donativo",
  "route": null
 },
 {
  "q": "Cómo creo un proveedor",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear un proveedor",
  "route": "c/proveedores"
 },
 {
  "q": "Cómo creo una reserva",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear una reserva",
  "route": null
 },
 {
  "q": "Cómo veo el calendario",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo ver el calendario",
  "route": null
 },
 {
  "q": "Cómo creo un recordatorio",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear un recordatorio",
  "route": null
 },
 {
  "q": "Cómo creo una idea",
  "lang": "es",
  "kind": "answer",
  "title": "Cómo crear un aviso o una idea",
  "route": "c/ideas"
 },
 {
  "q": "Cómo gestiono los documentos",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo añadir un documento a una ficha",
  "route": null
 },
 {
  "q": "Cómo instalo la app",
  "lang": "es",
  "kind": "choice",
  "title": "Cómo instalar la app en el móvil",
  "route": null
 }
];
function blockOf(html,name){
  const m=html.match(new RegExp('(?:const|let|var)?\\s*'+name+'\\s*=\\s*'));
  if(!m)return null;let j=m.index+m[0].length,depth=0,started=false,inS=false,esc=false,q='';
  for(let k=j;k<html.length;k++){const c=html[k];
    if(inS){if(esc)esc=false;else if(c==='\\')esc=true;else if(c===q)inS=false;}
    else{if(c==="'\"\`"){inS=true;q=c;}else if(c==='{'||c==='['||c==='('){depth++;started=true;}else if(c==='}'||c===']'||c===')'){depth--;if(started&&depth===0)return html.slice(m.index,k+1);}}}
  return null;
}
function esc(s){return String(s==null?'—':s).replace(/&/g,'&amp;').replace(/</g,'&lt;');}
async function run(){
  const idx=await (await fetch('index.html')).text();
  const man=await (await fetch('manual.html')).text();
  const names=['CHAT_COMO','CHAT_ROLES','CHAT_ROUTES','CHAT_SYN'];
  const drift=names.map(n=>{let a=null,b=null;try{a=JSON.stringify(new Function(blockOf(idx,n)+'; return '+n+';')());}catch(e){}try{b=JSON.stringify(new Function(blockOf(man,n)+'; return '+n+';')());}catch(e){}return n+': '+(a&&b&&a===b?'idéntico':'DIFERENTE');});
  document.getElementById('drift').innerHTML=drift.map(d=>'<span class="'+(d.includes('idéntico')?'ok':'bad')+'">'+esc(d)+'</span>').join('<br>');
  const core=idx.split('/* CHAT-CORE-START */')[1].split('/* CHAT-CORE-END */')[0];
  const sb=new Function('LANG',core+'; return {chatAsk,setLang:function(v){LANG=v;}};')('es');
  let ok=0;const rows=document.getElementById('rows');
  CORPUS.forEach((c,i)=>{
    sb.setLang(c.lang);let r=null,err=null;try{r=sb.chatAsk(c.q);}catch(e){err=String(e);}
    let got='',pass=false;
    if(err){got='ERROR: '+err;}
    else if(!r){got='(sin respuesta)';pass=c.kind==='none';}
    else if(r.kind==='answer'){got=r.title+(r.route?' · '+r.route:'');pass=c.kind==='answer'&&r.title===c.title&&(!c.route||r.route===c.route);}
    else if(r.kind==='choice'){const opts=r.opts.map(o=>o.kind==='como'?o.e.t:o.s.title);got='¿Querías decir…? '+opts.join(' / ');pass=c.kind==='choice'&&(!c.title||opts.includes(c.title));}
    else{got=r.kind;pass=c.kind===r.kind;}
    if(pass)ok++;
    rows.insertAdjacentHTML('beforeend','<tr><td>'+(i+1)+'</td><td>'+esc(c.q)+' <span class="muted">('+esc(c.lang)+')</span></td><td>'+esc(c.kind+(c.title?' · '+c.title:''))+'</td><td>'+esc(got)+'</td><td class="'+(pass?'ok':'bad')+'">'+(pass?'OK':'FALLO')+'</td></tr>');
  });
  document.getElementById('sum').innerHTML='<b>'+ok+'/'+CORPUS.length+' correctas</b> · Deriva: '+(drift.every(d=>d.includes('idéntico'))?'sin deriva':'CON DERIVA');
}
run();
</script></body></html>
