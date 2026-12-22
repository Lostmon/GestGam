<?php
/* BojosXtu GestGam 2.6.3 — install.php (monolito 3 de 3)
 * Instalador de un solo uso. Protegido por una clave que SOLO puede poner quien tenga acceso al servidor:
 *   a) variable de entorno GESTGAM_SETUP_TOKEN, o
 *   b) un fichero «install.token» junto a este archivo (mín. 16 caracteres, súbelo por FTP).
 * Tras instalar se borra el token y se intenta borrar este archivo. Bórralo tú si sigue ahí.
 * Uso CLI para regenerar la política CSP tras editar index.html:  php install.php csp
 */
define('GG_LIB',1); define('GG_INSTALLING',1);
require __DIR__.'/api.php';

function h($s):string{ return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function csp_hashes():array{
  $js=[];$css=[];
  foreach(['index.html','manual.html'] as $f){ $p=__DIR__.'/'.$f; if(!is_file($p)) continue; $t=(string)file_get_contents($p);
    if(preg_match('#<script>(.*?)</script>#s',$t,$m)) $js[]='sha256-'.base64_encode(hash('sha256',$m[1],true));
    if(preg_match('#<style>(.*?)</style>#s',$t,$n)) $css[]='sha256-'.base64_encode(hash('sha256',$n[1],true)); }
  $v=__DIR__.'/verificar.php'; if(is_file($v)){ $t=(string)file_get_contents($v); if(preg_match('#<style>(.*?)</style>#s',$t,$n)) $css[]='sha256-'.base64_encode(hash('sha256',$n[1],true)); }
  return [$js,$css];
}
function csp_line():string{
  /* El CSP ya no usa hashes de script/style (desde la 2.1.2). Los hashes obligaban a
     regenerar el .htaccess en cada cambio de index.html/manual.html y, si no
     se hacía, el navegador bloqueaba el script y la app se quedaba en
     "Cargando…" sin error visible. La protección XSS de GestGam está en
     construir el DOM con nodos de texto (sin innerHTML), no en el CSP. */
  return "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; manifest-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'";
}
if(PHP_SAPI==='cli'){ echo ($argv[1]??'')==='csp'?csp_line()."\n":"Uso: php install.php csp\n"; exit; }

header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Frame-Options: DENY'); header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");
function page(string $title,string $body,int $code=200):void{
  http_response_code($code);
  echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).'</title><style>'
   .'body{font:16px/1.5 system-ui,sans-serif;background:#f2f5f4;color:#1d2b30;margin:0;padding:24px}main{max-width:640px;margin:0 auto;background:#fff;border:1px solid #d5dedd;border-radius:6px;padding:28px}'
   .'h1{font:600 26px Georgia,serif;margin:0 0 6px}label{display:block;margin:14px 0 4px;font-weight:600}input{width:100%;box-sizing:border-box;padding:9px;border:1px solid #9fb0ad;border-radius:4px;font:inherit}'
   .'button{margin-top:20px;padding:10px 18px;border:0;border-radius:4px;background:#2b5d7a;color:#fff;font:inherit;cursor:pointer}.err{background:#fbeaec;border:1px solid #a63a47;padding:10px;border-radius:4px}.ok{background:#e8f4ee;border:1px solid #2f7a55;padding:10px;border-radius:4px}'
   .'code,pre{background:#eef2f1;padding:2px 5px;border-radius:3px;font-size:14px}pre{padding:10px;overflow:auto}.hint{color:#5b6b70;font-size:14px}</style></head><body><main>'.$body.'</main></body></html>';
  exit;
}
$env=getenv('GESTGAM_DATA_DIR'); $cand=($env!==false&&$env!=='')?rtrim($env,'/\\'):dirname(__DIR__).'/gestgam_data';
function has_users(string $f):bool{ if(!is_file($f)) return false; try{ $p=new PDO('sqlite:'.$f); return (int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn()>0; }catch(Throwable $e){ return false; } }
$installed=is_file(__DIR__.'/installed.lock')||has_users($cand.'/gestgam.sqlite')||has_users(__DIR__.'/data/gestgam.sqlite');
if($installed) page('Ya instalado','<h1>GestGam ya está instalado</h1><p>Por seguridad el instalador no se puede volver a usar. Borra <code>install.php</code> del servidor.</p>',403);
$https=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||http_allowed();
if(!$https&&!is_https()) page('HTTPS requerido','<h1>Se requiere HTTPS</h1><p>La contraseña del administrador no debe viajar sin cifrar. Accede por <code>https://</code>.</p>',403);
$token=(string)(getenv('GESTGAM_SETUP_TOKEN')?:(is_file(__DIR__.'/install.token')?trim((string)file_get_contents(__DIR__.'/install.token')):''));
if(strlen($token)<16) page('Falta la clave de instalación','<h1>Antes de instalar</h1><p>Para que nadie más pueda instalar la aplicación antes que tú, crea un fichero llamado <code>install.token</code> en esta misma carpeta con una clave aleatoria de al menos 16 caracteres (súbelo por FTP o SFTP) y recarga esta página.</p><p class="hint">También puedes definir la variable de entorno <code>GESTGAM_SETUP_TOKEN</code>.</p>',403);
$miss=[]; foreach(['pdo_sqlite','openssl','mbstring','json','fileinfo','dom','zip'] as $e) if(!extension_loaded($e)) $miss[]=$e;
if(version_compare(PHP_VERSION,'8.1.0','<')) $miss[]='PHP 8.1+ (tienes '.PHP_VERSION.')';
if($miss) page('Requisitos','<h1>Faltan requisitos</h1><div class="err">'.h(implode(', ',$miss)).'</div><p>Pide a tu hosting que los active.</p>',500);

$cs=$_COOKIE['gg_inst']??''; if(!preg_match('/^[a-f0-9]{32}$/',$cs)){ $cs=bin2hex(random_bytes(16)); setcookie('gg_inst',$cs,['path'=>'/','secure'=>is_https(),'httponly'=>true,'samesite'=>'Strict']); }
$err=''; $v=['org'=>'','nombre'=>'','email'=>''];
if($_SERVER['REQUEST_METHOD']==='POST'){
  $v=['org'=>trim((string)($_POST['org']??'')),'nombre'=>trim((string)($_POST['nombre']??'')),'email'=>strtolower(trim((string)($_POST['email']??'')))];
  try{
    if(!hash_equals($cs,(string)($_POST['csrf']??''))) fail('Formulario caducado. Recarga la página.');
    $dd=function_exists('data_dir')?data_dir():''; $attFile=($dd!==''&&is_dir($dd)&&is_writable($dd))?$dd.'/gg_inst_attempts.json':sys_get_temp_dir().'/gg_inst_'.hash('sha256',__DIR__).'.json'; $att=json_decode((string)@file_get_contents($attFile),true)?:[]; $att=array_values(array_filter($att,fn($x)=>$x>time()-900));
     if(count($att)>=10) fail('Demasiados intentos con la clave de instalación. Espera 15 minutos.');
     if(!hash_equals($token,(string)($_POST['token']??''))){ $att[]=time(); $ok=@file_put_contents($attFile,json_encode($att),LOCK_EX); if($ok!==false) @chmod($attFile,0600); else { sleep(2); if(count($att)>=10) fail('Demasiados intentos con la clave de instalación. Espera 15 minutos.'); } fail('La clave de instalación no es correcta.'); }
     @unlink($attFile);
    if($v['org']===''||mb_strlen($v['org'])>80) fail('Indica el nombre de la entidad (máx. 80 caracteres).');
    if($v['nombre']===''||mb_strlen($v['nombre'])>100) fail('Indica tu nombre (máx. 100 caracteres).');
    if(!filter_var($v['email'],FILTER_VALIDATE_EMAIL)) fail('El email no es válido.');
    $pw=(string)($_POST['password']??''); if(!hash_equals($pw,(string)($_POST['password2']??''))) fail('Las contraseñas no coinciden.');
    pw_check($pw,$v['email']);
    if($env===false||$env===''){ if(!is_dir($cand)) @mkdir($cand,0700); }
    $dd=data_dir(); if(!is_dir($dd)&&!@mkdir($dd,0700,true)) fail('No se pudo crear la carpeta de datos «'.$dd.'». Revisa los permisos.');
    foreach(['','/uploads','/backups'] as $s) if(!is_dir($dd.$s)&&!@mkdir($dd.$s,0700,true)) fail('No se pudo crear '.$dd.$s);
    @chmod($dd,0700);
    $deny="<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n";
    @file_put_contents($dd.'/.htaccess',$deny); @file_put_contents($dd.'/index.html','');
    $kf=$dd.'/app.key'; if(!is_file($kf)){ if(file_put_contents($kf,bin2hex(random_bytes(32)),LOCK_EX)===false) fail('No se pudo escribir app.key'); @chmod($kf,0600); }
    migrate();
    foreach(['org_nombre'=>$v['org'],'max_horas_dia'=>'12','retencion_anios'=>'5','require_2fa_privileged'=>'1','mail_from'=>''] as $k=>$x) set_setting($k,$x);
    if((int)qv('SELECT COUNT(*) FROM users')>0) fail('La base de datos ya contiene usuarios. Instalación cancelada.');
    q('INSERT INTO users(email,nombre,roles,estado,pass_hash,created_at,pw_changed_at) VALUES(?,?,?,?,?,?,?)',[$v['email'],$v['nombre'],je(['Admin']),'Activo',pw_hash($pw),time(),time()]);
    dde_seed_defaults(); // 2.6.3 RC: el DDE no necesita tablas nuevas (dde_plantillas/dde_documentos/dde_importaciones viven en records), pero una instalación limpia nace con las 5 plantillas por defecto.
    audit('install',null,null,['version'=>GG_VERSION]);
    @chmod($dd.'/gestgam.sqlite',0600);
    // Cabeceras de seguridad (Apache). En otros servidores, ver las instrucciones finales.
    $ht=__DIR__.'/.htaccess'; $csp=csp_line();
    $rules="# GestGam 2.6.3 — seguridad (requiere mod_headers)\n<IfModule mod_headers.c>\n  Header always set Content-Security-Policy \"$csp\"\n  Header always set X-Content-Type-Options \"nosniff\"\n  Header always set X-Frame-Options \"DENY\"\n  Header always set Referrer-Policy \"no-referrer\"\n  Header always set Permissions-Policy \"camera=(), microphone=(), geolocation=(), payment=()\"\n  Header always set Cross-Origin-Opener-Policy \"same-origin\"\n  Header always set Strict-Transport-Security \"max-age=31536000; includeSubDomains\"\n</IfModule>\n<FilesMatch \"(^install\\.token|^installed\\.lock|\\.sqlite.*|\\.key|\\.ggbak|\\.ggsnap)$\">\n  <IfModule mod_authz_core.c>\n    Require all denied\n  </IfModule>\n  <IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n  </IfModule>\n</FilesMatch>\n";
    $htmsg=is_file($ht)?(@file_put_contents(__DIR__.'/.htaccess.gestgam',$rules)!==false?'Ya existía un .htaccess: he guardado las reglas en <code>.htaccess.gestgam</code>; añádelas al tuyo.':'No se pudo escribir .htaccess'):(@file_put_contents($ht,$rules)!==false?'He creado <code>.htaccess</code> con las cabeceras de seguridad.':'No se pudo escribir .htaccess');
    file_put_contents(__DIR__.'/installed.lock','installed '.date('c')."\n"); @unlink(__DIR__.'/install.token');
    // ¿Está la carpeta de datos accesible por web?
    $rp=realpath($dd); $dr=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false; $inside=$rp&&$dr&&strpos($rp.DIRECTORY_SEPARATOR,$dr.DIRECTORY_SEPARATOR)===0;
    $warn='';
    if($inside){
      $url=(is_https()?'https':'http').'://'.($_SERVER['HTTP_HOST']??'localhost').substr($rp,strlen($dr)).'/gestgam.sqlite';
      $r=@file_get_contents($url,false,stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>4,'method'=>'HEAD'],'ssl'=>['verify_peer'=>false]]));
      $st=isset($http_response_header[0])&&preg_match('#\s(\d{3})\s#',$http_response_header[0],$mm)?(int)$mm[1]:0;
      if($st===200) $warn='<div class="err"><b>¡ATENCIÓN!</b> La base de datos es accesible por web. No uses la aplicación hasta bloquear la carpeta <code>'.h($rp).'</code> (o muévela fuera del web root y define <code>GESTGAM_DATA_DIR</code>).</div>';
      else $warn='<p class="hint">La carpeta de datos está dentro del web root; el servidor ha respondido '.($st?:'sin respuesta').' al comprobarlo. Compruébalo tú también con «Copias y estado». Lo ideal es moverla fuera.</p>';
    }
    @unlink(__FILE__); $gone=!is_file(__FILE__);
    page('Instalado','<h1>GestGam instalado</h1><div class="ok">Administrador creado: <b>'.h($v['email']).'</b></div>'.$warn
      .'<h2>Siguientes pasos</h2><ol><li>'.($gone?'El instalador se ha borrado solo.':'<b>Borra <code>install.php</code> del servidor ahora.</b>').'</li><li>Entra en <code>index.html</code> y activa la verificación en dos pasos (obligatoria para Admin y Editor).</li><li>'.$htmsg.' Si tras instalar ves «Error 500», borra ese <code>.htaccess</code> y configura las cabeceras en el servidor.</li>'
      .'<li>Copias automáticas: programa en el cron del servidor <code>php '.h(__DIR__).'/api.php cron</code> a diario y define <code>GESTGAM_BACKUP_PASS</code> (mín. 14 caracteres).</li>'
      .'<li>Datos en: <code>'.h($dd).'</code>. <b>Guarda una copia de <code>app.key</code></b> en un lugar seguro: sin ella no se pueden leer los secretos 2FA.</li></ol>'
      .'<h2>Si usas Nginx</h2><pre>location ~ ^/(data|uploads|backups)/ { deny all; return 404; }\nlocation ~ \\.(sqlite|key|ggbak|ggsnap)$ { deny all; }\nadd_header Content-Security-Policy "'.h($csp).'" always;\nadd_header X-Content-Type-Options nosniff always;\nadd_header X-Frame-Options DENY always;\nadd_header Referrer-Policy no-referrer always;\nadd_header Strict-Transport-Security "max-age=31536000" always;</pre>');
  }catch(ApiError $e){ $err=$e->getMessage(); }
  catch(Throwable $e){ error_log('GestGam install: '.$e->getMessage()); $err='Error durante la instalación: '.$e->getMessage(); }
}
page('Instalar GestGam','<h1>Instalar GestGam 2.6.3 (Release Candidate)</h1><p class="hint">Gestión para asociaciones: socios, grupos, actividades, voluntariado y acompañamientos.</p>'
 .($err?'<div class="err" role="alert">'.h($err).'</div>':'')
 .'<form method="post" autocomplete="off"><input type="hidden" name="csrf" value="'.h($cs).'">'
 .'<label for="token">Clave de instalación (de <code>install.token</code>)</label><input id="token" name="token" type="password" required>'
 .'<label for="org">Nombre de la entidad</label><input id="org" name="org" value="'.h($v['org']).'" maxlength="80" required>'
 .'<label for="nombre">Tu nombre (administrador/a)</label><input id="nombre" name="nombre" value="'.h($v['nombre']).'" maxlength="100" required>'
 .'<label for="email">Tu email</label><input id="email" name="email" type="email" value="'.h($v['email']).'" required>'
 .'<label for="password">Contraseña (mín. 12 caracteres)</label><input id="password" name="password" type="password" minlength="12" required>'
 .'<label for="password2">Repite la contraseña</label><input id="password2" name="password2" type="password" minlength="12" required>'
 .'<button type="submit">Instalar</button></form>');
