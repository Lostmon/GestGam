<?php
/* BojosXtu GestGam 2.6.6 — api.php (monolito 2 de 3)
 * Reescritura segura: SQLite (PDO) + sesión HttpOnly + CSRF + 2FA + auditoría encadenada.
 * Requisitos: PHP >= 8.1 con pdo_sqlite, openssl, mbstring, json, fileinfo, dom. Sin dependencias externas.
 * Datos: GESTGAM_DATA_DIR, o ../gestgam_data (recomendado, fuera del web root), o ./data (protegida).
 */
/* ÍNDICE (líneas aproximadas; cada sección empieza con un banner
   ===== N. Nombre =====). La cabecera inicial describe el despliegue.
   1. Cabecera y versión — línea 32
   2. Carpeta de datos y base de datos — línea 49
   3. HTTP y seguridad — línea 153
   4. Roles y permisos básicos — línea 182
   5. Ajustes y cifrado — línea 190
   6. Contraseñas y 2FA — línea 208
   7. Límites y auditoría — línea 247
   8. Sesión y usuarios — línea 259
   9. Esquema, permisos y proyección (can() y regla_pasar_asistencia() aquí) — línea 289
   10. Hooks y automatizaciones — línea 624
   11. Escritura — línea 831
   12. Acciones de cuenta — línea 968
   13. Voluntarios — línea 1083
   14. CRUD genérico — línea 1182
   15. Actividades y asistencia — línea 1280
   16. Horas, entradas, cuotas e importación — línea 1380
   17. RGPD — línea 1470
   18. Búsqueda, panel e informes — línea 1549
   19. Público, archivos, email y usuarios — línea 1833
   20. Ajustes y migración de datos — línea 1998
   21. Auditoría y copias — línea 2140
   22. Salud, mantenimiento, CLI y router — línea 2238
*/
const GG_VERSION='2.6.6';
const SESSION_IDLE=1800;
const SESSION_MAX=28800;
const PRIV=['Admin','Editor'];
const ROLES=['Admin','Editor','Voluntario','Socio','Lector','Junta'];
$GLOBALS['gg_tx']=0;
date_default_timezone_set(getenv('GESTGAM_TZ')?:'Europe/Madrid');

class ApiError extends Exception{
  public array $extra=[];
  public function __construct(string $m,int $c=400,array $x=[]){ parent::__construct($m,$c); $this->extra=$x; }
}
function fail(string $m,int $c=400,array $x=[]){ throw new ApiError($m,$c,$x); }
function je($x):string{ return json_encode($x,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); }
function jd($s){ return is_string($s)?json_decode($s,true):null; }

/* ---------- Rutas, base de datos y transacciones ---------- */
/* ===== 2. Carpeta de datos y base de datos ===== */

function data_dir():string{
  /* La carpeta configurada en Ajustes (resuelta por db()): tiene prioridad. */
  if(!empty($GLOBALS['GG_DATA_DIR_OVERRIDE'])) return $GLOBALS['GG_DATA_DIR_OVERRIDE'];
  static $d=null; if($d!==null) return $d;
  $e=getenv('GESTGAM_DATA_DIR'); if(is_string($e)&&$e!=='') return $d=rtrim($e,'/\\');
  $out=dirname(__DIR__).'/gestgam_data'; if(@is_dir($out)) return $d=$out;
  return $d=__DIR__.'/data';
}
/* Si la carpeta de datos queda dentro del web root: protege la carpeta
   (la misma protección que escribe install.php) y deja arrancar. */
function protect_data_dir():void{
  $dd=data_dir(); if(!is_dir($dd)) return;
  $deny="<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n";
  if(!is_file($dd.'/.htaccess')) @file_put_contents($dd.'/.htaccess',$deny);
  if(!is_file($dd.'/index.html')) @file_put_contents($dd.'/index.html','');
}
function db():PDO{
  static $p=null; if($p) return $p;
  /* Datos dentro del web root: avisar, proteger y seguir (no impedir).
     El aviso aparece en «Copias y estado» (salud del sistema); la
     protección es un .htaccess en la propia carpeta de datos. */
  $dr=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false;
  $rp=realpath(data_dir())?:data_dir();
  $wr=$dr?:realpath(__DIR__); /* En CLI no hay DOCUMENT_ROOT: la app vive en __DIR__. */
  if($wr&&strpos($rp.DIRECTORY_SEPARATOR,$wr.DIRECTORY_SEPARATOR)===0){ $GLOBALS['GG_DATA_IN_WEBROOT']=true; protect_data_dir(); }
  $f=data_dir().'/gestgam.sqlite';
  if(!is_file($f)&&!defined('GG_INSTALLING')) fail('Aplicación no instalada. Ejecuta install.php.',503);
  $p=new PDO('sqlite:'.$f,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
  $p->exec('PRAGMA foreign_keys=ON'); $p->exec('PRAGMA busy_timeout=8000');
  try{ $p->query('PRAGMA journal_mode=WAL')->fetchAll(); }catch(Throwable $e){}
  $p->exec('PRAGMA synchronous=FULL');
  /* Ajuste data_dir: si en Ajustes hay una carpeta de datos configurada y
     existe con gestgam.sqlite, se usa esa. Si no existe o no tiene la base
     de datos, se sigue con la de por defecto (arranque). Lectura directa
     sobre la conexión de arranque: setting() llamaría a db() (recursión). */
  try{ $st=$p->prepare('SELECT v FROM settings WHERE k=?'); $st->execute(['data_dir']); $cfg=$st->fetchColumn(); }catch(Throwable $e){ $cfg=false; }
  if(is_string($cfg)&&$cfg!==''){
    $cfg=data_dir_norm($cfg); $boot=data_dir();
    if($cfg!==''&&$cfg!==$boot&&is_file($cfg.'/gestgam.sqlite')){
      try{
        $p2=new PDO('sqlite:'.$cfg.'/gestgam.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $p2->exec('PRAGMA foreign_keys=ON'); $p2->exec('PRAGMA busy_timeout=8000');
        try{ $p2->query('PRAGMA journal_mode=WAL')->fetchAll(); }catch(Throwable $e){}
        $p2->exec('PRAGMA synchronous=FULL');
        /* Sonda antes de cambiar: la base configurada debe ser legible,
           tener las tablas de GestGam y ser escribible por el servidor
           (SQLite con WAL necesita escribir en el fichero Y en la carpeta).
           Si no lo es, no se cambia: se sigue con la de arranque y se deja
           el motivo en GG_DATA_DIR_ERROR (visible en Ajustes), en vez de
           dejar la app muerta con un "Error interno de datos". */
        $usable=is_writable($cfg)&&is_writable($cfg.'/gestgam.sqlite')
          &&(int)$p2->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('settings','records')")->fetchColumn()>=1;
        if(!$usable) throw new RuntimeException('la carpeta o la base de datos no son escribibles por el servidor, o la base está incompleta');
        $GLOBALS['GG_DATA_DIR_OVERRIDE']=$cfg;
        $rp2=realpath($cfg)?:$cfg;
        if($wr&&strpos($rp2.DIRECTORY_SEPARATOR,$wr.DIRECTORY_SEPARATOR)===0){ $GLOBALS['GG_DATA_IN_WEBROOT']=true; protect_data_dir(); }
        $p=$p2;
      }catch(Throwable $e){
        $GLOBALS['GG_DATA_DIR_ERROR']='La carpeta de datos configurada ('.$cfg.') no se pudo usar ('.$e->getMessage().'): se sigue usando la de arranque.';
        error_log('GestGam data_dir: '.$GLOBALS['GG_DATA_DIR_ERROR']);
      }
    }
  }
  /* Migración ligera de índices (una sola vez por base de datos): las
     instalaciones anteriores a la 2.0.x no tienen estos índices y migrate()
     solo se ejecuta al instalar. Si las tablas aún no existen (instalación
     en curso) se omite sin error; la siguiente petición ya los tendrá. */
  try{ $uv=(int)$p->query('PRAGMA user_version')->fetchColumn();
    if($uv<3&&(int)$p->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('records','audit')")->fetchColumn()===2){
      $p->exec('DROP INDEX IF EXISTS idx_records_col');
      $p->exec('CREATE INDEX IF NOT EXISTS idx_records_col_id ON records(col,deleted_at,id DESC)');
      $p->exec('CREATE INDEX IF NOT EXISTS idx_audit_action ON audit(action,id DESC)');
      $p->exec('PRAGMA user_version=3');
    }
    if($uv<4&&(int)$p->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='records'")->fetchColumn()===1){
      /* VERI*FACTU Fase 2: tablas fiscales en instalaciones existentes. */
      foreach($GLOBALS['vf_sql'] as $s) $p->exec($s);
      $p->exec('PRAGMA user_version=4');
    }
    if($uv<5&&(int)$p->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='verifactu_envios'")->fetchColumn()===1){
      /* 2.4.8: columna resolucion en verifactu_envios (constancia de la revisión manual). La migración es transaccional: si algo falla, la columna no queda a medias. */
      $p->exec('BEGIN IMMEDIATE');
      try{
        $cols=array_column($p->query('PRAGMA table_info(verifactu_envios)')->fetchAll(),'name');
        if(!in_array('resolucion',$cols,true)) $p->exec('ALTER TABLE verifactu_envios ADD COLUMN resolucion TEXT');
        $p->exec('PRAGMA user_version=5');
        $p->exec('COMMIT');
      }catch(Throwable $e){ try{ $p->exec('ROLLBACK'); }catch(Throwable $x){} throw $e; }
    }
  }catch(Throwable $e){ error_log('GestGam migración fiscal fallida: '.$e->getMessage()); $GLOBALS['vf_esquema_ok']=false; }
  /* Verificación: las tablas fiscales deben existir. Si faltan, las operaciones VERI*FACTU quedan bloqueadas (verifactu_activo / vf_esquema_ok) en vez de fallar a medias. Durante la instalación (GG_INSTALLING) las tablas aún no existen y es normal: las crea migrate(). */
  if(!defined('GG_INSTALLING')&&($GLOBALS['vf_esquema_ok']??true)&&(int)$p->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('verifactu_records','verifactu_chain','verifactu_events','verifactu_queue','verifactu_envios')")->fetchColumn()<5){ error_log('GestGam migración fiscal: faltan tablas VERI*FACTU'); $GLOBALS['vf_esquema_ok']=false; }
  return $p;
}
function q(string $sql,array $p=[]):PDOStatement{ $s=db()->prepare($sql); $s->execute($p); if(preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i',$sql)) $GLOBALS['gg_rec_cache']=[]; return $s; }
function qa(string $sql,array $p=[]):array{ return q($sql,$p)->fetchAll(); }
function q1(string $sql,array $p=[]){ $r=q($sql,$p)->fetch(); return $r===false?null:$r; }
function qv(string $sql,array $p=[]){ $r=q($sql,$p)->fetch(PDO::FETCH_NUM); return $r===false?null:$r[0]; }
function tx(callable $f){
  if($GLOBALS['gg_tx']>0){ $GLOBALS['gg_tx']++; try{ return $f(); } finally{ $GLOBALS['gg_tx']--; } }
  db()->exec('BEGIN IMMEDIATE'); $GLOBALS['gg_tx']=1;
  try{ $r=$f(); db()->exec('COMMIT'); return $r; }
  catch(Throwable $e){ try{ db()->exec('ROLLBACK'); }catch(Throwable $x){} throw $e; }
  finally{ $GLOBALS['gg_tx']=0; }
}
function next_id(string $col):int{
  q('INSERT OR IGNORE INTO seq(col,n) VALUES(?,0)',[$col]); q('UPDATE seq SET n=n+1 WHERE col=?',[$col]);
  return (int)qv('SELECT n FROM seq WHERE col=?',[$col]);
}
$vf_sql=[
  'CREATE TABLE IF NOT EXISTS verifactu_config(id INTEGER PRIMARY KEY AUTOINCREMENT,taxpayer_nif TEXT NOT NULL UNIQUE,taxpayer_name TEXT NOT NULL,enabled INTEGER NOT NULL DEFAULT 0,environment TEXT NOT NULL DEFAULT \'test\' CHECK(environment IN (\'test\',\'prod\')),operating_mode TEXT NOT NULL DEFAULT \'verifactu\' CHECK(operating_mode IN (\'verifactu\',\'no_verifactu\')),certificate_reference TEXT,created_at INTEGER NOT NULL,updated_at INTEGER NOT NULL)',
  'CREATE TABLE IF NOT EXISTS verifactu_records(id INTEGER PRIMARY KEY AUTOINCREMENT,taxpayer_id INTEGER NOT NULL REFERENCES verifactu_config(id),invoice_col TEXT NOT NULL DEFAULT \'facturas\',invoice_id INTEGER NOT NULL,record_type TEXT NOT NULL CHECK(record_type IN (\'alta\',\'anulacion\')),intento INTEGER NOT NULL DEFAULT 1,record_timestamp TEXT NOT NULL,payload TEXT NOT NULL,previous_record_id INTEGER REFERENCES verifactu_records(id),previous_hash TEXT NOT NULL DEFAULT \'\',current_hash TEXT NOT NULL UNIQUE,xml_payload TEXT,created_at INTEGER NOT NULL,UNIQUE(taxpayer_id,invoice_col,invoice_id,record_type,intento))',
  'CREATE TRIGGER IF NOT EXISTS verifactu_records_no_update BEFORE UPDATE ON verifactu_records BEGIN SELECT RAISE(ABORT,\'verifactu_records es solo de añadir\'); END',
  'CREATE TRIGGER IF NOT EXISTS verifactu_records_no_delete BEFORE DELETE ON verifactu_records BEGIN SELECT RAISE(ABORT,\'verifactu_records es solo de añadir\'); END',
  'CREATE INDEX IF NOT EXISTS idx_vf_records_taxpayer ON verifactu_records(taxpayer_id,id)',
  'CREATE INDEX IF NOT EXISTS idx_vf_records_invoice ON verifactu_records(invoice_col,invoice_id)',
  'CREATE TABLE IF NOT EXISTS verifactu_chain(taxpayer_id INTEGER PRIMARY KEY REFERENCES verifactu_config(id) ON DELETE CASCADE,last_record_id INTEGER REFERENCES verifactu_records(id),last_hash TEXT NOT NULL DEFAULT \'\',updated_at INTEGER NOT NULL)',
  'CREATE TABLE IF NOT EXISTS verifactu_submissions(id INTEGER PRIMARY KEY AUTOINCREMENT,taxpayer_id INTEGER NOT NULL REFERENCES verifactu_config(id),batch_reference TEXT NOT NULL UNIQUE,xml_payload TEXT NOT NULL,submitted_at INTEGER,response_received_at INTEGER,submission_status TEXT NOT NULL DEFAULT \'pending\',attempts INTEGER NOT NULL DEFAULT 0)',
  'CREATE INDEX IF NOT EXISTS idx_vf_submissions_taxpayer ON verifactu_submissions(taxpayer_id,id)',
  'CREATE TABLE IF NOT EXISTS verifactu_submission_records(submission_id INTEGER NOT NULL REFERENCES verifactu_submissions(id) ON DELETE CASCADE,record_id INTEGER NOT NULL REFERENCES verifactu_records(id),PRIMARY KEY(submission_id,record_id))',
  'CREATE TABLE IF NOT EXISTS verifactu_responses(id INTEGER PRIMARY KEY AUTOINCREMENT,submission_id INTEGER NOT NULL REFERENCES verifactu_submissions(id) ON DELETE CASCADE,response_payload TEXT NOT NULL,response_status TEXT NOT NULL,error_code TEXT,error_description TEXT,received_at INTEGER NOT NULL)',
  'CREATE INDEX IF NOT EXISTS idx_vf_responses_submission ON verifactu_responses(submission_id)',
  'CREATE TABLE IF NOT EXISTS verifactu_envios(id INTEGER PRIMARY KEY AUTOINCREMENT,registro_id INTEGER NOT NULL,entorno TEXT NOT NULL,modo TEXT NOT NULL,endpoint TEXT NOT NULL,estado TEXT NOT NULL,http_status INTEGER,respuesta TEXT,resolucion TEXT,created_at INTEGER NOT NULL)',
  'CREATE TABLE IF NOT EXISTS verifactu_events(id INTEGER PRIMARY KEY AUTOINCREMENT,taxpayer_id INTEGER NOT NULL REFERENCES verifactu_config(id),event_type TEXT NOT NULL,event_timestamp TEXT NOT NULL,event_payload TEXT NOT NULL,previous_hash TEXT NOT NULL DEFAULT \'\',current_hash TEXT NOT NULL,created_at INTEGER NOT NULL)',
  'CREATE TRIGGER IF NOT EXISTS verifactu_events_no_update BEFORE UPDATE ON verifactu_events BEGIN SELECT RAISE(ABORT,\'verifactu_events es solo de añadir\'); END',
  'CREATE TRIGGER IF NOT EXISTS verifactu_events_no_delete BEFORE DELETE ON verifactu_events BEGIN SELECT RAISE(ABORT,\'verifactu_events es solo de añadir\'); END',
  'CREATE INDEX IF NOT EXISTS idx_vf_events_taxpayer ON verifactu_events(taxpayer_id,id)',
  'CREATE TABLE IF NOT EXISTS verifactu_queue(id INTEGER PRIMARY KEY AUTOINCREMENT,taxpayer_id INTEGER NOT NULL REFERENCES verifactu_config(id),invoice_col TEXT NOT NULL DEFAULT \'facturas\',invoice_id INTEGER NOT NULL,operation TEXT NOT NULL CHECK(operation IN (\'alta\',\'anulacion\')),idempotency_key TEXT NOT NULL UNIQUE,status TEXT NOT NULL DEFAULT \'pending\' CHECK(status IN (\'pending\',\'processing\',\'submitted\',\'accepted\',\'accepted_with_errors\',\'rejected\',\'retry\',\'manual_review\')),attempts INTEGER NOT NULL DEFAULT 0,next_attempt_at INTEGER,error_message TEXT,created_at INTEGER NOT NULL,processed_at INTEGER,lease_owner TEXT,lease_expires_at INTEGER,intento INTEGER NOT NULL DEFAULT 1)',
  'CREATE INDEX IF NOT EXISTS idx_vf_queue_status ON verifactu_queue(status,next_attempt_at)',
  'CREATE INDEX IF NOT EXISTS idx_vf_queue_invoice ON verifactu_queue(invoice_col,invoice_id)',
];
function migrate():void{
  $db=db();
  $sql=[
  'CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY AUTOINCREMENT,email TEXT NOT NULL UNIQUE COLLATE NOCASE,nombre TEXT NOT NULL,roles TEXT NOT NULL DEFAULT \'["Lector"]\',estado TEXT NOT NULL DEFAULT \'Pendiente\',pass_hash TEXT,totp_secret TEXT,totp_pending TEXT,totp_last_step INTEGER NOT NULL DEFAULT 0,recovery TEXT,token_hash TEXT,token_exp INTEGER,socio_id INTEGER,created_at INTEGER NOT NULL,last_login INTEGER,pw_changed_at INTEGER)',
  'CREATE INDEX IF NOT EXISTS idx_users_token ON users(token_hash)',
  'CREATE TABLE IF NOT EXISTS sessions(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,token_hash TEXT NOT NULL UNIQUE,csrf TEXT NOT NULL,created INTEGER NOT NULL,last_seen INTEGER NOT NULL,expires INTEGER NOT NULL,ip TEXT,ua TEXT)',
  'CREATE TABLE IF NOT EXISTS attempts(id INTEGER PRIMARY KEY AUTOINCREMENT,kind TEXT NOT NULL,ip TEXT,k TEXT NOT NULL,ts INTEGER NOT NULL)',
  'CREATE INDEX IF NOT EXISTS idx_attempts ON attempts(kind,k,ts)',
  'CREATE TABLE IF NOT EXISTS records(col TEXT NOT NULL,id INTEGER NOT NULL,data TEXT NOT NULL,owner_id INTEGER,version INTEGER NOT NULL DEFAULT 1,created_at INTEGER NOT NULL,updated_at INTEGER NOT NULL,deleted_at INTEGER,PRIMARY KEY(col,id))',
  'DROP INDEX IF EXISTS idx_records_col',
  'CREATE INDEX IF NOT EXISTS idx_records_col_id ON records(col,deleted_at,id DESC)',
  'CREATE TABLE IF NOT EXISTS seq(col TEXT PRIMARY KEY,n INTEGER NOT NULL)',
  'CREATE TABLE IF NOT EXISTS audit(id INTEGER PRIMARY KEY AUTOINCREMENT,ts INTEGER NOT NULL,user_id INTEGER,email TEXT,ip TEXT,action TEXT NOT NULL,col TEXT,rid INTEGER,detail TEXT,prev TEXT NOT NULL,hash TEXT NOT NULL)',
  'CREATE TRIGGER IF NOT EXISTS audit_no_update BEFORE UPDATE ON audit BEGIN SELECT RAISE(ABORT,\'audit es solo de añadir\'); END',
  'CREATE TRIGGER IF NOT EXISTS audit_no_delete BEFORE DELETE ON audit BEGIN SELECT RAISE(ABORT,\'audit es solo de añadir\'); END',
  'CREATE INDEX IF NOT EXISTS idx_audit_action ON audit(action,id DESC)',
  'CREATE TABLE IF NOT EXISTS files(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT,mime TEXT,size INTEGER,sha TEXT,path TEXT,col TEXT,owner_id INTEGER,ts INTEGER)',
  'CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY,v TEXT)',
  ];
  foreach($GLOBALS['vf_sql'] as $s) $db->exec($s);
  foreach($sql as $s) $db->exec($s);
  /* 2.4.6: la versión transmitida de cada envío queda en
     verifactu_envios.xml_enviado (verifactu_records es solo de añadir:
     nunca se reescribe). */
  $cols=array_column(qa('PRAGMA table_info(verifactu_envios)'),'name');
  if(!in_array('xml_enviado',$cols,true)) $db->exec('ALTER TABLE verifactu_envios ADD COLUMN xml_enviado TEXT');
  /* 2.4.6 rev 4: el sobre SOAP exacto transmitido queda en
     verifactu_envios.soap_enviado, junto al XML (xml_enviado). Así se
     puede reconstruir exactamente qué se transmitió. */
  if(!in_array('soap_enviado',$cols,true)) $db->exec('ALTER TABLE verifactu_envios ADD COLUMN soap_enviado TEXT');
  /* 2.4.8: constancia de la resolución de la revisión manual (no_recibido / aceptado) en cada envío revisado. */
  if(!in_array('resolucion',$cols,true)) $db->exec('ALTER TABLE verifactu_envios ADD COLUMN resolucion TEXT');
  /* 2.4.6 rev 6: lease de envío en la cola (propietario + vencimiento).
     Sin estas columnas, la reclamación no puede distinguir una petición
     activa de una abandonada. */
  $qcols=array_column(qa('PRAGMA table_info(verifactu_queue)'),'name');
  if(!in_array('lease_owner',$qcols,true)) $db->exec('ALTER TABLE verifactu_queue ADD COLUMN lease_owner TEXT');
  if(!in_array('lease_expires_at',$qcols,true)) $db->exec('ALTER TABLE verifactu_queue ADD COLUMN lease_expires_at INTEGER');
  if(!in_array('intento',$qcols,true)) $db->exec('ALTER TABLE verifactu_queue ADD COLUMN intento INTEGER NOT NULL DEFAULT 1');
  /* 2.4.6 rev 7: intentos de alta (subsanación). Una alta rechazada
     por la AEAT no se puede reenviar (mismo XML) ni borrar (registros
     solo de añadir): la subsanación es un nuevo intento. La tabla se
     recrea con la columna intento y la unicidad por intento. La
     recreación es transaccional y verifica el recuento de filas. */
  $rcols=array_column(qa('PRAGMA table_info(verifactu_records)'),'name');
  if(!in_array('intento',$rcols,true)){
    $nAntes=(int)qv('SELECT COUNT(*) FROM verifactu_records');
    $yaTx=$db->inTransaction(); if(!$yaTx) $db->beginTransaction();
    try{
      $db->exec("CREATE TABLE verifactu_records_new(id INTEGER PRIMARY KEY AUTOINCREMENT,taxpayer_id INTEGER NOT NULL REFERENCES verifactu_config(id),invoice_col TEXT NOT NULL DEFAULT 'facturas',invoice_id INTEGER NOT NULL,record_type TEXT NOT NULL CHECK(record_type IN ('alta','anulacion')),intento INTEGER NOT NULL DEFAULT 1,record_timestamp TEXT NOT NULL,payload TEXT NOT NULL,previous_record_id INTEGER REFERENCES verifactu_records(id),previous_hash TEXT NOT NULL DEFAULT '',current_hash TEXT NOT NULL UNIQUE,xml_payload TEXT,created_at INTEGER NOT NULL,UNIQUE(taxpayer_id,invoice_col,invoice_id,record_type,intento))");
      $db->exec('INSERT INTO verifactu_records_new(id,taxpayer_id,invoice_col,invoice_id,record_type,intento,record_timestamp,payload,previous_record_id,previous_hash,current_hash,xml_payload,created_at) SELECT id,taxpayer_id,invoice_col,invoice_id,record_type,1,record_timestamp,payload,previous_record_id,previous_hash,current_hash,xml_payload,created_at FROM verifactu_records');
      $db->exec('DROP TABLE verifactu_records');
      $db->exec('ALTER TABLE verifactu_records_new RENAME TO verifactu_records');
      $db->exec("CREATE TRIGGER IF NOT EXISTS verifactu_records_no_update BEFORE UPDATE ON verifactu_records BEGIN SELECT RAISE(ABORT,'verifactu_records es solo de añadir'); END");
      $db->exec("CREATE TRIGGER IF NOT EXISTS verifactu_records_no_delete BEFORE DELETE ON verifactu_records BEGIN SELECT RAISE(ABORT,'verifactu_records es solo de añadir'); END");
      $nDespues=(int)qv('SELECT COUNT(*) FROM verifactu_records');
      if($nDespues!==$nAntes) throw new Exception('Migración verifactu_records: recuento incoherente ('.$nAntes.' -> '.$nDespues.')');
      if(!$yaTx) $db->commit();
    }catch(Throwable $e){ if(!$yaTx&&$db->inTransaction()) $db->rollBack(); throw $e; }
  }
  $db->exec('PRAGMA user_version=4');
}

/* ---------- Utilidades de petición ---------- */
/* ===== 3. HTTP y seguridad ===== */

function client_ip():string{
  $ip=$_SERVER['REMOTE_ADDR']??'0.0.0.0'; $tp=getenv('GESTGAM_TRUSTED_PROXY');
  if($tp&&in_array($ip,array_map('trim',explode(',',$tp)),true)&&!empty($_SERVER['HTTP_X_FORWARDED_FOR'])){
    $xff=explode(',',$_SERVER['HTTP_X_FORWARDED_FOR']); $c=trim(end($xff)); if(filter_var($c,FILTER_VALIDATE_IP)) return $c;
  }
  return $ip;
}
function is_https():bool{
  if(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off') return true;
  $tp=getenv('GESTGAM_TRUSTED_PROXY');
  return (bool)($tp&&($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https'&&in_array($_SERVER['REMOTE_ADDR']??'',array_map('trim',explode(',',$tp)),true));
}
function http_allowed():bool{ return in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)||getenv('GESTGAM_ALLOW_HTTP')==='1'; }
function app_path():string{ $p=rtrim(dirname($_SERVER['SCRIPT_NAME']??'/'),'/\\'); return $p===''?'/':$p; }
function sec_headers():void{
  header('Content-Type: application/json; charset=utf-8'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');
  header('Referrer-Policy: no-referrer'); header('X-Frame-Options: DENY'); header('Cross-Origin-Resource-Policy: same-origin');
  header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  if(is_https()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
function origin_ok():bool{
  $o=$_SERVER['HTTP_ORIGIN']??''; if($o===''){ $o=$_SERVER['HTTP_REFERER']??''; if($o==='') return false; /* Un POST sin Origin ni Referer no es del navegador: se rechaza (evita CSRF de login). */ }
  $h=parse_url($o,PHP_URL_HOST); $p=parse_url($o,PHP_URL_PORT);
  $host=$_SERVER['HTTP_HOST']??''; $oh=$h.($p?':'.$p:'');
  $sch=strtolower((string)parse_url($o,PHP_URL_SCHEME)); return $h&&strcasecmp($oh,$host)===0&&$sch===(is_https()?'https':'http');
}
function json_out(array $d,int $code=200):void{ http_response_code($code); echo je($d); exit; }
/* ===== 4. Roles y permisos básicos ===== */

function has_role(array $u,array $r):bool{ return (bool)array_intersect($u['roles'],$r); }
function role_in(array $u,array $r):bool{ return has_role($u,$r); }
function is_priv(array $u):bool{ return has_role($u,PRIV); }
function need(array $u,array $r):void{ if(!has_role($u,$r)) fail('No tienes permiso para esta acción',403); }

/* ---------- Ajustes, claves y criptografía ---------- */
/* ===== 5. Ajustes y cifrado ===== */

function setting(string $k,$d=null){ $v=qv('SELECT v FROM settings WHERE k=?',[$k]); return $v===null?$d:$v; }
function set_setting(string $k,string $v):void{ q('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v',[$k,$v]); }
function app_key(string $label):string{
  static $m=null;
  if($m===null){ $f=data_dir().'/app.key'; $h=is_file($f)?trim((string)file_get_contents($f)):''; if(strlen($h)!==64||!ctype_xdigit($h)) fail('Falta la clave de la aplicación (app.key).',500); $m=hex2bin($h); }
  return hash_hmac('sha256',$label,$m,true);
}
function enc(string $p,string $label='enc'):string{
  $iv=random_bytes(12); $c=openssl_encrypt($p,'aes-256-gcm',app_key($label),OPENSSL_RAW_DATA,$iv,$tag,'gg');
  return base64_encode($iv.$tag.$c);
}
function dec(string $b,string $label='enc'){
  $r=base64_decode($b,true); if($r===false||strlen($r)<28) return null;
  $p=openssl_decrypt(substr($r,28),'aes-256-gcm',app_key($label),OPENSSL_RAW_DATA,substr($r,0,12),substr($r,12,16),'gg');
  return $p===false?null:$p;
}
/* IBAN en reposo: se guarda cifrado con enc() (AES-256-GCM) y el prefijo
   'ENC:'. En listados y exportaciones se muestra enmascarado (••••1234);
   el valor completo solo se descifra al usarlo (remesa, XML) o con la
   acción iban_ver (Admin/Editor, auditada). */
function iban_cifrar(string $iban):string{ return 'ENC:'.enc($iban,'iban'); }
function iban_descifrar($v):?string{
  if(!is_string($v)||$v==='') return null;
  if(str_starts_with($v,'ENC:')) return dec(substr($v,4),'iban');
  return $v; /* legado sin cifrar: se devuelve tal cual hasta que la migración lo cifre */
}
function iban_mascara($v):string{
  $d=iban_descifrar($v); if($d===null||$d==='') return '';
  $n=sepa_normalizar_iban($d); if($n==='') return '';
  return '••••'.substr($n,-4);
}
function iban_es_mascara($v):bool{ return is_string($v)&&str_starts_with($v,'••••'); }
/* Migración idempotente: cifra los IBAN en texto plano que sigan en
   socios/proveedores/cuentas sin perder datos (los inválidos se dejan
   tal cual). Se llama al guardar (desde hook()) y desde el cron. */
function iban_migrar(?string $solo=null,?int $excluir=null,?array $u=null):int{
  $n=0;
  foreach($solo!==null?[$solo]:['socios','proveedores','cuentas'] as $col){
    foreach(rec_all($col) as $r){
      if($excluir!==null&&(int)$r['id']===$excluir) continue;
      $v=$r['data']['iban']??null;
      if(!is_string($v)||$v===''||str_starts_with($v,'ENC:')) continue;
      $norm=sepa_normalizar_iban($v);
      if(!sepa_validar_iban($norm)) continue;
      $d=$r['data']; $d['iban']=iban_cifrar($norm);
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),$col,(int)$r['id']]);
      $n++;
    }
  }
  if($n>0&&$u!==null) audit('iban_migrar',$solo,null,['migrados'=>$n],$u);
  return $n;
}
/* ===== 6. Contraseñas y 2FA ===== */

function pw_pre(string $p):string{ return base64_encode(hash_hmac('sha256',$p,app_key('pepper'),true)); }
function pw_hash(string $p):string{
  $pre=pw_pre($p);
  return defined('PASSWORD_ARGON2ID')?password_hash($pre,PASSWORD_ARGON2ID):password_hash($pre,PASSWORD_BCRYPT,['cost'=>12]);
}
function pw_ok(string $p,?string $h):bool{ return $h?password_verify(pw_pre($p),$h):false; }
function dummy_hash():string{ $h=setting('dummy_hash'); if(!$h){ $h=pw_hash(bin2hex(random_bytes(12))); set_setting('dummy_hash',$h); } return $h; }
function pw_check(string $p,string $email=''):void{
  if(mb_strlen($p)<12) fail('La contraseña debe tener al menos 12 caracteres.',422);
  if(mb_strlen($p)>200) fail('Contraseña demasiado larga.',422);
  $l=mb_strtolower($p); $loc=strtolower(explode('@',$email)[0]);
  if(strlen($loc)>=4&&strpos($l,$loc)!==false) fail('La contraseña no puede contener tu email.',422);
  if(count(array_unique(preg_split('//u',$l,-1,PREG_SPLIT_NO_EMPTY)))<5) fail('Contraseña demasiado simple.',422);
  foreach(['password','contraseña','contrasena','123456789','qwertyuiop','bojosxtu','gestgam','saludmental'] as $w) if(strpos($l,$w)!==false) fail('Contraseña demasiado previsible.',422);
}
function b32e(string $b):string{
  $a='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits=''; foreach(str_split($b) as $c) $bits.=str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT);
  $o=''; foreach(str_split($bits,5) as $ch) $o.=$a[bindec(str_pad($ch,5,'0'))]; return $o;
}
function totp_at(string $secret,int $step):string{
  $h=hash_hmac('sha1',pack('N2',0,$step),$secret,true); $o=ord($h[19])&15;
  $v=((ord($h[$o])&127)<<24)|(ord($h[$o+1])<<16)|(ord($h[$o+2])<<8)|ord($h[$o+3]);
  return str_pad((string)($v%1000000),6,'0',STR_PAD_LEFT);
}
function totp_check(array $u,string $code):bool{
  $sec=dec((string)($u['totp_secret']??'')); if($sec===null||!preg_match('/^\d{6}$/',$code)) return false;
  $now=intdiv(time(),30);
  for($i=-1;$i<=1;$i++){ $st=$now+$i; if(hash_equals(totp_at($sec,$st),$code)){ $n=q('UPDATE users SET totp_last_step=? WHERE id=? AND totp_last_step<?',[$st,$u['id'],$st]); if($n->rowCount()===1) return true; } }
  return false;
}
function recovery_new():array{
  $codes=[]; $hashes=[];
  for($i=0;$i<10;$i++){ $c=substr(bin2hex(random_bytes(5)),0,5).'-'.substr(bin2hex(random_bytes(5)),0,5); $codes[]=$c; $hashes[]=hash_hmac('sha256',$c,app_key('rec')); }
  return [$codes,$hashes];
}

/* ---------- Límite de intentos, auditoría y sesiones ---------- */
/* ===== 7. Límites y auditoría ===== */

function rl_hits(string $kind,string $k,int $win):int{ return (int)qv('SELECT COUNT(*) FROM attempts WHERE kind=? AND k=? AND ts>?',[$kind,$k,time()-$win]); }
function rl_add(string $kind,string $k):void{ q('INSERT INTO attempts(kind,ip,k,ts) VALUES(?,?,?,?)',[$kind,client_ip(),$k,time()]); }
function audit(string $action,?string $col=null,$rid=null,$detail=null,?array $u=null):void{
  tx(function() use($action,$col,$rid,$detail,$u){
    $prev=(string)(qv('SELECT hash FROM audit ORDER BY id DESC LIMIT 1')?:'');
    $row=[time(),isset($u['id'])?(int)$u['id']:null,$u['email']??null,client_ip(),$action,$col,$rid===null?null:(int)$rid,$detail===null?null:je($detail)];
    $h=hash('sha256',$prev.'|'.je($row));
    q('INSERT INTO audit(ts,user_id,email,ip,action,col,rid,detail,prev,hash) VALUES(?,?,?,?,?,?,?,?,?,?)',array_merge($row,[$prev,$h]));
  });
}
/* ===== 8. Sesión y usuarios ===== */

function auth():array{
  static $c=null; if($c!==null) return $c;
  $tok=$_COOKIE['gg_sid']??''; if(!is_string($tok)||!preg_match('/^[a-f0-9]{64}$/',$tok)) fail('No autenticado',401,['code'=>'auth']);
  $s=q1('SELECT s.id AS sid,s.csrf,s.last_seen,s.expires,u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token_hash=?',[hash('sha256',$tok)]);
  $now=time();
  if(!$s||(int)$s['expires']<$now||$now-(int)$s['last_seen']>SESSION_IDLE||$s['estado']!=='Activo'){ if($s) q('DELETE FROM sessions WHERE id=?',[$s['sid']]); fail('Sesión caducada',401,['code'=>'auth']); }
  if($now-(int)$s['last_seen']>60) q('UPDATE sessions SET last_seen=? WHERE id=?',[$now,$s['sid']]);
  $s['id']=(int)$s['id']; $s['roles']=jd($s['roles'])?:['Lector']; return $c=$s;
}
function session_new(array $u):string{
  $tok=bin2hex(random_bytes(32)); $csrf=bin2hex(random_bytes(24)); $now=time();
  q('INSERT INTO sessions(user_id,token_hash,csrf,created,last_seen,expires,ip,ua) VALUES(?,?,?,?,?,?,?,?)',[$u['id'],hash('sha256',$tok),$csrf,$now,$now,$now+SESSION_MAX,client_ip(),substr($_SERVER['HTTP_USER_AGENT']??'',0,200)]);
  q('DELETE FROM sessions WHERE user_id=? AND id NOT IN(SELECT id FROM sessions WHERE user_id=? ORDER BY id DESC LIMIT 5)',[$u['id'],$u['id']]);
  setcookie('gg_sid',$tok,['expires'=>0,'path'=>app_path(),'secure'=>is_https(),'httponly'=>true,'samesite'=>'Strict']);
  return $csrf;
}
function needs2fa(array $u):bool{ return setting('require_2fa_privileged','1')==='1'&&is_priv($u)&&empty($u['totp_secret']); }
function me_payload(array $u):array{
  return ['id'=>(int)$u['id'],'email'=>$u['email'],'nombre'=>$u['nombre'],'roles'=>$u['roles'],'totp'=>!empty($u['totp_secret']),'must_enroll_2fa'=>needs2fa($u),'csrf'=>$u['csrf'],'org'=>setting('org_nombre','Asociación'),'idioma'=>setting('idioma','es'),'data_en_webroot'=>!empty($GLOBALS['GG_DATA_IN_WEBROOT']),'version'=>GG_VERSION];
}
function user_by_email(string $e){ $u=q1('SELECT * FROM users WHERE email=?',[strtolower($e)]); if($u) $u['roles']=jd($u['roles'])?:['Lector']; return $u; }
function reauth(array $u,array $in):void{
  $k='ra:'.$u['id']; if(rl_hits('reauth',$k,900)>=5) fail('Demasiados intentos. Espera 15 minutos.',429);
  $row=q1('SELECT pass_hash FROM users WHERE id=?',[$u['id']]);
  if(!pw_ok((string)($in['password_confirm']??''),$row['pass_hash']??null)){ rl_add('reauth',$k); audit('reauth_fail',null,null,null,$u); fail('Contraseña incorrecta.',403,['code'=>'reauth']); }
}

/* ---------- Esquema: define campos, permisos y reglas de cada colección ---------- */
/* ===== 9. Esquema, permisos y proyección ===== */

function P($a,$e,$v,$s,$l,$j=''):array{ return ['Admin'=>$a,'Editor'=>$e,'Voluntario'=>$v,'Socio'=>$s,'Lector'=>$l,'Junta'=>$j]; }
/* Catalán: etiquetas del esquema ES->CA. Solo etiquetas ('l'), nunca valores de enum (son datos). */
function i18n_ca():array{ static $m=null; if($m!==null) return $m; $m=[
'Socios'=>'Socis', 'Grupos'=>'Grups', 'Espacios'=>'Espais', 'Actividades'=>'Activitats', 'Asistencias'=>'Assistències',
'Voluntarios'=>'Voluntaris', 'Horas de voluntariado'=>'Hores de voluntariat', 'Acompañamientos'=>'Acompanyaments', 'Sesiones de acompañamiento'=>'Sessions d’acompanyament', 'Tareas'=>'Tasques',
'Comentarios de tarea'=>'Comentaris de tasca', 'Comentario'=>'Comentari', 'Mensajes'=>'Missatges', 'Documentos'=>'Documents', 'Economía'=>'Economia',
'Subvenciones'=>'Subvencions', 'Cuotas y pagos'=>'Quotes i pagaments', 'Donativos'=>'Donatius', 'Campañas'=>'Campanyes', 'Eventos y entradas'=>'Esdeveniments i entrades',
'Entradas'=>'Entrades', 'Reservas de actividades'=>'Reserves d’activitats', 'Lista de espera'=>'Llista d’espera', 'Contactos'=>'Contactes', 'Entidades colaboradoras'=>'Entitats col·laboradores',
'Contenidos del portal'=>'Continguts del portal', 'Ideas y propuestas'=>'Idees i propostes', 'Avisos'=>'Avisos', 'Automatizaciones'=>'Automatitzacions', 'Mis recordatorios'=>'Els meus recordatoris',
'Nombre'=>'Nom', 'Apellidos'=>'Cognoms', 'DNI/NIE (para el certificado)'=>'DNI/NIE (per al certificat)', 'Email'=>'Correu electrònic', 'Teléfono'=>'Telèfon',
'Dirección'=>'Adreça', 'Población'=>'Població', 'Fecha de alta'=>'Data d’alta', 'Estado'=>'Estat', 'Fecha de baja'=>'Data de baixa',
'Cuota'=>'Quota', 'Importe cuota (€)'=>'Import de quota (€)', 'Consentimiento RGPD'=>'Consentiment RGPD', 'Fecha del consentimiento'=>'Data del consentiment', 'Notas'=>'Notes',
'Notas administrativas (nunca datos de salud)'=>'Notes administratives (mai dades de salut)', 'Anonimizado'=>'Anonimitzat', 'Descripción'=>'Descripció', 'Email del coordinador'=>'Correu del coordinador/a', 'Días'=>'Dies',
'Hora de inicio'=>'Hora d’inici', 'Hora de fin'=>'Hora de fi', 'Plazas'=>'Places', 'Lugar'=>'Lloc', 'Ubicación'=>'Ubicació',
'Categoría'=>'Categoria', 'Capacidad'=>'Capacitat', 'Título'=>'Títol', 'Tipo'=>'Tipus', 'Fecha'=>'Data',
'Espacio'=>'Espai', 'Responsable'=>'Responsable', 'Aforo'=>'Aforament', 'Grupos (máx. 2)'=>'Grups (màx. 2)', 'Resultados y observaciones'=>'Resultats i observacions',
'Actividad'=>'Activitat', 'Socio'=>'Soci', 'Presente'=>'Present', 'Nota'=>'Nota', 'Persona acompañada'=>'Persona acompanyada',
'Voluntario/a'=>'Voluntari/a', 'Objetivo (sin datos clínicos)'=>'Objectiu (sense dades clíniques)', 'Fecha de inicio'=>'Data d’inici', 'Próxima cita'=>'Pròxima cita', 'Próxima sesión'=>'Pròxima sessió',
'Duración (min)'=>'Durada (min)', 'Resumen (sin datos clínicos)'=>'Resum (sense dades clíniques)', 'Asignada a'=>'Assignada a', 'Vence'=>'Venç', 'Prioridad'=>'Prioritat',
'Para'=>'Per a', 'Asunto'=>'Assumpte', 'Mensaje'=>'Missatge', 'Leído'=>'Llegit', 'Archivo (PDF/imagen)'=>'Arxiu (PDF/imatge)',
'Concepto'=>'Concepte', 'Importe (€)'=>'Import (€)', 'Factura'=>'Factura', 'Método'=>'Mètode', 'Fecha de pago'=>'Data de pagament',
'Entidad'=>'Entitat', 'Solicitado (€)'=>'Sol·licitat (€)', 'Concedido (€)'=>'Concedit (€)', 'Justificante'=>'Justificant', 'Inicio'=>'Inici',
'Fin'=>'Fi', 'Límite de justificación'=>'Límit de justificació', 'Año'=>'Any', 'Anónimo'=>'Anònim', 'Nº de certificado'=>'Núm. de certificat',
'Objetivo (€)'=>'Objectiu (€)', 'Precio (€)'=>'Preu (€)', 'Código'=>'Codi', 'Titular'=>'Titular', 'Usada el'=>'Utilitzada el',
'Validada por'=>'Validada per', 'Validada el'=>'Validada el', 'Motivo'=>'Motiu', 'Horas'=>'Hores', 'Años de conservación'=>'Anys de conservació',
'Máximo de horas por día'=>'Màxim d’hores per dia', 'Remitente de emails'=>'Remitent de correus', 'Nombre de la entidad'=>'Nom de l’entitat', 'Cargo'=>'Càrrec', 'Formación'=>'Formació',
'Disponibilidad'=>'Disponibilitat', 'Convenio firmado'=>'Conveni signat', 'Áreas'=>'Àrees', 'Grupo'=>'Grup', 'Tarea'=>'Tasca',
'Solicitud'=>'Sol·licitud', 'Subvención'=>'Subvenció', 'Evento'=>'Esdeveniment', 'Acompañamiento'=>'Acompanyament', 'Texto'=>'Text',
'Texto (sin HTML)'=>'Text (sense HTML)', 'Texto del aviso'=>'Text de l’avís', 'Dirigido a'=>'Adreçat a', 'Disparador'=>'Disparador', 'Frecuencia'=>'Freqüència',
'Días de antelación'=>'Dies d’antelació', 'Recordatorio'=>'Recordatori', 'Publicado'=>'Publicat', 'Visible en el portal'=>'Visible al portal', 'Visible en el portal público'=>'Visible al portal públic',
'Visible para socios y voluntarios'=>'Visible per a socis i voluntaris', 'Roles'=>'Rols', 'Socio vinculado'=>'Soci vinculat', 'Activa'=>'Activa', 'Hecho'=>'Fet','Proyectos'=>'Projectes','Proyecto'=>'Projecte','Presupuesto (€)'=>'Pressupost (€)',
    'Grupos'=>'Grups','Actividades'=>'Activitats','Notas'=>'Notes','Fecha de fin'=>'Data de fi','Fecha de inicio'=>'Data d’inici',
 'Plantillas de documento'=>'Plantilles de document', 'Documentos generados'=>'Documents generats', 'Importaciones'=>'Importacions', 'Colección'=>'Col·lecció', 'Contenido (HTML)'=>'Contingut (HTML)', 'Orientación'=>'Orientació', 'Grupo de versiones'=>'Grup de versions', 'Plantilla'=>'Plantilla', 'Registro'=>'Registre', 'Generado por'=>'Generat per', 'Archivo'=>'Fitxer', 'Modo'=>'Mode', 'Filas'=>'Files', 'Creadas'=>'Creades', 'Actualizadas'=>'Actualitzades', 'Omitidas'=>'Omeses', 'Con error'=>'Amb error', 'Detalle (para revertir)'=>'Detall (per revertir)', 'Histórica'=>'Històrica', 'Completada'=>'Completada', 'Revertida'=>'Revertida', 'Datos y documentos'=>'Dades i documents',];
  return $m; }
function traducir_esquema(array &$S):void{ if(setting('idioma','es')!=='ca') return; $m=i18n_ca();
  foreach($S as &$c){ if(isset($c['l'])&&isset($m[$c['l']])) $c['l']=$m[$c['l']];
    if(!empty($c['f'])&&is_array($c['f'])) foreach($c['f'] as &$f) if(isset($f['l'])&&isset($m[$f['l']])) $f['l']=$m[$f['l']]; } }
/* Esquema dirigido por servidor: cada colección define sus campos,
   permisos y traducción. Cambiar un campo aquí cambia listados,
   formularios, informes y proyección a la vez. Un campo nuevo debe
   añadirse con su traducción en i18n_ca() y su validación en vfield(). */
function schema():array{
  static $S=null; if($S!==null) return $S;
  $s=fn($l,$m=120,$r=0)=>['t'=>'s','l'=>$l,'max'=>$m,'req'=>$r];
  $x=fn($l,$m=2000,$r=0)=>['t'=>'x','l'=>$l,'max'=>$m,'req'=>$r];
  $d=fn($l,$r=0)=>['t'=>'d','l'=>$l,'req'=>$r];
  $tm=fn($l)=>['t'=>'t','l'=>$l];
  $em=fn($l,$r=0)=>['t'=>'e','l'=>$l,'req'=>$r];
  $ph=fn($l)=>['t'=>'p','l'=>$l];
  $n=fn($l,$min=0,$max=1000000,$r=0)=>['t'=>'n','l'=>$l,'min'=>$min,'max'=>$max,'req'=>$r];
  $i=fn($l,$min=0,$max=100000,$r=0)=>['t'=>'i','l'=>$l,'min'=>$min,'max'=>$max,'req'=>$r];
  $b=fn($l)=>['t'=>'b','l'=>$l];
  $en=fn($l,$v,$def=null,$r=0)=>['t'=>'en','l'=>$l,'v'=>$v,'def'=>$def,'req'=>$r];
  $ref=fn($l,$c,$r=0)=>['t'=>'ref','l'=>$l,'c'=>$c,'req'=>$r];
  $refs=fn($l,$c,$max=20)=>['t'=>'refs','l'=>$l,'c'=>$c,'max'=>$max];
  $ms=fn($l,$v)=>['t'=>'ms','l'=>$l,'v'=>$v];
  $dni=fn($l)=>['t'=>'dni','l'=>$l]; $nif=fn($l,$max=20)=>['t'=>'nif','l'=>$l,'max'=>$max];
  $f=fn($l)=>['t'=>'f','l'=>$l]; $c=fn($l)=>['t'=>'c','l'=>$l];
  $ST=['Admin','Editor']; $ALL=['Admin','Editor','Voluntario','Socio','Lector']; $W=['Admin','Editor','Voluntario','Socio'];
  $S=[
  'socios'=>['l'=>'Socios','sens'=>1,'title'=>['nombre','apellidos'],'f'=>[
     'nombre'=>$s('Nombre',80,1),'apellidos'=>$s('Apellidos',120,1),'dni'=>$nif('DNI/NIE/CIF'),'email'=>$em('Email'),'telefono'=>$ph('Teléfono'),
     'direccion'=>$s('Dirección',160),'cp'=>$s('C.P.',10),'poblacion'=>$s('Población',80),'fecha_alta'=>$d('Fecha de alta'),
     'estado'=>$en('Estado',['Alta','Pendiente','Baja'],'Alta',1),'fecha_baja'=>$d('Fecha de baja'),
     'periodicidad'=>$en('Cuota',['Anual','Exento'],'Anual'),'cuota'=>$n('Importe cuota (€)',0,5000),'iban'=>$s('IBAN',34),'domiciliacion'=>$b('Autoriza domiciliación'),'bic'=>$s('BIC',11),'mandato_ref'=>$s('Referencia del mandato SEPA',35),'mandato_fecha'=>$d('Fecha de firma del mandato'),'tipo_deudor'=>$en('Tipo de deudor',['Persona','Empresa'],'Persona'),'mandato_tipo'=>$en('Tipo de mandato',['CORE','B2B'],'CORE'),'mandato_orig_ref'=>$s('Mandato original: referencia',35),'mandato_orig_iban'=>$s('Mandato original: IBAN',34),'mandato_orig_acreedor'=>$s('Mandato original: acreedor',35),'mandato_orig_acreedor_nombre'=>$s('Mandato original: nombre acreedor',70),
     'grupos'=>$refs('Grupos','grupos'),'roles'=>$ms('Roles',['Socio','Voluntario','Junta']),
     'consentimiento'=>$b('Consentimiento RGPD'),'consentimiento_fecha'=>$d('Fecha del consentimiento'),
     'notas'=>$x('Notas administrativas (nunca datos de salud)',500),'anonimizado'=>$b('Anonimizado')],
     'ro'=>['fecha_baja','anonimizado','mandato_orig_ref','mandato_orig_iban','mandato_orig_acreedor','mandato_orig_acreedor_nombre'],'r'=>P('all','all','coord','own','','auth') /* Junta: lectura */,'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'grupos'=>['l'=>'Grupos','title'=>['nombre'],'f'=>[
     'nombre'=>$s('Nombre',80,1),'descripcion'=>$x('Descripción',600),'lugar'=>$ref('Lugar','espacios'),'coordinador_email'=>$em('Email del coordinador')+['pick'=>'voluntarios'],
     'dias'=>$ms('Días',['L','M','X','J','V','S','D']),'hora_inicio'=>$tm('Hora de inicio'),'hora_fin'=>$tm('Hora de fin'),'duracion_min'=>$i('Duración habitual (min)',0,1440),'color'=>$c('Color'),'fecha_inicio'=>$d('Fecha inicio'),'fecha_fin'=>$d('Fecha fin'),'plazas'=>$i('Plazas',0,500),
     'estado'=>$en('Estado',['Activo','Completo','Inactivo'],'Activo',1)],
     'r'=>P('all','all','auth','auth','auth','auth') /* Junta: lectura */,'c'=>['Admin'],'u'=>['Admin'],'d'=>['Admin']],
  'espacios'=>['l'=>'Espacios','title'=>['nombre'],'f'=>['nombre'=>$s('Nombre',80,1),'ubicacion'=>$s('Ubicación',160),'aforo'=>$i('Aforo',0,2000),'notas'=>$x('Notas',400)],
     'r'=>P('all','all','auth','auth','auth'),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'actividades'=>['l'=>'Actividades','title'=>['titulo'],'f'=>[
     'titulo'=>$s('Título',120,1),'tipo'=>$en('Tipo',['Taller','Charla','Sesión de grupo','Evento','Otro'],'Taller',1),'fecha'=>$d('Fecha inicio',1),'fecha_fin'=>$d('Fecha fin'),
     'hora_inicio'=>$tm('Inicio'),'hora_fin'=>$tm('Fin'),'duracion_min'=>$i('Duración (min)',0,1440),'color'=>$c('Color'),'espacio_id'=>$ref('Espacio','espacios'),'grupos'=>$refs('Grupos (máx. 2)','grupos',2),'voluntarios'=>$refs('Voluntarios/as','voluntarios',20),
     'responsable_email'=>$em('Responsable')+['pick'=>'voluntarios'],'aforo'=>$i('Aforo',0,2000),'publica'=>$b('Visible en el portal público'),
     'estado'=>$en('Estado',['Planificada','Realizada','Cancelada'],'Planificada',1),'descripcion'=>$x('Descripción',1000),'resultados'=>$x('Resultados y observaciones',2000)],
     'r'=>P('all','all','auth','auth','auth','auth') /* Junta: lectura */,'hide'=>['resultados'],'own'=>['responsable_email'],
     'c'=>['Admin'],'cf'=>['titulo','tipo','fecha','fecha_fin','hora_inicio','hora_fin','duracion_min','espacio_id','grupos','voluntarios','aforo','descripcion'],
     'force'=>['publica'=>false,'responsable_email'=>'@email'],'u'=>['Admin'],'uf'=>['resultados','estado'],'d'=>['Admin']],
  'proyectos'=>['l'=>'Proyectos','title'=>['titulo'],'f'=>[
      'codigo'=>$s('Código',40),'titulo'=>$s('Título',120,1),'descripcion'=>$x('Descripción',1000),'justificacion'=>$x('Justificación / necesidad',1000),
      'estado'=>$en('Estado',['Borrador','Planificado','Aprobado','En curso','Pausado','Suspendido','Finalizado','Cancelado'],'Planificado',1),
      'responsable_email'=>$em('Responsable')+['pick'=>'voluntarios'],
      'grupos'=>$refs('Grupos','grupos',5),'actividades'=>$refs('Actividades','actividades',20),
      'fecha_inicio'=>$d('Fecha de inicio'),'fecha_fin'=>$d('Fecha de fin'),
      'presupuesto'=>$n('Presupuesto (€)',0,10000000),'prioridad'=>$en('Prioridad',['Baja','Media','Alta'],'Media',1),
      'objetivos'=>$x('Objetivo general',1000),'objetivos_especificos'=>$x('Objetivos específicos',1000),'destinatarios'=>$x('Destinatarios / población beneficiaria',600),'ambito'=>$s('Ámbito territorial',120),'riesgo'=>$en('Nivel de riesgo',['Bajo','Medio','Alto'],'Bajo',1),'resultados'=>$x('Resultados esperados',1000),
      'avance'=>$n('Avance (%)',0,100),
      'notas'=>$x('Notas',1000)],
      'r'=>P('all','all','auth','auth','auth'),'own'=>['responsable_email'],
      'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'fases'=>['l'=>'Fases de proyecto','title'=>['titulo'],'f'=>[
      'proyecto_id'=>$ref('Proyecto','proyectos',1),
      'titulo'=>$s('Título',120,1),'descripcion'=>$x('Descripción',600),
      'fecha_inicio'=>$d('Fecha de inicio'),'fecha_fin'=>$d('Fecha de fin'),
      'estado'=>$en('Estado',['Pendiente','En curso','Completada','Cancelada'],'Pendiente',1),
      'responsable_email'=>$em('Responsable')+['pick'=>'voluntarios'],
      'notas'=>$x('Notas',600)],
      'r'=>P('all','all','auth','auth','auth'),'own'=>['responsable_email'],
      'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'proyecto_partidas'=>['l'=>'Partidas de proyecto','title'=>['concepto'],'f'=>[
      'proyecto_id'=>$ref('Proyecto','proyectos',1),'concepto'=>$s('Concepto',160,1),
      'categoria'=>$en('Categoría',['Personal','Material','Desplazamientos','Servicios externos','Alquileres','Comunicación','Otros'],'Otros',1),
      'importe_previsto'=>$n('Importe previsto (€)',0,10000000),'notas'=>$x('Notas',500)],
      'r'=>P('all','all','auth','auth','auth'),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'proyecto_financiacion'=>['l'=>'Financiación de proyecto','title'=>['fuente'],'f'=>[
      'proyecto_id'=>$ref('Proyecto','proyectos',1),
      'fuente'=>$en('Fuente',['Subvención','Fondos propios','Donativos','Cuotas','Otra'],'Subvención',1),
      'subvencion_id'=>$ref('Subvención','subvenciones'),
      'importe_asignado'=>$n('Importe asignado (€)',0,10000000,1),'notas'=>$x('Notas',500)],
      'r'=>P('all','all','auth','auth','auth'),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'proyecto_hitos'=>['l'=>'Hitos de proyecto','title'=>['titulo'],'f'=>[
      'proyecto_id'=>$ref('Proyecto','proyectos',1),'titulo'=>$s('Título',160,1),
      'fecha'=>$d('Fecha prevista'),'estado'=>$en('Estado',['Pendiente','Alcanzado','Retrasado','Cancelado'],'Pendiente',1),
      'responsable_email'=>$em('Responsable')+['pick'=>'voluntarios'],'notas'=>$x('Notas',500)],
      'r'=>P('all','all','auth','auth','auth'),'own'=>['responsable_email'],'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'proyecto_indicadores'=>['l'=>'Indicadores de proyecto','title'=>['nombre'],'f'=>[
      'proyecto_id'=>$ref('Proyecto','proyectos',1),'nombre'=>$s('Indicador',160,1),
      'tipo'=>$en('Tipo',['Cuantitativo','Cualitativo'],'Cuantitativo',1),
      'unidad'=>$s('Unidad',40),'objetivo'=>$n('Objetivo',0,10000000),'resultado'=>$n('Resultado',0,10000000),
      'evidencia'=>$x('Evidencia / fuente',500),'notas'=>$x('Notas',500)],
      'r'=>P('all','all','auth','auth','auth'),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'asistencias'=>['l'=>'Asistencias','title'=>['actividad_id'],'f'=>['actividad_id'=>$ref('Actividad','actividades',1),'grupo_id'=>$ref('Grupo','grupos'),'socio_id'=>$ref('Socio','socios'),'voluntario_id'=>$ref('Voluntario/a','voluntarios'),'fecha'=>$d('Fecha de la sesión'),'presente'=>$b('Presente'),'justificada'=>$b('Falta justificada'),'nota'=>$s('Nota',200)],
     'r'=>P('all','all','coord','',''),'c'=>[],'u'=>[],'d'=>['Admin']],
  'voluntarios'=>['l'=>'Voluntarios','sens'=>1,'title'=>['nombre'],'f'=>[
     'socio_id'=>$ref('Socio vinculado','socios'),'nombre'=>$s('Nombre',120,1),'apellidos'=>$s('Apellidos',120),'email'=>$em('Email',1),'telefono'=>$ph('Teléfono'),'areas'=>$s('Áreas',200),
     'disponibilidad'=>$s('Disponibilidad',200),'estado'=>$en('Estado',['Activo','Pausa','Baja'],'Activo',1),'fecha_alta'=>$d('Fecha de alta'),'formacion'=>$x('Formación',300),'grupos'=>$refs('Grupos','grupos')],
     'own'=>['email'],'r'=>P('all','all','own','','','auth') /* Junta: lectura */,'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'horas'=>['l'=>'Horas de voluntariado','title'=>['persona_email','fecha'],'f'=>[
     'persona_email'=>$em('Voluntario/a',1),'fecha'=>$d('Fecha',1),'horas'=>$n('Horas',0.25,24,1),'tipo'=>$en('Tipo',['Actividad','Acompañamiento','Gestión','Otro'],'Actividad',1),
     'actividad_id'=>$ref('Actividad','actividades'),'acompanamiento_id'=>$ref('Acompañamiento','acompanamientos'),'sesion_id'=>$ref('Sesión','acompanamiento_sesiones'),'descripcion'=>$s('Descripción',200),
     'estado'=>$en('Estado',['Pendiente','Validada','Rechazada'],'Pendiente',1),'validada_por'=>$s('Validada por',160),'validada_el'=>$d('Validada el'),'motivo'=>$s('Motivo',200)],
     'ro'=>['estado','validada_por','validada_el','motivo','sesion_id'],'own'=>['persona_email'],'r'=>P('all','all','own','',''),
     'c'=>['Admin','Editor','Voluntario'],'cf'=>['fecha','horas','tipo','actividad_id','descripcion'],'force'=>['persona_email'=>'@email'],
     'u'=>['Admin','Editor','Voluntario'],'uf'=>['fecha','horas','tipo','actividad_id','descripcion'],'d'=>['Admin','Voluntario']],
  'acompanamientos'=>['l'=>'Acompañamientos','sens'=>1,'title'=>['voluntario_email'],'f'=>[
     'socio_id'=>$ref('Persona acompañada','socios',1),'voluntario_email'=>$em('Voluntario/a',1),'fecha_inicio'=>$d('Inicio'),
     'estado'=>$en('Estado',['Activo','Pausado','Finalizado'],'Activo',1),'frecuencia'=>$s('Frecuencia',80),'objetivo'=>$x('Objetivo (sin datos clínicos)',300),'proxima_cita'=>$d('Próxima cita')],
     'own'=>['voluntario_email'],'r'=>P('all','all','own','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'acompanamiento_sesiones'=>['l'=>'Sesiones de acompañamiento','sens'=>1,'title'=>['fecha'],'f'=>[
     'acompanamiento_id'=>$ref('Acompañamiento','acompanamientos',1),'fecha'=>$d('Fecha',1),'duracion_min'=>$i('Duración (min)',5,480,1),
     'horas'=>$n('Horas de voluntariado',0,24),'resumen'=>$x('Resumen (sin datos clínicos)',500),'proxima'=>$d('Próxima sesión')],
     'r'=>P('all','all','own','',''),'c'=>['Admin','Editor','Voluntario'],'cf'=>['acompanamiento_id','fecha','duracion_min','horas','resumen','proxima'],
     'u'=>['Admin','Editor','Voluntario'],'uf'=>['duracion_min','horas','resumen','proxima'],'d'=>['Admin']],
  'tareas'=>['l'=>'Tareas','title'=>['titulo'],'f'=>[
     'titulo'=>$s('Título',120,1),'descripcion'=>$x('Descripción',1000),'asignado_email'=>$em('Asignada a')+['pick'=>'usuarios'],'vence'=>$d('Vence'),
     'grupo_id'=>$ref('Grupo','grupos'),'proyecto_id'=>$ref('Proyecto','proyectos'),'actividad_id'=>$ref('Actividad','actividades'),
     'prioridad'=>$en('Prioridad',['Baja','Media','Alta'],'Media',1),'estado'=>$en('Estado',['Pendiente','En curso','Hecha'],'Pendiente',1)],
     'own'=>['asignado_email'],'r'=>P('all','all','own','','','own'),'c'=>['Admin','Editor','Voluntario'],'cf'=>['titulo','descripcion','vence','prioridad','grupo_id','proyecto_id','actividad_id'],
     'force'=>['asignado_email'=>'@email'],'u'=>['Admin','Editor','Voluntario','Junta'],'uf'=>['estado'],'d'=>['Admin','Editor']],
  'comentarios'=>['l'=>'Comentarios de tarea','title'=>['texto'],'f'=>['tarea_id'=>$ref('Tarea','tareas',1),'texto'=>$x('Comentario',1000,1)],
     'r'=>P('all','all','own','',''),'c'=>['Admin','Editor','Voluntario'],'cf'=>['tarea_id','texto'],'u'=>[],'d'=>['Admin']],
  'mensajes'=>['l'=>'Mensajes','title'=>['asunto'],'f'=>[
     'para_email'=>$em('Para',1),'asunto'=>$s('Asunto',150,1),'cuerpo'=>$x('Mensaje',3000,1),'de_email'=>$em('De'),'leido'=>$b('Leído')],
     'ro'=>['de_email'],'own'=>['para_email','de_email'],'r'=>P('own','own','own','own',''),'c'=>$W,'cf'=>['para_email','asunto','cuerpo'],
     'sys'=>['de_email'=>'@email'],'u'=>$W,'uf'=>['leido'],'d'=>$W],
  'documentos'=>['l'=>'Documentos','title'=>['titulo'],'f'=>[
     'titulo'=>$s('Título',150,1),'categoria'=>$en('Categoría',['Estatutos','Actas','Memorias','Protocolos','Cartel','Para firmar','Para entregar','Otros'],'Otros',1),'fecha'=>$d('Fecha'),
     'entidad'=>$en('Vinculado a',['General','Grupo','Proyecto','Subvención','Actividad','Socio','Voluntario','Usuario'],'General'),'entidad_id'=>$i('ID del registro vinculado',0,100000000),
     'publico'=>$b('Visible para socios y voluntarios'),'archivo'=>$f('Archivo (PDF/imagen)')],
     'r'=>P('all','all','auth','auth','auth'),'rf'=>fn($d,$u)=>!empty($d['publico']),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
      'cf'=>['titulo','categoria','fecha','entidad','entidad_id','publico','archivo']],
  'economia'=>['l'=>'Economía','title'=>['concepto'],'f'=>[
     'tipo'=>$en('Tipo',['Ingreso','Gasto'],'Gasto',1),'fecha'=>$d('Fecha',1),'concepto'=>$s('Concepto',160,1),'importe'=>$n('Importe (€)',0.01,10000000,1),
     'categoria'=>$s('Categoría',60),'subvencion_id'=>$ref('Subvención','subvenciones'),
     'proyecto_id'=>$ref('Proyecto','proyectos'),'grupo_id'=>$ref('Grupo','grupos'),'voluntario_id'=>$ref('Voluntario/a','voluntarios'),'actividad_id'=>$ref('Actividad','actividades'),'socio_id'=>$ref('Socio','socios'),'factura'=>$f('Factura'),'factura_id'=>$ref('Factura','facturas'),
     'proveedor'=>$s('Proveedor',120),'vencimiento'=>$d('Vencimiento'),'metodo'=>$en('Método',['Efectivo','Transferencia','Bizum','Otro']),'cuenta_id'=>$ref('Cuenta','cuentas'),'subv_partida_id'=>$ref('Partida de subvención','subv_partidas'),'proyecto_partida_id'=>$ref('Partida de proyecto','proyecto_partidas'),'importe_imputado'=>$n('Importe imputado a subvención (€)',0,10000000),'notas'=>$x('Notas',500),
     'estado'=>$en('Estado',['Previsto','Confirmado'],'Confirmado',1)],
     'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
     'cf'=>['tipo','fecha','concepto','importe','categoria','grupo_id','actividad_id','proyecto_id','proyecto_partida_id','subvencion_id','subv_partida_id','importe_imputado','factura','factura_id','proveedor','vencimiento','metodo','cuenta_id','notas','estado']],
  'subv_imputaciones'=>['l'=>'Imputaciones a subvenciones','title'=>['importe'],'f'=>[
      'gasto_id'=>$ref('Gasto','economia',1),
      'subvencion_id'=>$ref('Subvención','subvenciones',1),
      'subv_partida_id'=>$ref('Partida','subv_partidas'),
      'importe'=>$n('Importe imputado (€)',0,10000000,1),
      'notas'=>$x('Notas',500)],
      'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
      'cf'=>['gasto_id','subvencion_id','subv_partida_id','importe','notas'],
      'uf'=>['gasto_id','subvencion_id','subv_partida_id','importe','notas']],
  'presupuestos'=>['l'=>'Presupuestos','title'=>['categoria','anio'],'f'=>[
      'anio'=>$i('Año',2000,2100,1),
      'categoria'=>$s('Categoría',60,1),
      'tipo'=>$en('Tipo',['Ingreso','Gasto'],'Gasto',1),
      'proyecto_id'=>$ref('Proyecto','proyectos'),'grupo_id'=>$ref('Grupo','grupos'),
      'importe_previsto'=>$n('Importe previsto (€)',0,10000000,1),
      'notas'=>$x('Notas',500)],
      'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'subvenciones'=>['l'=>'Subvenciones','title'=>['nombre'],'f'=>[
     'nombre'=>$s('Nombre',150,1),'entidad'=>$s('Entidad',120),'proyecto_id'=>$ref('Proyecto','proyectos'),'grupo_id'=>$ref('Grupo','grupos'),'importe_solicitado'=>$n('Solicitado (€)',0,10000000),'importe_concedido'=>$n('Concedido (€)',0,10000000),
     'estado'=>$en('Estado',['Solicitada','Concedida','Denegada','Justificada'],'Solicitada',1),'fecha_solicitud'=>$d('Solicitud'),'fecha_limite'=>$d('Límite de justificación'),
     'expediente'=>$s('Código de expediente',80),'convocatoria'=>$s('Convocatoria / programa',160),'enlace_convocatoria'=>$s('Enlace a la convocatoria',300),'bdns'=>$s('Nº convocatoria / BDNS',60),
     'fecha_apertura'=>$d('Apertura de la convocatoria'),'fecha_cierre'=>$d('Cierre de presentación'),'fecha_presentacion'=>$d('Fecha de presentación'),'registro_entrada'=>$s('Registro de entrada',80),
     'responsable'=>$s('Responsable interno',120),'modalidad'=>$en('Modalidad',['Concurrencia competitiva','Nominativa','Convenio','Otra']),
     'fecha_resolucion'=>$d('Fecha de resolución'),'fecha_aceptacion'=>$d('Fecha de aceptación'),
     'ejecucion_desde'=>$d('Ejecución desde'),'ejecucion_hasta'=>$d('Ejecución hasta'),
     'porcentaje_financiacion'=>$n('Porcentaje de financiación (%)',0,100),'cofinanciacion'=>$n('Cofinanciación obligatoria (€)',0,10000000),
     'modalidad_justificacion'=>$en('Modalidad de justificación',['Cuenta justificativa','Módulos','Estados contables','Otra']),
     'obligaciones_publicidad'=>$x('Obligaciones de publicidad',500),'condiciones'=>$x('Condiciones especiales',1000),
     'justificante'=>$f('Justificante'),'notas'=>$x('Notas',600)],
     'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'pagos'=>['l'=>'Cuotas y pagos','title'=>['concepto'],'f'=>[
     'socio_id'=>$ref('Socio','socios',1),'concepto'=>$s('Concepto',120,1),'anio'=>$i('Año',2000,2100),'importe'=>$n('Importe (€)',0,100000,1),
     'estado'=>$en('Estado',['Pendiente','Pagado','Devuelto','Anulado'],'Pendiente',1),'factura_id'=>$ref('Factura','facturas'),'fecha_pago'=>$d('Fecha de pago'),'metodo'=>$en('Método',['Efectivo','Transferencia','Domiciliación','Bizum']),'vencimiento'=>$d('Vencimiento'),'remesa_id'=>$ref('Remesa','remesas'),'economia_id'=>$ref('Movimiento de cobro','economia'),'sepa_mandato_huella'=>$s('Huella del mandato SEPA',64)],
      'ro'=>['remesa_id','sepa_mandato_huella','factura_id','economia_id'],
     'ownsoc'=>'socio_id','r'=>P('all','all','','own',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'donativos'=>['l'=>'Donativos','title'=>['donante_nombre'],'f'=>[
     'donante_nombre'=>$s('Nombre',120,1),'donante_dni'=>$nif('DNI/NIF (para el certificado)'),'donante_email'=>$em('Email'),'importe'=>$n('Importe (€)',0.01,1000000,1),
     'fecha'=>$d('Fecha',1),'estado'=>$en('Estado',['Pendiente','Recibido'],'Pendiente',1),'metodo'=>$en('Método',['Efectivo','Transferencia','Bizum','Otro']),
     'proyecto_id'=>$ref('Proyecto','proyectos'),'campana_id'=>$ref('Campaña','campanas'),
     'num_certificado'=>$s('Nº de certificado',20),'certificado'=>$b('Certificado'),'certificado_fecha'=>$d('Fecha del certificado'),'anonimo'=>$b('Anónimo')],
     'ro'=>['num_certificado','certificado','certificado_fecha'],'r'=>P('all','all','','own',''),'c'=>['Admin','Editor','Socio'],'cf'=>['donante_nombre','importe','fecha','metodo','anonimo','proyecto_id','campana_id'],
     'force'=>['estado'=>'Pendiente'],'u'=>$ST,'d'=>['Admin']],
  'proveedores'=>['l'=>'Proveedores','title'=>['nombre'],'f'=>[
      'nombre'=>$s('Nombre',150,1),'cif'=>$nif('CIF/NIF'),'contacto'=>$s('Persona de contacto',120),
      'telefono'=>$ph('Teléfono'),'email'=>$em('Email'),'direccion'=>$s('Dirección',200),
      'iban'=>$s('IBAN / cuenta',34),'notas'=>$x('Notas',500)],
      'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
      'cf'=>['nombre','cif','contacto','telefono','email','direccion','iban','notas'],
      'uf'=>['nombre','cif','contacto','telefono','email','direccion','iban','notas']],
   'facturas'=>['l'=>'Facturas','title'=>['serie','numero'],'f'=>[
      'tipo'=>$en('Tipo',['Emitida','Recibida'],'Emitida',1),'serie'=>$s('Serie',4,1),'numero'=>$i('Número',1,999999),
      'fecha'=>$d('Fecha de emisión',1),'vencimiento'=>$d('Vencimiento'),
      'proveedor_id'=>$ref('Proveedor','proveedores'),'socio_id'=>$ref('Socio','socios'),'cuenta_id'=>$ref('Cuenta','cuentas'),
      'cliente_nombre'=>$s('Cliente / razón social',150),'cliente_dni'=>$nif('DNI/NIF del cliente'),
      'cliente_pais'=>$s('País del cliente (código ISO, p. ej. ES)',2),'cliente_id_otro_tipo'=>$en('Tipo de identificación extranjera (IDOtro: 02 NIF-IVA, 03 Pasaporte, 04 Doc. oficial, 05 Cert. residencia, 06 Otro, 07 No censado)',['02','03','04','05','06','07']),'cliente_id_otro'=>$s('Identificador extranjero (IDOtro)',50),
      'concepto'=>$s('Concepto',200,1),'base'=>$n('Base imponible (€)',-10000000,10000000,1),
      'iva_pct'=>$n('IVA (%)',0,100,1),'iva'=>$n('Cuota IVA (€)',-10000000,10000000),'total'=>$n('Total (€)',-10000000,10000000),
      'estado'=>$en('Estado',['Pendiente','Pagada','Vencida','Anulada'],'Pendiente',1),
      'economia_id'=>$ref('Movimiento económico','economia'),'archivo'=>$f('Archivo (PDF)'),'notas'=>$x('Notas',500),'sepa_fichero'=>$s('Fichero SEPA',80),'sepa_fecha'=>$d('Fecha del fichero SEPA'),'sepa_mandato_huella'=>$s('Huella del mandato SEPA',64),'sepa_cobro_confirmado'=>$s('Cobro SEPA confirmado',1),'sepa_cobro_origen'=>$s('Origen de la confirmación de cobro SEPA',40),'sepa_cobro_fecha'=>$d('Fecha de confirmación del cobro SEPA'),'sepa_cobro_motivo'=>$x('Motivo del cobro manual SEPA',500),       'rectifica_id'=>$ref('Factura original','facturas'),'sustituida_por'=>$ref('Rectificativa por sustitución (R2)','facturas'),'tipo_rectificativa'=>$en('Tipo de rectificativa',['R1','R2','R3','R4','R5']),'tipo_fiscal'=>$en('Tipo de factura fiscal (F1 completa / F2 simplificada; vacío = inferir por destinatario)',['F1','F2']),'clase_rectificativa'=>$en('Clase de rectificativa (S sustitutiva / I por diferencias)',['S','I']),'motivo_rectificativa'=>$x('Motivo de la rectificación',500),'conciliacion_r2'=>$s('Conciliación R2',80),'cobro_previo_importe'=>$n('Cobro ya contabilizado en recibos (€)',0,10000000),'desglose_fiscal'=>$x('Desglose fiscal (JSON: [{impuesto, clave_regimen, calificacion, tipo_impositivo, base, cuota}]; vacío = desglose único)',8000)],
      'ro'=>['numero','iva','total','economia_id','sepa_fichero','sepa_fecha','sepa_mandato_huella','sepa_cobro_confirmado','sepa_cobro_origen','sepa_cobro_fecha','sepa_cobro_motivo','sustituida_por','conciliacion_r2','cobro_previo_importe'], /* 2.4.5: conciliacion_r2 solo la escribe a_factura_conciliar_r2() con UPDATE directo; en 'f' para que build_data() no la borre en un update genérico, en 'ro' para que el CRUD no la toque. */ /* Auditoría 2.4.2: sustituida_por solo la escribe a_factura_rectificar() con UPDATE directo (bypass rec_write); el CRUD genérico ya no puede fijar una sustitución falsa. */
      'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
      'cf'=>['tipo','serie','fecha','vencimiento','proveedor_id','socio_id','cliente_nombre','cliente_dni','tipo_fiscal','desglose_fiscal','concepto','base','iva_pct','estado','cuenta_id','archivo','notas'],
      'uf'=>['tipo','serie','fecha','vencimiento','proveedor_id','socio_id','cliente_nombre','cliente_dni','concepto','base','iva_pct','estado','cuenta_id','archivo','notas']], /* Auditoría 2.4.1: rectifica_id/tipo/motivo fuera de uf: la única vía para crear rectificativas es a_factura_rectificar(). */
   'factura_lineas'=>['l'=>'Líneas de factura','title'=>['descripcion'],'f'=>[
      'factura_id'=>$ref('Factura','facturas',1),'descripcion'=>$s('Descripción',200,1),
      'cantidad'=>$n('Cantidad',0,100000,1),'precio'=>$n('Precio unitario (€)',0,1000000,1),
      'importe'=>$n('Importe (€)',0,100000000)],
      'ro'=>['importe'],
      'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
      'cf'=>['factura_id','descripcion','cantidad','precio'],
      'uf'=>['factura_id','descripcion','cantidad','precio']],
'cuentas'=>['l'=>'Cuentas','title'=>['nombre'],'f'=>[
      'nombre'=>$s('Nombre',120,1),'tipo'=>$en('Tipo',['Banco','Caja','Otro'],'Banco',1),
      'banco'=>$s('Banco',120),'iban'=>$s('IBAN / cuenta',34),
      'saldo_inicial'=>$n('Saldo inicial (€)',-10000000,10000000),'activa'=>$b('Activa'),'notas'=>$x('Notas',500)],
      'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
      'cf'=>['nombre','tipo','banco','iban','saldo_inicial','activa','notas'],
      'uf'=>['nombre','tipo','banco','iban','saldo_inicial','activa','notas']],
'remesas'=>['l'=>'Remesas','title'=>['fecha'],'f'=>[
      'fecha'=>$d('Fecha',1),'cuenta_id'=>$ref('Cuenta','cuentas',1),
      'estado'=>$en('Estado',['Preparada','Generada','Enviada','Cobrada','Devuelta','Anulada'],'Preparada',1),
      'total'=>$n('Total (€)',0,10000000),'notas'=>$x('Notas',500),'sepa_fichero'=>$s('Fichero SEPA',80),'sepa_fecha'=>$d('Fecha del fichero SEPA'),'sepa_preavisada'=>$d('Fecha de preaviso SEPA')],
      'ro'=>['total','sepa_fichero','sepa_fecha','sepa_preavisada'],
      'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
      'cf'=>['fecha','cuenta_id','notas'],
      'uf'=>['fecha','cuenta_id','estado','notas']],
'subv_partidas'=>['l'=>'Partidas de subvención','title'=>['concepto'],'f'=>[
      'subvencion_id'=>$ref('Subvención','subvenciones',1),
      'concepto'=>$s('Concepto',160,1),
      'importe_previsto'=>$n('Importe previsto (€)',0,10000000),
      'importe_justificado'=>$n('Importe justificado (€)',0,10000000),
      'notas'=>$x('Notas',500)],
      'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin'],
      'cf'=>['subvencion_id','concepto','importe_previsto','notas'],
      'uf'=>['subvencion_id','concepto','importe_previsto','notas']],
'campanas'=>['l'=>'Campañas','title'=>['nombre'],'f'=>['nombre'=>$s('Nombre',120,1),'descripcion'=>$x('Descripción',800),'objetivo_eur'=>$n('Objetivo (€)',0,10000000),
     'inicio'=>$d('Inicio'),'fin'=>$d('Fin'),'estado'=>$en('Estado',['Planificada','Activa','Cerrada'],'Planificada',1)],
     'r'=>P('all','all','auth','auth','auth'),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'eventos'=>['l'=>'Eventos y entradas','title'=>['nombre'],'f'=>['nombre'=>$s('Nombre',120,1),'fecha'=>$d('Fecha',1),'lugar'=>$s('Lugar',120),'aforo'=>$i('Aforo',0,10000),
     'precio'=>$n('Precio (€)',0,10000),'estado'=>$en('Estado',['Planificado','Abierto','Cerrado','Realizado'],'Planificado',1),'descripcion'=>$x('Descripción',800),'publico'=>$b('Visible en el portal')],
     'r'=>P('all','all','auth','auth','auth'),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'entradas'=>['l'=>'Entradas','title'=>['codigo'],'f'=>['evento_id'=>$ref('Evento','eventos',1),'codigo'=>$s('Código',20),'titular'=>$s('Titular',120,1),'email'=>$em('Email'),
     'estado'=>$en('Estado',['Emitida','Usada'],'Emitida',1),'usada_el'=>$s('Usada el',30),'validada_por'=>$s('Validada por',160)],
     'ro'=>['evento_id','codigo','estado','usada_el','validada_por'],'r'=>P('all','all','','',''),'c'=>[],'u'=>$ST,'uf'=>['titular','email'],'d'=>['Admin']],
  'reservas'=>['l'=>'Reservas de actividades','title'=>['nombre'],'f'=>[
     'actividad_id'=>$ref('Actividad','actividades',1),'nombre'=>$s('Nombre',120,1),'email'=>$em('Email',1),'telefono'=>$ph('Teléfono'),
     'estado'=>$en('Estado',['Pendiente','Confirmada','Cancelada'],'Pendiente',1),'notas'=>$s('Notas',200)],
     'own'=>['email'],'r'=>P('all','all','own','own',''),'c'=>$W,'cf'=>['actividad_id','telefono','notas'],'force'=>['nombre'=>'@name','email'=>'@email'],
     'u'=>$W,'uf'=>['estado'],'d'=>['Admin']],
  'lista_espera'=>['l'=>'Lista de espera','title'=>['nombre'],'f'=>[
     'grupo_id'=>$ref('Grupo','grupos',1),'socio_id'=>$ref('Socio','socios'),'nombre'=>$s('Nombre',120,1),'email'=>$em('Email'),'telefono'=>$ph('Teléfono'),
     'estado'=>$en('Estado',['Pendiente','Contactado','Admitido','Descartado'],'Pendiente',1),'posicion'=>$i('Posición',0,10000),'notas'=>$s('Notas',200)],
     'ro'=>['posicion'],'own'=>['email'],'r'=>P('all','all','own','own',''),'c'=>['Admin'],'cf'=>['grupo_id','telefono','notas'],'force'=>['nombre'=>'@name','email'=>'@email'],
     'u'=>['Admin'],'d'=>['Admin']],
  'pertenencias'=>['l'=>'Pertenencias','title'=>['socio_id'],'f'=>[
     'socio_id'=>$ref('Socio','socios',1),'grupo_id'=>$ref('Grupo','grupos',1),'fecha_alta'=>$d('Fecha de alta',1),'fecha_baja'=>$d('Fecha de baja'),
     'estado'=>$en('Estado',['Activa','Finalizada'],'Activa',1),'motivo_baja'=>$s('Motivo de baja',200)],
     'r'=>P('all','all','auth','auth','auth','auth') /* Junta: lectura */,'c'=>['Admin'],'u'=>['Admin'],'d'=>['Admin']],
  'contactos'=>['l'=>'Contactos','title'=>['nombre'],'f'=>['nombre'=>$s('Nombre',120,1),'entidad'=>$s('Entidad',120),'cargo'=>$s('Cargo',80),'email'=>$em('Email'),'telefono'=>$ph('Teléfono'),'notas'=>$x('Notas',500)],
     'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'entidades'=>['l'=>'Entidades colaboradoras','title'=>['nombre'],'f'=>['nombre'=>$s('Nombre',120,1),'tipo'=>$s('Tipo',60),'web'=>$s('Web',200),'convenio'=>$b('Convenio firmado'),'notas'=>$x('Notas',500)],
     'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'contenidos'=>['l'=>'Contenidos del portal','title'=>['titulo'],'f'=>['titulo'=>$s('Título',150,1),'tipo'=>$en('Tipo',['Noticia','Transparencia','Página'],'Noticia',1),
     'cuerpo'=>$x('Texto (sin HTML)',20000),'publicado'=>$b('Publicado'),'fecha'=>$d('Fecha')],
     'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'ideas'=>['l'=>'Ideas y propuestas','title'=>['titulo'],'f'=>['titulo'=>$s('Título',150,1),'descripcion'=>$x('Descripción',1500),
     'estado'=>$en('Estado',['Nueva','En estudio','Aprobada','Descartada'],'Nueva',1)],
     'r'=>P('all','all','own','own',''),'c'=>$W,'cf'=>['titulo','descripcion'],'u'=>$ST,'uf'=>['titulo','descripcion','estado'],'d'=>['Admin']],
  'notificaciones'=>['l'=>'Avisos','title'=>['titulo'],'f'=>['titulo'=>$s('Título',150,1),'cuerpo'=>$x('Texto',1000),
     'para_rol'=>$en('Dirigido a',['Todos','Admin','Editor','Voluntario','Socio'],'Todos',1),'para_email'=>$em('O a una persona'),'para_socio_id'=>$ref('O a un socio','socios'),'fecha'=>$d('Fecha'),'remesa_id'=>$ref('Remesa SEPA','remesas'),'email_estado'=>$en('Estado del correo',['pendiente','enviando','enviado','fallido','sin_email'],'pendiente'),'email_intentos'=>$i('Intentos de correo',0,99),'email_motivo'=>$s('Motivo del último fallo',80),'email_reserva'=>$i('Reserva de envío',0,9999999999)],
     'r'=>P('all','all','auth','auth','auth'),'rf'=>fn($d,$u)=>!empty($d['para_socio_id'])?(int)$d['para_socio_id']===(int)(my_socio($u)??0):(!empty($d['para_email'])?strcasecmp((string)$d['para_email'],(string)$u['email'])===0:(($d['para_rol']??'Todos')==='Todos'||in_array($d['para_rol'],$u['roles'],true))),
     'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'automatizaciones'=>['l'=>'Automatizaciones','title'=>['nombre'],'f'=>['nombre'=>$s('Nombre',100,1),'disparador'=>$en('Disparador',['Actividad próxima','Cuota pendiente'],'Actividad próxima',1),
     'dias_antes'=>$i('Días de antelación',0,60),'activa'=>$b('Activa'),'texto'=>$x('Texto del aviso',300)],
     'r'=>P('all','all','','',''),'c'=>$ST,'u'=>$ST,'d'=>['Admin']],
  'recordatorios'=>['l'=>'Mis recordatorios','title'=>['texto'],'f'=>['texto'=>$s('Recordatorio',300,1),'fecha'=>$d('Fecha',1),'hecho'=>$b('Hecho')],
     'r'=>P('own','own','own','own','own'),'c'=>$ALL,'cf'=>['texto','fecha','hecho'],'u'=>$ALL,'uf'=>['texto','fecha','hecho'],'d'=>$ALL],
   'dde_plantillas'=>['l'=>'Plantillas de documento','title'=>['nombre'],'f'=>[
      'nombre'=>$s('Nombre',80,1),'coleccion'=>$en('Colección',['socios','voluntarios','grupos','actividades','contactos','entidades','pertenencias','pagos','donativos','facturas','proyectos','subvenciones','eventos'],'socios',1),
      'contenido'=>$x('Contenido (HTML)',100000,1),'orientacion'=>$en('Orientación',['Vertical','Horizontal'],'Vertical'),'estado'=>$en('Estado',['Activa','Histórica'],'Activa'),
      'grupo_id'=>$i('Grupo de versiones',0,1000000),'version'=>$i('Versión',1,1000)],
      'r'=>P('all','all','','','',''),'c'=>PRIV,'u'=>PRIV,'d'=>['Admin']],
   'dde_documentos'=>['l'=>'Documentos generados','title'=>['plantilla_nombre'],'f'=>[
      'plantilla_nombre'=>$s('Plantilla',80),'coleccion'=>$s('Colección',40),'registro_id'=>$i('Registro',0,1000000),
      'contenido'=>$x('Contenido (HTML)',100000),'generado_por'=>$s('Generado por',120),'fecha'=>$d('Fecha')],
      'r'=>P('all','all','','','',''),'c'=>[],'u'=>[],'d'=>['Admin']],
   'dde_importaciones'=>['l'=>'Importaciones','title'=>['archivo'],'f'=>[
      'coleccion'=>$s('Colección',40),'archivo'=>$s('Archivo',120),'modo'=>$en('Modo',['crear_actualizar','solo_crear','solo_actualizar','usuarios'],'crear_actualizar'),
      'filas_total'=>$i('Filas',0,100000),'filas_creadas'=>$i('Creadas',0,100000),'filas_actualizadas'=>$i('Actualizadas',0,100000),
      'filas_omitidas'=>$i('Omitidas',0,100000),'filas_error'=>$i('Con error',0,100000),'detalle'=>$x('Detalle (para revertir)',2000000),
      'estado'=>$en('Estado',['Completada','Revertida'],'Completada'),'fecha'=>$d('Fecha'),'usuario'=>$s('Usuario',120)],
      'r'=>P('all','all','','','',''),'c'=>[],'u'=>[],'d'=>[]],
  ];
  traducir_esquema($S);
  return $S;
}

/* ---------- Validación ---------- */
function dni_ok(string $d):bool{
  $d=strtoupper($d); $L='TRWAGMYFPDXBNJZSQVHLCKE';
  if(preg_match('/^\d{8}[A-Z]$/',$d)) return $L[(int)substr($d,0,8)%23]===$d[8];
  if(preg_match('/^[XYZ]\d{7}[A-Z]$/',$d)){ $n=(int)(strtr($d[0],'XYZ','012').substr($d,1,7)); return $L[$n%23]===$d[8]; }
  return false;
}
function nif_ok(string $d):bool{
  $d=strtoupper($d); if(dni_ok($d)) return true;
  if(!preg_match('/^[ABCDEFGHJNPQRSUVW][0-9]{7}[0-9A-J]$/',$d)) return false;
  $sum=0; for($i=0;$i<7;$i++){ $n=(int)$d[$i+1]; if($i%2===0){ $n*=2; $sum+=(int)($n/10)+($n%10); } else $sum+=$n; }
  $c=10-($sum%10); if($c===10) $c=0; $let='JABCDEFGHI'[$c]; $tipo=$d[0]; $ctrl=$d[8];
  if(in_array($tipo,['K','P','Q','S'],true)) return $ctrl===$let;
  if(in_array($tipo,['A','B','E','H'],true)) return $ctrl===(string)$c;
  return $ctrl===(string)$c||$ctrl===$let;
}
function vfield(array $sp,$v,bool $aceptaPapelera=false,?array $u=null){
  $l=$sp['l']; $t=$sp['t'];
  if($v===null||$v===''||(is_array($v)&&!$v)){ if(!empty($sp['req'])) fail("«$l» es obligatorio",422); return null; }
  switch($t){
    case 's': case 'x': case 'e': case 'p': case 'dni': case 'nif':
      if(is_int($v)||is_float($v)) $v=(string)$v;
      if(!is_string($v)) fail("«$l» no es válido",422);
      $c=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u','',$v); if($c===null) fail("«$l» tiene una codificación no válida",422); $v=$c;
      if($t!=='x') $v=preg_replace('/\s+/u',' ',$v); $v=trim((string)$v);
      if($v===''){ if(!empty($sp['req'])) fail("«$l» es obligatorio",422); return null; }
      $max=$sp['max']??($t==='e'?160:80); if(mb_strlen($v)>$max) fail("«$l» supera $max caracteres",422);
      if($t==='e'){ $v=strtolower($v); if(!filter_var($v,FILTER_VALIDATE_EMAIL)) fail("«$l» no es un email válido",422); }
      if($t==='p'&&!preg_match('/^[0-9+() .-]{6,20}$/',$v)) fail("«$l» no es un teléfono válido",422);
      if($t==='dni'){ $v=strtoupper(str_replace([' ','-'],'',$v)); if(!dni_ok($v)) fail("«$l» no es un DNI/NIE válido",422); }
      if($t==='nif'){ $v=strtoupper(str_replace([' ','-'],'',$v)); if(!nif_ok($v)) fail("«$l» no es un NIF válido",422); }
      return $v;
    case 'n': if(!is_numeric($v)) fail("«$l» debe ser un número",422); $f=round((float)$v,2); if($f<($sp['min']??0)||$f>($sp['max']??1e9)) fail("«$l» está fuera de rango",422); return $f;
    case 'i': if(!is_numeric($v)||(float)$v!=(int)$v) fail("«$l» debe ser un entero",422); $i=(int)$v; if($i<($sp['min']??0)||$i>($sp['max']??1e9)) fail("«$l» está fuera de rango",422); return $i;
    case 'd': if(!is_string($v)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$v,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[1]<1900||(int)$m[1]>2100) fail("«$l» no es una fecha válida",422); return $v;
    case 't': if(!is_string($v)||!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/',$v)) fail("«$l» no es una hora válida",422); return $v;
    case 'b': if($v===true||$v===1||$v==='1'||$v==='true') return true; if($v===false||$v===0||$v==='0'||$v==='false') return false; fail("«$l» no es válido",422);
    case 'en': if(!is_string($v)||!in_array($v,$sp['v'],true)) fail("«$l» no es un valor permitido",422); return $v;
    case 'ms': if(!is_array($v)) fail("«$l» no es válido",422); $o=[]; foreach($v as $x){ if(!is_string($x)||!in_array($x,$sp['v'],true)) fail("«$l» contiene un valor no permitido",422); $o[$x]=1; } return array_keys($o);
    case 'ref': if(!is_numeric($v)||(int)$v<1) fail("«$l» no es válido",422); if(!rec_get($sp['c'],(int)$v)&&!($aceptaPapelera&&rec_get($sp['c'],(int)$v,true))) fail("«$l»: el registro seleccionado no existe",422); return (int)$v;
    case 'refs': if(!is_array($v)||count($v)>($sp['max']??20)) fail("«$l» no es válido o tiene demasiados elementos",422); $o=[]; foreach($v as $x){ if(!is_numeric($x)||(int)$x<1||(!rec_get($sp['c'],(int)$x)&&!($aceptaPapelera&&rec_get($sp['c'],(int)$x,true)))) fail("«$l»: algún registro no existe",422); $o[(int)$x]=1; } return array_keys($o);
    case 'c': if(!is_string($v)||!preg_match('/^#[0-9a-fA-F]{6}$/',$v)) fail("«$l» no es un color válido",422); return strtolower($v); case 'f': if($v==='__quitar__'){ if(!empty($sp['req'])) fail("«$l» es obligatorio",422); return '__GG_CLEAR__'; } $fr=is_numeric($v)?q1('SELECT id,owner_id FROM files WHERE id=?',[(int)$v]):null; if(!$fr) fail("«$l»: el archivo no existe",422); if(!$aceptaPapelera&&$u&&!is_priv($u)&&(int)$fr['owner_id']!==(int)$u['id']) fail("«$l»: ese archivo no lo has subido tú",403); return (int)$v;
  }
  fail("Tipo de campo desconocido",500);
}
function build_data(array $S,array $raw,array $keepRefs=[],?array $u=null):array{
  $d=[]; foreach($S['f'] as $k=>$sp){ $v=vfield($sp,$raw[$k]??null,in_array($k,$keepRefs,true),$u); if($v==='__GG_CLEAR__') $d[$k]=null; elseif($v!==null) $d[$k]=$v; }
  if(strlen(je($d))>65000) fail('El registro es demasiado grande',422);
  return $d;
}
function force_val($v,array $u){ return $v==='@email'?$u['email']:($v==='@uid'?(int)$u['id']:($v==='@name'?$u['nombre']:($v==='@today'?date('Y-m-d'):$v))); }

/* ---------- Acceso a registros y permisos ---------- */
function rec_cast(array $r):array{ $r['id']=(int)$r['id']; $r['version']=(int)$r['version']; $r['data']=jd($r['data'])?:[]; return $r; }
function rec_all(string $col,bool $deleted=false):array{
  /* Caché por petición: antes cada rec_all() releía y decodificaba toda la tabla
     (el informe o el panel lo hacían 10+ veces). q() la invalida en cualquier escritura. */
  $k=$col.'|'.($deleted?'1':'0');
  if(isset($GLOBALS['gg_rec_cache'][$k])) return $GLOBALS['gg_rec_cache'][$k];
  $o=[]; foreach(qa('SELECT id,data,owner_id,version,created_at,updated_at,deleted_at FROM records WHERE col=? AND deleted_at IS '.($deleted?'NOT ':'').'NULL ORDER BY id DESC',[$col]) as $r) $o[]=rec_cast($r);
  return $GLOBALS['gg_rec_cache'][$k]=$o;
}
function rec_get(string $col,int $id,bool $any=false){
  $r=q1('SELECT id,data,owner_id,version,created_at,updated_at,deleted_at FROM records WHERE col=? AND id=?'.($any?'':' AND deleted_at IS NULL'),[$col,$id]);
  return $r?rec_cast($r):null;
}
function out_rec(array $r,?array $d=null):array{
  return ['id'=>$r['id'],'version'=>$r['version'],'created_at'=>(int)$r['created_at'],'updated_at'=>(int)$r['updated_at'],'owner_id'=>$r['owner_id']===null?null:(int)$r['owner_id'],'deleted'=>!empty($r['deleted_at']),'d'=>$d??$r['data']];
}
function read_scope(string $col,array $u):string{
  $rank=['all'=>4,'coord'=>3,'auth'=>2,'own'=>1,''=>0]; $best='';
  foreach($u['roles'] as $r){ $s=schema()[$col]['r'][$r]??''; if($rank[$s]>$rank[$best]) $best=$s; }
  return $best;
}
function my_socio(array $u){
  static $c=[]; $k=(int)$u['id']; if(array_key_exists($k,$c)) return $c[$k];
  if(!empty($u['socio_id'])) return $c[$k]=(int)$u['socio_id'];
  /* Por email solo si la coincidencia es inequívoca: si dos socios
     comparten correo, no se asigna ninguno (podría ver avisos ajenos);
     hace falta vínculo explícito socio_id. */
  $hits=[]; foreach(rec_all('socios') as $r) if(!empty($r['data']['email'])&&strcasecmp($r['data']['email'],$u['email'])===0) $hits[]=$r['id'];
  return $c[$k]=count($hits)===1?$hits[0]:null;
}
function my_groups(array $u):array{
  static $g=[]; $k=(int)$u['id'];
  if(!isset($g[$k])){ $g[$k]=[]; foreach(rec_all('grupos') as $r) if(strcasecmp((string)($r['data']['coordinador_email']??''),$u['email'])===0) $g[$k][]=$r['id']; }
  return $g[$k];
}
function is_own(string $col,array $r,array $u):bool{
  $S=schema()[$col]; $d=$r['data'];
  if($r['owner_id']!==null&&(int)$r['owner_id']===(int)$u['id']) return true;
  foreach($S['own']??[] as $k) if($u['email']!==''&&strcasecmp((string)($d[$k]??''),$u['email'])===0) return true;
  if(!empty($S['ownsoc'])){ $sid=my_socio($u); if($sid&&(int)($d[$S['ownsoc']]??0)===$sid) return true; }
  if($col==='socios'){ $sid=my_socio($u); if($sid&&$sid===$r['id']) return true; }
  return false;
}
function coord_ok(string $col,array $r,array $u):bool{
  $mg=my_groups($u); $d=$r['data'];
  if($col==='socios') return $mg&&array_intersect($d['grupos']??[],$mg);
  if($col==='asistencias'){ $a=rec_get('actividades',(int)($d['actividad_id']??0)); return $a&&(array_intersect($a['data']['grupos']??[],$mg)||strcasecmp((string)($a['data']['responsable_email']??''),$u['email'])===0); }
  return false;
}
function can_see(string $col,array $r,array $u,string $scope):bool{
  $S=schema()[$col];
  if($scope==='all') return true;
  /* Economía del coordinador: movimientos de sus grupos y de las actividades de sus grupos. La regla vive en can('ver_economia'). */
  if($col==='economia'&&can($u,'ver_economia','economia',['data'=>$r['data']])) return true;
  if($scope==='') return false;
  if($col==='comentarios'){ $t=rec_get('tareas',(int)($r['data']['tarea_id']??0)); return $t&&can_see('tareas',$t,$u,read_scope('tareas',$u)); }
  if($col==='documentos'){ $d=$r['data']; if(!empty($d['publico'])) return true;
    /* Privado, pero vinculado a la persona / grupo / usuario: el propio
       interesado, el coordinador del grupo o el usuario pueden verlo. */
    $ent=(string)($d['entidad']??''); $eid=(int)($d['entidad_id']??0);
    if($eid>0&&$ent==='Socio'&&$eid===(int)(my_socio($u)??0)) return true;
    if($ent==='Usuario'&&$eid===(int)$u['id']) return true;
    if($ent==='Grupo'&&in_array($eid,my_groups($u),true)) return true;
    if($ent==='Voluntario'&&$eid>0){ $vr=rec_get('voluntarios',$eid); if($vr&&strcasecmp((string)($vr['data']['email']??''),$u['email'])===0) return true; }
    if($ent==='Actividad'&&$eid>0){ $a=rec_get('actividades',$eid); if($a&&array_intersect(array_map('intval',(array)($a['data']['grupos']??[])),my_groups($u))) return true; }
    return false; }
  if($scope==='auth') return !isset($S['rf'])||$S['rf']($r['data'],$u);
  if(is_own($col,$r,$u)) return true;
  return $scope==='coord'&&coord_ok($col,$r,$u);
}
function project(string $col,array $r,array $u):array{
  $d=$r['data'];
  /* El IBAN nunca sale en texto plano de una ficha, un listado ni una
     exportación: se muestra enmascarado (••••1234). */
  if(!empty($d['iban'])) $d['iban']=iban_mascara($d['iban']);
  if(is_priv($u)) return $d;
  if($col==='socios'){ if(is_own($col,$r,$u)){ unset($d['notas']); return $d; } return array_intersect_key($d,array_flip(['nombre','apellidos','email','telefono','grupos','estado'])); }
  foreach(schema()[$col]['hide']??[] as $k) if(!is_own($col,$r,$u)) unset($d[$k]);
  return $d;
}

/* ---------- Reglas de negocio por colección (se ejecutan siempre en el servidor) ---------- */
/* 2.1.5: fechas y horas en formatos estrictos. Sin esto, una hora en un campo
   de fecha («13:00» en fecha_fin) se comparaba como cadena («13:00» < «2026-12-09»
   porque '1' < '2') y saltaba el error confuso de fechas. La hora siempre se guarda
   en 24 h (HH:MM); la fecha, en AAAA-MM-DD real. Vacío se deja tal cual. */
function norm_fecha($v,string $etiqueta){
  $v=trim((string)$v); if($v==='') return $v;
  if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$v,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])) fail($etiqueta.' no es una fecha válida (AAAA-MM-DD)',422);
  return $v;
}
function norm_hora($v,string $etiqueta){
  $v=trim((string)$v); if($v==='') return $v;
  /* 2.1.6: aceptar AM/PM y separadores . , : el picker en 12 h guardaba «4:50» de la
     tarde como «04:50» y la validación rechazaba el grupo. «4:50 PM» -> «16:50». */
  $pm=false; $am=false;
  if(preg_match('/p\.?\s*m\.?$/i',$v)){ $pm=true; $v=(string)preg_replace('/p\.?\s*m\.?$/i','',$v); }
  elseif(preg_match('/a\.?\s*m\.?$/i',$v)){ $am=true; $v=(string)preg_replace('/a\.?\s*m\.?$/i','',$v); }
  $v=str_replace([',','.'],':',trim($v));
  if(preg_match('/^\d{3,4}$/',$v)){ $v=strlen($v)===3?substr($v,0,1).':'.substr($v,1):substr($v,0,2).':'.substr($v,2); } /* 1650 -> 16:50: el teclado numérico del móvil no tiene «:». */
  if(!preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/',$v,$m)) fail($etiqueta.' debe ser una hora en 24 horas (HH:MM, p. ej. 15:00)',422);
  $h=(int)$m[1]; $mi=(int)$m[2]; if($mi>59) fail($etiqueta.' debe ser una hora en 24 horas (HH:MM, p. ej. 15:00)',422);
  if($pm){ if($h<12) $h+=12; } elseif($am){ if($h===12) $h=0; }
  if($h>23) fail($etiqueta.' debe ser una hora en 24 horas (HH:MM, p. ej. 15:00)',422);
  return sprintf('%02d:%02d',$h,$mi);
}
/* Filtro clínico: sin datos de salud en estas colecciones. */
function is_clinical(string $t):bool{
  /* 2.1.4: detector HEURÍSTICO, no garantía. Aviso, no bloqueo. Sin acentos para
     cubrir castellano y catalán con los mismos tallos (depressió, ansietat,
     diabetis, fòbia...). No detecta todos los datos sensibles ni todos los campos. */
  $t=' '.mb_strtolower($t,'UTF-8').' ';
  $t=strtr($t,['à'=>'a','á'=>'a','è'=>'e','é'=>'e','í'=>'i','ï'=>'i','ò'=>'o','ó'=>'o','ú'=>'u','ü'=>'u','ç'=>'c']);
  $rx='/\b(depres|ansiedad|ansietat|ansios|trastorn|bipolar|esquizof|autis|tdah|adicc|addicc|alcoholis|drogodepend|demenci|alzheimer|parkinson|cancer|tumor|diabet|hipertens|asma|epil|fob|anor|bulim|insomni|estres postraum|tept|duelo patol|dol patol|suicid|autolesi|patolog)\w*/u';
  return (bool)preg_match($rx,$t); }
/* Aviso clínico (no bloqueo): si el texto menciona un diagnóstico o condición
   concreta, el servidor responde 422 con code clinical_warning, salvo que la
   petición confirme con confirm_clinical=true. La confirmación se audita con
   el nombre del campo, nunca con el texto. */
function clinical_check(string $col,string $campo,string $texto,bool $confirmado,array $u,?int $id):void{
  if(!is_clinical($texto)) return;
  if(!$confirmado) fail('Este texto parece contener un dato clínico ('.$campo.'). Revisa que no sea información de salud; si es necesario guardarlo tal cual, confirma el aviso.',422,['code'=>'clinical_warning','campo'=>$campo]);
  audit('clinical_override',$col,$id,['campo'=>$campo],$u);
}
/* ERP Fase 1: recalcula base/IVA/total de una factura a partir de sus líneas. */
/* Juego de caracteres SEPA (pain.008): mayúsculas sin acentos, dígitos y
   / - ? : ( ) . , ' + espacio. Todo lo demás se elimina. */
function sepa_txt(string $s,int $max):string{
  $s=mb_strtoupper($s,'UTF-8');
  $s=strtr($s,['Ñ'=>'N','Ç'=>'C','Á'=>'A','À'=>'A','È'=>'E','É'=>'E','Í'=>'I','Ï'=>'I','Ò'=>'O','Ó'=>'O','Ú'=>'U','Ü'=>'U','Ä'=>'A','Ö'=>'O','Â'=>'A','Ê'=>'E','Î'=>'I','Ô'=>'O','Û'=>'U','Ã'=>'A','Õ'=>'O','Å'=>'A','Æ'=>'AE','Œ'=>'OE','L·L'=>'L-L']);
  $s=(string)preg_replace('/[^A-Z0-9\/\-?:().,\' +]/u','',$s);
  $s=(string)preg_replace('/\s+/u',' ',$s);
  return mb_substr(trim($s),0,$max,'UTF-8');
}
function sepa_normalizar_iban(string $iban):string{ return strtoupper((string)preg_replace('/[^A-Za-z0-9]/','',$iban)); }
function sepa_validar_iban(string $iban):bool{ $iban=sepa_normalizar_iban($iban); if(!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/',$iban)) return false; /* ISO 13616: los 4 primeros caracteres van al final antes del mod 97. */ $iban=substr($iban,4).substr($iban,0,4); $num=''; foreach(str_split($iban) as $ch){ $num.=ctype_alpha($ch)?(string)(ord($ch)-55):$ch; } $r=0; $n=strlen($num); for($i=0;$i<$n;$i++) $r=($r*10+(int)$num[$i])%97; return $r===1; }
/* Estado del esquema fiscal: false si la migración de db() falló o faltan tablas VERI*FACTU. Si db() aún no ha corrido, se comprueba directo (sin silenciar errores). */
function vf_esquema_ok():bool{
  /* Auditoría 2.4.1: respetar el indicador de db(). Sin esto, una
     migración fallida a medias (tablas creadas, cambios incompletos)
     devolvía true porque las tablas existían. */
  if(($GLOBALS['vf_esquema_ok']??true)===false) return false;
  /* Una sola lista de tablas (vf_tablas()): la misma que usan la copia,
     la restauración y la verificación. Si se añade una tabla fiscal,
     basta añadirla allí. */
  try{ foreach(vf_tablas() as $t){ $ex=qa("SELECT name FROM sqlite_master WHERE type='table' AND name=?",[$t]); if(!$ex) return false; } }catch(Throwable $e){ return false; }
  return true;
}
function verifactu_activo():bool{ return setting('verifactu_enabled','0')==='1'&&vf_esquema_ok(); }
/* ---------- VERI*FACTU Fase 3: motor fiscal y encadenamiento ----------
   Huellas segun la especificacion tecnica de AEAT (Orden HAC/1177/2024):
   alta = 8 campos, anulacion = 5 campos, evento = 9 campos, siempre
   'campo=valor' unidos por '&', UTF-8, SHA-256 en hexadecimal en mayusculas.
   NumSerieFactura = serie + '/' + numero (p. ej. 'A/12'), como en los
   ejemplos oficiales. Solo se registran facturas Emitidas; las Recibidas
   no son registros VERI*FACTU. TipoFactura: F1 con destinatario, F2 sin el.
   F2/R1-R5 llegaran con las rectificativas en la Fase 4. */
function verifactu_fecha(string $f):string{ $p=explode('-',$f); return count($p)===3?$p[2].'-'.$p[1].'-'.$p[0]:$f; }
function verifactu_importe($x):string{ return number_format((float)$x,2,'.',''); }
function verifactu_hash_pares(array $pares):string{ $t=[]; foreach($pares as [$k,$v]) $t[]=$k.'='.(string)$v; return strtoupper(hash('sha256',implode('&',$t))); }
function verifactu_hash_alta(array $d):string{ return verifactu_hash_pares([['IDEmisorFactura',$d['nif']],['NumSerieFactura',$d['num_serie']],['FechaExpedicionFactura',$d['fecha']],['TipoFactura',$d['tipo']],['CuotaTotal',$d['cuota']],['ImporteTotal',$d['total']],['Huella',$d['prev']],['FechaHoraHusoGenRegistro',$d['ts']]]); }
function verifactu_hash_anulacion(array $d):string{ return verifactu_hash_pares([['IDEmisorFacturaAnulada',$d['nif']],['NumSerieFacturaAnulada',$d['num_serie']],['FechaExpedicionFacturaAnulada',$d['fecha']],['Huella',$d['prev']],['FechaHoraHusoGenRegistro',$d['ts']]]); }
function verifactu_hash_evento(array $d):string{ return verifactu_hash_pares([['NIF',$d['nif_prod']],['ID',$d['id']],['IdSistemaInformatico',$d['sistema']],['Version',$d['version']],['NumeroInstalacion',$d['instalacion']],['NIF',$d['nif_ob']],['TipoEvento',$d['tipo']],['HuellaEvento',$d['prev']],['FechaHoraHusoGenRegistro',$d['ts']]]); }

/* ===== VERI*FACTU: QR de validación (codificador propio, sin librerías) =====
   QR de modo byte, nivel de corrección M, versiones 1-8 (el enlace de
   validación de la AEAT cabe en la 8: 152 bytes). Reed-Solomon con
   polinomio 0x11D, máscaras 0-7 con penalización, información de
   formato y de versión.
   El enlace usa los parámetros que publica la AEAT para ValidarQR:
   nif, numserie (serie/número), fecha (DD-MM-AAAA) e importe. */
function vf_qr_gf_tables():array{
  $exp=array_fill(0,512,0); $log=array_fill(0,256,0); $x=1;
  for($i=0;$i<255;$i++){ $exp[$i]=$x; $log[$x]=$i; $x<<=1; if($x&0x100) $x^=0x11D; }
  for($i=255;$i<512;$i++) $exp[$i]=$exp[$i-255];
  return [$exp,$log];
}
function vf_qr_gf_mul(int $a,int $b,array $exp,array $log):int{
  if($a===0||$b===0) return 0;
  return $exp[$log[$a]+$log[$b]];
}
function vf_qr_rs_gen(int $n,array $exp,array $log):array{
  $g=[1];
  for($i=0;$i<$n;$i++){ $c=$exp[$i]; $ng=array_fill(0,count($g)+1,0); $ng[0]=$g[0];
    for($j=1;$j<count($g);$j++) $ng[$j]=$g[$j]^vf_qr_gf_mul($g[$j-1],$c,$exp,$log);
    $ng[count($g)]=vf_qr_gf_mul($g[count($g)-1],$c,$exp,$log); $g=$ng;
  }
  return $g;
}
function vf_qr_rs_ec(array $data,int $n,array $exp,array $log):array{
  $g=vf_qr_rs_gen($n,$exp,$log); $msg=array_merge($data,array_fill(0,$n,0));
  for($i=0;$i<count($data);$i++){ $coef=$msg[$i]; if($coef===0) continue;
    for($j=0;$j<count($g);$j++) $msg[$i+$j]^=vf_qr_gf_mul($g[$j],$coef,$exp,$log);
  }
  return array_slice($msg,count($data));
}
function vf_qr_format_bits(int $ec,int $mask):int{
  $data=($ec<<3)|$mask; $rem=$data;
  for($i=0;$i<10;$i++) $rem=(($rem<<1)^((($rem>>9)&1)?0x537:0));
  return (($data<<10)|$rem)^0x5412;
}
function vf_qr_version_bits(int $ver):int{
  $rem=$ver;
  for($i=0;$i<12;$i++) $rem=(($rem<<1)^((($rem>>11)&1)?0x1F25:0));
  return ($ver<<12)|$rem;
}
function vf_qr_data_cw(string $text,int $version):array{
  $dl=[1=>16,2=>28,3=>44,4=>64,5=>86,6=>108,7=>124,8=>154][$version];
  $bits='0100'.str_pad(decbin(strlen($text)),8,'0',STR_PAD_LEFT);
  for($i=0;$i<strlen($text);$i++) $bits.=str_pad(decbin(ord($text[$i])),8,'0',STR_PAD_LEFT);
  $term=min(4,$dl*8-strlen($bits)); $bits.=str_repeat('0',$term);
  while(strlen($bits)%8) $bits.='0';
  $cw=[]; for($i=0;$i<strlen($bits);$i+=8) $cw[]=bindec(substr($bits,$i,8));
  $pad=[0xEC,0x11]; $k=0;
  while(count($cw)<$dl){ $cw[]=$pad[$k%2]; $k++; }
  return $cw;
}
function vf_qr_mask_fn(int $mask,int $y,int $x):bool{
  switch($mask){
    case 0: return ($y+$x)%2===0;
    case 1: return $y%2===0;
    case 2: return $x%3===0;
    case 3: return ($y+$x)%3===0;
    case 4: return (intdiv($y,2)+intdiv($x,3))%2===0;
    case 5: return (($y*$x)%2+($y*$x)%3)===0;
    case 6: return ((($y*$x)%2+($y*$x)%3)%2)===0;
    default: return ((($y+$x)%2+($y*$x)%3)%2)===0;
  }
}
function vf_qr_penalty(array $m,int $size):int{
  $pen=0;
  for($y=0;$y<$size;$y++){ $run=1; $prev=$m[$y][0];
    for($x=1;$x<$size;$x++){ if($m[$y][$x]===$prev) $run++; else { if($run>=5) $pen+=3+($run-5); $run=1; $prev=$m[$y][$x]; } }
    if($run>=5) $pen+=3+($run-5);
  }
  for($x=0;$x<$size;$x++){ $run=1; $prev=$m[0][$x];
    for($y=1;$y<$size;$y++){ if($m[$y][$x]===$prev) $run++; else { if($run>=5) $pen+=3+($run-5); $run=1; $prev=$m[$y][$x]; } }
    if($run>=5) $pen+=3+($run-5);
  }
  for($y=0;$y<$size-1;$y++) for($x=0;$x<$size-1;$x++){ $c=$m[$y][$x]; if($c===$m[$y][$x+1]&&$c===$m[$y+1][$x]&&$c===$m[$y+1][$x+1]) $pen+=3; }
  $p1=[1,0,1,1,1,0,1,0,0,0,0]; $p2=[0,0,0,0,1,0,1,1,1,0,1];
  for($y=0;$y<$size;$y++) for($x=0;$x<=$size-11;$x++){ $seg=[]; for($k=0;$k<11;$k++) $seg[]=$m[$y][$x+$k]?1:0; if($seg===$p1||$seg===$p2) $pen+=40; }
  for($x=0;$x<$size;$x++) for($y=0;$y<=$size-11;$y++){ $seg=[]; for($k=0;$k<11;$k++) $seg[]=$m[$y+$k][$x]?1:0; if($seg===$p1||$seg===$p2) $pen+=40; }
  $black=0; foreach($m as $row) foreach($row as $v) if($v) $black++;
  $pen+=(int)(abs($black*100/($size*$size)-50)/5)*10;
  return $pen;
}
function vf_qr_matrix(string $text):array{
  $caps=[1=>14,2=>26,3=>42,4=>62,5=>84,6=>106,7=>122,8=>152];
  $version=null; foreach($caps as $v=>$c) if(strlen($text)<=$c){ $version=$v; break; }
  if($version===null) fail('El enlace VERI*FACTU supera los 152 bytes de la versión 8',422);
  [$exp,$log]=vf_qr_gf_tables();
  $spec=[1=>[26,10,1],2=>[44,16,1],3=>[70,26,1],4=>[100,18,2],5=>[134,24,2],6=>[172,16,4],7=>[196,18,4],8=>[242,22,4]];
  [$total,$ecLen,$blocks]=$spec[$version];
  $dataLen=$total-$blocks*$ecLen;
  $data=vf_qr_data_cw($text,$version);
  $d1=intdiv($dataLen,$blocks); $r=$dataLen%$blocks;
  $blks=[]; $off=0;
  for($b=0;$b<$blocks;$b++){ $ln=$d1+($b>=$blocks-$r?1:0); $blks[]=array_slice($data,$off,$ln); $off+=$ln; }
  $ecs=[]; foreach($blks as $b) $ecs[]=vf_qr_rs_ec($b,$ecLen,$exp,$log);
  $cw=[]; $mx=max(array_map('count',$blks));
  for($i=0;$i<$mx;$i++) foreach($blks as $b) if($i<count($b)) $cw[]=$b[$i];
  for($i=0;$i<$ecLen;$i++) foreach($ecs as $e) $cw[]=$e[$i];
  $rem=[1=>0,2=>7,3=>7,4=>7,5=>7,6=>7,7=>0,8=>0][$version];
  $bits=''; foreach($cw as $b) $bits.=str_pad(decbin($b),8,'0',STR_PAD_LEFT);
  $bits.=str_repeat('0',$rem);
  $size=17+4*$version;
  $mod=array_fill(0,$size,array_fill(0,$size,false)); $fun=array_fill(0,$size,array_fill(0,$size,false));
  $setf=function(int $x,int $y,bool $v) use(&$mod,&$fun){ $mod[$y][$x]=$v; $fun[$y][$x]=true; };
  $finder=function(int $cx,int $cy) use($size,$setf){ for($dy=-4;$dy<=4;$dy++) for($dx=-4;$dx<=4;$dx++){ $x=$cx+$dx; $y=$cy+$dy; if($x>=0&&$x<$size&&$y>=0&&$y<$size){ $dd=max(abs($dx),abs($dy)); $setf($x,$y,$dd!==2&&$dd!==4); } } };
  $finder(3,3); $finder($size-4,3); $finder(3,$size-4);
  for($i=0;$i<$size;$i++){ $v=($i%2===0); if(!$fun[6][$i]) $setf($i,6,$v); if(!$fun[$i][6]) $setf(6,$i,$v); }
  $align=[1=>[],2=>[6,18],3=>[6,22],4=>[6,26],5=>[6,30],6=>[6,34],7=>[6,22,38],8=>[6,24,42]][$version];
  $na=count($align);
  for($i=0;$i<$na;$i++) for($j=0;$j<$na;$j++){ if(($i===0&&$j===0)||($i===0&&$j===$na-1)||($i===$na-1&&$j===0)) continue;
    $cx=$align[$j]; $cy=$align[$i];
    for($dy=-2;$dy<=2;$dy++) for($dx=-2;$dx<=2;$dx++) $setf($cx+$dx,$cy+$dy,max(abs($dx),abs($dy))!==1);
  }
  for($i=0;$i<6;$i++){ $fun[8][$i]=true; $fun[$i][8]=true; }
  $fun[8][7]=true; $fun[8][8]=true; $fun[7][8]=true;
  for($i=9;$i<15;$i++) $fun[14-$i][8]=true;
  for($i=0;$i<8;$i++) $fun[8][$size-1-$i]=true;
  for($i=8;$i<15;$i++) $fun[$size-15+$i][8]=true;
  $fun[4*$version+9][8]=true;
  if($version>=7) for($i=0;$i<18;$i++){ $a=$size-11+($i%3); $b=intdiv($i,3); $fun[$a][$b]=true; $fun[$b][$a]=true; }
  $k=0; $right=$size-1;
  while($right>=1){ if($right===6) $right=5;
    for($vert=0;$vert<$size;$vert++) for($j=0;$j<2;$j++){ $x=$right-$j; $up=(($right+1)&2)===0; $y=$up?$size-1-$vert:$vert;
      if(!$fun[$y][$x]&&$k<strlen($bits)){ $mod[$y][$x]=$bits[$k]==='1'; $k++; } }
    $right-=2;
  }
  /* Elección de máscara por penalización. */
  $best=null; $bestMask=0; $bestMod=null;
  for($mask=0;$mask<8;$mask++){
    $m=$mod;
    for($y=0;$y<$size;$y++) for($x=0;$x<$size;$x++) if(!$fun[$y][$x]&&vf_qr_mask_fn($mask,$y,$x)) $m[$y][$x]=!$m[$y][$x];
    $pn=vf_qr_penalty($m,$size);
    if($best===null||$pn<$best){ $best=$pn; $bestMask=$mask; $bestMod=$m; }
  }
  $mod=$bestMod; $mask=$bestMask;
  $fmt=vf_qr_format_bits(0,$mask);
  for($i=0;$i<6;$i++){ $mod[8][$i]=((($fmt>>$i)&1)===1); $mod[$i][8]=((($fmt>>$i)&1)===1); }
  $mod[8][7]=((($fmt>>6)&1)===1); $mod[8][8]=((($fmt>>7)&1)===1); $mod[7][8]=((($fmt>>8)&1)===1);
  for($i=9;$i<15;$i++) $mod[14-$i][8]=((($fmt>>$i)&1)===1);
  for($i=0;$i<8;$i++) $mod[8][$size-1-$i]=((($fmt>>$i)&1)===1);
  for($i=8;$i<15;$i++) $mod[$size-15+$i][8]=((($fmt>>$i)&1)===1);
  $mod[4*$version+9][8]=true;
  if($version>=7){ $ver=vf_qr_version_bits($version);
    for($i=0;$i<18;$i++){ $bit=((($ver>>$i)&1)===1); $a=$size-11+($i%3); $b=intdiv($i,3); $mod[$a][$b]=$bit; $mod[$b][$a]=$bit; }
  }
  return [$mod,$size,$mask,$fun,$version];
}
/* Autocomprobación: relee la matriz, deshace la máscara, desintercala
   los bloques y verifica cabecera, texto y síndromes Reed-Solomon.
   La cabecera se comprueba DESPUÉS de desintercalar: en el flujo
   intercalado los primeros bits del segundo codeword pertenecen a
   otro bloque. */
function vf_qr_verificar(array $mod,array $fun,int $size,int $version,int $mask,string $text):bool{
  $spec=[1=>[26,10,1],2=>[44,16,1],3=>[70,26,1],4=>[100,18,2],5=>[134,24,2],6=>[172,16,4],7=>[196,18,4],8=>[242,22,4]];
  [$total,$ecLen,$blocks]=$spec[$version];
  [$exp,$log]=vf_qr_gf_tables();
  $bits=''; $right=$size-1;
  while($right>=1){ if($right===6) $right=5;
    for($vert=0;$vert<$size;$vert++) for($j=0;$j<2;$j++){ $x=$right-$j; $up=(($right+1)&2)===0; $y=$up?$size-1-$vert:$vert;
      if($fun[$y][$x]) continue;
      $bits.=($mod[$y][$x]^vf_qr_mask_fn($mask,$y,$x))?'1':'0'; }
    $right-=2;
  }
  $cw=[]; for($i=0;$i<$total;$i++) $cw[]=bindec(substr($bits,$i*8,8));
  $dataLen=$total-$blocks*$ecLen; $d1=intdiv($dataLen,$blocks); $r=$dataLen%$blocks;
  $lens=[]; for($b=0;$b<$blocks;$b++) $lens[]=$d1+($b>=$blocks-$r?1:0);
  $maxLen=max($lens);
  $blks=array_fill(0,$blocks,[]); $pos=0;
  for($i=0;$i<$maxLen;$i++) for($b=0;$b<$blocks;$b++) if($i<$lens[$b]) $blks[$b][]=$cw[$pos++];
  $ecs=array_fill(0,$blocks,[]);
  for($i=0;$i<$ecLen;$i++) for($b=0;$b<$blocks;$b++) $ecs[$b][]=$cw[$pos++];
  $dataBits='';
  foreach($blks as $blk) foreach($blk as $b) $dataBits.=str_pad(decbin($b),8,'0',STR_PAD_LEFT);
  if(substr($dataBits,0,4)!=='0100') return false;
  if(bindec(substr($dataBits,4,8))!==strlen($text)) return false;
  $off=12; $got='';
  for($i=0;$i<strlen($text);$i++){ $got.=chr(bindec(substr($dataBits,$off,8))); $off+=8; }
  if($got!==$text) return false;
  foreach($blks as $b=>$blk){ $full=array_merge($blk,$ecs[$b]);
    $g=vf_qr_rs_gen($ecLen,$exp,$log); $msg=$full;
    for($i=0;$i<count($msg)-$ecLen;$i++){ $coef=$msg[$i]; if($coef===0) continue;
      for($j=0;$j<count($g);$j++) $msg[$i+$j]^=vf_qr_gf_mul($g[$j],$coef,$exp,$log);
    }
    foreach(array_slice($msg,count($msg)-$ecLen) as $s) if($s!==0) return false;
  }
  return true;
}
function vf_qr_svg(string $text):array{
  [$mod,$size,$mask,$fun,$version]=vf_qr_matrix($text);
  if(!vf_qr_verificar($mod,$fun,$size,$version,$mask,$text)) fail('El QR generado no supera su autocomprobación',500);
  $quiet=4; $n=$size+2*$quiet; $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$n.' '.$n.'" role="img" aria-label="Código QR VERI*FACTU"><rect width="'.$n.'" height="'.$n.'" fill="#fff"/>';
  for($y=0;$y<$size;$y++) for($x=0;$x<$size;$x++) if($mod[$y][$x]) $svg.='<rect x="'.($x+$quiet).'" y="'.($y+$quiet).'" width="1" height="1" fill="#000"/>';
  $svg.='</svg>';
  return ['svg'=>$svg,'modulos'=>$size];
}
function verifactu_qr_url(array $d):string{
  $ob=verifactu_obligado_activo();
  $params=['nif'=>$ob['taxpayer_nif'],'numserie'=>(string)($d['serie']??'A').'/'.(string)($d['numero']??''),'fecha'=>verifactu_fecha((string)($d['fecha']??date('Y-m-d'))),'importe'=>verifactu_importe($d['total']??0)];
  $host=(($ob['environment']??setting('verifactu_entorno','test'))==='prod')?'www2.agenciatributaria.gob.es':'prewww2.aeat.es';
  return 'https://'.$host.'/wlpl/TIKE-CONT/ValidarQR?'.http_build_query($params,'','&',PHP_QUERY_RFC3986);
}
/* QR de una factura con alta VERI*FACTU. Si aún no tiene alta, la crea
   (misma transacción que el alta normal). */
function a_verifactu_registrar(array $in,array $u){
  need($u,['Admin']);
  $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  /* POST + CSRF: la ruta es POST, así que main() ya exigió el token
     X-CSRF-Token de la sesión. Solo Admin, como verifactu_qr. */
  $reg=verifactu_crear_registro_alta($fid,$u);
  /* verifactu_crear_registro_alta() crea dentro de tx() y audita
     verifactu_alta; si el registro ya existía, se audita aquí que se
     devolvió el existente (no se crea otro). */
  if(!empty($reg['existente'])) tx(function() use($fid,$reg,$u){ audit('verifactu_registrar','facturas',$fid,['registro_id'=>$reg['registro_id'],'existente'=>true],$u); });
  $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404);
  $url=verifactu_qr_url($f['data']);
  /* El QR es un artefacto derivado: si su generación falla (p. ej. el
     SVG no pasa el validador), el registro fiscal ya creado NO falla.
     El QR se puede reintentar después sin crear otro registro. */
  $qrOk=true; $qrErr=''; $qr=['svg'=>'','modulos'=>0];
  try{ $qr=vf_qr_svg($url); }catch(Throwable $e){ $qrOk=false; $qrErr=$e->getMessage(); }
  return ['ok'=>true,'registro_id'=>$reg['registro_id'],'hash'=>$reg['hash'],'url'=>$url,'svg'=>$qr['svg'],'modulos'=>$qr['modulos'],'qr_ok'=>$qrOk,'qr_error'=>$qrErr];
}
function a_verifactu_qr(array $in,array $u){
  need($u,['Admin']);
  $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  return tx(function() use($fid,$u){
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404);
    if(($f['data']['tipo']??'')!=='Emitida') fail('VERI*FACTU solo admite facturas emitidas',422);
    /* Lectura: NO crea ningún registro. Si no hay alta, 409 con
       code sin_registro: el frontend pide confirmación y llama a
       verifactu_registrar. */
    $rec=q1("SELECT * FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=? AND record_type='alta'",[$fid]);
    if(!$rec) fail('Esta factura aún no tiene registro VERI*FACTU. Genéralo primero.',409,['code'=>'sin_registro']);
    audit('verifactu_qr','facturas',$fid,['registro_id'=>(int)$rec['id']],$u);
    $url=verifactu_qr_url($f['data']);
    $qr=vf_qr_svg($url);
    return ['ok'=>true,'url'=>$url,'svg'=>$qr['svg'],'modulos'=>$qr['modulos']];
  });
}

/* ===== VERI*FACTU: XML RegFactu (AEAT) =====
   Se genera un SistemaFacturacion con un solo RegistroFactura (alta o
   anulación) por registro. El XML se guarda en verifactu_records.xml_payload
   al crear el registro. Los registros antiguos (sin XML) se regeneran al
   vuelo al pedirlos: los registros fiscales son solo de añadir y el trigger
   impide UPDATE, así que no se reescribe lo ya guardado.
   Campos según el esquema RegFactu: Cabecera (ObligadoEmision, TipoComunicacion
   A0), RegistroAlta / RegistroAnulacion con Encadenamiento (PrimerRegistro o
   RegistroAnterior con la huella anterior) y SistemaInformatico. */
/* Namespaces VERI*FACTU (dos esquemas oficiales, no uno solo):
   - SuministroLR.xsd: RegFactuSistemaFacturacion, Cabecera, RegistroFactura.
   - SuministroInformacion.xsd: todo lo interior (ObligadoEmision,
     RegistroAlta, RegistroAnulacion, IDFactura y demás).
   Ponerlo todo en un solo namespace hace que el XML no valide contra
   los XSD oficiales aunque esté bien formado. */
const VERIFACTU_NS_LR='https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroLR.xsd';
const VERIFACTU_NS_INFO='https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroInformacion.xsd';
function verifactu_xml_doc():DOMDocument{ $d=new DOMDocument('1.0','UTF-8'); $d->formatOutput=true; return $d; }
function verifactu_xml_el(DOMDocument $d,DOMElement $p,string $tag,string $val='',string $ns=VERIFACTU_NS_INFO):DOMElement{ $e=$d->createElementNS($ns,$tag); if($val!=='') $e->appendChild($d->createTextNode($val)); $p->appendChild($e); return $e; }
function verifactu_xml_sistema(DOMDocument $d,DOMElement $p,array $ob):void{
  $s=verifactu_xml_el($d,$p,'SistemaInformatico');
  verifactu_xml_el($d,$s,'NombreRazon',(string)($ob['taxpayer_name']??''));
  verifactu_xml_el($d,$s,'NIF',(string)($ob['taxpayer_nif']??''));
  verifactu_xml_el($d,$s,'NombreSistemaInformatico','GestGam');
  /* IdSistemaInformatico: el XSD oficial lo limita a 2 caracteres
     (maxLength 2). 'GG' es el identificador del sistema; no confundir
     con NombreSistemaInformatico, que sí puede contener 'GestGam'. */
  verifactu_xml_el($d,$s,'IdSistemaInformatico','GG');
  verifactu_xml_el($d,$s,'Version',(string)($ob['sistema_version']??GG_VERSION));
  verifactu_xml_el($d,$s,'NumeroInstalacion','1');
  verifactu_xml_el($d,$s,'TipoUsoPosibleSoloVerifactu','S');
  verifactu_xml_el($d,$s,'TipoUsoPosibleMultiOT','N');
  verifactu_xml_el($d,$s,'IndicadorMultiplesOT','N');
}
function verifactu_xml_encadenamiento(DOMDocument $d,DOMElement $p,string $prevHash,?array $prevPay,string $emisorNif):void{
  $e=verifactu_xml_el($d,$p,'Encadenamiento');
  if($prevHash===''||!$prevPay){ verifactu_xml_el($d,$e,'PrimerRegistro','S'); return; }
  verifactu_xml_el($d,$e,'PrimerRegistro','N');
  $r=verifactu_xml_el($d,$e,'RegistroAnterior');
  /* El emisor del registro anterior es el de SU instantánea, no el
     obligado actual: si el NIF cambió entre registros, el
     encadenamiento seguiría siendo el del registro anterior. */
  verifactu_xml_el($d,$r,'IDEmisorFactura',(string)($prevPay['emisor_nif']??$emisorNif));
  verifactu_xml_el($d,$r,'NumSerieFactura',(string)($prevPay['num_serie']??''));
  verifactu_xml_el($d,$r,'FechaExpedicionFactura',(string)($prevPay['fecha_expedicion_fiscal']??''));
  verifactu_xml_el($d,$r,'Huella',$prevHash);
}
/* IDOtro: identificación extranjera del destinatario (AEAT).
   Devuelve '' si es válido (o si no hay IDOtro) o el mensaje de
   error. Reglas AEAT: NIF e IDOtro son excluyentes; si IDType es
   distinto de 02 (NIF-IVA), CodigoPais es obligatorio; con
   CodigoPais ES, IDType debe ser 03 (Pasaporte) o 07 (No censado);
   IDType 07 exige CodigoPais ES. */
function verifactu_idotro_error(string $pais,string $tipo,string $id):string{
  $pais=strtoupper(trim($pais)); $tipo=trim($tipo); $id=trim($id);
  if($id==='') return '';
  if(!in_array($tipo,['02','03','04','05','06','07'],true)) return 'Tipo de identificación extranjera (IDOtro) no válido: debe ser 02 (NIF-IVA), 03 (Pasaporte), 04 (Documento oficial), 05 (Certificado de residencia), 06 (Otro) o 07 (No censado).';
  if($pais!==''&&!preg_match('/^[A-Z]{2}$/',$pais)) return 'El código de país (IDOtro) debe tener 2 letras (ISO, p. ej. ES, FR).';
  if($tipo!=='02'&&$pais==='') return 'CodigoPais es obligatorio cuando el tipo de identificación extranjera (IDOtro) es distinto de 02 (NIF-IVA).';
  if($pais==='ES'&&!in_array($tipo,['03','07'],true)) return 'Con CodigoPais ES, el tipo de identificación extranjera (IDOtro) debe ser 03 (Pasaporte) o 07 (No censado).';
  if($tipo==='07'&&$pais!=='ES') return 'El tipo de identificación extranjera 07 (No censado) exige CodigoPais ES.';
  return '';
}
/* ===== Desglose fiscal VERI*FACTU (auditoría SEPA/VeriFactu) =====
   Una factura puede llevar VARIOS DetalleDesglose: varios tipos de IVA,
   operaciones exentas (S2), no sujetas (N1/N2) o inversión del sujeto
   pasivo. El desglose explícito vive en la factura (campo desglose_fiscal,
   JSON) y se congela en el payload del registro. Sin desglose explícito,
   el XML emite el desglose único legado (01/S1/tipo de la factura).
   El HASH no incluye el desglose: la especificación AEAT fija sus campos
   (emisor, serie, fecha, tipo, cuota, importe, huella, marca de tiempo);
   añadirle campos rompería la conformidad. La integridad del desglose la
   cubren el payload inmutable, el XML guardado y la validación XSD.
   Reglas: 1-20 entradas; impuesto/clave_regimen de 2 dígitos;
   calificacion S1/S2/N1/N2; S1: cuota = base*tipo/100 (±0,01);
   S2/N1/N2: cuota 0 y tipo 0; la suma de bases debe cuadrar con la base
   de la factura (±0,01). */
function verifactu_validar_desglose(string $json,float $base):array{
  $raw=jd($json); if(!is_array($raw)||!$raw||count($raw)>20) fail('Desglose fiscal no válido: debe ser un JSON con entre 1 y 20 entradas',422);
  $out=[]; $sumBase=0.0;
  foreach($raw as $i=>$e){ if(!is_array($e)) fail('Desglose fiscal: la entrada '.($i+1).' no es un objeto',422);
    $imp=(string)($e['impuesto']??''); $reg=(string)($e['clave_regimen']??''); $cal=strtoupper((string)($e['calificacion']??''));
    if(!preg_match('/^\d{2}$/',$imp)) fail('Desglose fiscal: impuesto no válido en la entrada '.($i+1).' (01 IVA, 02 IGIC, 03 IPSI)',422);
    if(!preg_match('/^\d{2}$/',$reg)) fail('Desglose fiscal: clave de régimen no válida en la entrada '.($i+1),422);
    if(!in_array($cal,['S1','S2','N1','N2'],true)) fail('Desglose fiscal: calificación no válida en la entrada '.($i+1).' (S1, S2, N1, N2)',422);
    $tipo=(float)($e['tipo_impositivo']??0); $b=(float)($e['base']??0); $c=(float)($e['cuota']??0);
    if($tipo<0||$tipo>100) fail('Desglose fiscal: tipo impositivo fuera de rango en la entrada '.($i+1),422);
    if($cal==='S1'&&abs($c-round($b*$tipo/100,2))>0.01) fail('Desglose fiscal: la cuota de la entrada '.($i+1).' no cuadra con base x tipo (S1)',422);
    if(in_array($cal,['S2','N1','N2'],true)&&(abs($c)>0.009||abs($tipo)>0.009)) fail('Desglose fiscal: en operaciones exentas o no sujetas (entrada '.($i+1).') el tipo y la cuota deben ser 0',422);
    $out[]=['impuesto'=>$imp,'clave_regimen'=>$reg,'calificacion'=>$cal,'tipo_impositivo'=>round($tipo,2),'base'=>round($b,2),'cuota'=>round($c,2)]; $sumBase+=$b; }
  if(abs($sumBase-$base)>0.01) fail('Desglose fiscal: la suma de bases ('.number_format($sumBase,2,',','.').' €) no cuadra con la base de la factura ('.number_format($base,2,',','.').' €)',422);
  return $out;
}
function verifactu_desglose_de_factura(array $d):array{
  $j=trim((string)($d['desglose_fiscal']??'')); if($j==='') return [];
  $raw=jd($j); if(!is_array($raw)) return [];
  $out=[]; foreach($raw as $e){ if(!is_array($e)) continue; $out[]=['impuesto'=>(string)($e['impuesto']??'01'),'clave_regimen'=>(string)($e['clave_regimen']??'01'),'calificacion'=>(string)($e['calificacion']??'S1'),'tipo_impositivo'=>(float)($e['tipo_impositivo']??0),'base'=>(float)($e['base']??0),'cuota'=>(float)($e['cuota']??0)]; }
  return $out;
}
function verifactu_xml_alta(array $rec,array $pay,array $ob,?array $prevPay):string{
  $d=verifactu_xml_doc();
  /* Raíz, Cabecera y RegistroFactura: namespace SuministroLR.xsd.
     Todo lo demás: SuministroInformacion.xsd. */
  $root=$d->createElementNS(VERIFACTU_NS_LR,'RegFactuSistemaFacturacion'); $d->appendChild($root);
  $cab=verifactu_xml_el($d,$root,'Cabecera','',VERIFACTU_NS_LR);
  $oe=verifactu_xml_el($d,$cab,'ObligadoEmision');
  verifactu_xml_el($d,$oe,'NombreRazon',(string)($ob['taxpayer_name']??''));
  verifactu_xml_el($d,$oe,'NIF',(string)($ob['taxpayer_nif']??''));
  $rf=verifactu_xml_el($d,$root,'RegistroFactura','',VERIFACTU_NS_LR);
  $a=verifactu_xml_el($d,$rf,'RegistroAlta');
  verifactu_xml_el($d,$a,'IDVersion','1.0');
  $idf=verifactu_xml_el($d,$a,'IDFactura');
  verifactu_xml_el($d,$idf,'IDEmisorFactura',(string)($ob['taxpayer_nif']??''));
  verifactu_xml_el($d,$idf,'NumSerieFactura',(string)($pay['num_serie']??''));
  verifactu_xml_el($d,$idf,'FechaExpedicionFactura',(string)($pay['fecha_expedicion_fiscal']??''));
  verifactu_xml_el($d,$a,'NombreRazonEmisor',(string)($ob['taxpayer_name']??''));
  verifactu_xml_el($d,$a,'TipoFactura',(string)($pay['tipo_factura']??'F1'));
  /* FINAL4 (VF-02): Subsanacion/RechazoPrevio solo en el intento que subsana un rechazo previo (S/N según el esquema AEAT; se emite solo cuando es S). */
  if(!empty($pay['subsanacion'])&&$pay['subsanacion']==='S') verifactu_xml_el($d,$a,'Subsanacion','S');
  if(!empty($pay['rechazo_previo'])&&$pay['rechazo_previo']==='S') verifactu_xml_el($d,$a,'RechazoPrevio','S');
  /* Rectificativa: TipoRectificativa ANTES de FacturasRectificadas;
     cada IDFacturaRectificada lleva IDEmisorFactura (emisor de la
     factura original, de la instantánea), NumSerie y Fecha.
     TipoRectificativa es independiente de R1-R5: S = por sustitución,
     I = por diferencias. Para S se informa ImporteRectificacion con
     la base y la cuota de la factura original sustituida; para I no
     se rellena (el desglose ya lleva la diferencia). Registros
     antiguos sin clase usan la equivalencia histórica R2→S, resto→I. */
  if(!empty($pay['factura_rectificada'])){
    /* Sin clase explícita no se genera: R2 no significa necesariamente
       S (rev 6). La clase se asigna una vez en la ficha de la factura
       (rectificativas antiguas) o con Rectificar (nuevas). */
    $clase=(string)($pay['clase_rectificativa']??'');
    if(!in_array($clase,['S','I'],true)) fail('La rectificativa no tiene clase (S sustitutiva / I por diferencias): asígnala en la ficha de la factura antes de generar o enviar el registro. En rectificativas antiguas sin clase se puede fijar una vez.',422);
    verifactu_xml_el($d,$a,'TipoRectificativa',$clase);
    $frs=verifactu_xml_el($d,$a,'FacturasRectificadas');
    $fr1=verifactu_xml_el($d,$frs,'IDFacturaRectificada');
    verifactu_xml_el($d,$fr1,'IDEmisorFactura',(string)($pay['factura_rectificada']['emisor']??($ob['taxpayer_nif']??'')));
    verifactu_xml_el($d,$fr1,'NumSerieFactura',(string)($pay['factura_rectificada']['num_serie']??''));
    verifactu_xml_el($d,$fr1,'FechaExpedicionFactura',(string)($pay['factura_rectificada']['fecha']??''));
    if($clase==='S'&&!empty($pay['factura_rectificada']['base_rectificada'])){
      $ir=verifactu_xml_el($d,$a,'ImporteRectificacion');
      verifactu_xml_el($d,$ir,'BaseRectificada',(string)$pay['factura_rectificada']['base_rectificada']);
      verifactu_xml_el($d,$ir,'CuotaRectificada',(string)$pay['factura_rectificada']['cuota_rectificada']);
    }
  }
  $desc=(string)($pay['concepto']??''); if($desc==='') $desc='Factura emitida';
  verifactu_xml_el($d,$a,'DescripcionOperacion',mb_substr($desc,0,500));
  /* Destinatarios: NIF e IDOtro son excluyentes (AEAT). Nunca se emite
     un NIF vacío: el XSD exige exactamente 9 caracteres. Si hay nombre
     pero ni NIF válido ni IDOtro, el constructor del payload ya habría
     fallado; aquí no se emite identificación. */
  $destNombre=(string)($pay['destinatario_nombre']??''); $destNif=(string)($pay['destinatario_nif']??'');
  $destPais=(string)($pay['destinatario_pais']??''); $destIdTipo=(string)($pay['destinatario_id_otro_tipo']??''); $destIdOtro=(string)($pay['destinatario_id_otro']??'');
  if(in_array($pay['tipo_factura']??'F1',['F1','R1','R2','R3','R4','R5'],true)&&$destNombre!==''){
    $dests=verifactu_xml_el($d,$a,'Destinatarios');
    $dest=verifactu_xml_el($d,$dests,'IDDestinatario');
    verifactu_xml_el($d,$dest,'NombreRazon',$destNombre);
    if($destNif!==''&&nif_ok($destNif)) verifactu_xml_el($d,$dest,'NIF',$destNif);
    elseif($destIdOtro!==''){
      $errIdo=verifactu_idotro_error($destPais,$destIdTipo,$destIdOtro);
      if($errIdo!=='') fail($errIdo,422);
      $otro=verifactu_xml_el($d,$dest,'IDOtro');
      if($destPais!=='') verifactu_xml_el($d,$otro,'CodigoPais',strtoupper($destPais));
      verifactu_xml_el($d,$otro,'IDType',$destIdTipo);
      verifactu_xml_el($d,$otro,'ID',$destIdOtro);
    }
  }
  /* ClaveRegimen y CalificacionOperacion van dentro de
     DetalleDesglose, no en el alta. */
  $desg=verifactu_xml_el($d,$a,'Desglose');
  if(!empty($pay['desglose'])&&is_array($pay['desglose'])){ foreach($pay['desglose'] as $e){ $det=verifactu_xml_el($d,$desg,'DetalleDesglose'); verifactu_xml_el($d,$det,'Impuesto',(string)($e['impuesto']??'01')); verifactu_xml_el($d,$det,'ClaveRegimen',(string)($e['clave_regimen']??'01')); verifactu_xml_el($d,$det,'CalificacionOperacion',(string)($e['calificacion']??'S1')); verifactu_xml_el($d,$det,'TipoImpositivo',verifactu_importe($e['tipo_impositivo']??0)); verifactu_xml_el($d,$det,'BaseImponibleOimporteNoSujeto',verifactu_importe($e['base']??0)); verifactu_xml_el($d,$det,'CuotaRepercutida',verifactu_importe($e['cuota']??0)); } }
  else{ $det=verifactu_xml_el($d,$desg,'DetalleDesglose'); verifactu_xml_el($d,$det,'Impuesto','01'); verifactu_xml_el($d,$det,'ClaveRegimen','01'); verifactu_xml_el($d,$det,'CalificacionOperacion','S1'); verifactu_xml_el($d,$det,'TipoImpositivo',verifactu_importe($pay['iva_pct']??0)); verifactu_xml_el($d,$det,'BaseImponibleOimporteNoSujeto',verifactu_importe($pay['base']??0)); verifactu_xml_el($d,$det,'CuotaRepercutida',verifactu_importe($pay['cuota_total']??0)); }
  verifactu_xml_el($d,$a,'CuotaTotal',verifactu_importe($pay['cuota_total']??0));
  verifactu_xml_el($d,$a,'ImporteTotal',verifactu_importe($pay['importe_total']??0));
  verifactu_xml_encadenamiento($d,$a,(string)($rec['previous_hash']??''),$prevPay,(string)($ob['taxpayer_nif']??''));
  verifactu_xml_sistema($d,$a,$ob);
  verifactu_xml_el($d,$a,'FechaHoraHusoGenRegistro',(string)($rec['record_timestamp']??''));
  verifactu_xml_el($d,$a,'TipoHuella','01');
  verifactu_xml_el($d,$a,'Huella',(string)($rec['current_hash']??''));
  return $d->saveXML();
}

function verifactu_xml_anulacion(array $rec,array $pay,array $ob,?array $prevPay):string{
  $d=verifactu_xml_doc();
  $root=$d->createElementNS(VERIFACTU_NS_LR,'RegFactuSistemaFacturacion'); $d->appendChild($root);
  $cab=verifactu_xml_el($d,$root,'Cabecera','',VERIFACTU_NS_LR);
  $oe=verifactu_xml_el($d,$cab,'ObligadoEmision');
  verifactu_xml_el($d,$oe,'NombreRazon',(string)($ob['taxpayer_name']??''));
  verifactu_xml_el($d,$oe,'NIF',(string)($ob['taxpayer_nif']??''));
  $rf=verifactu_xml_el($d,$root,'RegistroFactura','',VERIFACTU_NS_LR);
  $a=verifactu_xml_el($d,$rf,'RegistroAnulacion');
  verifactu_xml_el($d,$a,'IDVersion','1.0');
  /* La anulación identifica la factura con un bloque IDFactura con
     los campos con sufijo Anulada. */
  $idf=verifactu_xml_el($d,$a,'IDFactura');
  verifactu_xml_el($d,$idf,'IDEmisorFacturaAnulada',(string)($ob['taxpayer_nif']??''));
  verifactu_xml_el($d,$idf,'NumSerieFacturaAnulada',(string)($pay['num_serie']??''));
  verifactu_xml_el($d,$idf,'FechaExpedicionFacturaAnulada',(string)($pay['fecha_expedicion_fiscal']??''));
  verifactu_xml_encadenamiento($d,$a,(string)($rec['previous_hash']??''),$prevPay,(string)($ob['taxpayer_nif']??''));
  verifactu_xml_sistema($d,$a,$ob);
  verifactu_xml_el($d,$a,'FechaHoraHusoGenRegistro',(string)($rec['record_timestamp']??''));
  verifactu_xml_el($d,$a,'TipoHuella','01');
  verifactu_xml_el($d,$a,'Huella',(string)($rec['current_hash']??''));
  return $d->saveXML();
}

function verifactu_xml_de_registro(array $rec):string{
  $pay=jd((string)($rec['payload']??'{}')); if(!is_array($pay)) $pay=[];
  $ob=q1('SELECT * FROM verifactu_config WHERE id=?',[(int)$rec['taxpayer_id']]); if(!$ob) fail('Obligado tributario no encontrado',404);
  /* Instantánea del obligado: el XML de un registro se regenera con
     los datos del obligado EN EL MOMENTO DE SU CREACIÓN, no con la
     configuración actual (que puede haber cambiado). Los registros
     creados antes de la instantánea usan la configuración actual. */
  if(!empty($pay['sistema_version'])) $ob['sistema_version']=$pay['sistema_version'];
  if(isset($pay['obligado'])&&is_array($pay['obligado'])){
    if((string)($pay['obligado']['nombre']??'')!=='') $ob['taxpayer_name']=$pay['obligado']['nombre'];
    if((string)($pay['obligado']['nif']??'')!=='') $ob['taxpayer_nif']=$pay['obligado']['nif'];
  }
  $prevPay=null;
  if(!empty($rec['previous_record_id'])){
    $pr=q1('SELECT * FROM verifactu_records WHERE id=?',[(int)$rec['previous_record_id']]);
    if($pr){ $prevPay=jd((string)($pr['payload']??'{}')); if(!is_array($prevPay)) $prevPay=null; }
  }
  $rec2=['previous_hash'=>(string)($rec['previous_hash']??''),'record_timestamp'=>(string)($rec['record_timestamp']??''),'current_hash'=>(string)($rec['current_hash']??'')];
  return $rec['record_type']==='anulacion'?verifactu_xml_anulacion($rec2,$pay,$ob,$prevPay):verifactu_xml_alta($rec2,$pay,$ob,$prevPay);
}

function verifactu_obligado_activo():array{
  if(!verifactu_activo()) fail('VERI*FACTU no esta activado en Ajustes',422);
  $nif=setting('verifactu_nif','');
  $row=$nif!==''?q1('SELECT * FROM verifactu_config WHERE taxpayer_nif=?',[$nif]):null;
  if(!$row) $row=q1('SELECT * FROM verifactu_config WHERE enabled=1 ORDER BY id LIMIT 1');
  if(!$row) fail('No hay ningun obligado tributario VERI*FACTU configurado',422);
  return $row;
}
/* Alta VERI*FACTU con intentos (rev 7): $intento=0 devuelve el último
   intento existente o crea el 1; $intento>0 (subsanación) crea ese
   intento concreto. La unicidad es por intento: una factura puede
   tener varios intentos de alta, pero cada intento es único. */
function verifactu_crear_registro_alta(int $fid,?array $u=null,int $intento=0,?array $subs=null):array{
  return tx(function() use($fid,$u,$intento,$subs){
    if($intento>0){
      $ex=q1("SELECT * FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=? AND record_type='alta' AND intento=?",[$fid,$intento]);
      if($ex) return ['registro_id'=>(int)$ex['id'],'hash'=>$ex['current_hash'],'existente'=>true];
    }else{
      $ex=q1("SELECT * FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=? AND record_type='alta' ORDER BY intento DESC LIMIT 1",[$fid]);
      if($ex) return ['registro_id'=>(int)$ex['id'],'hash'=>$ex['current_hash'],'existente'=>true];
      $intento=1;
    }
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404); $d=$f['data'];
    if(($d['tipo']??'')!=='Emitida') fail('VERI*FACTU solo registra facturas emitidas',422);
    $ob=verifactu_obligado_activo(); $tid=(int)$ob['id'];
    /* FINAL4 (VF-03): la cadena debe estar íntegra ANTES de crear un
       registro. La verificación manual no puede ser el único control:
       si la cadena está comprometida, no se crea nada y se audita. */
    $vrfCad=verifactu_verificar_cadena($tid);
    if(empty($vrfCad['ok'])){ audit('verifactu_cadena_rota','facturas',$fid,['error'=>$vrfCad['error']??'cadena no íntegra','operacion'=>'crear_registro'],$u); fail('VERI*FACTU: la cadena de registros no es íntegra ('.($vrfCad['error']??'').'). No se puede crear un nuevo registro hasta revisarla.',409); }
    $chain=q1('SELECT * FROM verifactu_chain WHERE taxpayer_id=?',[$tid]);
    $prev=(string)($chain['last_hash']??''); $prev_id=$chain['last_record_id']??null;
    $num_serie=(string)($d['serie']??'A').'/'.(string)($d['numero']??'');
    $fecha=verifactu_fecha((string)($d['fecha']??date('Y-m-d')));
    $tipo=in_array(($d['tipo_fiscal']??''),['F1','F2'],true)?(string)$d['tipo_fiscal']:((!empty($d['socio_id'])||!empty($d['cliente_nombre']))?'F1':'F2');
    /* Rectificativa: el alta sale con el tipo R1-R5 y referencia la
       factura original. */
    /* Rectificativa: el alta sale con el tipo R1-R5 y referencia la
       factura original. Para la clase S (sustitutiva) se guardan la
       base y la cuota de la original: el XML las emite como
       ImporteRectificacion. */
    $rect=null; $origTieneDest=false;
    if(!empty($d['tipo_rectificativa'])){
      $tipo=(string)$d['tipo_rectificativa'];
      $orig=rec_get('facturas',(int)($d['rectifica_id']??0));
      if(!$orig) fail('La factura rectificada no existe',422);
      $od=$orig['data'];
      $origTieneDest=!empty($od['cliente_nombre'])||!empty($od['socio_id']);
      $rect=['emisor'=>$ob['taxpayer_nif'],'num_serie'=>(string)($od['serie']??'A').'/'.(string)($od['numero']??''),'fecha'=>verifactu_fecha((string)($od['fecha']??'')),'base_rectificada'=>verifactu_importe($od['base']??0),'cuota_rectificada'=>verifactu_importe($od['iva']??0)];
    }
    /* Destinatario: si la factura no trae cliente_nombre pero sí
       socio_id, se usa el socio (nombre + apellidos y NIF). Sin
       destinatario identificado, una F1 (o la rectificativa de una
       factura con destinatario) no puede registrarse: la AEAT exige
       NIF o IDOtro. Una F2 (o la rectificativa de una F2) no lleva
       Destinatarios. */
    $destNombre=(string)($d['cliente_nombre']??''); $destNif=(string)($d['cliente_dni']??'');
    if($destNombre===''&&!empty($d['socio_id'])){
      $soc=rec_get('socios',(int)$d['socio_id']);
      if($soc){ $sd=$soc['data']; $destNombre=trim((string)($sd['nombre']??'').' '.(string)($sd['apellidos']??'')); $destNif=(string)($sd['dni']??''); }
    }
    $destPais=(string)($d['cliente_pais']??''); $destIdTipo=(string)($d['cliente_id_otro_tipo']??''); $destIdOtro=(string)($d['cliente_id_otro']??'');
    $errIdo=verifactu_idotro_error($destPais,$destIdTipo,$destIdOtro);
    if($errIdo!=='') fail($errIdo,422);
    $exigeDest=($tipo==='F1')||(!empty($d['tipo_rectificativa'])&&$origTieneDest);
    $tieneNif=$destNif!==''&&nif_ok($destNif);
    if($exigeDest&&$destNombre==='') fail('La factura '.$tipo.' exige destinatario identificado: indica el cliente (o el socio) con su NIF o su identificación extranjera (IDOtro).',422);
    if($exigeDest&&!$tieneNif&&$destIdOtro==='') fail('El destinatario de la factura '.$tipo.' no tiene identificación válida: indica su NIF o su identificación extranjera (IDOtro: país, tipo e identificador).',422);
    $ts=date('Y-m-d\TH:i:sP');
    $datos=['nif'=>$ob['taxpayer_nif'],'num_serie'=>$num_serie,'fecha'=>$fecha,'tipo'=>$tipo,'cuota'=>verifactu_importe($d['iva']??0),'total'=>verifactu_importe($d['total']??0),'prev'=>$prev,'ts'=>$ts];
    $hash=verifactu_hash_alta($datos);
    $payload=['emisor_nif'=>$ob['taxpayer_nif'],'obligado'=>['nombre'=>(string)($ob['taxpayer_name']??''),'nif'=>$ob['taxpayer_nif']],'num_serie'=>$num_serie,'fecha_expedicion'=>(string)($d['fecha']??''),'fecha_expedicion_fiscal'=>$fecha,'tipo_factura'=>$tipo,'factura_rectificada'=>$rect,'clase_rectificativa'=>(string)($d['clase_rectificativa']??''),'motivo_rectificativa'=>(string)($d['motivo_rectificativa']??''),'destinatario_nombre'=>$destNombre,'destinatario_nif'=>$destNif,'destinatario_pais'=>$destPais,'destinatario_id_otro_tipo'=>$destIdTipo,'destinatario_id_otro'=>$destIdOtro,'socio_id'=>(int)($d['socio_id']??0),'concepto'=>(string)($d['concepto']??''),'base'=>verifactu_importe($d['base']??0),'iva_pct'=>(string)($d['iva_pct']??''),'cuota_total'=>$datos['cuota'],'importe_total'=>$datos['total'],'sistema_version'=>GG_VERSION,'tipo_fiscal'=>(string)($d['tipo_fiscal']??''),'huella_anterior'=>$prev,'fecha_hora_generacion'=>$ts]; $dg0=verifactu_desglose_de_factura($d); if($dg0) $payload['desglose']=$dg0;
    /* FINAL4 (VF-02): la subsanación se distingue de un alta nueva. */
    if($subs){ $payload['subsanacion']='S'; $payload['rechazo_previo']='S'; if(!empty($subs['rechazo_motivo'])) $payload['rechazo_motivo']=(string)$subs['rechazo_motivo']; }
    $prevPay=null; if($prev_id){ $pr=q1('SELECT * FROM verifactu_records WHERE id=?',[$prev_id]); if($pr){ $prevPay=jd((string)($pr['payload']??'{}')); if(!is_array($prevPay)) $prevPay=null; } }
    $xml=verifactu_xml_alta(['previous_hash'=>$prev,'record_timestamp'=>$ts,'current_hash'=>$hash],$payload,$ob,$prevPay);
    q("INSERT INTO verifactu_records(taxpayer_id,invoice_col,invoice_id,record_type,intento,record_timestamp,payload,previous_record_id,previous_hash,current_hash,xml_payload,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)",[$tid,'facturas',$fid,'alta',$intento,$ts,je($payload),$prev_id,$prev,$hash,$xml,time()]);
    $rid=(int)db()->lastInsertId();
    q('INSERT INTO verifactu_chain(taxpayer_id,last_record_id,last_hash,updated_at) VALUES(?,?,?,?) ON CONFLICT(taxpayer_id) DO UPDATE SET last_record_id=excluded.last_record_id,last_hash=excluded.last_hash,updated_at=excluded.updated_at',[$tid,$rid,$hash,time()]);
    q("INSERT OR IGNORE INTO verifactu_queue(taxpayer_id,invoice_col,invoice_id,operation,intento,idempotency_key,status,created_at) VALUES(?,?,?,?,?,?,?,?)",[$tid,'facturas',$fid,'alta',$intento,'alta-facturas-'.$fid.($intento>1?'-intento-'.$intento:''),'pending',time()]);
    audit('verifactu_alta','facturas',$fid,['registro_id'=>$rid,'hash'=>$hash,'num_serie'=>$num_serie,'intento'=>$intento],$u);
    return ['registro_id'=>$rid,'hash'=>$hash,'existente'=>false,'intento'=>$intento];
  });
}
/* Subsanación (rev 7): un alta rechazada por la AEAT no se reenvía.
   Se corrigen los datos en la factura (p. ej. el NIF del destinatario,
   que sí es editable en facturas pagadas) y se genera un NUEVO intento
   de alta con los datos corregidos. El intento enlaza con la cabeza
   actual de la cadena, como cualquier alta. El registro rechazado
   queda como historia: los registros son solo de añadir. */
function verifactu_crear_subsanacion(int $fid,?array $u=null):array{
  return tx(function() use($fid,$u){
    $alta=q1("SELECT * FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=? AND record_type='alta' ORDER BY intento DESC LIMIT 1",[$fid]);
    if(!$alta) fail('La factura no tiene registro de alta VERI*FACTU',422);
    $qrow=q1('SELECT * FROM verifactu_queue WHERE invoice_col=? AND invoice_id=? AND operation=? AND intento=?',['facturas',$fid,'alta',(int)$alta['intento']]);
    if(!$qrow||($qrow['status']??'')!=='rejected') fail('La subsanación solo procede si el último intento de alta fue rechazado por la AEAT (estado actual: '.($qrow['status']??'sin cola').'). Si el envío quedó ambiguo, usa "Marcar como revisado".',422);
    $max=(int)qv('SELECT MAX(intento) FROM verifactu_records WHERE invoice_col=? AND invoice_id=? AND record_type=?',['facturas',$fid,'alta']);
    $subs=['rechazo_motivo'=>(string)($qrow['error_message']??'')];
    try{ $res=verifactu_crear_registro_alta($fid,$u,$max+1,$subs); }
    catch(PDOException $e){ if(stripos($e->getMessage(),'UNIQUE')!==false) fail('Otra subsanación se creó a la vez; vuelve a intentarlo.',409); throw $e; }
    audit('verifactu_subsanar','facturas',$fid,['registro_id'=>$res['registro_id'],'intento'=>$max+1,'anterior_rechazado'=>(int)$alta['id'],'subsanacion'=>'S','rechazo_previo'=>'S','rechazo_motivo'=>(string)($qrow['error_message']??'')],$u);
    return $res;
  });
}
function verifactu_crear_registro_anulacion(int $fid,?array $u=null):array{
  return tx(function() use($fid,$u){
    $ex=q1("SELECT * FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=? AND record_type='anulacion'",[$fid]);
    if($ex) return ['registro_id'=>(int)$ex['id'],'hash'=>$ex['current_hash'],'existente'=>true];
    /* La anulación referencia el ÚLTIMO intento de alta (rev 7): si
       hubo una subsanación, el alta vigente es la última, no la
       rechazada. */
    $alta=q1("SELECT * FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=? AND record_type='alta' ORDER BY intento DESC LIMIT 1",[$fid]);
    if(!$alta) fail('La factura no tiene registro de alta VERI*FACTU',422);
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404); $d=$f['data'];
    if(($d['estado']??'')!=='Anulada') fail('Para el registro de anulacion la factura debe estar en estado Anulada',422);
    $ob=verifactu_obligado_activo(); $tid=(int)$ob['id'];
    /* FINAL4 (VF-03): la cadena debe estar íntegra ANTES de crear un
       registro. La verificación manual no puede ser el único control:
       si la cadena está comprometida, no se crea nada y se audita. */
    $vrfCad=verifactu_verificar_cadena($tid);
    if(empty($vrfCad['ok'])){ audit('verifactu_cadena_rota','facturas',$fid,['error'=>$vrfCad['error']??'cadena no íntegra','operacion'=>'crear_registro'],$u); fail('VERI*FACTU: la cadena de registros no es íntegra ('.($vrfCad['error']??'').'). No se puede crear un nuevo registro hasta revisarla.',409); }
    $chain=q1('SELECT * FROM verifactu_chain WHERE taxpayer_id=?',[$tid]);
    $prev=(string)($chain['last_hash']??''); $prev_id=$chain['last_record_id']??null;
    $num_serie=(string)($d['serie']??'A').'/'.(string)($d['numero']??'');
    $fecha=verifactu_fecha((string)($d['fecha']??date('Y-m-d')));
    $ts=date('Y-m-d\TH:i:sP');
    $datos=['nif'=>$ob['taxpayer_nif'],'num_serie'=>$num_serie,'fecha'=>$fecha,'prev'=>$prev,'ts'=>$ts];
    $hash=verifactu_hash_anulacion($datos);
    $payload=['emisor_nif'=>$ob['taxpayer_nif'],'obligado'=>['nombre'=>(string)($ob['taxpayer_name']??''),'nif'=>$ob['taxpayer_nif']],'num_serie'=>$num_serie,'fecha_expedicion'=>(string)($d['fecha']??''),'fecha_expedicion_fiscal'=>$fecha,'tipo_factura'=>'anulacion','sistema_version'=>GG_VERSION,'alta_registro_id'=>(int)$alta['id'],'huella_anterior'=>$prev,'fecha_hora_generacion'=>$ts];
    $prevPay=null; if($prev_id){ $pr=q1('SELECT * FROM verifactu_records WHERE id=?',[$prev_id]); if($pr){ $prevPay=jd((string)($pr['payload']??'{}')); if(!is_array($prevPay)) $prevPay=null; } }
    $xml=verifactu_xml_anulacion(['previous_hash'=>$prev,'record_timestamp'=>$ts,'current_hash'=>$hash],$payload,$ob,$prevPay);
    q("INSERT INTO verifactu_records(taxpayer_id,invoice_col,invoice_id,record_type,record_timestamp,payload,previous_record_id,previous_hash,current_hash,xml_payload,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)",[$tid,'facturas',$fid,'anulacion',$ts,je($payload),$prev_id,$prev,$hash,$xml,time()]);
    $rid=(int)db()->lastInsertId();
    q('INSERT INTO verifactu_chain(taxpayer_id,last_record_id,last_hash,updated_at) VALUES(?,?,?,?) ON CONFLICT(taxpayer_id) DO UPDATE SET last_record_id=excluded.last_record_id,last_hash=excluded.last_hash,updated_at=excluded.updated_at',[$tid,$rid,$hash,time()]);
    q("INSERT OR IGNORE INTO verifactu_queue(taxpayer_id,invoice_col,invoice_id,operation,idempotency_key,status,created_at) VALUES(?,?,?,?,?,?,?)",[$tid,'facturas',$fid,'anulacion','anulacion-facturas-'.$fid,'pending',time()]);
    audit('verifactu_anulacion','facturas',$fid,['registro_id'=>$rid,'hash'=>$hash,'num_serie'=>$num_serie],$u);
    return ['registro_id'=>$rid,'hash'=>$hash,'existente'=>false];
  });
}
function verifactu_registrar_evento(string $tipo,array $payload,?array $u=null):array{
  return tx(function() use($tipo,$payload,$u){
    $ob=verifactu_obligado_activo(); $tid=(int)$ob['id'];
    $prev=(string)(qv('SELECT current_hash FROM verifactu_events WHERE taxpayer_id=? ORDER BY id DESC LIMIT 1',[$tid])??'');
    $ts=date('Y-m-d\TH:i:sP');
    $prod=setting('org_nif','')!==''?setting('org_nif',''):$ob['taxpayer_nif'];
    $hash=verifactu_hash_evento(['nif_prod'=>$prod,'id'=>'','sistema'=>'GestGam','version'=>GG_VERSION,'instalacion'=>'1','nif_ob'=>$ob['taxpayer_nif'],'tipo'=>$tipo,'prev'=>$prev,'ts'=>$ts]);
    $ev=['tipo_evento'=>$tipo,'payload'=>$payload,'fecha_hora_generacion'=>$ts,'huella_anterior'=>$prev];
    q('INSERT INTO verifactu_events(taxpayer_id,event_type,event_timestamp,event_payload,previous_hash,current_hash,created_at) VALUES(?,?,?,?,?,?,?)',[$tid,$tipo,$ts,je($ev),$prev,$hash,time()]);
    $eid=(int)db()->lastInsertId();
    audit('verifactu_evento','verifactu_events',$eid,['tipo'=>$tipo],$u);
    return ['evento_id'=>$eid,'hash'=>$hash];
  });
}
function verifactu_verificar_cadena(int $tid):array{
  $rows=qa('SELECT * FROM verifactu_records WHERE taxpayer_id=? ORDER BY id ASC',[$tid]);
  $prev=''; $prev_id=null;
  foreach($rows as $r){
    $p=jd($r['payload'])?:[];
    $datos=['nif'=>$p['emisor_nif']??'','num_serie'=>$p['num_serie']??'','fecha'=>$p['fecha_expedicion_fiscal']??'','tipo'=>$p['tipo_factura']??'','cuota'=>$p['cuota_total']??'','total'=>$p['importe_total']??'','prev'=>$p['huella_anterior']??'','ts'=>$p['fecha_hora_generacion']??''];
    $calc=$r['record_type']==='anulacion'?verifactu_hash_anulacion($datos):verifactu_hash_alta($datos);
    if($calc!==$r['current_hash']) return ['ok'=>false,'registros'=>count($rows),'error'=>'Huella incorrecta en el registro '.(int)$r['id']];
    if((string)($r['previous_hash']??'')!==$prev) return ['ok'=>false,'registros'=>count($rows),'error'=>'Encadenamiento roto en el registro '.(int)$r['id']];
    if($prev_id===null&&(int)($r['previous_record_id']??0)!==0) return ['ok'=>false,'registros'=>count($rows),'error'=>'El primer registro debe ser el origen de la cadena'];
    if($prev_id!==null&&(int)($r['previous_record_id']??0)!==$prev_id) return ['ok'=>false,'registros'=>count($rows),'error'=>'Referencia al registro anterior incorrecta en '.(int)$r['id']];
    $prev=$r['current_hash']; $prev_id=(int)$r['id'];
  }
  /* 2.4.8: el puntero final de verifactu_chain debe coincidir con el último registro real; si no, el siguiente registro se enlazaría a un anterior incorrecto aunque todo el historial sea válido. Los cuatro casos se diagnostican por separado: falta de puntero, puntero a otro registro, huella del puntero distinta y puntero residual sin registros. */
  $chain=q1('SELECT * FROM verifactu_chain WHERE taxpayer_id=?',[$tid]);
  if(count($rows)>0){
    if(!$chain) return ['ok'=>false,'registros'=>count($rows),'error'=>'Hay registros pero no existe puntero de cadena'];
    if((int)($chain['last_record_id']??0)!==$prev_id) return ['ok'=>false,'registros'=>count($rows),'error'=>'El puntero de cadena apunta a otro registro'];
    if((string)($chain['last_hash']??'')!==$prev) return ['ok'=>false,'registros'=>count($rows),'error'=>'El puntero final de la cadena no coincide con el último registro'];
  }elseif($chain&&((int)($chain['last_record_id']??0)!==0||(string)($chain['last_hash']??'')!=='')){ return ['ok'=>false,'registros'=>0,'error'=>'No hay registros pero queda un puntero de cadena residual']; }
  return ['ok'=>true,'registros'=>count($rows)];
}
function a_verifactu_generar(array $in,array $u){ need($u,['Admin']); $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422); return ($in['tipo']??'alta')==='anulacion'?verifactu_crear_registro_anulacion($fid,$u):verifactu_crear_registro_alta($fid,$u); }
function a_verifactu_verificar(array $in,array $u){ need($u,['Admin']); $ob=verifactu_obligado_activo(); return verifactu_verificar_cadena((int)$ob['id']); }
function a_verifactu_registros(array $in,array $u){ need($u,['Admin']); $ob=verifactu_obligado_activo(); $rows=qa('SELECT * FROM verifactu_records WHERE taxpayer_id=? ORDER BY id DESC LIMIT 200',[(int)$ob['id']]); return ['registros'=>array_map(fn($r)=>['id'=>(int)$r['id'],'factura_id'=>(int)$r['invoice_id'],'tipo'=>$r['record_type'],'intento'=>(int)($r['intento']??1),'hash'=>$r['current_hash'],'prev'=>$r['previous_hash'],'ts'=>$r['record_timestamp'],'xml'=>!empty($r['xml_payload'])],$rows)];
}
function a_verifactu_xml(array $in,array $u){ need($u,['Admin']);
  $rec=null;
  if(!empty($in['id'])) $rec=q1('SELECT * FROM verifactu_records WHERE id=?',[(int)$in['id']]);
  elseif(!empty($in['factura_id'])){ $tipo=($in['tipo']??'alta')==='anulacion'?'anulacion':'alta'; /* 2.4.8: por factura, el ÚLTIMO intento (subsanación), no el primero. */ $rec=q1("SELECT * FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=? AND record_type=? ORDER BY intento DESC, id DESC LIMIT 1",[(int)$in['factura_id'],$tipo]); }
  if(!$rec) fail('Registro fiscal no encontrado',404);
  $xml=!empty($rec['xml_payload'])?(string)$rec['xml_payload']:verifactu_xml_de_registro($rec);
  /* 2.4.7: xml = artefacto guardado en la creación (inmutable); xml_preparado = el que generaría el código actual desde el payload (el que se enviaría). Si el generador cambió desde la creación, pueden diferir: coinciden=false lo señala. */ $preparado=verifactu_xml_de_registro($rec); return ['registro_id'=>(int)$rec['id'],'factura_id'=>(int)$rec['invoice_id'],'tipo'=>$rec['record_type'],'hash'=>$rec['current_hash'],'fichero'=>'verifactu-'.$rec['record_type'].'-'.(int)$rec['invoice_id'].'.xml','xml'=>$xml,'xml_preparado'=>$preparado,'coinciden'=>$xml===$preparado,'intento'=>(int)($rec['intento']??1)]; }
/* Envíos VERI*FACTU a AEAT. El XML se REGENERA desde el payload en cada
   envío (el xml_payload guardado es el artefacto histórico de la
   creación, inmutable, y puede tener el formato antiguo). Antes de
   enviar, el XML se valida contra los XSD oficiales descargados; sin
   ellos, el envío real se bloquea. dry_run valida y registra el intento
   como 'validado': NO se envía nada a la AEAT. El envío real exige
   envío real activado en Ajustes, endpoint https y certificado digital
   configurado; sin eso falla con el motivo, nunca finge un envío.
   Cada intento queda registrado en verifactu_envios, con la versión
   transmitida en xml_enviado, y la cola queda marcada con el estado
   fiscal real de la respuesta. */
/* Interpreta la respuesta de la AEAT (RegFactu). Un HTTP 2xx NO es aceptación fiscal: la respuesta puede traer un rechazo o errores de validación. Sin marcadores reconocibles no se afirma aceptación: se devuelve 'respuesta_recibida'. */
function verifactu_interpretar_respuesta(string $resp):array{
    $txt=trim($resp);
    /* Respuesta vacía o no XML: no hay estado fiscal que interpretar. */
    if($txt==='') return ['estado'=>'respuesta recibida','interpretacion'=>'La AEAT respondió sin contenido: no hay estado fiscal que interpretar. Revisa el envío en la pantalla VERI*FACTU.','nivel'=>'warn'];
    $xml=@simplexml_load_string($txt);
    if($xml===false){
      /* Texto plano con una pista (algunos endpoints devuelven texto).
         El orden importa: 'Incorrecto' y 'ParcialmenteCorrecto' contienen
         'Correcto'; se comprueban primero y por palabra exacta. */
      if(preg_match('/\bParcialmente\s*Correcto\b/i',$txt)) return ['estado'=>'aceptado con errores','interpretacion'=>'La AEAT aceptó el envío con errores (ParcialmenteCorrecto).','nivel'=>'warn'];
      if(preg_match('/\bIncorrecto\b/i',$txt)) return ['estado'=>'rechazado','interpretacion'=>'La AEAT rechazó el envío (Incorrecto).','nivel'=>'err'];
      if(preg_match('/\bRechazado\b/i',$txt)) return ['estado'=>'rechazado','interpretacion'=>'La AEAT rechazó el envío.','nivel'=>'err'];
      if(preg_match('/\b(Correcto|Aceptado)\b/i',$txt)) return ['estado'=>'aceptado','interpretacion'=>'La AEAT aceptó el envío.','nivel'=>'ok'];
      return ['estado'=>'respuesta recibida','interpretacion'=>'La AEAT respondió con un formato no reconocido (ni XML ni texto interpretable). Revisa la respuesta completa en la pantalla VERI*FACTU.','nivel'=>'warn'];
    }
    /* SOAP o XML directo: se busca por nombre local, sin depender del
       prefijo de namespace (la AEAT usa varios). */
    $doc=new DOMDocument(); @$doc->loadXML($txt); $xp=new DOMXPath($doc);
    $val=function(string $local) use($xp){ $n=$xp->query("//*[local-name()='".$local."']"); return $n&&$n->length?(string)$n->item(0)->textContent:''; };
    $all=function(string $local) use($xp){ $o=[]; $n=$xp->query("//*[local-name()='".$local."']"); if($n) foreach($n as $x) $o[]=(string)$x->textContent; return $o; };
    $estado=$val('EstadoEnvio'); $codigo=$val('CodigoError'); $desc=$val('DescripcionError');
    /* Resultados por registro (RespuestaLinea): un envío puede traer
       registros aceptados y otros rechazados. */
    $regs=$all('EstadoRegistro');
    $regErr=[]; $regCod=$all('CodigoErrorRegistro'); $regDes=$all('DescripcionErrorRegistro');
    foreach($regs as $i=>$re){ $rl=strtolower(trim((string)$re)); if($rl==='incorrecto'||$rl==='parcialmentecorrecto') $regErr[]='registro '.($i+1).': '.$re.(isset($regCod[$i])&&$regCod[$i]!==''?' (código '.$regCod[$i].')':'').(isset($regDes[$i])&&$regDes[$i]!==''?' '.$regDes[$i]:''); }
    /* Comparación por estado EXACTO (normalizado): 'Incorrecto' contiene
       'correcto' y con str_contains() se clasificaba como aceptado (P0
       auditoría 2.4.0). */
    $norm=function(string $e):string{ return strtolower(preg_replace('/\s+/','',trim($e))); };
    $map=function(string $e) use($norm):string{
      switch($norm($e)){
        case 'correcto': return 'aceptado';
        case 'parcialmentecorrecto': return 'aceptado con errores';
        case 'incorrecto': return 'rechazado';
        default: return 'respuesta recibida';
      }
    };
    $detalle=($codigo!==''?(' Código '.$codigo.'.'):'').($desc!==''?(' '.$desc):'');
    $detReg=$regErr?(' Registros con error: '.implode('; ',$regErr).'.'):'';
    if($estado===''){
      if(!$regs) return ['estado'=>'respuesta recibida','interpretacion'=>'La AEAT respondió con un XML sin EstadoEnvio: no se puede confirmar aceptación ni rechazo. Revisa la respuesta completa en la pantalla VERI*FACTU.','nivel'=>'warn'];
      /* Sin estado global: se deriva de los registros. */
      $nInc=0; $nPar=0; foreach($regs as $re){ $n=$norm((string)$re); if($n==='incorrecto') $nInc++; if($n==='parcialmentecorrecto') $nPar++; }
      if($nInc>0&&$nInc===count($regs)) return ['estado'=>'rechazado','interpretacion'=>'La AEAT rechazó el envío (todos los registros Incorrecto).'.$detReg,'nivel'=>'err'];
      if($nInc>0||$nPar>0) return ['estado'=>'aceptado con errores','interpretacion'=>'La AEAT aceptó el envío con errores (algunos registros Incorrecto o ParcialmenteCorrecto).'.$detReg,'nivel'=>'warn'];
      return ['estado'=>'aceptado','interpretacion'=>'La AEAT aceptó el envío (todos los registros Correcto).','nivel'=>'ok'];
    }
    $base=$map($estado);
    /* El estado global manda, pero un registro Incorrecto degrada un
       'Correcto' global a aceptado con errores: el envío no es limpio. */
    if($base==='aceptado'&&$regErr) return ['estado'=>'aceptado con errores','interpretacion'=>'La AEAT aceptó el envío con errores (estado global Correcto, pero hay registros con error).'.$detReg,'nivel'=>'warn'];
    if($base==='aceptado') return ['estado'=>'aceptado','interpretacion'=>'La AEAT aceptó el envío.'.$detalle,'nivel'=>'ok'];
    if($base==='aceptado con errores') return ['estado'=>'aceptado con errores','interpretacion'=>'La AEAT aceptó el envío con errores (ParcialmenteCorrecto).'.$detalle.$detReg,'nivel'=>'warn'];
    if($base==='rechazado') return ['estado'=>'rechazado','interpretacion'=>'La AEAT rechazó el envío (Incorrecto).'.$detalle.$detReg,'nivel'=>'err'];
    return ['estado'=>'respuesta recibida','interpretacion'=>'La AEAT respondió con el estado «'.$estado.'» (no reconocido).'.$detalle,'nivel'=>'warn'];
  }
  /* Auditoría 2.4.2: lista blanca de endpoints oficiales de la AEAT.
     Un endpoint libre permitía apuntar el envío a cualquier servidor
     HTTPS (SSRF con certificado y contraseña del cliente). Hosts
     oficiales: www1/www2.agenciatributaria.gob.es (producción) y
     prewww1/prewww2.aeat.es (pruebas/preproducción); ruta exacta del
     servicio SistemaFacturacion. */
  function vf_endpoint_ok(string $url):bool{
    $p=parse_url($url); if($p===false) return false;
    if(($p['scheme']??'')!=='https') return false;
    $host=strtolower((string)($p['host']??''));
    if(!in_array($host,['www1.agenciatributaria.gob.es','www2.agenciatributaria.gob.es','prewww1.aeat.es','prewww2.aeat.es'],true)) return false;
    if(($p['path']??'')!=='/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP') return false;
    if(isset($p['port'])&&(int)$p['port']!==443) return false;
    if(isset($p['user'])||isset($p['pass'])) return false;
    return true;
  }
  /* Sobre SOAP 1.1 para el envío VERI*FACTU: se quita la declaración
   XML del cuerpo y se mete dentro de Envelope/Body. */
function verifactu_soap_envelope(string $xml):string{
  $cuerpo=preg_replace('/^<\?xml[^?]*\?>\s*/','',$xml);
  return '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Header/><soapenv:Body>'.$cuerpo.'</soapenv:Body></soapenv:Envelope>';
}
/* ---------- Esquemas XSD oficiales VERI*FACTU ---------- */
/* Validación real contra los XSD oficiales de la AEAT. Los esquemas
   se descargan UNA VEZ desde la AEAT (Ajustes > VERI*FACTU > Descargar
   esquemas oficiales) y quedan versionados en xsd/ junto a la app:
   nunca se descargan durante un envío. Sin ellos, el envío real se
   bloquea.
   Los esquemas de la AEAT están todos en la misma carpeta
   (tikeV1.0/cont/ws/): SuministroLR.xsd importa SuministroInformacion.xsd
   por ruta relativa, y este importa xmldsig-core-schema.xsd por URL
   absoluta. El cargador externo mapea esas referencias a las copias
   locales, así que los XSD oficiales se conservan byte a byte y la
   validación no toca la red: todo lo externo se resuelve a un fichero
   local (fail-closed: una referencia desconocida da un flujo vacío y
   la validación falla en vez de salir a internet). */
function verifactu_xsd_dir():string{
  /* En tests, GG_XSD_DIR_OVERRIDE apunta a un xsd/ temporal: así el
     test valida contra sus copias y puede manipularlas sin tocar la
     instalación real. Igual que GG_DATA_DIR_OVERRIDE para los datos. */
  if(!empty($GLOBALS['GG_XSD_DIR_OVERRIDE'])) return (string)$GLOBALS['GG_XSD_DIR_OVERRIDE'];
  return __DIR__.'/xsd';
}
function verifactu_xsd_archivos():array{
  return [
    ['nombre'=>'SuministroLR.xsd','url'=>'https://prewww2.aeat.es/static_files/common/internet/dep/aplicaciones/es/aeat/tikeV1.0/cont/ws/SuministroLR.xsd'],
    ['nombre'=>'SuministroInformacion.xsd','url'=>'https://prewww2.aeat.es/static_files/common/internet/dep/aplicaciones/es/aeat/tikeV1.0/cont/ws/SuministroInformacion.xsd'],
    ['nombre'=>'xmldsig-core-schema.xsd','url'=>'https://www.w3.org/TR/2002/REC-xmldsig-core-20020212/xmldsig-core-schema.xsd'],
  ];
}
/* Verifica un directorio de esquemas: cada fichero debe existir, ser
   XML bien formado, tener la raíz xs:schema con el targetNamespace
   esperado y declarar la dependencia que le corresponde (LR importa
   Info; Info importa xmldsig). Así "descargados y verificados" es una
   verificación real, no una comprobación de existencia. */
function verifactu_xsd_verificar_dir(string $dir):array{
  $esperados=['SuministroLR.xsd'=>VERIFACTU_NS_LR,'SuministroInformacion.xsd'=>VERIFACTU_NS_INFO,'xmldsig-core-schema.xsd'=>'http://www.w3.org/2000/09/xmldsig#'];
  $archivos=[]; $errores=[]; $ok=true;
  foreach(verifactu_xsd_archivos() as $a){
    $f=$dir.'/'.$a['nombre']; $existe=is_file($f);
    $verificado=false; $error=''; $sha=$existe?hash_file('sha256',$f):''; $tam=$existe?filesize($f):0;
    if(!$existe) $error='No descargado.';
    else{
      $doc=new DOMDocument(); $prev=libxml_use_internal_errors(true);
      $bien=@$doc->load($f); $errs=libxml_get_errors(); libxml_clear_errors(); libxml_use_internal_errors($prev);
      if(!$bien) $error='No es XML bien formado.';
      elseif(!$doc->documentElement||$doc->documentElement->localName!=='schema') $error='La raíz no es xs:schema.';
      elseif($doc->documentElement->getAttribute('targetNamespace')!==$esperados[$a['nombre']]) $error='targetNamespace inesperado: '.$doc->documentElement->getAttribute('targetNamespace').' (esperado '.$esperados[$a['nombre']].').';
      else{
        $xp=new DOMXPath($doc); $imports=$xp->query("//*[local-name()='import']");
        $importados=[]; if($imports) foreach($imports as $imp) $importados[]=$imp->getAttribute('namespace');
        if($a['nombre']==='SuministroLR.xsd'&&!in_array(VERIFACTU_NS_INFO,$importados,true)) $error='No importa SuministroInformacion.xsd.';
        elseif($a['nombre']==='SuministroInformacion.xsd'&&!in_array('http://www.w3.org/2000/09/xmldsig#',$importados,true)) $error='No importa el esquema de firmas xmldsig.';
        else $verificado=true;
      }
    }
    if(!$verificado) $ok=false;
    if($error!=='') $errores[]=$a['nombre'].': '.$error;
    $archivos[]=['nombre'=>$a['nombre'],'existe'=>$existe,'verificado'=>$verificado,'error'=>$error,'sha256'=>$sha,'tamano'=>$tam];
  }
  return ['ok'=>$ok,'archivos'=>$archivos,'errores'=>$errores];
}
/* Manifiesto de instalación de los XSD (rev 6): la primera descarga es
   confianza en la fuente (TOFU): se descarga por HTTPS desde las URLs
   oficiales de la AEAT con verificación TLS y se registran las huellas
   SHA-256, el origen y la fecha. A partir de ahí, cualquier fichero
   cuya huella no coincida con el manifiesto se considera manipulado:
   la comprobación estructural sola no basta, porque un fichero
   manipulado puede conservar targetNamespace e imports. Sin manifiesto
   (esquemas instalados antes de la rev 6 o copiados a mano) solo se
   aplica la comprobación estructural y el estado lo indica. */
function verifactu_xsd_manifiesto():?array{
  $m=setting('verifactu_xsd_manifiesto','');
  if($m==='') return null;
  $d=jd($m); if(!is_array($d)) return ['invalido'=>true];
  /* HMAC con la clave de la aplicación (app.key, fuera de la BD): si
     alguien modifica el manifiesto sin conocer la clave, la
     verificación falla. Los manifiestos de antes de la rev 7 no
     tienen HMAC: se aceptan solo por sus huellas y se marcan
     legado_sin_hmac (el estado lo señala y la próxima descarga
     repone el manifiesto con HMAC). Si app.key no está disponible
     o el HMAC no verifica, el manifiesto es inválido: un fallo del
     HMAC nunca se trata como «no pasa nada». */
  try{
    if(array_key_exists('hmac',$d)){
      $hmac=$d['hmac']; unset($d['hmac']);
      if(!is_string($hmac)||$hmac===''||!hash_equals(hash_hmac('sha256',je($d),app_key('verifactu_xsd_manifiesto')),$hmac)) return ['invalido'=>true];
    }else $d['legado_sin_hmac']=true;
  }catch(Throwable $e){ return ['invalido'=>true]; }
  return $d;
}
function verifactu_xsd_guardar_manifiesto(string $dir,array $origen):void{
  $hashes=[]; foreach(verifactu_xsd_archivos() as $a){ $f=$dir.'/'.$a['nombre']; if(is_file($f)) $hashes[$a['nombre']]=hash_file('sha256',$f); }
  /* Las tres huellas son obligatorias: un manifiesto incompleto no
     protege nada (un fichero sin huella registrada no se detectaría
     como manipulado). */
  if(count($hashes)!==3) throw new Exception('No se pudieron calcular las huellas SHA-256 de los tres esquemas.');
  $man=['instalado_en'=>time(),'origen'=>$origen,'sha256'=>$hashes];
  /* 2.4.9: el HMAC se calcula SIN catch que silencie el fallo. Si app_key() falla (sin app.key, ilegible o no válido), la excepción sube ANTES de set_setting: un manifiesto nuevo NUNCA se guarda sin HMAC. El llamador (descarga de esquemas) la convierte en aviso explícito con manifiesto_guardado=false. Los manifiestos históricos sin HMAC siguen identificándose como legado, pero ya no se confunden con uno autenticado. */
  $hmac=hash_hmac('sha256',je($man),app_key('verifactu_xsd_manifiesto'));
  if($hmac==='') throw new Exception('No se pudo calcular el HMAC del manifiesto de esquemas.');
  $man['hmac']=$hmac;
  set_setting('verifactu_xsd_manifiesto',je($man));
}
function verifactu_rrmdir(string $dir):void{
  if(!is_dir($dir)) return;
  foreach(scandir($dir) as $f){ if($f==='.'||$f==='..') continue; $p=$dir.'/'.$f; is_dir($p)?verifactu_rrmdir($p):@unlink($p); }
  @rmdir($dir);
}
function verifactu_xsd_estado():array{
  $v=verifactu_xsd_verificar_dir(verifactu_xsd_dir());
  $man=verifactu_xsd_manifiesto();
  $errores=$v['errores'];
  if($man!==null){
    if(!empty($man['invalido'])) $errores[]='El manifiesto de instalación de los esquemas no verifica (puede haber sido modificado): vuelve a descargar los esquemas oficiales.';
    else{
      /* Manifiesto completo y con formato válido: los tres esquemas,
         cada uno con una huella SHA-256. Un hash ausente o con formato
         no válido bloquea la validación: sin huella registrada, un
         fichero manipulado pasaría desapercibido. */
      $esperados=array_column(verifactu_xsd_archivos(),'nombre');
      $hashes=is_array($man['sha256']??null)?$man['sha256']:[];
      if(count($hashes)!==3||count(array_diff($esperados,array_keys($hashes)))>0) $errores[]='El manifiesto de instalación está incompleto (faltan huellas de los tres esquemas): vuelve a descargar los esquemas oficiales.';
      else{
        foreach($hashes as $nombre=>$h){ if(!is_string($h)||!preg_match('/^[0-9a-f]{64}$/',$h)) $errores[]='El manifiesto tiene una huella no válida para '.$nombre.': vuelve a descargar los esquemas oficiales.'; }
        if($v['ok']&&empty($errores)){
          foreach($v['archivos'] as $o){
            $esperado=$hashes[$o['nombre']]??'';
            if($esperado!==''&&($o['sha256']??'')!==''&&$o['sha256']!==$esperado)
              $errores[]=$o['nombre'].': su huella SHA-256 no coincide con la registrada al descargar los esquemas: el fichero puede haber sido manipulado. Vuelve a descargar los esquemas oficiales.';
          }
        }
      }
    }
  }
  return ['disponible'=>$v['ok']&&empty($errores),'dir'=>verifactu_xsd_dir(),'archivos'=>$v['archivos'],'errores'=>$errores,
    'manifiesto'=>$man===null?'sin_registrar':'registrado','manifiesto_legado'=>!empty($man['legado_sin_hmac']),'verificado_completo'=>empty($errores)&&$man!==null&&empty($man['invalido'])&&empty($man['legado_sin_hmac']),'origen'=>$man['origen']??[]];
}


function verifactu_validar_xsd(string $xml,bool $exigir_manifiesto=false):array{
  $est=verifactu_xsd_estado();
  if(!$est['disponible']){
    $faltan=[]; $corruptos=[];
    foreach($est['archivos'] as $o){ if(!$o['existe']) $faltan[]=$o['nombre']; elseif(empty($o['verificado'])) $corruptos[]=$o['nombre'].($o['error']!==''?' ('.$o['error'].')':''); }
    if($faltan) return ['disponible'=>false,'ok'=>false,'motivo'=>'sin_xsd','errores'=>['Esquemas oficiales XSD no descargados: '.implode(', ',$faltan).'. Descárgalos en Ajustes > VERI*FACTU > Descargar esquemas oficiales.']];
    return ['disponible'=>false,'ok'=>false,'motivo'=>'error_validacion','errores'=>['Los esquemas oficiales XSD están presentes pero no verifican: '.implode(', ',$est['errores']).'. Vuelve a descargarlos en Ajustes > VERI*FACTU.']];
  }
  /* 2.4.8: sin manifiesto registrado, los esquemas presentes no son verificables (pueden haber sido sustituidos). El envío real lo exige; el dry_run no (permite validar el XML sin tocar el manifiesto). */
  /* FINAL4 (VF-01): que exista un manifiesto 'registrado' NO basta: un
     manifiesto legado sin HMAC seguía superando la puerta del envío real.
     La puerta exige verificado_completo (manifiesto autenticado y completo:
     sin errores, con HMAC, sin invalido y sin legado_sin_hmac). */
  if($exigir_manifiesto&&empty($est['verificado_completo'])) return ['disponible'=>true,'ok'=>false,'motivo'=>'manifiesto_no_verificado','errores'=>['El manifiesto XSD no está autenticado y completo (sin HMAC, incompleto o modificado): vuelve a descargar los esquemas oficiales en Ajustes > VERI*FACTU para registrar sus huellas.']];
  $dir=verifactu_xsd_dir(); $lr=$dir.'/SuministroLR.xsd';
  $map=[]; foreach(verifactu_xsd_archivos() as $a) $map[$a['nombre']]=$dir.'/'.$a['nombre'];
  /* libxml_set_external_entity_loader() devuelve true, NO el cargador
     anterior: no sirve para restaurarlo. El anterior se obtiene con
     libxml_get_external_entity_loader() (PHP 8.2+; en 8.1 no existe y
     se restaura el cargador por defecto pasando null). Todo se
     restaura en finally, incluso si la validación lanza una excepción:
     ni el cargador ni el modo de errores internos quedan alterados
     para el resto del proceso. */
  $prevLoader=function_exists('libxml_get_external_entity_loader')?libxml_get_external_entity_loader():null;
  $prevErr=libxml_use_internal_errors(true);
  $doc=new DOMDocument(); $ok=false; $errs=[]; $errorValidacion=false;
  try{
    libxml_set_external_entity_loader(function($public,$system,$context) use($map){
      foreach($map as $nombre=>$local){ if(str_contains((string)$system,$nombre)) return fopen($local,'r'); }
      return fopen('php://memory','r');
    });
    if(@$doc->loadXML($xml)) $ok=@$doc->schemaValidate($lr);
    else $errs[]='El XML no es un documento XML bien formado.';
    foreach(libxml_get_errors() as $e) $errs[]=trim((string)($e->message));
  }catch(Throwable $e){
    $errorValidacion=true; $errs[]='Error al validar contra los XSD: '.$e->getMessage(); $ok=false;
  }finally{
    libxml_clear_errors();
    libxml_use_internal_errors($prevErr);
    libxml_set_external_entity_loader($prevLoader);
  }
  $errs=array_values(array_unique(array_filter($errs)));
  if($ok) return ['disponible'=>true,'ok'=>true,'motivo'=>'ok','errores'=>[],'verificado_completo'=>(bool)($est['verificado_completo']??false)];
  if($errorValidacion) return ['disponible'=>true,'ok'=>false,'motivo'=>'error_validacion','errores'=>$errs];
  return ['disponible'=>true,'ok'=>false,'motivo'=>'xml_no_valido','errores'=>$errs];
}


function a_verifactu_xsd(array $in,array $u){
  need($u,['Admin']);
  $accion=(string)($in['accion']??'estado');
  if($accion==='descargar'){
    if(!function_exists('curl_init')) fail('Descarga no disponible: este servidor no tiene cURL.',501);
    $dir=verifactu_xsd_dir();
    /* Descarga atómica todo-o-nada (rev 6): los tres ficheros se
       descargan y verifican en una carpeta temporal HERMANA de xsd/
       (misma partición, para que el intercambio sea un rename atómico);
       solo cuando el conjunto completo supera las comprobaciones se
       intercambia la carpeta entera por la anterior. Un fallo a mitad
       deja los esquemas anteriores intactos: nunca queda una
       combinación de versiones a medias. */
    $tmp=$dir.'.tmp-'.uniqid('',true);
    
    $descargados=[]; $fallo=''; $aviso_manifiesto='';
    /* Bloqueo exclusivo de descarga/instalación (rev 7): dos descargas
       simultáneas no pueden ejecutar el intercambio al mismo tiempo.
       El bloqueo cubre toda la operación, desde la descarga hasta el
       intercambio. Si está ocupado, 409: el llamador reintenta después.
       El intervalo entre los dos rename() (microsegundos, xsd/ no
       existe) no se puede eliminar en PHP (renameat2(RENAME_EXCHANGE)
       no está disponible): los lectores fallan cerrados (sin_xsd),
       nunca leen una mezcla de versiones. */
    $lockPath=$dir.'.descarga.lock';
    $lock=@fopen($lockPath,'c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){ if($lock) @fclose($lock); fail('Otra descarga de esquemas está en curso. Espera a que termine y vuelve a intentarlo.',409); } if(!@mkdir($tmp,0770,true)){ flock($lock,LOCK_UN); @fclose($lock); fail('No se pudo crear la carpeta temporal de descarga.',500); } /* 2.4.7: el bloqueo se coge ANTES de crear la temporal: si está ocupado se falla sin dejar una temporal huérfana. */
    try{
      foreach(verifactu_xsd_archivos() as $a){
        $host=parse_url($a['url'],PHP_URL_HOST);
        if(!in_array($host,['prewww2.aeat.es','www.w3.org'],true)) throw new Exception('Origen de esquema no permitido: '.$host);
        $ch=curl_init($a['url']);
        curl_setopt($ch,CURLOPT_RETURNTRANSFER,true);
        curl_setopt($ch,CURLOPT_TIMEOUT,30);
        curl_setopt($ch,CURLOPT_FOLLOWLOCATION,false);
        curl_setopt($ch,CURLOPT_MAXREDIRS,0);
        if(defined('CURLPROTO_HTTPS')) curl_setopt($ch,CURLOPT_PROTOCOLS,CURLPROTO_HTTPS);
        /* La fuente se autentica por TLS: solo HTTPS con el certificado
           del servidor verificado, contra las URLs oficiales. */
        curl_setopt($ch,CURLOPT_SSL_VERIFYPEER,true);
        curl_setopt($ch,CURLOPT_SSL_VERIFYHOST,2);
        $body=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $err=curl_error($ch); curl_close($ch);
        if($body===false||$http<200||$http>=300) throw new Exception('No se pudo descargar '.$a['nombre'].' (HTTP '.$http.')'.($err?': '.$err:''));
        if(strpos($body,'<xs:schema')===false&&strpos($body,'<xsd:schema')===false&&strpos($body,'targetNamespace')===false) throw new Exception('El fichero descargado no parece un XSD: '.$a['nombre']);
        $n=file_put_contents($tmp.'/'.$a['nombre'],$body);
        if($n===false||$n!==strlen($body)) throw new Exception('No se pudo escribir el fichero temporal: '.$a['nombre']);
        $descargados[]=$a['nombre'];
      }
      $ver=verifactu_xsd_verificar_dir($tmp);
      if(!$ver['ok']) throw new Exception('Los esquemas descargados no verifican: '.implode(' ',array_slice($ver['errores'],0,3)));
      /* Intercambio de carpetas: la nueva completa sustituye a la
         anterior con dos rename atómicos. Los ficheros que no son XSD
         (p. ej. xsd/README.txt) se conservan copiándolos a la carpeta
         nueva antes del intercambio. Si la verificación posterior
         falla, se intercambia de vuelta y se informa si la
         restauración tampoco verifica. */
      if(is_dir($dir)) foreach(scandir($dir) as $f){
        if($f==='.'||$f==='..') continue;
        if(in_array($f,array_column(verifactu_xsd_archivos(),'nombre'),true)) continue;
        if(is_file($dir.'/'.$f)&&!@copy($dir.'/'.$f,$tmp.'/'.$f)) throw new Exception('No se pudo conservar '.$f.' en la carpeta nueva');
      }
      $bak=$dir.'.bak-'.uniqid('',true);
      if(is_dir($dir)&&!@rename($dir,$bak)) throw new Exception('No se pudo apartar la carpeta xsd/ anterior');
      if(!@rename($tmp,$dir)){
        if(is_dir($bak)) @rename($bak,$dir);
        throw new Exception('No se pudo instalar la carpeta xsd/ nueva');
      }
      $verPost=verifactu_xsd_verificar_dir($dir);
      if(!$verPost['ok']){
        $bad=$dir.'.bad-'.uniqid('',true);
        $apartado=@rename($dir,$bad);
        $restaurado=is_dir($bak)&&@rename($bak,$dir);
        if($apartado&&$restaurado){
          verifactu_rrmdir($bad);
          $verBack=verifactu_xsd_verificar_dir($dir);
          throw new Exception('La instalación no verifica: '.implode(' ',array_slice($verPost['errores'],0,3)).'. Se restauró la versión anterior.'.($verBack['ok']?'':' ¡La restauración tampoco verifica! Revisa la carpeta xsd/ manualmente.'));
        }
        throw new Exception('La instalación no verifica y NO se pudo restaurar la versión anterior: la carpeta xsd/ está en estado inconsistente (nueva en '.($apartado?$bad:'sin apartar').'). Revisa manualmente.');
      }
      verifactu_rrmdir($bak);
      /* Manifiesto: a partir de ahora, cualquier fichero cuya huella
         no coincida con esta se considera manipulado. Si el guardado
         falla, los XSD quedan instalados pero sin manifiesto (el estado
         lo indica y la próxima descarga lo regenera). */
      try{ verifactu_xsd_guardar_manifiesto($dir,array_column(verifactu_xsd_archivos(),'url')); }catch(Throwable $e){ $aviso_manifiesto='El manifiesto de los esquemas no se pudo registrar con HMAC (app.key no disponible o error al guardarlo). Los esquemas se instalaron, pero su verificación no está protegida contra manipulación: revisa app.key y vuelve a descargar los esquemas.'; error_log('GestGam verifactu_xsd: manifiesto no registrado: '.$e->getMessage()); }
    }catch(Throwable $e){ $fallo=$e->getMessage(); }
    finally{ /* 2.4.7: se elimina TODA la carpeta temporal (no solo los tres XSD): la conservación de ficheros extra dejaba la temporal huérfana al fallar rmdir sobre una carpeta no vacía. */ verifactu_rrmdir($tmp); foreach(verifactu_xsd_archivos() as $a){ @unlink($dir.'/.tmp-'.$a['nombre']); }
      if(isset($lock)&&is_resource($lock)){ flock($lock,LOCK_UN); @fclose($lock); }
    }
    if($fallo!=='') fail($fallo,502);
    audit('verifactu_xsd_descargar','verifactu_config',null,['archivos'=>$descargados],$u);
    return ['ok'=>true,'descargados'=>$descargados,'manifiesto_guardado'=>$aviso_manifiesto==='','aviso_manifiesto'=>$aviso_manifiesto]+verifactu_xsd_estado();
  }
  return ['ok'=>true]+verifactu_xsd_estado();
}

/* Reclamación de la cola con lease (rev 6). Devuelve 'ok' si esta
   petición se queda con el registro, 'processing' si otra petición lo
   tiene con un lease vigente, 'accepted' si ya fue aceptado y
   'processed' en cualquier otro estado final. El lease (propietario +
   vencimiento) sustituye al timeout fijo de 10 minutos: un lease vencido de un envío en curso NO significa que no transmitiera (2.4.7: un proceso suspendido más de 120 s puede seguir vivo y enviar después): la cola pasa a revisión manual y el envío se detiene. Si no hay fila en la
   cola, se crea en processing con el lease: la clave única impide
   que dos peticiones la creen a la vez. Un lease sin vencimiento
   (filas de antes de la rev 6) se trata como vencido para poder
   recuperarlas. */
/* Reclamación de la cola con lease (rev 6) y máquina de estados (rev 7).
   Devuelve 'ok' si esta petición se queda con el registro, 'processing'
   si otra petición lo tiene con un lease vigente, 'accepted' si ya fue
   aceptado, 'rejected' si la AEAT lo rechazó (terminal para ese intento:
   no se reenvía el mismo XML, procede la subsanación), 'manual_review'
   si un envío anterior quedó ambiguo (primero hay que resolverlo con
   "Marcar como revisado") y 'processed' en cualquier otro estado final.
   Un rechazo fiscal NO es reclamable: reenviar el mismo XML sería
   repetir el error. Un envío ambiguo tampoco: primero hay que revisar. */
function verifactu_reclamar_cola(array $rec,string $owner,int $ttl=120):string{
  $op=$rec['record_type']; $fid=(int)$rec['invoice_id']; $tid=(int)($rec['taxpayer_id']??0); $intento=(int)($rec['intento']??1);
  $qrow=q1('SELECT * FROM verifactu_queue WHERE invoice_col=? AND invoice_id=? AND operation=? AND intento=?',['facturas',$fid,$op,$intento]);
  $venc=time()+$ttl;
  if(!$qrow){
    try{ q('INSERT INTO verifactu_queue(taxpayer_id,invoice_col,invoice_id,operation,intento,idempotency_key,status,attempts,created_at,processed_at,lease_owner,lease_expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$tid,'facturas',$fid,$op,$intento,$op.'-facturas-'.$fid.($intento>1?'-intento-'.$intento:''),'processing',1,time(),time(),$owner,$venc]); return 'ok'; }
    catch(PDOException $e){ if(stripos($e->getMessage(),'UNIQUE')!==false) return 'processing'; throw $e; }
  }
  if((string)($qrow['status']??'')==='processing'){
    /* 2.4.7: lease vencido de un envío en curso: el vencimiento NO demuestra que la petición anterior no transmitiera (un proceso suspendido más de 120 s puede seguir vivo y enviar después). NO se reclama para transmitir: la cola pasa a revisión manual y este envío se detiene. Solo se reenvía tras resolverlo con Marcar como revisado (resolución no_recibido). */
    $leaseVencido=empty($qrow['lease_expires_at'])||(int)$qrow['lease_expires_at']<time();
    if(!$leaseVencido) return 'processing';
    /* 2.4.8: la comprobación del lease va DENTRO del UPDATE (con la guarda de estado): si otra petición renovó el lease entre la lectura y el UPDATE, no se marca manual_review por error. Si el UPDATE no toca ninguna fila, se vuelve a leer el estado real y se decide según él. */
    $ahora=time();
    $up=q('UPDATE verifactu_queue SET status=?,error_message=?,processed_at=?,lease_owner=NULL,lease_expires_at=NULL WHERE id=? AND status=? AND (lease_expires_at IS NULL OR lease_expires_at < ?)',['manual_review','Lease vencido de un envío en curso: el envío anterior puede seguir vivo y haber llegado a la AEAT. No se ha retransmitido: comprueba el estado en la AEAT y resuélvelo con Marcar como revisado.',$ahora,(int)$qrow['id'],'processing',$ahora]);
    if($up->rowCount()>0){ q('INSERT INTO verifactu_envios(registro_id,entorno,modo,endpoint,estado,http_status,respuesta,created_at) VALUES(?,?,?,?,?,?,?,?)',[(int)$rec['id'],setting('verifactu_entorno','test'),setting('verifactu_modo','verifactu'),'','reclamado',null,'Lease vencido de un envío en curso: no se ha retransmitido. La petición anterior puede seguir viva y su envío puede haber llegado a la AEAT; la cola pasa a revisión manual.',time()]); return 'manual_review'; }
    $act=q1('SELECT status FROM verifactu_queue WHERE id=?',[(int)$qrow['id']]);
    $s=(string)($act['status']??'');
    if($s==='processing') return 'processing';
    if($s==='accepted'||$s==='accepted_with_errors') return 'accepted';
    if($s==='manual_review') return 'manual_review';
    return 'processed';
  }
  $st=q('UPDATE verifactu_queue SET status=?,attempts=attempts+1,error_message=NULL,processed_at=?,lease_owner=?,lease_expires_at=? WHERE id=? AND status IN (?,?)',['processing',time(),$owner,$venc,(int)$qrow['id'],'pending','retry']);
  if($st->rowCount()===0){
    $act=q1('SELECT status FROM verifactu_queue WHERE id=?',[(int)$qrow['id']]);
    $stQ=(string)($act['status']??($qrow['status']??''));
    if($stQ==='processing') return 'processing';
    if(in_array($stQ,['accepted','accepted_with_errors'],true)) return 'accepted';
    if($stQ==='rejected') return 'rejected';
    if($stQ==='manual_review') return 'manual_review';
    return 'processed';
  }
  return 'ok';
}
/* Clasificación de un error cURL en el envío (rev 7): la diferencia
   entre "no salió ningún byte" y "puede haber llegado" decide si el
   reintento es seguro o si el resultado es ambiguo. Solo los errores
   en los que la conexión nunca se estableció o el handshake TLS falló
   garantizan que la AEAT no recibió el XML. Cualquier otro (timeout,
   conexión cortada, error de envío/recepción) es ambiguo: la AEAT
   puede haber recibido el registro y perdido la respuesta. Por
   defecto, ante la duda, ambiguo. */
function verifactu_curl_no_transmitio(int $errno):bool{
  return in_array($errno,[1,3,6,7,35,58,59,60,77],true);
}
function a_verifactu_enviar(array $in,array $u){
  need($u,['Admin']);
  $rid=(int)($in['id']??0); if(!$rid) fail('Registro no indicado',422);
  $dry=!empty($in['dry_run']);
  $rec=q1('SELECT * FROM verifactu_records WHERE id=?',[$rid]);
  if(!$rec) fail('Registro fiscal no encontrado',404);
  /* FINAL4 (VF-03): volver a comprobar la cadena antes de transmitir.
     En dry_run no se transmite, así que no bloquea la inspección. */
  if(!$dry){ $vrfCad=verifactu_verificar_cadena((int)($rec['taxpayer_id']??0)); if(empty($vrfCad['ok'])){ audit('verifactu_cadena_rota','facturas',(int)($rec['invoice_id']??0),['error'=>$vrfCad['error']??'cadena no íntegra','operacion'=>'enviar','registro_id'=>$rid],$u); fail('VERI*FACTU: la cadena de registros no es íntegra ('.($vrfCad['error']??'').'). No se puede transmitir hasta revisarla.',409); } }
  /* El XML se REGENERA desde el payload: el xml_payload guardado es el
     artefacto histórico de la creación (inmutable). NUNCA se reescribe
     verifactu_records: su trigger verifactu_records_no_update rechaza
     cualquier UPDATE. La versión transmitida queda en
     verifactu_envios.xml_enviado (el XML) y verifactu_envios.soap_enviado
     (el sobre SOAP exacto que se transmitió). */
  $xml=verifactu_xml_de_registro($rec);
  $doc=new DOMDocument(); if(!@$doc->loadXML($xml)) fail('El XML del registro no es válido',422);
  if($doc->documentElement->localName!=='RegFactuSistemaFacturacion'||$doc->documentElement->namespaceURI!==VERIFACTU_NS_LR) fail('El XML del registro no cumple el esquema VERI*FACTU (raíz o namespace incorrectos)',422);
  if(!$dry){ $eh=(int)setting('verifactu_espera_hasta_'.(int)($rec['taxpayer_id']??0),'0'); if($eh>time()) fail('La AEAT indicó un tiempo de espera entre envíos: inténtalo dentro de '.($eh-time()).' segundos',429); }
  $entorno=setting('verifactu_entorno','test');
  $modo=setting('verifactu_modo','verifactu');
  /* Marca la cola con el estado fiscal real de la respuesta: la cola
     es lo que ve el usuario como "pendiente / aceptado / rechazado". */
  /* Propietario del lease: token aleatorio por petición. $cola solo
     libera el estado si el lease sigue siendo nuestro: si otra
     petición reclamó el registro tras vencer nuestro lease, no
     sobrescribimos su estado. */
  $owner=bin2hex(random_bytes(16));
  $cola=function(string $estadoFiscal,?string $msg) use($rec,$owner){
    $map=['aceptado'=>'accepted','aceptado con errores'=>'accepted_with_errors','rechazado'=>'rejected','respuesta recibida'=>'manual_review','error'=>'retry'];
    $nuevo=$map[$estadoFiscal]??'retry';
    $intento=(int)($rec['intento']??1);
    if($nuevo==='retry') q('UPDATE verifactu_queue SET status=?,attempts=attempts+1,error_message=?,next_attempt_at=?,processed_at=?,lease_owner=NULL,lease_expires_at=NULL WHERE invoice_col=? AND invoice_id=? AND operation=? AND intento=? AND lease_owner=?',[$nuevo,$msg,time()+300,time(),'facturas',(int)$rec['invoice_id'],$rec['record_type'],$intento,$owner]);
    else q('UPDATE verifactu_queue SET status=?,error_message=?,processed_at=?,lease_owner=NULL,lease_expires_at=NULL WHERE invoice_col=? AND invoice_id=? AND operation=? AND intento=? AND lease_owner=?',[$nuevo,null,time(),'facturas',(int)$rec['invoice_id'],$rec['record_type'],$intento,$owner]);
  };
  $valXsd=verifactu_validar_xsd($xml,!$dry);
  if($dry){
    /* dry_run: cuatro resultados distintos. Solo validado_xsd es un
       éxito; los demás devuelven ok:false para que el frontend no
       los presente como una validación superada. Un XML que no valida
       NO es "validación parcial por ausencia de XSD". */
    $estadoDry=$valXsd['motivo']==='ok'?'validado_xsd':($valXsd['motivo']==='sin_xsd'?'xsd_no_disponible':($valXsd['motivo']==='sin_manifiesto'?'sin_manifiesto':($valXsd['motivo']==='error_validacion'?'error_validacion':'xml_no_valido')));
    $avisoDry=$valXsd['motivo']==='ok'?'Validación local: el XML es correcto según los XSD oficiales. NO se ha enviado nada a la AEAT.'
      :($valXsd['motivo']==='sin_xsd'?'No se pudo validar: los esquemas oficiales XSD no están descargados. Descárgalos en Ajustes > VERI*FACTU > Descargar esquemas oficiales. NO se ha enviado nada a la AEAT.'
      :($valXsd['motivo']==='sin_manifiesto'?'No se pudo validar: no hay manifiesto de instalación de los esquemas. Vuelve a descargar los esquemas oficiales en Ajustes > VERI*FACTU. NO se ha enviado nada a la AEAT.'
      :($valXsd['motivo']==='error_validacion'?'No se pudo validar: los esquemas oficiales XSD están presentes pero no verifican. Vuelve a descargarlos en Ajustes > VERI*FACTU. NO se ha enviado nada a la AEAT.'
      :'El XML NO valida contra los XSD oficiales: '.implode(' ',array_slice($valXsd['errores'],0,3)).' NO se ha enviado nada a la AEAT.')));
    q('INSERT INTO verifactu_envios(registro_id,entorno,modo,endpoint,estado,http_status,respuesta,xml_enviado,soap_enviado,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$rid,$entorno,$modo,'',$estadoDry,null,$avisoDry,null,null,time()]);
    return ['ok'=>$valXsd['motivo']==='ok','estado'=>$estadoDry,'aviso'=>$avisoDry];
  }
  /* Envío real: sin XSD oficiales, con XSD corruptos o sin validar
     contra ellos, no se envía nada. Enviar un XML sin validar contra
     el XSD es enviar a ciegas. */
  if($valXsd['motivo']==='sin_xsd') fail('No se puede enviar: los esquemas oficiales XSD no están descargados. Descárgalos en Ajustes > VERI*FACTU > Descargar esquemas oficiales y vuelve a intentarlo.',422);
  if($valXsd['motivo']==='error_validacion') fail('No se puede enviar: los esquemas oficiales XSD están presentes pero no verifican. Vuelve a descargarlos en Ajustes > VERI*FACTU y vuelve a intentarlo.',422);
  if($valXsd['motivo']==='manifiesto_no_verificado') fail('No se puede enviar: el manifiesto XSD no está autenticado y completo. Vuelve a descargar los esquemas oficiales en Ajustes > VERI*FACTU y vuelve a intentarlo.',422);
  if($valXsd['motivo']==='sin_manifiesto') fail('No se puede enviar: no hay manifiesto de instalación de los esquemas registrado. Vuelve a descargar los esquemas oficiales en Ajustes > VERI*FACTU y vuelve a intentarlo.',422);
  if(!$valXsd['ok']) fail('El XML no valida contra los XSD oficiales: '.implode(' ',array_slice($valXsd['errores'],0,3)),422);
  /* Checks previos al envío, ANTES de reclamar la cola (rev 6): ninguna
     comprobación que no requiere exclusión mutua debe dejar la fila en
     processing. Si algo de esto falla, la cola queda intacta y no hay
     que esperar al vencimiento del lease. */
  if(!vf_esquema_ok()) fail('El esquema fiscal está incompleto (faltan tablas VERI*FACTU). Revisa Copias y estado antes de enviar.',500);
  if(setting('verifactu_envio_real','0')!=='1') fail('El envío real está desactivado. Actívalo en Ajustes y vuelve a intentarlo.',422);
  $endpoint=setting('verifactu_endpoint','');
  if($endpoint===''||!vf_endpoint_ok($endpoint)) fail('Configura el endpoint oficial de la AEAT en Ajustes (lista blanca: www1/www2.agenciatributaria.gob.es o prewww1/prewww2.aeat.es).',422);
  if(!function_exists('curl_init')) fail('Envío real no disponible: este servidor no tiene cURL.',501);
  $cert=setting('verifactu_cert_path','');
  if($cert===''||!is_file($cert)) fail('Envío real no disponible: configura el certificado digital (PEM) en Ajustes.',422);
  /* Reclamación con lease: solo se reclama cuando todo lo anterior
     está en orden y el envío va a iniciarse de verdad. */
  $reclamado=verifactu_reclamar_cola($rec,$owner);
  if($reclamado==='processing') fail('El registro ya está en envío (otra petición lo está transmitiendo). Espera y consulta el estado.',409);
  if($reclamado==='accepted') fail('El registro ya fue aceptado por la AEAT y no se vuelve a enviar.',409);
  if($reclamado==='rejected') fail('El registro fue rechazado por la AEAT: no se puede reenviar el mismo XML. Corrige los datos y usa Subsanar para generar un nuevo intento.',409);
  if($reclamado==='manual_review') fail('El envío anterior quedó ambiguo (no se pudo confirmar si la AEAT recibió el registro). Resuélvelo con "Marcar como revisado" antes de volver a enviar.',409);
  if($reclamado==='processed'){
    $q2=q1('SELECT status FROM verifactu_queue WHERE invoice_col=? AND invoice_id=? AND operation=? AND intento=?',['facturas',(int)$rec['invoice_id'],$rec['record_type'],(int)($rec['intento']??1)]);
    fail('El registro ya fue procesado (estado '.(string)($q2['status']??'?').') y no se puede volver a enviar desde aquí.',409);
  }
  /* A partir de aquí el envío está reclamado. La máquina de estados
     (rev 7) distingue "antes de transmitir" de "transmitido": una
     excepción inesperada ANTES de transmitir libera el lease con
     $cola('error') (reintento seguro); DESPUÉS de transmitir, con
     $cola('respuesta recibida') (revisión manual, nunca reintento
     ciego). Los caminos normales ya llaman a $cola; la segunda llamada
     es inofensiva porque la condición de lease ya no coincide. */
  $fase='antes';
  try{
  $sobre=verifactu_soap_envelope($xml);
  $ch=curl_init($endpoint);
  curl_setopt($ch,CURLOPT_POST,true);
  curl_setopt($ch,CURLOPT_POSTFIELDS,$sobre);
  /* SOAP 1.1: text/xml con SOAPAction vacía, no application/xml. */
  curl_setopt($ch,CURLOPT_HTTPHEADER,['Content-Type: text/xml; charset=utf-8','SOAPAction: ""']);
  curl_setopt($ch,CURLOPT_RETURNTRANSFER,true);
  curl_setopt($ch,CURLOPT_TIMEOUT,60);
  /* Auditoría 2.4.2: sin redirecciones (el envío debe ir al endpoint
     de la lista blanca, no a donde apunte un 302) y solo HTTPS. */
  curl_setopt($ch,CURLOPT_FOLLOWLOCATION,false);
  curl_setopt($ch,CURLOPT_MAXREDIRS,0);
  if(defined('CURLPROTO_HTTPS')) curl_setopt($ch,CURLOPT_PROTOCOLS,CURLPROTO_HTTPS);
  /* Verificación TLS explícita: el envío solo va al endpoint oficial
     por HTTPS con certificado del servidor verificado. */
  curl_setopt($ch,CURLOPT_SSL_VERIFYPEER,true);
  curl_setopt($ch,CURLOPT_SSL_VERIFYHOST,2);
  curl_setopt($ch,CURLOPT_SSLCERT,$cert);
  $key=setting('verifactu_cert_key','');
  if($key!==''&&is_file($key)) curl_setopt($ch,CURLOPT_SSLKEY,$key);
  /* Contraseña del certificado: primero la variable de entorno
     GESTGAM_VERIFACTU_CERT_PASS; el ajuste heredado solo es respaldo
     (nunca se guarda ni se devuelve por Ajustes). */
  $envPass=getenv('GESTGAM_VERIFACTU_CERT_PASS');
  $pass=($envPass!==false&&(string)$envPass!=='')?(string)$envPass:setting('verifactu_cert_pass','');
  if($pass!=='') curl_setopt($ch,CURLOPT_SSLCERTPASSWD,$pass);
  /* Renovación del lease durante el envío (rev 7): mientras la
     transmisión está en curso, el lease se renueva cada 30 s. Así una
     transmisión larga no se ve reclamada por otra petición. La
     renovación solo aplica si el lease sigue siendo nuestro: si otra
     petición lo tomó tras vencer, no lo renovamos. La renovación
     reduce la ventana, pero no la elimina: un proceso suspendido no
     renueva, y el vencimiento sigue sin demostrar que el envío no
     llegó a la AEAT (por eso la máquina de estados es la protección
     real). */
  $ultimaRenovacion=time();
  curl_setopt($ch,CURLOPT_NOPROGRESS,false);
  curl_setopt($ch,CURLOPT_PROGRESSFUNCTION,function($ch,$dlTotal,$dlNow,$ulTotal,$ulNow) use($rec,$owner,&$ultimaRenovacion){
    if(time()-$ultimaRenovacion>=30){
      q('UPDATE verifactu_queue SET lease_expires_at=? WHERE invoice_col=? AND invoice_id=? AND operation=? AND intento=? AND lease_owner=?',[time()+120,'facturas',(int)$rec['invoice_id'],$rec['record_type'],(int)($rec['intento']??1),$owner]);
      $ultimaRenovacion=time();
    }
    return 0;
  });
  $resp=curl_exec($ch);
  /* A partir de aquí la petición puede haber sido transmitida: el
     resultado ya no es "no transmitido" sino "transmitido" (o
     ambiguo). */
  $fase='transmitido';
  $errno=(int)curl_errno($ch);
  $http=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
  $err=$resp===false?(string)curl_error($ch):'';
  curl_close($ch);
  if($resp===false){
    if(verifactu_curl_no_transmitio($errno)){
      /* Sin transmisión: ningún byte salió hacia la AEAT. Reintento
         seguro. */
      q('INSERT INTO verifactu_envios(registro_id,entorno,modo,endpoint,estado,http_status,respuesta,xml_enviado,soap_enviado,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$rid,$entorno,$modo,$endpoint,'error',0,$err,$xml,$sobre,time()]); $cola('error',$err); fail('Envío a AEAT fallido (sin transmitir): '.$err,502);
    }
    /* Transmisión ambigua: la AEAT puede haber recibido el XML y
       haberse perdido la respuesta. NO se reintenta a ciegas: la cola
       queda en revisión manual y el reenvío es una decisión explícita
       y auditada del administrador ("Marcar como revisado"). */
    q('INSERT INTO verifactu_envios(registro_id,entorno,modo,endpoint,estado,http_status,respuesta,xml_enviado,soap_enviado,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$rid,$entorno,$modo,$endpoint,'respuesta recibida',0,'Error de red tras transmitir (cURL '.$errno.'): '.$err.'. No se puede confirmar si la AEAT recibió el registro. Revisión manual.', $xml,$sobre,time()]); $cola('respuesta recibida','Error de red tras transmitir: no se puede confirmar si la AEAT recibió el registro.'); fail('Envío ambiguo (cURL '.$errno.'): la AEAT puede haber recibido el registro. No se reintenta automáticamente: resuélvelo con "Marcar como revisado".',502);
  }
  if($http<200||$http>=300){
    /* Respuesta HTTP sin estado fiscal: la petición LLEGÓ a la AEAT
       (el servidor respondió). No se reintenta automáticamente: la
       AEAT puede haberla procesado. Revisión manual. */
    q('INSERT INTO verifactu_envios(registro_id,entorno,modo,endpoint,estado,http_status,respuesta,xml_enviado,soap_enviado,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$rid,$entorno,$modo,$endpoint,'respuesta recibida',$http,(string)$resp,$xml,$sobre,time()]); $cola('respuesta recibida','La AEAT respondió con HTTP '.$http); fail('La AEAT respondió con HTTP '.$http.' sin estado fiscal: la petición llegó a la AEAT. No se reintenta automáticamente: resuélvelo con "Marcar como revisado".',502);
  }
  /* HTTP 2xx no es aceptación fiscal: se interpreta el contenido y se guarda el estado fiscal real (aceptado / aceptado con errores / rechazado / respuesta recibida). El estado 'enviado' ya no se usa: presentaba como aceptado lo que solo se había transmitido. */
  $interp=verifactu_interpretar_respuesta((string)$resp);
  if(preg_match('/<[^>]*TiempoEsperaEnvio[^>]*>(\d+)</',(string)$resp,$mw)) set_setting('verifactu_espera_hasta_'.(int)($rec['taxpayer_id']??0),(string)(time()+(int)$mw[1]));
  $estado=$interp['estado'];
  q('INSERT INTO verifactu_envios(registro_id,entorno,modo,endpoint,estado,http_status,respuesta,xml_enviado,soap_enviado,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$rid,$entorno,$modo,$endpoint,$estado,$http,(string)$resp,$xml,$sobre,time()]);
  $cola($estado,$interp['interpretacion']);
  audit('verifactu_enviar','verifactu_records',$rid,['http'=>$http,'estado_fiscal'=>$estado],$u);
  return ['ok'=>true,'estado'=>$estado,'interpretacion'=>$interp['interpretacion'],'nivel'=>$interp['nivel'],'http'=>$http,'aviso'=>$interp['interpretacion']];
  }catch(Throwable $e){ $cola($fase==='transmitido'?'respuesta recibida':'error',$e->getMessage()); throw $e; }
}


/* Marcar como revisado (rev 7): tras un envío ambiguo, el
   administrador confirma explícitamente que ha comprobado en la AEAT
   que el registro NO fue recibido (o que ya está aceptado y no hay
   que reenviarlo) y permite el reenvío. El reenvío tras un envío
   ambiguo es una decisión explícita y auditada, no un reintento
   automático. La nota queda en el historial de envíos. */
function a_verifactu_revisar(array $in,array $u){
  need($u,['Admin']); $rid=(int)($in['id']??0); if(!$rid) fail('Registro no indicado',422);
  $nota=trim((string)($in['nota']??'')); $resolucion=(string)($in['resolucion']??'');
  if(!in_array($resolucion,['no_recibido','aceptado'],true)) fail('Indica la resolución de la revisión: no_recibido (la AEAT confirma que no recibió el registro) o aceptado (la AEAT confirma que ya lo aceptó).',422);
  /* 2.4.8: la resolución completa corre en UNA transacción: si la cola cambió entre la lectura y el UPDATE (otra petición la resolvió), el UPDATE no toca ninguna fila y se devuelve 409 en vez de escribir una constancia sobre un estado que ya no es manual_review. */
  return tx(function() use ($rid,$nota,$resolucion,$u){
    $rec=q1('SELECT * FROM verifactu_records WHERE id=?',[$rid]); if(!$rec) fail('Registro fiscal no encontrado',404);
    $qrow=q1('SELECT * FROM verifactu_queue WHERE invoice_col=? AND invoice_id=? AND operation=? AND intento=?',['facturas',(int)$rec['invoice_id'],$rec['record_type'],(int)($rec['intento']??1)]);
    if(!$qrow||($qrow['status']??'')!=='manual_review') fail('El registro no está pendiente de revisión manual (estado actual: '.($qrow['status']??'sin cola').')',422);
    $suf=($nota!==''?' Nota: '.$nota:'');
    if($resolucion==='aceptado'){
      /* La AEAT confirma que ya lo aceptó: NO se reenvía (un segundo envío lo duplicaría). */
      $up=q('UPDATE verifactu_queue SET status=?,error_message=?,next_attempt_at=NULL,processed_at=?,lease_owner=NULL,lease_expires_at=NULL WHERE id=? AND status=?',['accepted','Revisado manualmente: la AEAT confirma que el registro ya fue aceptado; no se reenvía.'.$suf,time(),(int)$qrow['id'],'manual_review']);
      if($up->rowCount()!==1) fail('La cola cambió mientras se resolvía la revisión (estado actual: '.(string)(q1('SELECT status FROM verifactu_queue WHERE id=?',[(int)$qrow['id']])['status']??'?').'). Vuelve a cargar y revisa de nuevo.',409);
      q('INSERT INTO verifactu_envios(registro_id,entorno,modo,endpoint,estado,http_status,respuesta,resolucion,created_at) VALUES(?,?,?,?,?,?,?,?,?)',[$rid,setting('verifactu_entorno','test'),setting('verifactu_modo','verifactu'),'','revisado',null,'Revisión manual: resolución aceptado (la AEAT confirma que ya recibió y aceptó el registro; no se reenvía).'.$suf,'aceptado',time()]);
      audit('verifactu_revisar','verifactu_records',$rid,['nota'=>$nota,'resolucion'=>'aceptado'],$u);
      return ['ok'=>true,'estado'=>'revisado','resolucion'=>'aceptado','aviso'=>'La AEAT confirma que el registro ya fue aceptado: no se reenviará.'];
    }
    $up=q('UPDATE verifactu_queue SET status=?,error_message=?,next_attempt_at=NULL,processed_at=?,lease_owner=NULL,lease_expires_at=NULL WHERE id=? AND status=?',['retry','Revisado manualmente: la AEAT confirma que no recibió el registro; se puede reenviar.'.$suf,time(),(int)$qrow['id'],'manual_review']);
    if($up->rowCount()!==1) fail('La cola cambió mientras se resolvía la revisión (estado actual: '.(string)(q1('SELECT status FROM verifactu_queue WHERE id=?',[(int)$qrow['id']])['status']??'?').'). Vuelve a cargar y revisa de nuevo.',409);
    q('INSERT INTO verifactu_envios(registro_id,entorno,modo,endpoint,estado,http_status,respuesta,resolucion,created_at) VALUES(?,?,?,?,?,?,?,?,?)',[$rid,setting('verifactu_entorno','test'),setting('verifactu_modo','verifactu'),'','revisado',null,'Revisión manual: resolución no_recibido (la AEAT confirma que no recibió el registro; se puede reenviar).'.$suf,'no_recibido',time()]);
    audit('verifactu_revisar','verifactu_records',$rid,['nota'=>$nota,'resolucion'=>'no_recibido'],$u);
    return ['ok'=>true,'estado'=>'revisado','resolucion'=>'no_recibido','aviso'=>'Registro marcado como revisado: la AEAT confirma que no lo recibió y ya se puede volver a enviar.'];
  });
}
function a_verifactu_subsanar(array $in,array $u){
  need($u,['Admin']);
  $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  $res=verifactu_crear_subsanacion($fid,$u);
  $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404);
  $url=verifactu_qr_url($f['data']); $qr=vf_qr_svg($url);
  return ['ok'=>true,'registro_id'=>$res['registro_id'],'hash'=>$res['hash'],'intento'=>$res['intento']??null,'url'=>$url,'svg'=>$qr['svg'],'modulos'=>$qr['modulos']];
}
function a_verifactu_envios(array $in,array $u){
  need($u,['Admin']);
  $rows=q('SELECT * FROM verifactu_envios ORDER BY id DESC LIMIT 100');
  $out=[];
  foreach($rows as $r){ $out[]=['id'=>(int)$r['id'],'registro_id'=>(int)$r['registro_id'],'entorno'=>$r['entorno'],'modo'=>$r['modo'],'endpoint'=>$r['endpoint'],'estado'=>$r['estado'],'http_status'=>$r['http_status']!==null?(int)$r['http_status']:null,'respuesta'=>(string)($r['respuesta']??''),'fecha'=>date('d/m/Y H:i',(int)$r['created_at'])]; }
  return ['envios'=>$out];
}
function a_verifactu_evento(array $in,array $u){ need($u,['Admin']); $tipo=(string)($in['tipo']??''); if($tipo==='') fail('Indica el tipo de evento',422); return verifactu_registrar_evento($tipo,(array)($in['payload']??[]),$u); }
function sepa_acreedor():array{ return ['id'=>strtoupper((string)setting('sepa_acreedor_id','')),'nombre'=>(string)setting('sepa_nombre',setting('org_nombre','')),'iban'=>sepa_normalizar_iban((string)setting('sepa_iban','')),'bic'=>strtoupper((string)setting('sepa_bic',''))]; }
/* Validación estructural del pain.008 generado (sin XSD: no hay fichero XSD
   disponible sin conexión; la aceptación por el banco sigue pendiente de
   prueba real). Comprueba XML bien formado, GrpHdr, NbOfTxs, CtrlSum,
   mandato y fecha de firma en cada adeudo, y SeqTp válido por PmtInf. */
function sepa_validar_pain008(string $xml):void{
  /* Auditoría SEPA: si el admin subió el XSD oficial pain.008.001.02.xsd
     a la carpeta de datos (mismo patrón que los XSD de VERI*FACTU), se
     valida contra él con LIBXML_NONET. Sin XSD, se aplica la validación
     estructural propia (no se afirma validez bancaria). */
  $xsd=data_dir().'/pain.008.001.02.xsd';
  if(is_file($xsd)){
    /* FINAL4 (SEPA-03): el parámetro es $xml, no $x: la rama XSD nunca
       validaba nada. try/finally restaura el modo de errores de libxml
       aunque fail() lance; loadXML con LIBXML_NONET no sale a red. El
       XSD pain.008.001.02 no tiene imports externos: schemaValidate
       resuelve solo el fichero local. */
    $prevErr=libxml_use_internal_errors(true);
    try{
      $dom=new DOMDocument();
      if(!$dom->loadXML($xml,LIBXML_NONET)){ libxml_clear_errors(); fail('SEPA: XML no válido',422); }
      if(!$dom->schemaValidate($xsd)){ libxml_clear_errors(); fail('SEPA: el XML no pasa el XSD oficial pain.008.001.02',422); }
      libxml_clear_errors();
    } finally { libxml_use_internal_errors($prevErr); }
  }

  /* Validación completa pain.008.001.02 + rulebook SEPA sobre el
     documento generado: estructura y orden de elementos, totales de
     cabecera y por PmtInf, IBAN/BIC, importes, longitudes, fechas,
     duplicados y juego de caracteres SEPA. */
  libxml_use_internal_errors(true);
  $d=simplexml_load_string($xml);
  if($d===false) fail('Fichero SEPA no válido: XML mal formado',422);
  $NS='urn:iso:std:iso:20022:tech:xsd:pain.008.001.02';
  $d->registerXPathNamespace('p',$NS);
  $nombres=function($el) use($NS){ $o=[]; foreach($el->children($NS) as $c) $o[]=$c->getName(); return $o; };
  $charset=function($v){ return (bool)preg_match("/^[A-Z0-9\/\-?:().,' +]*$/",$v); };
  $fechaOk=function($v){ if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)) return false; $dt=DateTime::createFromFormat('Y-m-d',$v); return $dt&&$dt->format('Y-m-d')===$v; };
  $hoy=date('Y-m-d');
  $hdr=$d->xpath('//p:GrpHdr'); if(!$hdr) fail('Fichero SEPA no válido: falta GrpHdr',422); $hdr=$hdr[0];
  if($nombres($hdr)!==['MsgId','CreDtTm','NbOfTxs','CtrlSum','InitgPty']) fail('Fichero SEPA no válido: orden de GrpHdr incorrecto',422);
  $msgid=(string)($hdr->MsgId??''); if($msgid===''||mb_strlen($msgid,'UTF-8')>35||!$charset($msgid)) fail('Fichero SEPA no válido: MsgId vacío, mayor de 35 o con caracteres no SEPA',422);
  $cre=(string)($hdr->CreDtTm??''); $dtc=DateTime::createFromFormat('Y-m-d\TH:i:s',$cre); if(!$dtc||$dtc->format('Y-m-d\TH:i:s')!==$cre) fail('Fichero SEPA no válido: CreDtTm no válido',422);
  $nb=(string)($hdr->NbOfTxs??''); if(!preg_match('/^\d+$/',$nb)||(int)$nb<=0) fail('Fichero SEPA no válido: NbOfTxs no válido',422);
  $ctrl=(string)($hdr->CtrlSum??''); if(!preg_match('/^\d+\.\d{2}$/',$ctrl)) fail('Fichero SEPA no válido: CtrlSum con formato incorrecto',422);
  $nm=(string)($hdr->InitgPty->Nm??''); if($nm===''||mb_strlen($nm,'UTF-8')>70||!$charset($nm)) fail('Fichero SEPA no válido: nombre del iniciador vacío, mayor de 70 o con caracteres no SEPA',422);
  $pmts=$d->xpath('//p:PmtInf'); if(!$pmts) fail('Fichero SEPA no válido: sin PmtInf',422);
  $totTx=0; $totCent=0; $pmtIds=[]; $instrIds=[]; $e2eIds=[];
  foreach($pmts as $p){
    $hijos=$nombres($p); $nTx=0; $cab=[]; foreach($hijos as $h){ if($h==='DrctDbtTxInf') $nTx++; else $cab[]=$h; }
    $esp=['PmtInfId','PmtMtd','BtchBookg','NbOfTxs','CtrlSum','PmtTpInf','ReqdColltnDt','Cdtr','CdtrAcct']; if(in_array('CdtrAgt',$cab,true)) $esp[]='CdtrAgt'; $esp[]='ChrgBr'; $esp[]='CdtrSchmeId';
    if($cab!==$esp||count($hijos)!==count($esp)+$nTx) fail('Fichero SEPA no válido: orden de PmtInf incorrecto',422);
    $pid=(string)($p->PmtInfId??''); if($pid===''||mb_strlen($pid,'UTF-8')>35) fail('Fichero SEPA no válido: PmtInfId vacío o mayor de 35',422); if(in_array($pid,$pmtIds,true)) fail('Fichero SEPA no válido: PmtInfId duplicado',422); $pmtIds[]=$pid;
    if((string)($p->PmtMtd??'')!=='DD') fail('Fichero SEPA no válido: PmtMtd no es DD',422);
    if(!in_array((string)($p->BtchBookg??''),['true','false'],true)) fail('Fichero SEPA no válido: BtchBookg no es booleano',422);
    if((string)($p->PmtTpInf->SvcLvl->Cd??'')!=='SEPA') fail('Fichero SEPA no válido: SvcLvl no es SEPA',422);
    if(!in_array((string)($p->PmtTpInf->LclInstrm->Cd??''),['CORE','B2B'],true)) fail('Fichero SEPA no válido: LclInstrm no es CORE ni B2B',422);
    if(!in_array((string)($p->PmtTpInf->SeqTp??''),['FRST','RCUR','FNAL','OOFF'],true)) fail('Fichero SEPA no válido: SeqTp incorrecto',422);
    $rc=(string)($p->ReqdColltnDt??''); if(!$fechaOk($rc)) fail('Fichero SEPA no válido: ReqdColltnDt no válida',422); if($rc<$hoy) fail('Fichero SEPA no válido: la fecha de cobro ('.$rc.') es anterior a hoy; el banco la rechazará',422);
    $cnm=(string)($p->Cdtr->Nm??''); if($cnm===''||mb_strlen($cnm,'UTF-8')>70||!$charset($cnm)) fail('Fichero SEPA no válido: nombre del acreedor vacío, mayor de 70 o con caracteres no SEPA',422);
    if(!sepa_validar_iban((string)($p->CdtrAcct->Id->IBAN??''))) fail('Fichero SEPA no válido: IBAN del acreedor no válido',422);
    $cbic=(string)($p->CdtrAgt->FinInstnId->BIC??''); if($cbic!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/',$cbic)) fail('Fichero SEPA no válido: BIC del acreedor no válido',422);
    if((string)($p->ChrgBr??'')!=='SLEV') fail('Fichero SEPA no válido: ChrgBr no es SLEV',422);
    $sid=(string)($p->CdtrSchmeId->Id->PrvtId->Othr->Id??''); if($sid===''||mb_strlen($sid,'UTF-8')>35||!$charset($sid)) fail('Fichero SEPA no válido: identificador del acreedor vacío, mayor de 35 o con caracteres no SEPA',422);
    if((string)($p->CdtrSchmeId->Id->PrvtId->Othr->SchmeNm->Prtry??'')!=='SEPA') fail('Fichero SEPA no válido: CdtrSchmeId no es SEPA',422);
    $pnb=(string)($p->NbOfTxs??''); if(!preg_match('/^\d+$/',$pnb)||(int)$pnb!==$nTx) fail('Fichero SEPA no válido: NbOfTxs de PmtInf no coincide con los adeudos',422);
    $pctrl=(string)($p->CtrlSum??''); if(!preg_match('/^\d+\.\d{2}$/',$pctrl)) fail('Fichero SEPA no válido: CtrlSum de PmtInf con formato incorrecto',422);
    $pcent=0;
    foreach($p->children($NS) as $t){ if($t->getName()!=='DrctDbtTxInf') continue;
      $totTx++;
      $tn=$nombres($t); $tesp=['PmtId','InstdAmt','DrctDbtTx']; if(in_array('DbtrAgt',$tn,true)) $tesp[]='DbtrAgt'; $tesp[]='Dbtr'; $tesp[]='DbtrAcct'; $tesp[]='RmtInf';
      if($tn!==$tesp) fail('Fichero SEPA no válido: orden de DrctDbtTxInf incorrecto',422);
      $ins=(string)($t->PmtId->InstrId??''); if($ins===''||mb_strlen($ins,'UTF-8')>35) fail('Fichero SEPA no válido: InstrId vacío o mayor de 35',422); if(in_array($ins,$instrIds,true)) fail('Fichero SEPA no válido: InstrId duplicado',422); $instrIds[]=$ins;
      $ee=(string)($t->PmtId->EndToEndId??''); if($ee===''||mb_strlen($ee,'UTF-8')>35) fail('Fichero SEPA no válido: EndToEndId vacío o mayor de 35',422); if(in_array($ee,$e2eIds,true)) fail('Fichero SEPA no válido: EndToEndId duplicado',422); $e2eIds[]=$ee;
      $amt=(string)($t->InstdAmt??''); $ccy=(string)($t->InstdAmt['Ccy']??''); if($ccy!=='EUR') fail('Fichero SEPA no válido: InstdAmt sin Ccy=EUR',422); if(!preg_match('/^\d+\.\d{2}$/',$amt)||(float)$amt<=0) fail('Fichero SEPA no válido: InstdAmt debe ser mayor que cero con dos decimales',422); $pcent+=(int)round((float)$amt*100);
      $mid=(string)($t->DrctDbtTx->MndtRltdInf->MndtId??''); if($mid===''||mb_strlen($mid,'UTF-8')>35||!$charset($mid)) fail('Fichero SEPA no válido: referencia de mandato vacía, mayor de 35 o con caracteres no SEPA',422);
      $ds=(string)($t->DrctDbtTx->MndtRltdInf->DtOfSgntr??''); if(!$fechaOk($ds)) fail('Fichero SEPA no válido: fecha de firma del mandato no válida',422); if($ds>$hoy) fail('Fichero SEPA no válido: la fecha de firma del mandato ('.$ds.') es futura',422);
      if(!in_array((string)($t->DrctDbtTx->MndtRltdInf->AmdmntInd??''),['true','false'],true)) fail('Fichero SEPA no válido: AmdmntInd no es booleano',422);
      $dbic=(string)($t->DbtrAgt->FinInstnId->BIC??''); if($dbic!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/',$dbic)) fail('Fichero SEPA no válido: BIC del deudor no válido',422);
      $dnm=(string)($t->Dbtr->Nm??''); if($dnm===''||mb_strlen($dnm,'UTF-8')>70||!$charset($dnm)) fail('Fichero SEPA no válido: nombre del deudor vacío, mayor de 70 o con caracteres no SEPA',422);
      if(!sepa_validar_iban((string)($t->DbtrAcct->Id->IBAN??''))) fail('Fichero SEPA no válido: IBAN del deudor no válido',422);
      $us=(string)($t->RmtInf->Ustrd??''); if($us===''||mb_strlen($us,'UTF-8')>140||!$charset($us)) fail('Fichero SEPA no válido: concepto vacío, mayor de 140 o con caracteres no SEPA',422);
    }
    if($pctrl!==number_format($pcent/100,2,'.','')) fail('Fichero SEPA no válido: CtrlSum de PmtInf no coincide',422);
    $totCent+=$pcent;
  }
  if((int)$nb!==$totTx) fail('Fichero SEPA no válido: NbOfTxs no coincide con los adeudos',422);
  if($ctrl!==number_format($totCent/100,2,'.','')) fail('Fichero SEPA no válido: CtrlSum no coincide',422);
}
function sepa_pain008(array $ac,array $txs,string $msgId,string $fechaCobro,string $baseId):string{
  $e=function($s){ return htmlspecialchars(sepa_txt((string)$s,140),ENT_XML1,'UTF-8'); };
  /* El generador es la última puerta antes del banco: no emite XML que
     sepa inválido. La validación de salida (sepa_validar_pain008)
     vuelve a comprobarlo todo sobre el documento generado. */
  if($msgId===''||mb_strlen($msgId,'UTF-8')>35) fail('Fichero SEPA no válido: MsgId vacío o mayor de 35 caracteres',422);
  if(!preg_match('/^[RF][0-9]+(-G[0-9]+)?$/',$baseId)) fail('Fichero SEPA no válido: identificador base no válido',422);
  $dtc=DateTime::createFromFormat('Y-m-d',$fechaCobro); if(!$dtc||$dtc->format('Y-m-d')!==$fechaCobro) fail('Fichero SEPA no válido: fecha de cobro no válida',422);
  if($fechaCobro<=date('Y-m-d')) fail('Fichero SEPA no válido: la fecha de cobro ('.$fechaCobro.') debe ser posterior a hoy',422);
  if(!sepa_dia_target($fechaCobro)) fail('Fichero SEPA no válido: la fecha de cobro ('.$fechaCobro.') no es día hábil TARGET',422);
  if(sepa_txt((string)($ac['nombre']??''),70)==='') fail('Fichero SEPA no válido: nombre del acreedor vacío',422);
  if(!sepa_acreedor_ok((string)($ac['id']??''))) fail('Fichero SEPA no válido: identificador del acreedor no válido (módulo 97)',422);
  if(!sepa_validar_iban((string)($ac['iban']??''))) fail('Fichero SEPA no válido: IBAN del acreedor no válido',422);
  if(($ac['bic']??'')!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/',strtoupper((string)$ac['bic']))) fail('Fichero SEPA no válido: BIC del acreedor no válido',422);
  if(!$txs) fail('Fichero SEPA no válido: sin adeudos',422);
  foreach($txs as $t){
    if(sepa_txt((string)($t['nombre']??''),70)==='') fail('Fichero SEPA no válido: nombre del deudor vacío',422);
    if(sepa_txt((string)($t['mandato']??''),35)==='') fail('Fichero SEPA no válido: referencia de mandato vacía',422);
    if(!in_array(strtoupper((string)($t['esquema']??'CORE')),['CORE','B2B'],true)) fail('Fichero SEPA no válido: esquema de mandato no válido (debe ser CORE o B2B)',422);
    if(!sepa_validar_iban((string)($t['iban']??''))) fail('Fichero SEPA no válido: IBAN del deudor no válido',422);
    if(!empty($t['bic'])&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/',strtoupper((string)$t['bic']))) fail('Fichero SEPA no válido: BIC del deudor no válido',422);
    if(((float)($t['importe']??0))<=0) fail('Fichero SEPA no válido: el importe debe ser mayor que cero',422);
    $f=(string)($t['fecha']??date('Y-m-d')); $dtf=DateTime::createFromFormat('Y-m-d',$f); if(!$dtf||$dtf->format('Y-m-d')!==$f) fail('Fichero SEPA no válido: fecha de firma del mandato no válida',422);
    if($f>date('Y-m-d')) fail('Fichero SEPA no válido: la fecha de firma del mandato ('.$f.') es futura',422);
  }
  $sum=0.0; foreach($txs as $t) $sum+=(float)($t['importe']??0); $sumF=number_format($sum,2,'.',''); $n=count($txs); $ahora=date('Y-m-d\TH:i:s');
  $x='<?xml version="1.0" encoding="UTF-8"?>'."\n".'<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.008.001.02" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'."\n".'  <CstmrDrctDbtInitn>'."\n";
  $x.='    <GrpHdr><MsgId>'.$e($msgId).'</MsgId><CreDtTm>'.$ahora.'</CreDtTm><NbOfTxs>'.$n.'</NbOfTxs><CtrlSum>'.$sumF.'</CtrlSum><InitgPty><Nm>'.$e(sepa_txt($ac['nombre'],70)).'</Nm></InitgPty></GrpHdr>'."\n";
    /* Un PmtInf por esquema (CORE/B2B) y secuencia (FRST/RCUR): los adeudos
     de esquemas distintos no se mezclan. FRST = primer adeudo de ese
     mandato; RCUR = siguientes. El flag sepa_primer_cobro del socio solo se
     marca al cobrar de verdad (remesa cobrada / factura pagada con SEPA),
     no al generar el fichero. */
  $grupos=[];
  foreach($txs as $t){ $esq=strtoupper((string)($t['esquema']??'CORE')); $grupos[$esq.'-'.(empty($t['primer'])?'RCUR':'FRST')][]=$t; }
  /* Identificadores independientes por nivel (Max35Text): PmtInfId,
     InstrId y EndToEndId se construyen desde la base (R1 / F7), no
     desde el MsgId, para que nunca desborden por la longitud del
     MsgId. Se validan ANTES de construir el XML. */
  foreach($grupos as $clave=>$g){ [$esq,$seq]=explode('-',$clave,2); $pid='GG-P'.$baseId.'-'.$esq.'-'.$seq; if(mb_strlen($pid,'UTF-8')>35) fail('Fichero SEPA no válido: PmtInfId mayor de 35 caracteres',422); $iid='GG-I'.$baseId.'-'.$esq.'-'.$seq.'-'.count($g); if(mb_strlen($iid,'UTF-8')>35) fail('Fichero SEPA no válido: InstrId mayor de 35 caracteres',422); }
  foreach(['CORE','B2B'] as $esq){ foreach(['FRST','RCUR'] as $seq){ $g=$grupos[$esq.'-'.$seq]??[]; if(!$g) continue;
    $gs=0.0; foreach($g as $t) $gs+=(float)($t['importe']??0); $gsF=number_format($gs,2,'.',''); $gn=count($g);
    $x.='    <PmtInf><PmtInfId>'.$e('GG-P'.$baseId.'-'.$esq.'-'.$seq).'</PmtInfId><PmtMtd>DD</PmtMtd><BtchBookg>false</BtchBookg><NbOfTxs>'.$gn.'</NbOfTxs><CtrlSum>'.$gsF.'</CtrlSum><PmtTpInf><SvcLvl><Cd>SEPA</Cd></SvcLvl><LclInstrm><Cd>'.$esq.'</Cd></LclInstrm><SeqTp>'.$seq.'</SeqTp></PmtTpInf><ReqdColltnDt>'.$e($fechaCobro).'</ReqdColltnDt><Cdtr><Nm>'.$e(sepa_txt($ac['nombre'],70)).'</Nm></Cdtr><CdtrAcct><Id><IBAN>'.$e($ac['iban']).'</IBAN></Id></CdtrAcct>';
    $x.=$ac['bic']!==''?'<CdtrAgt><FinInstnId><BIC>'.$e($ac['bic']).'</BIC></FinInstnId></CdtrAgt>':'<CdtrAgt><FinInstnId><Othr><Id>NOTPROVIDED</Id></Othr></FinInstnId></CdtrAgt>';
    $x.='<ChrgBr>SLEV</ChrgBr><CdtrSchmeId><Id><PrvtId><Othr><Id>'.$e(sepa_txt($ac['id'],35)).'</Id><SchmeNm><Prtry>SEPA</Prtry></SchmeNm></Othr></PrvtId></Id></CdtrSchmeId>'."\n";
    foreach($g as $k=>$t){ $imp=number_format((float)($t['importe']??0),2,'.','');
      $x.='    <DrctDbtTxInf><PmtId><InstrId>'.$e('GG-I'.$baseId.'-'.$esq.'-'.$seq.'-'.($k+1)).'</InstrId><EndToEndId>'.$e('GG-I'.$baseId.'-'.$esq.'-'.$seq.'-'.($k+1)).'</EndToEndId></PmtId><InstdAmt Ccy="EUR">'.$imp.'</InstdAmt><DrctDbtTx><MndtRltdInf><MndtId>'.$e(sepa_txt($t['mandato'],35)).'</MndtId><DtOfSgntr>'.(string)($t['fecha']??date('Y-m-d')).'</DtOfSgntr>'.(empty($t['amend'])?'<AmdmntInd>false</AmdmntInd>':'<AmdmntInd>true</AmdmntInd><AmdmntInfDtls>'
        .(!empty($t['amend']['orgnl_ref'])?'<OrgnlMndtId>'.$e(sepa_txt($t['amend']['orgnl_ref'],35)).'</OrgnlMndtId>':'')
        .(!empty($t['amend']['orgnl_acreedor'])?'<OrgnlCdtrSchmeId><Nm>'.$e(sepa_txt($t['amend']['orgnl_acreedor_nombre']?:$ac['nombre'],70)).'</Nm><Id><PrvtId><Othr><Id>'.$e(sepa_txt($t['amend']['orgnl_acreedor'],35)).'</Id><SchmeNm><Prtry>SEPA</Prtry></SchmeNm></Othr></PrvtId></Id></OrgnlCdtrSchmeId>':'')
        .(!empty($t['amend']['smnda'])?'<OrgnlDbtrAgt><FinInstnId><Othr><Id>SMNDA</Id></Othr></FinInstnId></OrgnlDbtrAgt>':(!empty($t['amend']['orgnl_iban'])?'<OrgnlDbtrAcct><Id><IBAN>'.$e($t['amend']['orgnl_iban']).'</IBAN></Id></OrgnlDbtrAcct>':''))
        .'</AmdmntInfDtls>').'</MndtRltdInf></DrctDbtTx>';
      $x.=!empty($t['bic'])?'<DbtrAgt><FinInstnId><BIC>'.$e($t['bic']).'</BIC></FinInstnId></DbtrAgt>':'<DbtrAgt><FinInstnId><Othr><Id>NOTPROVIDED</Id></Othr></FinInstnId></DbtrAgt>';
      $x.='<Dbtr><Nm>'.$e(sepa_txt($t['nombre'],70)).'</Nm></Dbtr><DbtrAcct><Id><IBAN>'.$e($t['iban']).'</IBAN></Id></DbtrAcct><RmtInf><Ustrd>'.$e(sepa_txt((string)($t['concepto']??''),140)===''?'CUOTA':(string)($t['concepto']??'')).'</Ustrd></RmtInf></DrctDbtTxInf>'."\n"; }
    $x.='    </PmtInf>'."\n";
  }}
  $x.='  </CstmrDrctDbtInitn>'."\n".'</Document>';
  sepa_validar_pain008($x);
  return $x;
}
function sepa_preparar_deudor(array $sd,int $sid):array{
  $iban=sepa_normalizar_iban((string)(iban_descifrar($sd['iban']??'')??''));
  if(empty($sd['domiciliacion'])) fail('El socio no tiene autorizada la domiciliación',422);
  if(!sepa_validar_iban($iban)) fail('El IBAN del socio no es válido',422);
  $mref=(string)($sd['mandato_ref']??''); $mfecha=(string)($sd['mandato_fecha']??'');
  /* La referencia y la fecha deben ser las del mandato FIRMADO, registradas en
     la ficha del socio. GestGam no inventa mandatos: una referencia generada
     automáticamente no acredita que exista un mandato firmado. */
  if($mref===''||$mfecha==='') fail('El socio no tiene mandato SEPA registrado: indica la referencia del mandato firmado y su fecha de firma en su ficha',422);
  $tipo=strtoupper((string)($sd['mandato_tipo']??'CORE'));
  if(!in_array($tipo,['CORE','B2B'],true)) fail('El socio tiene un tipo de mandato no válido ('.$tipo.'): debe ser CORE o B2B',422);
  if($tipo==='B2B'&&($sd['tipo_deudor']??'Persona')!=='Empresa') fail('El socio tiene un mandato B2B pero está registrado como Persona: B2B es solo para empresas. Cambia el tipo de deudor a Empresa o el mandato a CORE.',422);
  $mp=sepa_mandato_primer($sid,$sd,$tipo);
  if($mp['primer']&&$mfecha!==''&&$mfecha<date('Y-m-d',strtotime('-36 months'))) fail('El mandato SEPA tiene más de 36 meses sin cobros y se considera caducado: hace falta un mandato nuevo firmado',422); $ac=sepa_acreedor();
  if(!$mp['primer']&&empty($sd['mandato_orig_ref'])){ $nd=$sd; $nd['mandato_orig_ref']=$mref; $nd['mandato_orig_iban']=$iban; $nd['mandato_orig_acreedor']=$ac['id']; $nd['mandato_orig_acreedor_nombre']=$ac['nombre']; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($nd),time(),'socios',$sid]); $sd=$nd; }
  $orig=['ref'=>(string)($sd['mandato_orig_ref']??''),'iban'=>sepa_normalizar_iban((string)($sd['mandato_orig_iban']??'')),'acreedor'=>(string)($sd['mandato_orig_acreedor']??''),'acreedor_nombre'=>(string)($sd['mandato_orig_acreedor_nombre']??'')];
  $amend=null;
  if($orig['ref']!==''&&($orig['ref']!==$mref||($orig['iban']!==''&&$orig['iban']!==$iban)||($orig['acreedor']!==''&&$orig['acreedor']!==$ac['id']))){
    $amend=['orgnl_ref'=>$orig['ref']!==$mref?$orig['ref']:'','orgnl_iban'=>($orig['iban']!==''&&$orig['iban']!==$iban)?$orig['iban']:'','orgnl_acreedor'=>($orig['acreedor']!==''&&$orig['acreedor']!==$ac['id'])?$orig['acreedor']:'','orgnl_acreedor_nombre'=>$orig['acreedor_nombre'],'smnda'=>($orig['iban']!==''&&$orig['iban']!==$iban&&substr($orig['iban'],4,4)!==substr($iban,4,4))];
  }
  return ['amend'=>$amend,'mandato'=>sepa_txt($mref,35),'fecha'=>$mfecha,'iban'=>$iban,'bic'=>strtoupper((string)preg_replace('/[^A-Za-z0-9]/','',(string)($sd['bic']??''))),'primer'=>$mp['primer'],'huella'=>$mp['huella'],'esquema'=>$tipo];
}
/* ===== SEPA por mandato (auditoría SEPA/VeriFactu) =====
   El ciclo FRST/RCUR pertenece al MANDATO, no al socio. La huella del
   mandato es SHA256(socio|ref|fecha|IBAN|esquema): si cambia cualquiera
   de esos datos, es otro mandato y su primer adeudo vuelve a ser FRST.
   El estado vive en el ajuste 'sepa_mandatos' (huella -> cobrado).
   Migración: el flag legado sepa_primer_cobro=1 se convierte en la
   primera huella que se calcule para ese socio (el mandato actual);
   un mandato distinto posterior ya crea su propia huella en FRST. */
function sepa_mandato_huella(int $sid,array $sd,string $esquema):string{
  $iban=sepa_normalizar_iban((string)(iban_descifrar($sd['iban']??'')??''));
  return hash('sha256',$sid.'|'.(string)($sd['mandato_ref']??'').'|'.(string)($sd['mandato_fecha']??'').'|'.$iban.'|'.strtoupper($esquema));
}
function sepa_mandatos_mapa():array{ $m=jd(setting('sepa_mandatos','[]')); return is_array($m)?$m:[]; }
function sepa_mandato_cobrado(string $h):bool{ $m=sepa_mandatos_mapa(); return !empty($m[$h]['cobrado']); }
function sepa_mandato_marcar(string $h,bool $cobrado,string $origen=''):void{
  $m=sepa_mandatos_mapa();
  if($cobrado) $m[$h]=['cobrado'=>true,'fecha'=>date('Y-m-d H:i:s'),'origen'=>$origen];
  else unset($m[$h]);
  set_setting('sepa_mandatos',je($m));
}
function sepa_dia_target(string $fecha):bool{
  $dt=DateTime::createFromFormat('Y-m-d',$fecha); if(!$dt||$dt->format('Y-m-d')!==$fecha) return false;
  if((int)$dt->format('N')>=6) return false;
  $md=$dt->format('m-d'); if(in_array($md,['01-01','05-01','12-25','12-26'],true)) return false;
  $y=(int)$dt->format('Y'); $a=$y%19;$b=intdiv($y,100);$c=$y%100;$d=intdiv($b,4);$e=$b%4;$f=intdiv($b+8,25);$g=intdiv($b-$f+1,3);
  $h=(19*$a+$b-$d-$g+15)%30;$i=intdiv($c,4);$k=$c%4;$l=(32+2*$e+2*$i-$h-$k)%7;$m=intdiv($a+11*$h+22*$l,451);
  $mes=intdiv($h+$l-7*$m+114,31);$dia=(($h+$l-7*$m+114)%31)+1;
  $pascua=new DateTime(sprintf('%04d-%02d-%02d',$y,$mes,$dia));
  $vs=(clone $pascua)->modify('-2 days')->format('Y-m-d'); $lp=(clone $pascua)->modify('+1 day')->format('Y-m-d');
  return $fecha!==$vs&&$fecha!==$lp;
}
function sepa_acreedor_ok(string $id):bool{
  $id=strtoupper(preg_replace('/[^A-Za-z0-9]/','',$id));
  if(!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{3}[A-Z0-9]{1,28}$/',$id)) return false;
  /* Modulo 97 excluyendo el codigo de negocio (posiciones 5-7). */
  $r=substr($id,7).substr($id,0,4); $num='';
  foreach(str_split($r) as $ch) $num.=ctype_digit($ch)?$ch:(string)(ord($ch)-55);
  $mod=0; foreach(str_split($num) as $ch) $mod=($mod*10+(int)$ch)%97;
  return $mod===1;
}
function sepa_mandato_primer(int $sid,array $sd,string $esquema):array{
  $h=sepa_mandato_huella($sid,$sd,$esquema); $m=sepa_mandatos_mapa();
  if(array_key_exists($h,$m)) return ['primer'=>empty($m[$h]['cobrado']),'huella'=>$h,'migrado'=>false];
  if(!empty($sd['sepa_primer_cobro'])){ sepa_mandato_marcar($h,true,'legado'); return ['primer'=>false,'huella'=>$h,'migrado'=>true]; }
  return ['primer'=>true,'huella'=>$h,'migrado'=>false];
}
function sepa_mandato_revertir_si_sin_cobros(int $sid,string $huella,int $excluir_remesa):void{
  $sigue=false;
  foreach(rec_all('remesas') as $rr){ if((int)$rr['id']===$excluir_remesa) continue; if(($rr['data']['estado']??'')!=='Cobrada') continue;
    foreach(rec_all('pagos') as $pp){ if((int)($pp['data']['remesa_id']??0)!==(int)$rr['id']) continue; if((int)($pp['data']['socio_id']??0)!==$sid) continue; if(($pp['data']['estado']??'')!=='Pagado') continue;
      $ph=(string)($pp['data']['sepa_mandato_huella']??''); if($ph===''||$ph===$huella){ $sigue=true; break 2; } } }
  /* FINAL4 (SEPA-02): una factura Pagada por otro medio NO cuenta como cobro SEPA: solo sepa_cobro_confirmado. */
  if(!$sigue) foreach(rec_all('facturas') as $ff){ if((int)($ff['data']['socio_id']??0)!==$sid) continue; if(empty($ff['data']['sepa_cobro_confirmado'])) continue;
    $fh=(string)($ff['data']['sepa_mandato_huella']??''); if($fh===''||$fh===$huella){ $sigue=true; break; } }
  if(!$sigue){ sepa_mandato_marcar($huella,false); $s=rec_get('socios',$sid); if($s&&!empty($s['data']['sepa_primer_cobro'])){ $sd=$s['data']; unset($sd['sepa_primer_cobro']); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($sd),time(),'socios',$sid]); } }
}
function a_sepa_mandato_reset(array $in,array $u){ need($u,PRIV); $sid=(int)($in['socio_id']??0); if(!$sid) fail('Socio no indicado',422);
  return tx(function() use($sid,$u){ $s=rec_get('socios',$sid); if(!$s) fail('Socio no encontrado',404);
    $esq=strtoupper((string)($s['data']['mandato_tipo']??'CORE')); $h=sepa_mandato_huella($sid,$s['data'],$esq);
    sepa_mandato_marcar($h,false); $sd=$s['data']; if(!empty($sd['sepa_primer_cobro'])){ unset($sd['sepa_primer_cobro']); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($sd),time(),'socios',$sid]); }
    audit('sepa_mandato_reset','socios',$sid,['huella'=>$h],$u); return ['ok'=>true,'huella'=>$h,'siguiente'=>'FRST']; }); }
function factura_tiene_registro_fiscal(int $fid):bool{
  try{ return (int)qv("SELECT COUNT(*) FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=?",[$fid])>0; }
  catch(Throwable $e){ fail('No se pudo verificar el registro VERI*FACTU de la factura: operacion bloqueada por seguridad',500); }
}
function factura_sincronizar_movimiento(array $d,int $fid,int $uid):void{
  $mov=null; if(!empty($d['economia_id'])) $mov=rec_get('economia',(int)$d['economia_id']);
  /* Conciliación R2 (2.4.5): en un par conciliado, uno de los dos
     movimientos queda neutralizado (importe 0) para no duplicar el
     ingreso. Sin este guarda, cualquier guardado posterior de la
     factura (por ejemplo, marcar la sustituta como Pagada) lo
     resucitaría con el total completo. Modo 'ajuste' (la original
     estaba Pagada): el vivo es el de la original + el ajuste, así
     que se neutraliza el de la rectificativa. Modo 'neutraliza'
     (la original no estaba Pagada): el vivo es el de la
     rectificativa, así que se neutraliza el de la original. */
  $conc=(string)($d['conciliacion_r2']??'');
  $neutralizar=false; $notaConc='';
  if($conc!==''){
    if(($d['tipo_rectificativa']??'')==='R2'&&str_contains($conc,'ajuste')){ $neutralizar=true; $notaConc='Conciliación R2: el ingreso queda en el movimiento de la original + el ajuste; este movimiento queda en 0 para no duplicarlo.'; }
    if(!empty($d['sustituida_por'])&&str_contains($conc,'neutraliza')){ $neutralizar=true; $notaConc='Conciliación R2: la sustituta es el movimiento vivo; este movimiento queda en 0 para no duplicarlo.'; }
  }
  $esRectNeg=!empty($d['tipo_rectificativa'])&&(float)($d['total']??0)<0;
  $tipo=(($d['tipo']??'')==='Emitida'&&!$esRectNeg)?'Ingreso':'Gasto'; $estado=($d['estado']??'')==='Pagada'?'Confirmado':'Previsto';
  $datos=['tipo'=>$tipo,'fecha'=>$d['fecha']??date('Y-m-d'),'concepto'=>'Factura '.($d['tipo']??'').' '.($d['serie']??'').($d['numero']??''),'importe'=>abs((float)($d['total']??0)),'cuenta_id'=>(int)($d['cuenta_id']??0),'metodo'=>'Transferencia','estado'=>$estado,'notas'=>'Factura '.($d['numero']??''),'factura_id'=>$fid,'socio_id'=>(int)($d['socio_id']??0)];
  if($neutralizar){ $datos['importe']=0; $datos['notas']=$notaConc; }
  /* 2.6.1 TES-02: parte del total ya cobrada y contabilizada via
     recibos/remesa no se vuelve a contar en el movimiento. */
  $cobroPrevio=(float)($d['cobro_previo_importe']??0);
  if($cobroPrevio>0&&!$neutralizar){ $datos['importe']=max(0,round($datos['importe']-$cobroPrevio,2)); $datos['notas']='Factura '.($d['numero']??'').'. Cobro previo en recibos: '.number_format($cobroPrevio,2,',','.').' EUR ya contabilizados, no se duplican.'; }
  if(!$mov){ $nid=insert_rec('economia',$datos,$uid); $dd=rec_get('facturas',$fid); if($dd){ $fd=$dd['data']; $fd['economia_id']=$nid; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($fd),time(),'facturas',$fid]); } return; }
  $dd=$mov['data']; $dd=array_merge($dd,$datos); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'economia',(int)$mov['id']]);
}
function factura_recalcular_valores(int $fid,float $base):void{
  $f=rec_get('facturas',$fid); if(!$f) return;
  $d=$f['data']; if(!empty($d['desglose_fiscal'])) return; /* Con desglose explícito, el desglose manda: no se recalcula con el tipo único. */ $pct=(float)($d['iva_pct']??21);
  $d['base']=round($base,2); $d['iva']=round($base*$pct/100,2); $d['total']=round($base+$d['iva'],2);
  q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'facturas',$fid]);
}

/* ===== 10. Hooks y automatizaciones ===== */

function hook(string $col,string $op,array &$d,?array $old,array $u,?int $id,array $in=[]):void{
  $today=date('Y-m-d');
  /* IBAN: al guardar en estas colecciones, cifra los IBAN en texto plano
     que queden (migración idempotente; el registro que se guarda queda
     excluido: su IBAN lo cifra el case de abajo). Va dentro de la tx() de
     rec_write(), así que si el guardado falla la migración se revierte. */
  if(in_array($col,['socios','proveedores','cuentas'],true)) iban_migrar($col,$id,$u);
  switch($col){
  case 'socios':
    foreach(rec_all('socios') as $r){ if($r['id']===$id) continue; $x=$r['data'];
      if(!empty($d['dni'])&&($x['dni']??null)===$d['dni']) fail('Ya existe un socio con ese DNI/NIE/CIF',409);
      if(!empty($d['email'])&&($x['email']??null)===$d['email']) fail('Ya existe un socio con ese email',409); }
    if(($d['estado']??'')==='Baja'){ if(empty($d['fecha_baja'])) $d['fecha_baja']=$old['fecha_baja']??$today; } else unset($d['fecha_baja']);
    /* B2B es solo para empresas: un socio Persona no puede tener mandato
       B2B. El tipo por defecto es Persona, así que un socio existente con
       B2B debe pasar a Empresa para seguir generándolo. */
    if(strtoupper((string)($d['mandato_tipo']??'CORE'))==='B2B'&&($d['tipo_deudor']??'Persona')!=='Empresa') fail('El socio tiene un mandato B2B pero está registrado como Persona: B2B es solo para empresas. Cambia el tipo de deudor a Empresa o el mandato a CORE.',422);
    if(!empty($old['anonimizado'])) $d['anonimizado']=true;
    /* Fase 1: capacidad. Al añadir un grupo al socio, el grupo debe tener plaza libre. */
    $nuevos=array_diff(array_map('intval',(array)($d['grupos']??[])),array_map('intval',(array)($old['grupos']??[])));
    foreach($nuevos as $gid){ $g=rec_get('grupos',(int)$gid); if(!$g) continue; $pl=grupo_plazas($g); if($pl>0&&grupo_ocupadas((int)$gid)>=$pl) fail('Grupo completo: «'.($g['data']['nombre']??'').'» no tiene plazas libres. La persona queda en la lista de espera.',409,['code'=>'grupo_completo','grupo_id'=>(int)$gid]); }
    if(!empty($d['consentimiento'])&&empty($d['consentimiento_fecha'])) $d['consentimiento_fecha']=$today;
    clinical_check($col,'notas',(string)($d['notas']??''),!empty($in['confirm_clinical']),$u,$id);
    /* IBAN cifrado en reposo: si el campo no viene en $d (rec_write lo
       apartó porque el guardado ya lo tiene cifrado), se restaura el
       guardado. El cliente nunca envía ENC: (recibe ••••1234): si lo
       envía, se rechaza. */
    if(!array_key_exists('iban',$d)&&$old&&array_key_exists('iban',$old)) $d['iban']=$old['iban'];
    if(array_key_exists('iban',$in)&&is_string($in['iban'])&&str_starts_with($in['iban'],'ENC:')) fail('El IBAN del socio no es válido (revisa los dígitos)',422);
    if(!empty($d['iban'])){
      if(str_starts_with((string)$d['iban'],'ENC:')){ /* ya cifrado: no tocar */ }
      elseif(iban_es_mascara($d['iban'])){ $d['iban']=$old['iban']??null; }
      else{ $d['iban']=sepa_normalizar_iban((string)$d['iban']); if(!sepa_validar_iban($d['iban'])) fail('El IBAN del socio no es válido (revisa los dígitos)',422); $d['iban']=iban_cifrar($d['iban']); }
    }
    if(!empty($d['bic'])){ $d['bic']=strtoupper((string)preg_replace('/[^A-Za-z0-9]/','',(string)$d['bic'])); if(!preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/',$d['bic'])) fail('El BIC del socio no es válido',422); }
    break;
  case 'grupos':
     /* 2.1.5: normalizar formatos antes de comparar (una hora en un campo de fecha ya no da el error confuso). */
     if(array_key_exists('hora_inicio',$d)) $d['hora_inicio']=norm_hora($d['hora_inicio'],'Hora de inicio');
     if(array_key_exists('hora_fin',$d)) $d['hora_fin']=norm_hora($d['hora_fin'],'Hora de fin');
     if(array_key_exists('fecha_inicio',$d)) $d['fecha_inicio']=norm_fecha($d['fecha_inicio'],'Fecha inicio');
     if(array_key_exists('fecha_fin',$d)) $d['fecha_fin']=norm_fecha($d['fecha_fin'],'Fecha fin');
     if(!empty($d['hora_inicio'])&&!empty($d['hora_fin'])&&$d['hora_fin']<=$d['hora_inicio']) fail('La hora de fin debe ser posterior a la de inicio',422);
     if(!empty($d['fecha_inicio'])&&!empty($d['fecha_fin'])&&$d['fecha_fin']<$d['fecha_inicio']) fail('La fecha de fin debe ser igual o posterior a la de inicio',422);
     break;
  case 'lista_espera':
    /* Posición automática: la siguiente del grupo (el campo es de solo lectura). */
    /* Sin duplicados: mismo email en Pendiente/Contactado en este grupo (antes era un segundo case inalcanzable). */
    if($op==='create'&&!empty($d['email'])){ foreach(rec_all('lista_espera') as $r){ $x=$r['data']; if((int)($x['grupo_id']??0)===(int)($d['grupo_id']??0)&&strcasecmp((string)($x['email']??''),(string)$d['email'])===0&&in_array($x['estado']??'',['Pendiente','Contactado'],true)) fail('Ya estás en la lista de espera de este grupo',409); } }
    if(empty($d['posicion'])){ $mx=0; foreach(rec_all('lista_espera') as $r) if((int)($r['data']['grupo_id']??0)===(int)($d['grupo_id']??0)) $mx=max($mx,(int)($r['data']['posicion']??0)); $d['posicion']=$mx+1; }
    break;
  case 'voluntarios':
    if(empty($d['socio_id'])&&!empty($d['email'])){ foreach(rec_all('socios') as $s){ if(strcasecmp((string)($s['data']['email']??''),(string)$d['email'])===0){ $d['socio_id']=(int)$s['id']; break; } } }
    break;
  case 'proveedores':
  case 'cuentas':
    if(!array_key_exists('iban',$d)&&$old&&array_key_exists('iban',$old)) $d['iban']=$old['iban'];
    if(array_key_exists('iban',$in)&&is_string($in['iban'])&&str_starts_with($in['iban'],'ENC:')) fail('El IBAN no es válido (revisa los dígitos)',422);
    if(!empty($d['iban'])){
      if(str_starts_with((string)$d['iban'],'ENC:')){ /* ya cifrado: no tocar */ }
      elseif(iban_es_mascara($d['iban'])){ $d['iban']=$old['iban']??null; }
      else{ $d['iban']=sepa_normalizar_iban((string)$d['iban']); if(!sepa_validar_iban($d['iban'])) fail('El IBAN no es válido (revisa los dígitos)',422); $d['iban']=iban_cifrar($d['iban']); }
    }
    break;
  case 'facturas':
     /* 2.6.1 VF-01: con registro VERI*FACTU los campos fiscales
        son inmutables sea cual sea el estado de cobro. Se pueden
        seguir tocando estado, cuenta, vencimiento, notas y
        archivo. La correccion fiscal va por rectificativa o
        subsanacion, no por edicion generica. */
     if($op==='update'&&$old&&$id&&factura_tiene_registro_fiscal((int)$id)){
       foreach(['tipo','serie','numero','fecha','socio_id','proveedor_id','cliente_nombre','cliente_dni','cliente_pais','cliente_id_otro_tipo','cliente_id_otro','concepto','base','iva_pct','iva','total','desglose_fiscal','tipo_fiscal','rectifica_id','tipo_rectificativa','clase_rectificativa','motivo_rectificativa'] as $k){
         if(array_key_exists($k,$d)&&$d[$k]!==($old[$k]??null)) fail('La factura ya tiene registro VERI*FACTU: no se puede cambiar '.$k.' ni su importe fiscal. Usa una rectificativa.',422);
       }
     }
     /* ERP Fase 1: numeración correlativa por serie y año; totales calculados. */
     if($op==='update'&&$old&&($old['estado']??'')==='Pagada'){ foreach(['tipo','serie','base','iva_pct','desglose_fiscal','cuenta_id','estado','fecha','rectifica_id','tipo_rectificativa','clase_rectificativa','motivo_rectificativa'] as $k) if(array_key_exists($k,$d)&&$d[$k]!==($old[$k]??null)&&!($k==='clase_rectificativa'&&($old[$k]??'')==='')) fail('La factura está pagada: no se puede cambiar su importe, su cuenta, su estado ni su fecha',422); }
      /* Factura sustituida por una R2: solo se puede anular (vía de
         escape). Editarla reabriría una factura que ya no existe
         fiscalmente: la sustituta la reemplazó por completo. */
      if($op==='update'&&$old&&!empty($old['sustituida_por'])&&(($d['estado']??($old['estado']??''))!=='Anulada')) fail('La factura fue sustituida por la rectificativa R2 nº '.($old['sustituida_por']??'').': solo se puede anular',422);
      /* Conciliación R2 (2.4.5): una factura conciliada no cambia de
         importes. La conciliación cuadró los movimientos con los
         totales de ese momento; cambiar la base o el IVA rompería
         el cuadre sin que nadie lo revisara. El estado sí se puede
         cambiar (por ejemplo, marcar la sustituta como Pagada: la
         guarda de factura_sincronizar_movimiento() mantiene el
         movimiento neutralizado en 0). */
      if($op==='update'&&$old&&!empty($old['conciliacion_r2'])){ foreach(['base','iva_pct','desglose_fiscal','total'] as $k) if(array_key_exists($k,$d)&&$d[$k]!==($old[$k]??null)) fail('La factura está conciliada (R2): no se puede cambiar su base, su IVA ni su total porque la conciliación cuadró los movimientos con esos importes.',422); }
     /* Auditoría 2.4.1: quitar los campos de uf no basta para Admin/Editor
        (su update usa todo el esquema menos ro). Un update genérico que
        convirtiera una factura ordinaria en rectificativa conservaría su
        número y saltaría la lógica R2 y el registro fiscal de
        rectificativa: bloqueado. La única vía es Rectificar. */
     /* Rev 6: la clase se puede fijar UNA vez en rectificativas antiguas
       sin clase (pendientes de revisión). Una vez asignada es inmutable
       como el resto de campos de rectificativa. */
     if($op==='update'&&$old) foreach(['rectifica_id','tipo_rectificativa','clase_rectificativa','motivo_rectificativa'] as $k) if(array_key_exists($k,$d)&&$d[$k]!==($old[$k]??null)&&!($k==='clase_rectificativa'&&($old[$k]??'')==='')) fail('Las rectificativas solo se crean con Rectificar: no se puede convertir una factura en rectificativa con una edición genérica',422);
     /* Auditoría 2.4.2: sustituida_por está en ro y rec_write ya no la
        toca, pero un cambio aquí sería una sustitución falsa: bloqueado
        también en el hook. */
     if($op==='update'&&$old&&array_key_exists('sustituida_por',$d)&&$d['sustituida_por']!==($old['sustituida_por']??null)) fail('La marca de sustitución (sustituida_por) solo la escribe Rectificar (R2): no se puede fijar con una edición genérica',422);
     if($op==='update'&&$old){ $d['numero']=$old['numero']??($d['numero']??null); $d['serie']=$old['serie']??($d['serie']??'A'); }
     if(empty($d['serie'])) $d['serie']='A';
     if($op==='create'&&empty($d['numero'])){
       $anio=substr((string)($d['fecha']??$today),0,4);
       $d['numero']=next_id('factura-'.$anio.'-'.$d['serie']);
     }
     if(($d['tipo']??'Emitida')==='Recibida'&&empty($d['proveedor_id'])) fail('La factura recibida necesita un proveedor',422);
     if(($d['tipo']??'Emitida')==='Emitida'&&empty($d['cliente_nombre'])&&empty($d['socio_id'])) fail('La factura emitida necesita un cliente (socio o nombre)',422);
     if($op==='update'){
       /* Si la factura ya tiene líneas, la base manda desde las líneas, no a mano. */
       $sum=0.0; $n=0; foreach(rec_all('factura_lineas') as $r){ if((int)($r['data']['factura_id']??0)===(int)$id){ $sum+=(float)($r['data']['importe']??0); $n++; } }
       if($n>0) $d['base']=round($sum,2);
     }
     $base=(float)($d['base']??0); $pct=(float)($d['iva_pct']??21);
      /* Factura rectificativa (R1-R5): exige original y motivo; una
         base negativa solo es válida como rectificativa.
         Reglas por tipo (Orden HAC/1177/2024): R2 es POR SUSTITUCIÓN
         (la rectificativa sustituye la factura original completa, así
         que solo puede existir una R2 por original); R1, R3, R4 y R5
         son POR DIFERENCIAS (la rectificativa recoge solo la diferencia
         respecto a la original, y pueden acumularse varias). */
      if(!empty($d['tipo_rectificativa'])){
        if(!in_array($d['tipo_rectificativa'],['R1','R2','R3','R4','R5'],true)) fail('Tipo de rectificativa no válido (R1-R5)',422);
        if(empty($d['rectifica_id'])) fail('La factura rectificativa necesita la factura original',422);
        if(empty(trim((string)($d['motivo_rectificativa']??'')))) fail('La factura rectificativa necesita el motivo',422);
        if($d['tipo_rectificativa']==='R2'&&$op==='create'){ foreach(rec_all('facturas') as $ex){ if((int)($ex['data']['rectifica_id']??0)===(int)($d['rectifica_id']??0)&&($ex['data']['tipo_rectificativa']??'')==='R2') fail('Ya existe una rectificativa por sustitución (R2) para esta factura',422); } }
        /* Clase S/I: independiente de R1-R5. Es obligatoria al crear
           la rectificativa (la fija Rectificar); en ediciones de
           rectificativas antiguas sin clase no se exige, y el XML usa
           la equivalencia histórica R2→S, resto→I. */
        if(!empty($d['clase_rectificativa'])&&!in_array($d['clase_rectificativa'],['S','I'],true)) fail('Clase de rectificativa no válida (S sustitutiva / I por diferencias)',422);
        if($op==='create'&&empty($d['clase_rectificativa'])) fail('La factura rectificativa necesita la clase (S sustitutiva / I por diferencias)',422);
        /* Auditoría 2.4.2: una creación genérica con campos de rectificativa
        saltaría a_factura_rectificar() (sin marcar la original, sin validar
        R2, sin auditoría de rectificativa). Solo la creación interna de
        Rectificar (flag GG_RECTIFICAR_INTERNO) puede traerlos. */
     if($op==='create'&&(!empty($d['rectifica_id'])||!empty($d['tipo_rectificativa'])||!empty($d['clase_rectificativa'])||!empty($d['motivo_rectificativa']))&&empty($GLOBALS['GG_RECTIFICAR_INTERNO'])) fail('Las rectificativas solo se crean con Rectificar: no se puede crear una rectificativa con un alta genérica',422);
     if($op==='create'&&!empty($d['rectifica_id'])){ $orig=rec_get('facturas',(int)$d['rectifica_id']); if($orig&&!empty($orig['data']['sustituida_por'])) fail('La factura original ya fue sustituida por la rectificativa R2 nº '.($orig['data']['sustituida_por']??'').': rectifica la sustituta, no la original',422); }
      }
      /* IDOtro: si se informa identificación extranjera, debe cumplir
         las reglas AEAT (CodigoPais obligatorio salvo IDType 02, etc.).
         Solo se valida cuando hay IDOtro: las facturas sin él no cambian. */
      if(!empty($d['cliente_id_otro'])){
        $errIdo=verifactu_idotro_error((string)($d['cliente_pais']??''),(string)($d['cliente_id_otro_tipo']??''),(string)$d['cliente_id_otro']);
        if($errIdo!=='') fail($errIdo,422);
      }
      if($base<0&&empty($d['tipo_rectificativa'])) fail('Una base negativa exige una factura rectificativa (R1-R5)',422);
     /* Auditoría 2.4.1: iva/total admiten negativos en el esquema porque
        build_data() revalida los campos ro con el valor guardado al
        editar. Son ro (el cliente no los envía) y el hook los recalcula
        siempre desde la base; una base negativa exige rectificativa,
        así que un iva/total negativo solo puede venir de una rectificativa. */
     if(!empty($d['desglose_fiscal'])){ $dg=verifactu_validar_desglose((string)$d['desglose_fiscal'],(float)$base); $d['desglose_fiscal']=je($dg); $d['iva']=round(array_sum(array_column($dg,'cuota')),2); $d['total']=round((float)$base+$d['iva'],2); }
     else{ $d['iva']=round($base*$pct/100,2); $d['total']=round($base+$d['iva'],2); }
      /* Auditoría SEPA: marcar Pagada NO prueba cobro SEPA (puede ser transferencia o efectivo). Solo un cobro SEPA confirmado (remesa cobrada) marca el primer cobro del mandato. */
     break;
  case 'factura_lineas':
     /* 2.6.1 VF-01: con registro VERI*FACTU el importe fiscal es
        inmutable; cambiar lineas desincronizaria factura y XML.
        Excepcion: flujo interno de recibos al crear la factura,
        donde las lineas suman el total ya registrado. */
     if(!($op==='create'&&!empty($GLOBALS['GG_RECIBOS_FACTURAR']))&&(int)($d['factura_id']??0)&&factura_tiene_registro_fiscal((int)$d['factura_id'])) fail('La factura ya tiene registro VERI*FACTU: no se pueden cambiar sus lineas ni su importe. Usa una rectificativa.',422);
     /* ERP Fase 1: importe de la línea y recálculo de la factura padre. */
     $d['importe']=round((float)($d['cantidad']??0)*(float)($d['precio']??0),2);
     $fid=(int)($d['factura_id']??0);
     if($fid){
       $sum=0.0; foreach(rec_all('factura_lineas') as $r){ $x=$r['data']; if((int)($x['factura_id']??0)!==$fid) continue; if($op==='update'&&(int)$r['id']===(int)$id) continue; $sum+=(float)($x['importe']??0); }
       factura_recalcular_valores($fid,$sum+$d['importe']);
     }
     break;
  case 'tareas':
    /* Solo el administrador asigna tareas a miembros de la Junta (a otros: asignarse
       una tarea a uno mismo siempre está permitido, y tocar otros campos de una tarea
       de la Junta sin cambiar su asignación también). */
    $asig=strtolower(trim((string)($d['asignado_email']??'')));
    $prev=strtolower(trim((string)($old['asignado_email']??'')));
    $yo=strtolower(trim((string)($u['email']??'')));
    if($asig!==''&&$asig!==$prev&&$asig!==$yo){
      $au=user_by_email($asig);
      if($au&&in_array('Junta',$au['roles']??[],true)&&!has_role($u,['Admin']))
        fail('Solo el administrador puede asignar tareas a miembros de la junta',403);
    }
    /* No-privilegiado: al cambiar la asignación, solo puede asignarse la tarea a sí mismo (antes era un segundo case inalcanzable). */
    if(!is_priv($u)&&$asig!==$prev&&$asig!==$yo) fail('Solo puedes asignarte tareas a ti mismo',403);
    foreach(['grupo_id'=>'grupos','proyecto_id'=>'proyectos','actividad_id'=>'actividades'] as $k=>$c){ if(!empty($d[$k])&&!rec_get($c,(int)$d[$k])) fail('El registro vinculado no existe',404); }
    if(!empty($d['grupo_id'])&&!empty($d['actividad_id'])){ $a=rec_get('actividades',(int)$d['actividad_id']); if($a&&!in_array((int)$d['grupo_id'],array_map('intval',(array)($a['data']['grupos']??[])),true)) fail('El grupo no pertenece a la actividad',422); }
    break;
  case 'actividades':
     /* 2.1.5: normalizar formatos antes de comparar. */
     if(array_key_exists('hora_inicio',$d)) $d['hora_inicio']=norm_hora($d['hora_inicio'],'Inicio');
     if(array_key_exists('hora_fin',$d)) $d['hora_fin']=norm_hora($d['hora_fin'],'Fin');
     if(array_key_exists('fecha',$d)) $d['fecha']=norm_fecha($d['fecha'],'Fecha inicio');
     if(array_key_exists('fecha_fin',$d)) $d['fecha_fin']=norm_fecha($d['fecha_fin'],'Fecha fin');
     if(!empty($d['hora_inicio'])&&!empty($d['hora_fin'])&&$d['hora_fin']<=$d['hora_inicio']) fail('La hora de fin debe ser posterior a la de inicio',422);
     if(!empty($d['fecha'])&&!empty($d['fecha_fin'])&&$d['fecha_fin']<$d['fecha']) fail('La fecha de fin debe ser igual o posterior a la de inicio',422);
    if(count($d['grupos']??[])>2) fail('Una actividad admite como máximo 2 grupos',422);
    if(($d['estado']??'')==='Realizada'&&trim((string)($d['resultados']??''))==='') fail('Una actividad Realizada exige resultados',422);
    if(count($d['grupos']??[])===2){ $g1=rec_get('grupos',(int)$d['grupos'][0]); $g2=rec_get('grupos',(int)$d['grupos'][1]);
      if($g1&&$g2){ $c1=strtolower(trim((string)($g1['data']['coordinador_email']??''))); $c2=strtolower(trim((string)($g2['data']['coordinador_email']??'')));
        if($c1!==''&&$c1===$c2) fail('Dos grupos en una actividad exigen coordinadores distintos',422); } }
    if(($d['estado']??'')!=='Cancelada'&&!empty($d['hora_inicio'])&&!empty($d['hora_fin'])){
      foreach(rec_all('actividades') as $r){ if($r['id']===$id) continue; $x=$r['data'];
        if(($x['estado']??'')==='Cancelada'||empty($x['hora_inicio'])||empty($x['hora_fin'])) continue;
        $fi=$d['fecha']??''; $ff=$d['fecha_fin']??$fi; $xi=$x['fecha']??''; $xf=$x['fecha_fin']??$xi;
        if($ff<$xi||$fi>$xf) continue;
        if($d['hora_fin']<=$x['hora_inicio']||$d['hora_inicio']>=$x['hora_fin']) continue;
        if(!empty($d['espacio_id'])&&($x['espacio_id']??null)===$d['espacio_id']) fail('Conflicto de espacio con «'.$x['titulo'].'»',409);
        if(array_intersect($d['grupos']??[],$x['grupos']??[])) fail('Un grupo ya tiene «'.$x['titulo'].'» a esa hora',409);
      }
    }
    break;
  case 'economia':
     /* 2.6.6 auditoría subvenciones: imputación coherente al crear y al editar. */
     $imp=(float)($d['importe_imputado']??0);
     if(($d['tipo']??'')!=='Gasto'&&($imp>0||!empty($d['subv_partida_id']))) fail('Solo un gasto puede imputarse a una subvención; un ingreso solo puede vincularse como cobro',422);
     if($imp<0) fail('El importe imputado no puede ser negativo',422);
     if($imp>0&&(empty($d['subvencion_id'])&&empty($d['subv_partida_id']))) fail('El importe imputado necesita una subvención o una partida',422);
     if($imp>(float)($d['importe']??0)+0.005) fail('El importe imputado no puede superar el importe del gasto',422);
     if(!empty($d['subv_partida_id'])){ $p=rec_get('subv_partidas',(int)$d['subv_partida_id']); if(!$p) fail('Partida de subvención no encontrada',404);
       $ps=(int)($p['data']['subvencion_id']??0);
       if(!empty($d['subvencion_id'])&&(int)$d['subvencion_id']!==$ps) fail('La partida pertenece a otra subvención',422);
       if(empty($d['subvencion_id'])) $d['subvencion_id']=$ps; }
     if(!empty($d['subvencion_id'])&&!rec_get('subvenciones',(int)$d['subvencion_id'])) fail('Subvención no encontrada',404);
     if(!empty($d['proyecto_partida_id'])){ $pp=rec_get('proyecto_partidas',(int)$d['proyecto_partida_id']); if(!$pp) fail('Partida de proyecto no encontrada',404);
       if(!empty($d['proyecto_id'])&&(int)$d['proyecto_id']!==(int)($pp['data']['proyecto_id']??0)) fail('La partida pertenece a otro proyecto',422);
       if(empty($d['proyecto_id'])) $d['proyecto_id']=(int)($pp['data']['proyecto_id']??0); }
     if($id!==null){ $sumaImp=0.0; $hayImp=false;
       foreach(rec_all('subv_imputaciones') as $x) if((int)($x['data']['gasto_id']??0)===$id){ $hayImp=true; $sumaImp+=(float)($x['data']['importe']??0); }
       if($hayImp&&($d['tipo']??'')!=='Gasto') fail('Un movimiento con imputaciones a subvenciones no puede convertirse en ingreso',422);
       if($sumaImp>(float)($d['importe']??0)+0.005) fail('La suma de imputaciones supera el importe del gasto',422); }
     if(!empty($d['voluntario_id'])&&($d['tipo']??'')!=='Gasto') fail('El voluntario solo se puede asignar a un gasto',422);
     if(!empty($d['actividad_id'])&&!rec_get('actividades',(int)$d['actividad_id'])) fail('Actividad no encontrada',404);
     if(!empty($d['socio_id'])&&!rec_get('socios',(int)$d['socio_id'])) fail('Socio no encontrado',404);
     if(!empty($d['grupo_id'])&&!rec_get('grupos',(int)$d['grupo_id'])) fail('Grupo no encontrado',404);
     if(!empty($d['grupo_id'])&&!empty($d['actividad_id'])){ $a=rec_get('actividades',(int)$d['actividad_id']); if($a&&!in_array((int)$d['grupo_id'],array_map('intval',(array)($a['data']['grupos']??[])),true)) fail('El grupo no pertenece a la actividad',422); }
     break;
   case 'subv_imputaciones':
     $g=rec_get('economia',(int)($d['gasto_id']??0)); if(!$g||($g['data']['tipo']??'')!=='Gasto') fail('La imputación necesita un gasto',422);
     if((float)($d['importe']??0)<=0) fail('El importe imputado debe ser positivo',422);
     if(!empty($d['subv_partida_id'])){ $p=rec_get('subv_partidas',(int)$d['subv_partida_id']); if(!$p) fail('Partida no encontrada',404);
       if((int)($p['data']['subvencion_id']??0)!==(int)($d['subvencion_id']??0)) fail('La partida pertenece a otra subvención',422); }
     $suma=(float)$d['importe'];
     foreach(rec_all('subv_imputaciones') as $x){ if($id!==null&&(int)$x['id']===$id) continue;
       if((int)($x['data']['gasto_id']??0)===(int)$d['gasto_id']) $suma+=(float)($x['data']['importe']??0); }
     if($suma>(float)($g['data']['importe']??0)+0.005) fail('La suma de imputaciones supera el importe del gasto',422);
     break;
   case 'proyecto_financiacion':
     if((float)($d['importe_asignado']??0)<=0) fail('El importe asignado debe ser positivo',422);
     if(($d['fuente']??'')==='Subvención'&&empty($d['subvencion_id'])) fail('Indica la subvención que financia',422);
     if(!empty($d['subvencion_id'])&&!rec_get('subvenciones',(int)$d['subvencion_id'])) fail('Subvención no encontrada',404);
     break;
   case 'proyectos':
     /* 2.1.5: mismo día de inicio y fin permitido (un proyecto de un día es válido). */
     if(array_key_exists('fecha_inicio',$d)) $d['fecha_inicio']=norm_fecha($d['fecha_inicio'],'Fecha de inicio');
     if(array_key_exists('fecha_fin',$d)) $d['fecha_fin']=norm_fecha($d['fecha_fin'],'Fecha de fin');
     if(!empty($d['fecha_inicio'])&&!empty($d['fecha_fin'])&&$d['fecha_fin']<$d['fecha_inicio']) fail('La fecha de fin debe ser igual o posterior a la de inicio',422);
     break;
   case 'fases':
     if(!empty($d['proyecto_id'])&&!rec_get('proyectos',(int)$d['proyecto_id'])) fail('Proyecto no encontrado',404);
     /* 2.1.5: mismo día de inicio y fin permitido. */
     if(array_key_exists('fecha_inicio',$d)) $d['fecha_inicio']=norm_fecha($d['fecha_inicio'],'Fecha de inicio');
     if(array_key_exists('fecha_fin',$d)) $d['fecha_fin']=norm_fecha($d['fecha_fin'],'Fecha de fin');
     if(!empty($d['fecha_inicio'])&&!empty($d['fecha_fin'])&&$d['fecha_fin']<$d['fecha_inicio']) fail('La fecha de fin debe ser igual o posterior a la de inicio',422);
     break;
   case 'presupuestos':
     if(!empty($d['proyecto_id'])&&!rec_get('proyectos',(int)$d['proyecto_id'])) fail('Proyecto no encontrado',404);
     if(!empty($d['grupo_id'])&&!rec_get('grupos',(int)$d['grupo_id'])) fail('Grupo no encontrado',404);
     break;
  case 'horas':
    if(!is_priv($u)){
      if($d['fecha']>$today) fail('No se pueden registrar horas futuras',422);
      if($old&&($old['estado']??'')!=='Pendiente') fail('Solo puedes modificar horas pendientes',403);
    }
    $max=(float)setting('max_horas_dia','12'); $sum=(float)$d['horas'];
    foreach(rec_all('horas') as $r){ if($r['id']===$id) continue; $x=$r['data'];
      if(($x['persona_email']??'')!==$d['persona_email']||($x['fecha']??'')!==$d['fecha']||($x['estado']??'')==='Rechazada') continue;
      $sum+=(float)$x['horas'];
      if(($x['tipo']??'')===$d['tipo']&&($x['actividad_id']??null)===($d['actividad_id']??null)&&($x['acompanamiento_id']??null)===($d['acompanamiento_id']??null)&&(float)$x['horas']===(float)$d['horas']) fail('Ya existe un registro idéntico',409);
    }
    if(!empty($d['acompanamiento_id'])){ $ac=rec_get('acompanamientos',(int)$d['acompanamiento_id']); if(!$ac) fail('Acompañamiento no encontrado',404); if(strcasecmp((string)($ac['data']['voluntario_email']??''),(string)$d['persona_email'])!==0) fail('El acompañamiento no es de este voluntario/a',422); }
    if($sum>$max) fail("Superas el máximo de $max h por día",422);
    break;
  case 'acompanamientos':
    $v=user_by_email($d['voluntario_email']);
    if(!$v||$v['estado']!=='Activo'||!in_array('Voluntario',$v['roles'],true)) fail('El voluntario/a debe ser un usuario activo con rol Voluntario',422);
    clinical_check($col,'objetivo',(string)($d['objetivo']??''),!empty($in['confirm_clinical']),$u,$id);
    break;
  case 'acompanamiento_sesiones':
    $a=rec_get('acompanamientos',(int)$d['acompanamiento_id']); if(!$a) fail('Acompañamiento no encontrado',404);
    if(!is_priv($u)&&(strcasecmp((string)($a['data']['voluntario_email']??''),$u['email'])!==0||($a['data']['estado']??'')!=='Activo')) fail('Este acompañamiento no es tuyo o no está activo',403);
    if($d['fecha']>$today) fail('No se pueden registrar sesiones futuras',422);
    clinical_check($col,'resumen',(string)($d['resumen']??''),!empty($in['confirm_clinical']),$u,$id);
    break;
    case 'mensajes':
    if($op==='create'){
      $t=user_by_email($d['para_email']); if(!$t||$t['estado']!=='Activo') fail('El destinatario no existe o no está activo',422);
      $c=(int)qv('SELECT COUNT(*) FROM records WHERE col=? AND owner_id=? AND created_at>?',['mensajes',$u['id'],time()-3600]);
      if($c>=20) fail('Has alcanzado el límite de mensajes por hora',429);
    } else {
      if(strcasecmp((string)($old['para_email']??''),$u['email'])!==0) fail('Solo el destinatario puede marcar como leído',403);
      $k=$old; $k['leido']=!empty($d['leido']); $d=$k;
    }
    break;
  case 'reservas':
    if($op==='create'){
      $a=rec_get('actividades',(int)$d['actividad_id']); if(!$a) fail('Actividad no encontrada',404); $ad=$a['data'];
      if(($ad['estado']??'')!=='Planificada') fail('La actividad no admite reservas',422);
      $n=0; foreach(rec_all('reservas') as $r){ $x=$r['data']; if((int)($x['actividad_id']??0)!==(int)$d['actividad_id']||($x['estado']??'')==='Cancelada') continue; $n++;
        if(strcasecmp((string)($x['email']??''),$d['email'])===0) fail('Ya existe una reserva con ese email para esta actividad',409); }
      if(!empty($ad['aforo'])&&$n>=(int)$ad['aforo']) fail('Aforo completo',409);
    } elseif(!is_priv($u)&&($d['estado']??'')!=='Cancelada') fail('Solo puedes cancelar tu reserva',403);
    break;
    case 'donativos':
    if(($d['estado']??'')==='Recibido'&&empty($d['num_certificado'])){ $y=substr($d['fecha'],0,4); $d['num_certificado']=$y.'-'.str_pad((string)next_id('cert'.$y),4,'0',STR_PAD_LEFT); }
    if(($d['estado']??'')!=='Recibido'){ $d['num_certificado']=$old['num_certificado']??null; $d['certificado']=false; unset($d['certificado_fecha']); /* El número queda reservado; el certificado se emite de nuevo al volver a Recibido. */ }
    if(array_key_exists('num_certificado',$d)&&$d['num_certificado']===null) unset($d['num_certificado']);
    if(!empty($d['proyecto_id'])&&!rec_get('proyectos',(int)$d['proyecto_id'])) fail('Proyecto no encontrado',404);
    if(!empty($d['campana_id'])&&!rec_get('campanas',(int)$d['campana_id'])) fail('Campaña no encontrada',404);
    break;
  case 'comentarios':
    $t=rec_get('tareas',(int)$d['tarea_id']); if(!$t||!can_see('tareas',$t,$u,read_scope('tareas',$u))) fail('Tarea no encontrada',404);
    break;
  case 'pagos':
    if(($d['estado']??'')==='Pagado'&&empty($d['fecha_pago'])) $d['fecha_pago']=$today;
    break;
  case 'entidades':
    if(!empty($d['web'])&&!preg_match('#^https?://[^\s]+$#i',$d['web'])) fail('La web debe empezar por http:// o https://',422);
    break;
  case 'asistencias':
    if(empty($d['socio_id'])&&empty($d['voluntario_id'])) fail('La asistencia debe indicar un socio o un voluntario',422);
    if(!empty($d['socio_id'])&&!rec_get('socios',(int)$d['socio_id'])) fail('Socio no encontrado',404);
    if(!empty($d['voluntario_id'])&&!rec_get('voluntarios',(int)$d['voluntario_id'])) fail('Voluntario/a no encontrado',404);
    break;
  case 'documentos':
    $mapD=['Grupo'=>'grupos','Proyecto'=>'proyectos','Subvención'=>'subvenciones','Actividad'=>'actividades','Socio'=>'socios','Voluntario'=>'voluntarios'];
    $ent=(string)($d['entidad']??'General');
    if($ent==='General'){ unset($d['entidad_id']); }
    elseif($ent==='Usuario'){ if(empty($d['entidad_id'])||!q1('SELECT id FROM users WHERE id=?',[(int)$d['entidad_id']])) fail('El usuario vinculado no existe',404); }
    elseif(!isset($mapD[$ent])||empty($d['entidad_id'])||!rec_get($mapD[$ent],(int)$d['entidad_id'])) fail('El registro vinculado no existe',404);
    break;
  case 'eventos':
    break;
  }
}

/* Sesión -> horas: si la sesión lleva horas, mantiene un registro de horas vinculado
   (sesion_id). Al poner las horas a 0 lo borra; al borrar la sesión, rec_delete borra sus horas. */
function sync_sesion_horas(int $sesion_id,array $d,array $u):void{
  $horas=(float)($d['horas']??0);
  $ex=null; foreach(rec_all('horas') as $r){ if((int)($r['data']['sesion_id']??0)===$sesion_id){ $ex=$r; break; } }
  if($horas<=0){ if($ex) q('UPDATE records SET deleted_at=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[time(),time(),'horas',(int)$ex['id']]); return; }
  $ac=rec_get('acompanamientos',(int)($d['acompanamiento_id']??0)); if(!$ac) return;
  $nd=['persona_email'=>(string)($ac['data']['voluntario_email']??''),'fecha'=>(string)($d['fecha']??date('Y-m-d')),'horas'=>$horas,'tipo'=>'Acompañamiento','acompanamiento_id'=>(int)$d['acompanamiento_id'],'sesion_id'=>$sesion_id,'descripcion'=>'Sesión de acompañamiento','estado'=>'Pendiente'];
  $max=(float)setting('max_horas_dia','12'); $sum=$horas;
  foreach(rec_all('horas') as $r){ if($ex&&(int)$r['id']===(int)$ex['id']) continue; $x=$r['data']; if(($x['persona_email']??'')!==$nd['persona_email']||($x['fecha']??'')!==$nd['fecha']||($x['estado']??'')==='Rechazada') continue; $sum+=(float)$x['horas']; }
  if($sum>$max) fail('Superas el máximo de '.$max.' h por día',422);
  if($ex){
    $old=$ex['data'];
    if((float)($old['horas']??0)===$horas&&(string)($old['fecha']??'')===$nd['fecha']&&strcasecmp((string)($old['persona_email']??''),$nd['persona_email'])===0&&(int)($old['acompanamiento_id']??0)===(int)($d['acompanamiento_id']??0)) return;
    $nd['estado']='Pendiente'; $nd['validada_por']=null; $nd['validada_el']=null; $nd['motivo']=null;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[je($nd),time(),'horas',(int)$ex['id']]);
    return;
  }
  insert_rec('horas',$nd,(int)$u['id']);
}

/* ---------- Motor genérico de escritura ---------- */
/* Un coordinador (Voluntario) puede crear documentos y movimientos SOLO
   vinculados a sus grupos o a actividades de sus grupos. Cualquier otro
   destino se rechaza; el resto de campos quedan fuera de 'cf' y se ignoran. */
/* Puerta única de permisos: una sola función para las acciones que
   mezclaban RBAC, proyección y lógica de coordinador. Devuelve
   true/false; quien llama elige el mensaje de error. Acciones:
   - 'upload': Admin/Editor, o coordinador con destino válido.
   - 'ver_documento': Admin/Editor, quien lo subió, o algún registro
     visible que lo referencia (primero la colección de la subida).
   - 'pasar_asistencia': delega en regla_pasar_asistencia(). No pasa por
     el filtro Voluntario: un responsable (Junta) puede pasar lista de
     su actividad. ctx: 'actividad' (registro) o 'actividad_id',
     'grupo' (registro) o 'grupo_id', 'conGrupo'.
   - 'ver_economia': coordinador del grupo del movimiento o de la
     actividad relacionada. ctx: 'data' (datos del registro) o
     'grupo_id'/'actividad_id' directos.
   El resto de permisos (lectura de colecciones, crear, editar, borrar)
   siguen en read_scope()/can_see(). */
function can(array $u,string $accion,?string $col=null,array $ctx=[]):bool{
  if(is_priv($u)) return true;
  if($accion==='pasar_asistencia'){
    $a=$ctx['actividad']??null;
    if(!is_array($a)){ $aid=(int)($ctx['actividad_id']??0); $a=$aid>0?rec_get('actividades',$aid):null; }
    if(!is_array($a)) return false;
    $g=$ctx['grupo']??null;
    if(!is_array($g)&&!empty($ctx['grupo_id'])) $g=rec_get('grupos',(int)$ctx['grupo_id']);
    $conGrupo=!empty($ctx['conGrupo'])||!empty($ctx['grupo_id'])||$g!==null;
    return regla_pasar_asistencia($a,$g,$u,$conGrupo)===null;
  }
  if(!has_role($u,['Voluntario'])) return false;
  if($accion==='upload'){
    if($col==='documentos') return coord_can_add('documentos',['entidad'=>(string)($ctx['entidad']??''),'entidad_id'=>(int)($ctx['entidad_id']??0)],$u);
    if($col==='economia') return coord_can_add('economia',['grupo_id'=>(int)($ctx['grupo_id']??0),'actividad_id'=>(int)($ctx['actividad_id']??0)],$u);
    return false;
  }
  if($accion==='ver_documento'){
    $fid=(int)($ctx['file_id']??0); if($fid<=0) return false;
    /* La fila de files ya la trae a_file(); si no, se consulta. */
    $f=$ctx['file']??null; if(!is_array($f)||(int)($f['id']??0)!==$fid) $f=q1('SELECT * FROM files WHERE id=?',[$fid]);
    if(!$f) return false;
    /* Quien lo subió puede descargarlo aunque aún no esté vinculado a un registro. */
    if((int)($f['owner_id']??0)===(int)$u['id']) return true;
    /* Primero la colección de la subida (el caso normal); después el
       resto, por si el archivo se reutilizó en otra colección. */
    $sch=schema(); $cols=array_keys($sch);
    $orden=array_values(array_unique(array_merge([(string)($f['col']??'')],$cols)));
    foreach($orden as $cc){ if(!isset($sch[$cc])) continue; foreach($sch[$cc]['f']??[] as $k=>$sp) if(($sp['t']??'')==='f') foreach(rec_all($cc) as $r) if((int)($r['data'][$k]??0)===$fid&&can_see($cc,$r,$u,read_scope($cc,$u))) return true; }
    return false;
  }
  if($accion==='ver_economia'){
    $d=(array)($ctx['data']??$ctx);
    return econ_link_ok((int)($d['grupo_id']??0),(int)($d['actividad_id']??0),$u);
  }
  return false;
}

/* Regla de asistencia (sugerencia 1): quién puede pasar lista de una
   actividad. Devuelve null si puede, o ['msg'=>...,'code'=>...].
   No comprueba que el grupo exista ni que pertenezca a la actividad:
   eso lo hace a_asistencia_save() con sus propios mensajes.
   $conGrupo=true cuando la petición trae grupo_id (aunque el grupo aún
   no se haya cargado). */
function regla_pasar_asistencia(array $a,?array $g,array $u,bool $conGrupo):?array{
  if(!act_for($a,$u)) return ['msg'=>'No puedes gestionar la asistencia de esta actividad','code'=>403];
  if($conGrupo&&$g!==null&&!is_priv($u)&&strcasecmp((string)($a['data']['responsable_email']??''),$u['email'])!==0&&!in_array((int)$g['id'],array_map('intval',(array)my_groups($u)),true)) return ['msg'=>'Solo puedes gestionar la asistencia de los grupos que coordinas','code'=>403];
  if(!$conGrupo&&!empty($a['data']['grupos'])&&!is_priv($u)&&strcasecmp((string)($a['data']['responsable_email']??''),$u['email'])!==0) return ['msg'=>'Indica el grupo: esta actividad tiene grupos y solo puedes pasar lista de los que coordinas','code'=>422];
  return null;
}

/* ===== 11. Escritura ===== */

/* Coherencia grupo↔actividad en movimientos económicos (coordinador).
   Si se informan los dos campos, el grupo debe pertenecer a la actividad
   Y estar coordinado por el usuario: si no, un coordinador del grupo A
   podría crear/ver un movimiento etiquetado como del grupo A pero ligado
   a una actividad del grupo B (o viceversa). */
function econ_link_ok(int $gid,int $aid,array $u):bool{
  $mg=my_groups($u);
  if($gid>0&&$aid>0){
    $a=rec_get('actividades',$aid); if(!$a) return false;
    $ag=array_map('intval',(array)($a['data']['grupos']??[]));
    return in_array($gid,$ag,true)&&in_array($gid,$mg,true);
  }
  if($gid>0) return in_array($gid,$mg,true);
  if($aid>0){
    $a=rec_get('actividades',$aid); if(!$a) return false;
    return !!array_intersect(array_map('intval',(array)($a['data']['grupos']??[])),$mg);
  }
  return false;
}
function coord_can_add(string $col,array $in,array $u):bool{
  if(!has_role($u,['Voluntario'])) return false;
  if($col==='documentos'){
    $ent=(string)($in['entidad']??''); $eid=(int)($in['entidad_id']??0); if($eid<=0) return false;
    if($ent==='Grupo') return in_array($eid,my_groups($u),true);
    if($ent==='Actividad'){ $a=rec_get('actividades',$eid); return !!$a&&!!array_intersect(array_map('intval',(array)($a['data']['grupos']??[])),my_groups($u)); }
    return false;
  }
  if($col==='economia'){
    return econ_link_ok((int)($in['grupo_id']??0),(int)($in['actividad_id']??0),$u);
  }
  return false;
}
function rec_write(string $col,string $op,?int $id,array $in,array $u):array{
  $S=schema()[$col]??fail('Colección desconocida',404); $priv=is_priv($u); $ro=$S['ro']??[];
  return tx(function() use($col,$op,$id,$in,$u,$S,$priv,$ro){
    $old=null; $row=null; $keepRefs=[];
    if($op==='update'){
      $row=rec_get($col,(int)$id); if(!$row||!can_see($col,$row,$u,read_scope($col,$u))) fail('Registro no encontrado',404);
      $old=$row['data'];
      if(!role_in($u,$S['u']??[])||(!$priv&&!is_own($col,$row,$u))) fail('No puedes modificar este registro',403);
      if(isset($in['version'])&&(int)$in['version']!==$row['version']) fail('Otra persona modificó este registro. Recarga y vuelve a intentarlo.',409,['code'=>'conflict']);
      $fields=$priv?array_diff(array_keys($S['f']),$ro):array_diff($S['uf']??[],$ro);
      $raw=$old; foreach($fields as $k) if(array_key_exists($k,$in)) $raw[$k]=$in[$k];
      /* IBAN cifrado (ENC:…, más de 34 caracteres): si el cliente no envía
         un valor nuevo, el guardado no debe pasar por la validación de
         longitud de vfield; hook() restaura el guardado. */
      if(is_string($raw['iban']??null)&&str_starts_with($raw['iban'],'ENC:')&&(!in_array('iban',$fields,true)||!array_key_exists('iban',$in))) $raw['iban']=null;
      /* Refs históricos: si el cliente no cambia un ref/refs cuyo destino está en papelera, vfield lo rechazaría (rec_get excluye papelera). Se marca para que build_data acepte el valor guardado; solo lo que el cliente cambia se valida de forma estricta. */
      foreach($S['f'] as $k=>$sp) if(in_array($sp['t']??'', ['ref','refs'], true)&&(!array_key_exists($k,$in)||($in[$k]??null)==($old[$k]??null))) $keepRefs[]=$k;
      /* P1 (auditoría 67309ac, máquina de estados SEPA): el
         estado de una remesa solo cambia con las acciones
         dedicadas (generar, marcar como enviada, cobrar,
         devolver, anular). Un cambio directo saltaría el
         historial SEPA. */
      if($col==='remesas'&&array_key_exists('estado',$in)&&($in['estado']??null)!==($old['estado']??null)) fail('El estado de la remesa solo cambia con las acciones SEPA (generar, marcar como enviada, cobrar, devolver, anular)',422);
    } else {
      if(!role_in($u,$S['c']??[])&&!coord_can_add($col,$in,$u)) fail('No puedes crear registros aquí',403);
      $fields=$priv?array_diff(array_keys($S['f']),$ro):array_diff($S['cf']??[],$ro);
      $raw=[]; foreach($S['f'] as $k=>$sp) if(isset($sp['def'])&&in_array($k,$fields,true)) $raw[$k]=$sp['def'];
      foreach($fields as $k) if(array_key_exists($k,$in)) $raw[$k]=$in[$k];
      if(!$priv) foreach($S['force']??[] as $k=>$v) $raw[$k]=force_val($v,$u);
      /* sys: valores del sistema en la creación. Se aplican siempre (también a
         privados) y después de los campos, así que un valor enviado por el
         cliente nunca puede sobrescribirlos. */
      foreach($S['sys']??[] as $k=>$v) $raw[$k]=force_val($v,$u);
    }
    $d=build_data($S,$raw,$keepRefs,$u);
    /* Campos internos que no están en schema() pero viven en data (los escribe el código, no el cliente): build_data() los omitiría y un update genérico los borraría. Se restauran desde $old. */
    if($op==='update'){ foreach(['socios'=>['sepa_primer_cobro'],'remesas'=>['economia_id','fecha_cobro']] as $c=>$campos) if($col===$c) foreach($campos as $k) if(array_key_exists($k,$old)) $d[$k]=$old[$k]; }
    hook($col,$op,$d,$old,$u,$id,$in);
    $now=time();
    if($op==='update'){
      $ch=[]; foreach(array_unique(array_merge(array_keys($d),array_keys($old))) as $k) if(($d[$k]??null)!==($old[$k]??null)) $ch[]=$k;
      if(!$ch) return out_rec($row,project($col,$row,$u));
      $st=q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=? AND version=? AND deleted_at IS NULL',[je($d),$now,$col,$id,$row['version']]);
      if($st->rowCount()!==1) fail('Conflicto de edición. Recarga el registro.',409,['code'=>'conflict']);
      audit('update',$col,$id,['campos'=>$ch],$u); $rid=$id;
    } else {
      $rid=next_id($col);
      q('INSERT INTO records(col,id,data,owner_id,version,created_at,updated_at) VALUES(?,?,?,?,1,?,?)',[$col,$rid,je($d),(int)$u['id'],$now,$now]);
      audit('create',$col,$rid,null,$u);
    }
    $new=rec_get($col,$rid); if($col==='acompanamiento_sesiones') sync_sesion_horas($rid,$d,$u); if($col==='socios') sync_pertenencias($rid,(array)($d['grupos']??[]),$u); if($col==='socios'&&in_array('Voluntario',(array)($d['roles']??[]),true)) heal_voluntarios($u); if($col==='facturas') factura_sincronizar_movimiento($d,$rid,(int)$u['id']);
      /* VERI*FACTU (P0 auditoría): la emisión y el registro fiscal son UNA sola transacción. rec_write ya corre dentro de tx() y verifactu_crear_registro_alta() usa el mismo tx() reentrante, así que si la generación fiscal falla la excepción sube, el tx exterior hace ROLLBACK y la factura NO queda guardada. No hay try/catch aquí a propósito: tragar el error dejaría una factura emitida sin registro fiscal. */
      if($col==='facturas'&&($d['tipo']??'')==='Emitida'&&verifactu_activo()){ verifactu_crear_registro_alta($rid,$u); } return out_rec($new,project($col,$new,$u));
  });
}
function insert_rec(string $col,array $d,?int $owner=null):int{
  $rid=next_id($col); $now=time();
  q('INSERT INTO records(col,id,data,owner_id,version,created_at,updated_at) VALUES(?,?,?,?,1,?,?)',[$col,$rid,je($d),$owner,$now,$now]);
  return $rid;
}
/* ---------- Integridad referencial al borrar: sin vínculos huérfanos ----------
   Al mandar un registro a la papelera: 1) se quita su id de todos los campos refs
   (listas de pertenencia: socios.grupos, actividades.grupos/voluntarios…),
   2) los campos ref que apuntan a él se ponen a null, salvo en colecciones de
   histórico (asistencias, pagos, horas, economía, subvenciones, donativos)
   donde el vínculo ES el registro, 3) los hijos sin sentido sin su padre se
   borran en cascada (sesión→horas, acompañamiento→sesiones, tarea→comentarios,
   actividad→reservas, grupo→lista de espera, evento→entradas), 4) los documentos
   vinculados a él pasan a General, 5) los usuarios pierden su socio_id si era ese. */
/* Política de referencias históricas: colecciones cuya referencia a un
   registro borrado se conserva a propósito (historia contable/asociativa).
   La usa refs_scrub() al borrar. Es un concepto distinto de la detección
   de huérfanos, que revisa TODAS las referencias vivas a socios como
   control de integridad, también las que no deberían sobrevivir. Ojo: horas, subvenciones y
   donativos hoy no guardan socio_id, así que no pueden señalar a un socio;
   quedan en la lista por si algún día lo guardan. */
function refs_historicas():array{
  return ['asistencias','pagos','horas','economia','subvenciones','donativos'];
}
function refs_scrub(string $col,int $id,array &$seen=[],?array &$changes=null):void{
  $key=$col.':'.$id; if(isset($seen[$key])) return; $seen[$key]=1;
  $S=schema();
  $keep=refs_historicas();
  $cascade=[
    'acompanamiento_sesiones'=>[['horas','sesion_id']],
    'acompanamientos'=>[['acompanamiento_sesiones','acompanamiento_id']],
    'tareas'=>[['comentarios','tarea_id']],
    'actividades'=>[['reservas','actividad_id']],
    'grupos'=>[['lista_espera','grupo_id']],
    'eventos'=>[['entradas','evento_id']],
    'facturas'=>[['factura_lineas','factura_id']],
    'proyectos'=>[['fases','proyecto_id']],
    'subvenciones'=>[['subv_partidas','subvencion_id']],
  ];
  foreach($cascade[$col]??[] as [$tcol,$field]){
    foreach(rec_all($tcol) as $r){
      if((int)($r['data'][$field]??0)===$id){
        if($changes!==null) $changes[]=['t'=>'cascade_trash','col'=>$tcol,'id'=>(int)$r['id']];
        q('UPDATE records SET deleted_at=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[time(),time(),$tcol,(int)$r['id']]);
        refs_scrub($tcol,(int)$r['id'],$seen,$changes);
      }
    }
  }
  foreach($S as $tcol=>$def){
    if($tcol===$col) continue;
    foreach($def['f'] as $field=>$sp){
      if(($sp['t']??'')==='refs'&&($sp['c']??'')===$col){
        foreach(rec_all($tcol) as $r){
          $v=(array)($r['data'][$field]??[]); if(!in_array($id,$v,true)) continue;
          $d=$r['data']; $d[$field]=array_values(array_filter($v,fn($x)=>(int)$x!==$id));
          if($changes!==null) $changes[]=['t'=>'refs_remove','col'=>$tcol,'id'=>(int)$r['id'],'field'=>$field,'value'=>$id];
          q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[je($d),time(),$tcol,(int)$r['id']]);
        }
      } elseif(($sp['t']??'')==='ref'&&($sp['c']??'')===$col&&!in_array($tcol,$keep,true)){
        foreach(rec_all($tcol) as $r){
          if((int)($r['data'][$field]??0)!==$id) continue;
          $d=$r['data']; $d[$field]=null;
          if($changes!==null) $changes[]=['t'=>'ref_clear','col'=>$tcol,'id'=>(int)$r['id'],'field'=>$field,'value'=>$id];
          q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[je($d),time(),$tcol,(int)$r['id']]);
        }
      }
    }
  }
  $ent=['grupos'=>'Grupo','proyectos'=>'Proyecto','subvenciones'=>'Subvención','actividades'=>'Actividad','socios'=>'Socio','voluntarios'=>'Voluntario'][$col]??null;
  if($ent!==null){
    foreach(rec_all('documentos') as $r){
      if(($r['data']['entidad']??'')!==$ent||(int)($r['data']['entidad_id']??0)!==$id) continue;
      $d=$r['data']; $d['entidad']='General'; $d['entidad_id']=null;
      if($changes!==null) $changes[]=['t'=>'doc_unlink','col'=>'documentos','id'=>(int)$r['id'],'entidad'=>$ent,'entidad_id'=>$id];
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[je($d),time(),'documentos',(int)$r['id']]);
    }
  }
  if($col==='socios'){ if($changes!==null) foreach(qa('SELECT id FROM users WHERE socio_id=?',[$id]) as $u2) $changes[]=['t'=>'user_socio_clear','col'=>'users','id'=>(int)$u2['id'],'value'=>$id]; q('UPDATE users SET socio_id=NULL WHERE socio_id=?',[$id]); }
}

function rec_delete(string $col,int $id,array $u):void{
  $S=schema()[$col]??fail('Colección desconocida',404);
  tx(function() use($col,$id,$u,$S){
    $row=rec_get($col,$id); if(!$row||!can_see($col,$row,$u,read_scope($col,$u))) fail('Registro no encontrado',404);
    if(!role_in($u,$S['d']??[])||(!is_priv($u)&&!is_own($col,$row,$u))) fail('No puedes eliminar este registro',403);
    if($col==='horas'&&!is_priv($u)&&($row['data']['estado']??'')!=='Pendiente') fail('Solo puedes eliminar horas pendientes',403);
    if($col==='factura_lineas'&&(int)($row['data']['factura_id']??0)&&factura_tiene_registro_fiscal((int)$row['data']['factura_id'])) fail('La factura ya tiene registro VERI*FACTU: no se pueden eliminar sus lineas.',422);
    if($col==='facturas'&&(int)qv("SELECT COUNT(*) FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=?",[$id])>0) fail('La factura tiene registros fiscales VERI*FACTU y no se puede eliminar. Anúlala con el procedimiento fiscal.',422);
      /* Auditoría 2.4.2: sin VERI*FACTU, el borrado podía dejar
         referencias colgando. Una factura sustituida con R2 activa no
         se elimina (la R2 seguiría apuntando a un registro en papelera),
         y una R2 que sustituye a otra tampoco (la original quedaría
         bloqueada para siempre por un sustituida_por huérfano). */
      /* Auditoría 2.4.3 (P1): ninguna factura con relación de
         rectificación se elimina, aunque la R2 esté anulada. La
         anulación fiscal no borra la trazabilidad documental:
         si se eliminara la original con la R2 anulada, la R2
         quedaría huérfana (rectifica_id sin destino); si se
         eliminara la R2, la original quedaría bloqueada por un
         sustituida_por huérfano. Por eso el bloqueo ya no mira
         el estado de la R2 (2.4.2 permitía borrar la original
         si la R2 estaba Anulada). */
      if($col==='facturas'&&!empty($row['data']['sustituida_por'])) fail('La factura fue sustituida por la rectificativa R2 nº '.($row['data']['sustituida_por']??'').' y no se puede eliminar, aunque la R2 esté anulada: la relación de sustitución se conserva para siempre.',422);
      if($col==='facturas'&&(!empty($row['data']['tipo_rectificativa'])||!empty($row['data']['rectifica_id']))) fail('La factura es una rectificativa y no se puede eliminar, aunque esté anulada: la trazabilidad fiscal se conserva para siempre.',422);
      if($col==='facturas'){ foreach(rec_all('facturas') as $r){ if((int)($r['data']['sustituida_por']??0)===$id) fail('Esta rectificativa R2 sustituye a la factura '.($r['data']['serie']??'').'/'.($r['data']['numero']??'').' y no se puede eliminar: anúlala con el procedimiento fiscal.',422);
        /* Auditoría 2.4.4 (P1): la comprobación inversa solo miraba
           sustituida_por, que solo se establece para R2. Las
           rectificativas R1/R3/R4/R5 tienen rectifica_id pero no
           sustituida_por: sin esta comprobación, en modo
           no_verifactu (sin registros fiscales que bloqueen el
           borrado) la original podía acabar en papelera y la
           rectificativa quedaba huérfana. */
        if((int)($r['data']['rectifica_id']??0)===$id) fail('La factura está rectificada por la rectificativa '.($r['data']['tipo_rectificativa']??'').' nº '.($r['data']['numero']??'').' y no se puede eliminar: la trazabilidad fiscal se conserva para siempre.',422); } }
    /* FINAL5: una actividad vinculada a grupos no se elimina: se da de
       baja (Cancelada) para no perder vinculaciones. El borrado actual
       hacía cascada a reservas y refs_scrub limpiaba los enlaces:
       grupos, asistencias, reservas, horas, tareas, economía y
       documentos quedarían huérfanos o vacíos. Lo mismo para un grupo
       con actividades, usuarios, pertenencias, lista de espera,
       asistencias, reservas en sus actividades, tareas, economía,
       subvenciones, proyectos o documentos. */
    if($col==='actividades'){
      $d=$row['data']; $parts=[];
      $nG=count(array_filter(array_map('intval',(array)($d['grupos']??[])))); if($nG) $parts[]=$nG.' grupo(s)';
      $nV=count(array_filter(array_map('intval',(array)($d['voluntarios']??[])))); if($nV) $parts[]=$nV.' voluntario(s)';
      /* FINAL6: «ha tenido» cuenta también la papelera: una reserva o
         asistencia borrada sigue siendo historia de la actividad y no
         debe permitir que se elimine. rec_all($c,true) devuelve solo
         los registros en papelera. */
      $cntA=function(string $c,string $f) use($id){ $n=0; foreach(rec_all($c) as $r) if((int)($r['data'][$f]??0)===$id) $n++; if(in_array($c,['asistencias','reservas'],true)) foreach(rec_all($c,true) as $r) if((int)($r['data'][$f]??0)===$id) $n++; return $n; };
      foreach([['asistencias','actividad_id','asistencia(s)'],['reservas','actividad_id','reserva(s)'],['horas','actividad_id','hora(s)'],['tareas','actividad_id','tarea(s)'],['economia','actividad_id','movimiento(s) de economía']] as $ck){ $n=$cntA($ck[0],$ck[1]); if($n) $parts[]=$n.' '.$ck[2]; }
      $nDoc=0; foreach(rec_all('documentos') as $r) if(($r['data']['entidad']??'')==='Actividad'&&(int)($r['data']['entidad_id']??0)===$id) $nDoc++; if($nDoc) $parts[]=$nDoc.' documento(s)';
      if($parts) fail('No se puede eliminar esta actividad: está vinculada a '.implode(', ',$parts).'. Para conservar las vinculaciones, dale de baja (estado Cancelada) en lugar de eliminarla.',422);
    }
    if($col==='grupos'){
      $parts=[]; $inIds=function(array $arr,int $id){ return in_array($id,array_map('intval',$arr),true); };
      $nAct=0; foreach(rec_all('actividades') as $r) if($inIds((array)($r['data']['grupos']??[]),$id)) $nAct++; if($nAct) $parts[]=$nAct.' actividad(es)';
      $nSoc=0; foreach(rec_all('socios') as $r) if($inIds((array)($r['data']['grupos']??[]),$id)) $nSoc++; if($nSoc) $parts[]=$nSoc.' socio(s)';
      $nVol=0; foreach(rec_all('voluntarios') as $r) if($inIds((array)($r['data']['grupos']??[]),$id)) $nVol++; if($nVol) $parts[]=$nVol.' voluntario(s)';
      $cntG=function(string $c,string $f) use($id){ $n=0; foreach(rec_all($c) as $r) if((int)($r['data'][$f]??0)===$id) $n++; if($c==='asistencias') foreach(rec_all($c,true) as $r) if((int)($r['data'][$f]??0)===$id) $n++; return $n; };
      foreach([['pertenencias','grupo_id','pertenencia(s)'],['lista_espera','grupo_id','persona(s) en lista de espera'],['asistencias','grupo_id','asistencia(s)'],['tareas','grupo_id','tarea(s)'],['economia','grupo_id','movimiento(s) de economía'],['subvenciones','grupo_id','subvención(es)'],['proyectos','grupo_id','proyecto(s)']] as $ck){ $n=$cntG($ck[0],$ck[1]); if($n) $parts[]=$n.' '.$ck[2]; }
      $nRes=0; $actIds=[]; foreach(array_merge(rec_all('actividades'),rec_all('actividades',true)) as $ar) if($inIds((array)($ar['data']['grupos']??[]),$id)) $actIds[]=(int)$ar['id']; foreach(array_merge(rec_all('reservas'),rec_all('reservas',true)) as $r) if(in_array((int)($r['data']['actividad_id']??0),$actIds,true)) $nRes++; if($nRes) $parts[]=$nRes.' reserva(s) en sus actividades';
      $nDoc=0; foreach(rec_all('documentos') as $r) if(($r['data']['entidad']??'')==='Grupo'&&(int)($r['data']['entidad_id']??0)===$id) $nDoc++; if($nDoc) $parts[]=$nDoc.' documento(s)';
      /* FINAL7 (revisión commit 1edf94e): $actIds ya incluye las actividades
         del grupo en papelera, pero solo se revisaban sus reservas. Una
         actividad eliminada conserva historia: horas, tareas, movimientos,
         documentos y asistencias que no apuntan ya al grupo. Se cuentan
         activas y en papelera. Una actividad eliminada SIN ninguna
         dependencia no bloquea: no hay trazabilidad que perder. */
      foreach([['horas','actividad_id','hora(s)'],['tareas','actividad_id','tarea(s)'],['economia','actividad_id','movimiento(s) de economía']] as $ck){ $nH=0; foreach(array_merge(rec_all($ck[0]),rec_all($ck[0],true)) as $r) if(in_array((int)($r['data'][$ck[1]]??0),$actIds,true)) $nH++; if($nH) $parts[]=$nH.' '.$ck[2].' en sus actividades (incluidas las eliminadas)'; }
      $nAsH=0; foreach(array_merge(rec_all('asistencias'),rec_all('asistencias',true)) as $r) if(in_array((int)($r['data']['actividad_id']??0),$actIds,true)&&(int)($r['data']['grupo_id']??0)!==$id) $nAsH++; if($nAsH) $parts[]=$nAsH.' asistencia(s) en sus actividades (incluidas las eliminadas)';
      $nDocH=0; foreach(array_merge(rec_all('documentos'),rec_all('documentos',true)) as $r) if(($r['data']['entidad']??'')==='Actividad'&&in_array((int)($r['data']['entidad_id']??0),$actIds,true)) $nDocH++; if($nDocH) $parts[]=$nDocH.' documento(s) en sus actividades (incluidas las eliminadas)';
      if($parts) fail('No se puede eliminar este grupo: tiene '.implode(', ',$parts).'. Para conservar las vinculaciones, dale de baja (estado Inactivo) en lugar de eliminarlo.',422);
    }
    $changes=[]; $seen=[];
    q('UPDATE records SET deleted_at=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[time(),time(),$col,$id]);
    /* Pertenencias ANTES de refs_scrub: refs_scrub anula socio_id/grupo_id y pertenencias_finalizar ya no encontraría las Activas. */
    if($col==='socios') pertenencias_finalizar($id,null,$u);
    if($col==='grupos') pertenencias_finalizar(null,$id,$u);
    refs_scrub($col,$id,$seen,$changes);
    if($col==='facturas'&&!empty($row['data']['economia_id'])){ $mid=(int)$row['data']['economia_id']; $mv=rec_get('economia',$mid); if($mv){ q('UPDATE records SET deleted_at=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[time(),time(),'economia',$mid]); if($changes!==null) $changes[]=['t'=>'economia_trash','col'=>'economia','id'=>$mid,'factura_id'=>$id]; } }
    /* Borrar una remesa libera sus pagos: si no, quedan Pendiente con remesa_id a una remesa en papelera, sin poder re-remesarse ni editarse. Se registra como ref_clear para que a_restore() lo revierta. */
    if($col==='remesas'){ foreach(rec_all('pagos') as $pr){ if((int)($pr['data']['remesa_id']??0)===$id){ $pd=$pr['data']; $pd['remesa_id']=null; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[je($pd),time(),'pagos',(int)$pr['id']]); if($changes!==null) $changes[]=['t'=>'ref_clear','col'=>'pagos','id'=>(int)$pr['id'],'field'=>'remesa_id','value'=>$id]; } } }
    if($col==='economia'&&!empty($row['data']['factura_id'])){ $f=rec_get('facturas',(int)$row['data']['factura_id']); if($f&&!empty($f['data']['economia_id'])){ $fd=$f['data']; $fd['economia_id']=null; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($fd),time(),'facturas',(int)$f['id']]); if($changes!==null) $changes[]=['t'=>'factura_unlink_economia','col'=>'facturas','id'=>(int)$f['id']]; } }
    audit('delete',$col,$id,['rel_snapshot'=>$changes],$u);
  });
}

/* ---------- Acciones: sesión y cuenta ---------- */
/* ===== 12. Acciones de cuenta ===== */

function login_fail(string $email):void{ $ip=client_ip(); rl_add('login','ip:'.$ip); rl_add('login','em:'.$email); rl_add('login','pr:'.$ip.'|'.$email); }
function a_login(array $in,$u0){
  $email=strtolower(trim((string)($in['email']??''))); $pass=(string)($in['password']??''); $ip=client_ip();
  if($email===''||$pass===''||strlen($email)>160) fail('Introduce tu email y tu contraseña',422);
  if(rl_hits('login','ip:'.$ip,900)>=30||rl_hits('login','pr:'.$ip.'|'.$email,900)>=5||rl_hits('login','em:'.$email,900)>=30) fail('Demasiados intentos. Espera 15 minutos.',429);
  if(random_int(1,50)===1) q('DELETE FROM attempts WHERE ts<?',[time()-86400]);
  $u=q1('SELECT * FROM users WHERE email=?',[$email]);
  $ok=pw_ok($pass,($u&&$u['pass_hash'])?$u['pass_hash']:dummy_hash());
  if(!$u||!$u['pass_hash']||!$ok){ login_fail($email); audit('login_fail',null,null,['email'=>substr($email,0,80)]); fail('Email o contraseña incorrectos',401); }
  if($u['estado']!=='Activo') fail('Tu cuenta no está activa. Contacta con la administración.',403);
  $u['roles']=jd($u['roles'])?:['Lector'];
  if(!empty($u['totp_secret'])){
    $code=preg_replace('/\D/','',(string)($in['code']??'')); $rec=strtolower(trim((string)($in['recovery']??'')));
    if($code===''&&$rec==='') fail('Introduce el código de tu app de autenticación',401,['code'=>'2fa_required']);
    $good=false;
    if($code!=='') $good=totp_check($u,$code);
    elseif($rec!==''){ $h=hash_hmac('sha256',$rec,app_key('rec'));
      $used=tx(function() use($u,$h){ $row=q1('SELECT recovery FROM users WHERE id=?',[$u['id']]); $list=jd($row['recovery']??null)?:[]; $k=array_search($h,$list,true); if($k===false) return false; unset($list[$k]); q('UPDATE users SET recovery=? WHERE id=?',[je(array_values($list)),$u['id']]); return true; });
      if($used){ $good=true; audit('recovery_used',null,null,null,$u); } }
    if(!$good){ login_fail($email); audit('login_fail_2fa',null,null,null,$u); fail('Código incorrecto',401,['code'=>'2fa_bad']); }
  }
  tx(function() use($u,$pass){
    q('UPDATE users SET last_login=? WHERE id=?',[time(),$u['id']]);
    $row=q1('SELECT pass_hash FROM users WHERE id=?',[$u['id']]);
    if($row&&password_needs_rehash($row['pass_hash'],defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_BCRYPT)) q('UPDATE users SET pass_hash=? WHERE id=?',[pw_hash($pass),$u['id']]);
  });
  q('DELETE FROM attempts WHERE kind=? AND k=?',['login','pr:'.$ip.'|'.$email]);
  $u['csrf']=session_new($u); audit('login',null,null,null,$u);
  return ['user'=>me_payload($u)];
}
function a_logout(array $in,$u){
  $tok=$_COOKIE['gg_sid']??''; if(is_string($tok)&&preg_match('/^[a-f0-9]{64}$/',$tok)) q('DELETE FROM sessions WHERE token_hash=?',[hash('sha256',$tok)]);
  setcookie('gg_sid','',['expires'=>1,'path'=>app_path(),'secure'=>is_https(),'httponly'=>true,'samesite'=>'Strict']);
  if($u) audit('logout',null,null,null,$u);
  return [];
}
function a_me(array $in,array $u){ return ['user'=>me_payload($u)]; }
function a_set_password(array $in,$u0){
  $ip=client_ip(); if(rl_hits('tok','ip:'.$ip,900)>=10) fail('Demasiados intentos. Espera 15 minutos.',429);
  $tok=(string)($in['token']??''); $pw=(string)($in['password']??'');
  $u=preg_match('/^[a-f0-9]{64}$/',$tok)?q1('SELECT * FROM users WHERE token_hash=? AND token_exp>?',[hash('sha256',$tok),time()]):null;
  if(!$u){ rl_add('tok','ip:'.$ip); fail('El enlace no es válido o ha caducado. Pide uno nuevo a la administración.',400); }
  pw_check($pw,$u['email']);
  $tokH=hash('sha256',$tok);
  tx(function() use($u,$pw,$tokH){
    $n=q("UPDATE users SET pass_hash=?,token_hash=NULL,token_exp=NULL,estado=CASE WHEN estado='Pendiente' THEN 'Activo' ELSE estado END,pw_changed_at=? WHERE id=? AND token_hash=? AND token_exp>?",[pw_hash($pw),time(),$u['id'],$tokH,time()]);
    if($n->rowCount()!==1) fail('El enlace ya se utilizó o ha caducado. Pide uno nuevo a la administración.',400);
    q('DELETE FROM sessions WHERE user_id=?',[$u['id']]); audit('password_set',null,null,null,$u);
  });
  return [];
}
/* Recuperación de contraseña (pública, sin sesión): no revela si el email
   existe. Si el usuario existe y está activo, genera un token (72 h, igual
   que la invitación) y envía el enlace por correo. El enlace abre la misma
   pantalla de crear contraseña que la invitación. Límite: 5 peticiones/IP/hora.
   El correo sale en el idioma de la aplicación. */
function a_request_password_reset(array $in,$u0){
  $t0=microtime(true);
  $ip=client_ip(); if(rl_hits('pwdreset','ip:'.$ip,3600)>=5) fail('Demasiados intentos. Espera una hora.',429);
  $email=strtolower(trim((string)($in['email']??'')));
  if(filter_var($email,FILTER_VALIDATE_EMAIL)){
    $u=q1('SELECT * FROM users WHERE LOWER(email)=? AND estado=?',[$email,'Activo']);
    if($u){
      $from=(string)setting('mail_from',''); $app=(string)setting('app_url','');
      if(!filter_var($from,FILTER_VALIDATE_EMAIL)||!str_starts_with($app,'https://')){
        /* Sin remitente o sin URL pública no se puede enviar: se registra
           el motivo (reset_no_enviado) y la respuesta al usuario no cambia. */
        $motivos=[];
        if(!filter_var($from,FILTER_VALIDATE_EMAIL)) $motivos[]='falta mail_from válido';
        if(!str_starts_with($app,'https://')) $motivos[]='falta app_url https';
        audit('reset_no_enviado','users',(int)$u['id'],['motivo'=>implode('; ',$motivos)],['id'=>(int)$u['id']]);
      }elseif(rl_hits('pwdreset','em:'.$email,3600)>=3){
        /* Límite por email: máx. 3 solicitudes por hora. No se emite
           token ni se envía email; la respuesta pública no cambia. */
        audit('password_reset_request','users',(int)$u['id'],['limitado'=>true],['id'=>(int)$u['id']]);
      }else{
        $exp=(int)($u['token_exp']??0);
        /* Token de restablecimiento emitido hace menos de 15 min (caduca
           en 1 h: le quedan más de 45 min): no se emite otro ni se reenvía. */
        $reciente=$exp>time()+45*60&&$exp<=time()+3600;
        if($reciente){
          audit('password_reset_request','users',(int)$u['id'],['reutilizado'=>true],['id'=>(int)$u['id']]);
        }else{
          $t=new_token((int)$u['id'],1);
          $link=rtrim($app,'/').'/#set='.$t; $ca=setting('idioma','es')==='ca';
          if($ca){ $asunto='Restablir la teva contrasenya de GestGam'; $cuerpo="Hola,\n\nHas demanat restablir la teva contrasenya de GestGam.\n\nEntra en aquest enllaç (caduca en 1 hora):\n$link\n\nSi no l’has demanat tu, ignora aquest missatge.\n"; }
          else{ $asunto='Restablecer tu contraseña de GestGam'; $cuerpo="Hola,\n\nHas pedido restablecer tu contraseña de GestGam.\n\nEntra en este enlace (caduca en 1 hora):\n$link\n\nSi no lo has pedido tú, ignora este mensaje.\n"; }
          $h="From: $from\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nX-Mailer: GestGam";
          @mail($email,'=?UTF-8?B?'.base64_encode($asunto).'?=',$cuerpo,$h);
          audit('password_reset_request','users',(int)$u['id'],null,['id'=>(int)$u['id']]);
        }
      }
      rl_add('pwdreset','em:'.$email);
    }
  }
  rl_add('pwdreset','ip:'.$ip);
  /* Retardo mínimo constante: la respuesta tarda al menos 600 ms exista o
     no la cuenta, se emita token o no, para no filtrar por tiempos. */
  $el=(microtime(true)-$t0)*1000; if($el<600) usleep((int)((600-$el)*1000));
  return ['sent'=>true];
}
function a_change_password(array $in,array $u){
  $row=q1('SELECT pass_hash FROM users WHERE id=?',[$u['id']]);
  $k='cp:'.$u['id']; if(rl_hits('reauth',$k,900)>=5) fail('Demasiados intentos. Espera 15 minutos.',429);
  if(!pw_ok((string)($in['current']??''),$row['pass_hash']??null)){ rl_add('reauth',$k); fail('La contraseña actual no es correcta.',403,['code'=>'reauth']); }
  $new=(string)($in['password']??''); pw_check($new,$u['email']);
  tx(function() use($u,$new){
    q('UPDATE users SET pass_hash=?,pw_changed_at=? WHERE id=?',[pw_hash($new),time(),$u['id']]);
    q('DELETE FROM sessions WHERE user_id=? AND id<>?',[$u['id'],$u['sid']]); audit('password_change',null,null,null,$u);
  });
  return [];
}
function a_2fa_setup(array $in,array $u){
  reauth($u,$in); if(!empty($u['totp_secret'])) fail('El 2FA ya está activo',409);
  return tx(function() use($u){
    $raw=random_bytes(20); q('UPDATE users SET totp_pending=? WHERE id=?',[enc($raw),$u['id']]);
    audit('2fa_setup_iniciado',null,null,null,$u);
    $sec=b32e($raw); $iss=rawurlencode(setting('org_nombre','GestGam'));
    return ['secret'=>$sec,'uri'=>'otpauth://totp/'.$iss.':'.rawurlencode($u['email']).'?secret='.$sec.'&issuer='.$iss.'&digits=6&period=30'];
  });
}
function a_2fa_verify(array $in,array $u){
  $p=q1('SELECT totp_pending FROM users WHERE id=?',[$u['id']]); if(!$p||!$p['totp_pending']) fail('Inicia primero la activación del 2FA',409);
  $k='2fa:'.$u['id']; if(rl_hits('reauth',$k,900)>=8) fail('Demasiados intentos. Espera 15 minutos.',429);
  $sec=dec($p['totp_pending']); $code=preg_replace('/\D/','',(string)($in['code']??'')); $now=intdiv(time(),30); $okk=false;
  if($sec!==null&&strlen($code)===6) for($i=-1;$i<=1;$i++) if(hash_equals(totp_at($sec,$now+$i),$code)){ $okk=true; $step=$now+$i; }
  if(!$okk){ rl_add('reauth',$k); fail('Código incorrecto. Comprueba la hora de tu móvil.',422); }
  [$codes,$hashes]=recovery_new();
  tx(function() use($u,$p,$hashes,$step){
    q('UPDATE users SET totp_secret=?,totp_pending=NULL,totp_last_step=?,recovery=? WHERE id=?',[$p['totp_pending'],$step,je($hashes),$u['id']]);
    q('DELETE FROM sessions WHERE user_id=? AND id<>?',[$u['id'],$u['sid']]); audit('2fa_enable',null,null,null,$u);
  });
  return ['recovery'=>$codes];
}
function a_2fa_disable(array $in,array $u){
  reauth($u,$in); if(is_priv($u)&&setting('require_2fa_privileged','1')==='1') fail('La política exige 2FA para tu rol.',403);
  $row=q1('SELECT * FROM users WHERE id=?',[$u['id']]);
  if(!totp_check($row,preg_replace('/\D/','',(string)($in['code']??'')))) fail('Código incorrecto',422);
  q('UPDATE users SET totp_secret=NULL,totp_pending=NULL,recovery=NULL WHERE id=?',[$u['id']]); audit('2fa_disable',null,null,null,$u); return [];
}
function a_sessions(array $in,array $u){
  $o=[]; foreach(qa('SELECT id,created,last_seen,ip,ua FROM sessions WHERE user_id=? ORDER BY last_seen DESC',[$u['id']]) as $s) $o[]=['id'=>(int)$s['id'],'created'=>(int)$s['created'],'last_seen'=>(int)$s['last_seen'],'ip'=>$s['ip'],'ua'=>$s['ua'],'current'=>(int)$s['id']===(int)$u['sid']];
  return ['sessions'=>$o];
}
function a_session_revoke(array $in,array $u){ q('DELETE FROM sessions WHERE id=? AND user_id=? AND id<>?',[(int)($in['id']??0),$u['id'],$u['sid']]); audit('session_revoke','sessions',(int)($in['id']??0),null,$u); return []; }

/* ---------- Acciones: CRUD genérico ---------- */
function a_schema(array $in,array $u){
  $o=[]; $priv=is_priv($u);
  foreach(schema() as $col=>$S){
    $sc=read_scope($col,$u); $ro=$S['ro']??[];
    $fe=$priv?array_values(array_diff(array_keys($S['f']),$ro)):array_values(array_diff($S['cf']??[],$ro));
    $fu=$priv?$fe:array_values(array_diff($S['uf']??[],$ro));
    $canC=role_in($u,$S['c']??[])&&count($fe)>0; if($sc===''&&!$canC) continue;
    $o[$col]=['l'=>$S['l'],'f'=>$S['f'],'title'=>$S['title']??[],'sens'=>!empty($S['sens']),'read'=>$sc!=='','scope'=>$sc,'c'=>$canC,'u'=>role_in($u,$S['u']??[])&&count($fu)>0,'d'=>role_in($u,$S['d']??[]),'fe'=>$fe,'fu'=>$fu,'ro'=>$ro];
  }
  return ['schema'=>$o];
}
/* FIX 2.2: autocuración de Voluntarios (Belén). Un usuario con rol Voluntario debe
   aparecer en Voluntarios aunque su ficha no se creara al guardar el usuario.
   Cubre los casos que la v2.1 se saltaba: usuario en estado Pendiente (nunca
   activó la invitación), email de la ficha de socio distinto del de usuario,
   y ficha en la papelera (se restaura, no se duplica). Si aun así no hay ficha,
   el listado añade una fila virtual que se materializa al abrirla. */
/* Datos de la ficha de voluntario: manda la ficha de socio si tiene datos, pero si su
   email o nombre están VACÍOS se usa el del usuario. ?? solo cubre null, no ''.
   Sin este fallback, una persona con socio sin email nunca aparecía en Voluntarios. */
/* ===== 13. Voluntarios ===== */

function vol_datos(array $u, ?array $srec):array{
  $semail=trim((string)($srec['data']['email']??''));
  $vemail=strtolower($semail!==''?$semail:trim((string)($u['email']??'')));
  $snombre=trim(trim((string)($srec['data']['nombre']??'')).' '.trim((string)($srec['data']['apellidos']??'')));
  $vnombre=($srec&&$snombre!=='')?$snombre:trim((string)($u['nombre']??''));
  return [$vnombre,$vemail];
}
/* Encuentra la ficha de socio de un usuario: la enlazada, o la que tiene su mismo
   email, o la que tiene su mismo nombre exacto (única). Cubre el caso «se creó
   desde la ficha de socios»: el usuario existe con rol Voluntario pero sin vínculo. */
function vol_socio_para(array $u):array{
  $sid=$u['socio_id']?(int)$u['socio_id']:null;
  if($sid){ $s=rec_get('socios',$sid); if($s) return [$sid,$s,'enlazado']; }
  $em=strtolower(trim((string)($u['email']??'')));
  if($em!==''){ $c=[];
    foreach(rec_all('socios') as $s){ if(strtolower(trim((string)($s['data']['email']??'')))===$em) $c[]=$s; }
    if(count($c)===1) return [(int)$c[0]['id'],$c[0],'email'];
  }
  return [null,null,null];
}
/* Autocuración de fichas de voluntario. Solo se ejecuta en puntos explícitos
   (guardar usuario, reparar voluntarios, cron); nunca en lecturas. Cada ficha
   autocreada o restaurada deja una entrada de auditoría. */
function heal_voluntarios(?array $actor=null):array{
  return tx(function() use($actor){
  $creadas=0; $restauradas=0;
  foreach(rec_all('voluntarios') as $vr){
    $sid=(int)($vr['data']['socio_id']??0); if(!$sid) continue;
    $srec=rec_get('socios',$sid); if(!$srec) continue;
    [$vn,$ve]=vol_datos(['nombre'=>'','email'=>''],$srec);
    $nd=$vr['data']; $ch=false;
    foreach(['nombre'=>$vn,'email'=>$ve] as $k=>$v){ if($v!==''&&($nd[$k]??null)!==$v){ $nd[$k]=$v; $ch=true; } }
    foreach(['telefono','dni','direccion','fecha_nacimiento'] as $k){ if(isset($srec['data'][$k])&&($nd[$k]??null)!==$srec['data'][$k]){ $nd[$k]=$srec['data'][$k]; $ch=true; } }
    $sr=$srec['data']['roles']??[];
    if(is_array($sr)&&!in_array('Voluntario',$sr,true)&&($nd['estado']??'')==='Activo'){
      $uvol=false; foreach(qa('SELECT roles FROM users WHERE socio_id=? AND estado<>?',[$sid,'Bloqueado']) as $uu){ if(in_array('Voluntario',jd($uu['roles'])?:[],true)) $uvol=true; }
      if(!$uvol){ $nd['estado']='Pausa'; $ch=true; }
    }
    if($ch){ q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($nd),time(),'voluntarios',(int)$vr['id']]); audit('voluntario_sincronizado','voluntarios',(int)$vr['id'],['socio_id'=>$sid],$actor); }
  }
  foreach(qa('SELECT * FROM users WHERE estado<>?',['Bloqueado']) as $u){
    $roles=jd($u['roles'])?:[];
    if(!in_array('Voluntario',$roles,true)) continue;
    [$socio,$srec,$modo]=vol_socio_para($u);
    [$vnombre,$vemail]=vol_datos($u,$srec);
    if($vnombre===''||$vemail==='') continue;
    if($modo==='email') q('UPDATE users SET socio_id=? WHERE id=?',[$socio,(int)$u['id']]);
    $existe=false; $borrada=null;
    foreach([rec_all('voluntarios'),rec_all('voluntarios',true)] as $lista){
      foreach($lista as $vr){
        $d=$vr['data']; $match=false;
        if($socio&&(int)($d['socio_id']??0)===$socio) $match=true;
        if(!$match&&empty($d['socio_id'])&&empty($d['usuario_id'])&&$vemail!==''&&strtolower((string)($d['email']??''))===$vemail) $match=true;
        if(!$match) continue;
        if(empty($vr['deleted_at'])){ $existe=true; break 2; }
        if(!$borrada) $borrada=$vr;
      }
    }
    if($existe) continue;
    if($borrada){ q('UPDATE records SET deleted_at=NULL,version=version+1,updated_at=? WHERE col=? AND id=?',[time(),'voluntarios',(int)$borrada['id']]); $restauradas++; audit('voluntario_autocreado','voluntarios',(int)$borrada['id'],['usuario_id'=>(int)$u['id'],'modo'=>'restaurada'],$actor); continue; }
    $rid=insert_rec('voluntarios',['socio_id'=>$socio,'nombre'=>$vnombre,'email'=>$vemail,'estado'=>'Activo','fecha_alta'=>date('Y-m-d')],(int)$u['id']); $creadas++; audit('voluntario_autocreado','voluntarios',$rid,['usuario_id'=>(int)$u['id'],'modo'=>'creada'],$actor);
  }
  /* 2.6.2: el rol marcado en la ficha de socio (socios.roles) también cuenta:
     crea/restaura su ficha en Voluntarios enlazada por socio_id. No concede
     rol de cuenta: eso sigue siendo solo de Admin en Usuarios. */
  foreach(rec_all('socios') as $srec){
    $sroles=$srec['data']['roles']??[];
    if(!is_array($sroles)||!in_array('Voluntario',$sroles,true)) continue;
    $socio=(int)$srec['id'];
    [$vnombre,$vemail]=vol_datos(['nombre'=>'','email'=>''],$srec);
    if($vnombre==='') continue;
    $existe=false; $borrada=null;
    foreach([rec_all('voluntarios'),rec_all('voluntarios',true)] as $lista){
      foreach($lista as $vr){ $d=$vr['data']; $match=false;
        if((int)($d['socio_id']??0)===$socio) $match=true;
        if(!$match&&empty($d['socio_id'])&&empty($d['usuario_id'])&&$vemail!==''&&strtolower((string)($d['email']??''))===$vemail) $match=true;
        if(!$match) continue;
        if(empty($vr['deleted_at'])){ $existe=true; break 2; }
        if(!$borrada) $borrada=$vr;
      }
    }
    if($existe) continue;
    if($borrada){ q('UPDATE records SET deleted_at=NULL,version=version+1,updated_at=? WHERE col=? AND id=?',[time(),'voluntarios',(int)$borrada['id']]); $restauradas++; audit('voluntario_autocreado','voluntarios',(int)$borrada['id'],['socio_id'=>$socio,'modo'=>'restaurada_desde_socio'],$actor); continue; }
    $rid=insert_rec('voluntarios',['socio_id'=>$socio,'nombre'=>$vnombre,'email'=>$vemail,'estado'=>'Activo','fecha_alta'=>date('Y-m-d')],null); $creadas++; audit('voluntario_autocreado','voluntarios',$rid,['socio_id'=>$socio,'modo'=>'creada_desde_socio'],$actor);
  }
  return ['creadas'=>$creadas,'restauradas'=>$restauradas];
  });
}
/* Reparar voluntarios: ejecuta la autocuración y devuelve un informe por usuario
   con rol Voluntario, para ver dentro de la app por qué alguien no aparece. */
function a_voluntarios_reparar(array $in,array $u){
  need($u,['Admin']); $rep=['creadas'=>0,'restauradas'=>0];
  try{ $rep=heal_voluntarios($u); }catch(Throwable $e){}
  $fichas=rec_all('voluntarios'); $informe=[];
  foreach(qa('SELECT * FROM users WHERE estado<>?',['Bloqueado']) as $usr){
    $roles=jd($usr['roles'])?:[];
    if(!in_array('Voluntario',$roles,true)) continue;
    [$socio,$srec,$modo]=vol_socio_para($usr);
    [$vnombre,$vemail]=vol_datos($usr,$srec);
    $socio_txt=$modo==='enlazado'?'Socio enlazado':($modo==='email'?'Socio encontrado por email (se enlazó)':'Sin socio: ningún socio con ese email');
    $tiene=false;
    foreach($fichas as $vr){ $d=$vr['data'];
      if($socio&&(int)($d['socio_id']??0)===$socio){ $tiene=true; break; }
      if($vemail!==''&&strtolower((string)($d['email']??''))===$vemail){ $tiene=true; break; }
    }
    if($vnombre===''||$vemail==='') $sit='NO SE PUDO CREAR: falta el nombre o el email. Revisa su usuario y su ficha de socio.';
    elseif($tiene) $sit='Ficha existente: aparece en Voluntarios.';
    else $sit='Sin ficha después de reparar: avisa con este informe.';
    $informe[]=['nombre'=>$usr['nombre'],'email'=>$usr['email'],'estado'=>$usr['estado'],'situacion'=>$socio_txt.' — '.$sit];
  }
  foreach(rec_all('socios') as $srec){ $sr=$srec['data']['roles']??[]; if(!is_array($sr)||!in_array('Voluntario',$sr,true)) continue;
    $tiene=false; foreach($fichas as $vr){ if((int)($vr['data']['socio_id']??0)===(int)$srec['id']){$tiene=true;break;} }
    $informe[]=['nombre'=>trim(($srec['data']['nombre']??'').' '.($srec['data']['apellidos']??'')),'email'=>(string)($srec['data']['email']??''),'estado'=>'Socio','situacion'=>'Rol Voluntario marcado en la ficha de socio — '.($tiene?'Ficha existente: aparece en Voluntarios.':'Sin ficha después de reparar: avisa con este informe.')];
  }
  $fichas=rec_all('voluntarios');
  return ['informe'=>$informe,'total_usuarios'=>count($informe),'total_fichas'=>count($fichas),'creadas'=>(int)$rep['creadas'],'restauradas'=>(int)$rep['restauradas']];
}
/* Materializa la fila virtual de un usuario con rol Voluntario sin ficha. */
function a_voluntario_materializar(array $in,array $u){
  $uid=(int)($in['user_id']??0); $usr=q1('SELECT * FROM users WHERE id=?',[$uid]); if(!$usr) fail('Usuario no encontrado',404);
  $roles=jd($usr['roles'])?:[];
  if(!in_array('Voluntario',$roles,true)) fail('Ese usuario no tiene rol Voluntario',422);
  if(!is_priv($u)&&strcasecmp((string)$u['email'],(string)$usr['email'])!==0) fail('No tienes acceso',403);
  $socio=$usr['socio_id']?(int)$usr['socio_id']:null;
  foreach(rec_all('voluntarios') as $vr){
    $d=$vr['data'];
    if($socio&&(int)($d['socio_id']??0)===$socio) return ['rec'=>out_rec($vr,project('voluntarios',$vr,$u))];
    if(strtolower((string)($d['email']??''))===strtolower((string)$usr['email'])) return ['rec'=>out_rec($vr,project('voluntarios',$vr,$u))];
  }
  $srec=$socio?rec_get('socios',$socio):null;
  [$vnombre,$vemail]=vol_datos($usr,$srec);
  if($vnombre===''||$vemail==='') fail('No se pudo crear la ficha: falta nombre o email',422);
  $rid=tx(function() use($socio,$vnombre,$vemail,$uid,$u){
    $rid=insert_rec('voluntarios',['socio_id'=>$socio,'nombre'=>$vnombre,'email'=>$vemail,'estado'=>'Activo','fecha_alta'=>date('Y-m-d')],$uid);
    audit('voluntario_autocreado','voluntarios',$rid,['usuario_id'=>$uid,'modo'=>'creada'],$u);
    return $rid;
  });
  $vr=rec_get('voluntarios',$rid); return ['rec'=>out_rec($vr,project('voluntarios',$vr,$u))];
}
/* ===== 14. CRUD genérico ===== */

function a_list(array $in,array $u){
  $col=(string)($in['col']??''); $S=schema()[$col]??fail('Colección desconocida',404);
  $scope=read_scope($col,$u); if($scope==='') fail('No tienes acceso a esta sección',403);
  $del=!empty($in['deleted']); if($del&&!has_role($u,['Admin'])) fail('Solo el administrador puede ver la papelera',403);
  $qs=mb_strtolower(trim((string)($in['q']??''))); $lim=min(500,max(1,(int)($in['limit']??200))); $off=max(0,(int)($in['offset']??0));
  $rows=[]; foreach(rec_all($col,$del) as $r){
    if(!$del&&!can_see($col,$r,$u,$scope)) continue;
    $d=project($col,$r,$u); if($qs!==''&&strpos(mb_strtolower(je($d)),$qs)===false) continue; $rows[]=out_rec($r,$d);
  }
  if($col==='remesas'&&!$del) foreach($rows as &$rr){ $rr['d']['estado']=sepa_remesa_estado($rr['d']); } unset($rr);
  if($col==='pagos'&&!$del){ $fe=[]; foreach(rec_all('facturas') as $fr) $fe[(int)$fr['id']]=(string)($fr['data']['estado']??'');
    foreach($rows as &$rr){ $fidL=(int)($rr['d']['factura_id']??0); if($fidL) $rr['d']['factura_estado']=$fe[$fidL]??'Anulada'; } unset($rr); }
  if($col==='voluntarios'&&!$del){
    // Fila virtual para usuarios con rol Voluntario sin ficha (Belén): aparece en el
    // listado y en el selector de actividades (que guarda el email). Se materializa
    // al abrirla. Respeta el ámbito: con 'own' solo la propia.
    $vistos=[];
    foreach($rows as $r){ $d=$r['d']; if(!empty($d['email'])) $vistos[strtolower((string)$d['email'])]=true; if(!empty($d['socio_id'])) $vistos['s'.(int)$d['socio_id']]=true; }
    foreach(qa('SELECT * FROM users WHERE estado<>?',['Bloqueado']) as $u2){
      $roles2=jd($u2['roles'])?:[];
      if(!in_array('Voluntario',$roles2,true)) continue;
      if($scope!=='all'&&strcasecmp((string)$u2['email'],(string)$u['email'])!==0) continue;
      [$socio2,$srec2,$modo2]=vol_socio_para($u2);
      [$vnombre2,$vemail2]=vol_datos($u2,$srec2);
      if($vnombre2===''||$vemail2==='') continue;
      if(!empty($vistos[strtolower($vemail2)])) continue;
      if($socio2&&!empty($vistos['s'.$socio2])) continue;
      $rows[]=['id'=>'u'.(int)$u2['id'],'version'=>0,'created_at'=>0,'updated_at'=>0,'owner_id'=>(int)$u2['id'],'deleted'=>false,
        'd'=>['socio_id'=>$socio2,'nombre'=>$vnombre2,'email'=>$vemail2,'estado'=>'Activo','fecha_alta'=>date('Y-m-d')],'_virtual'=>true];
      $vistos[strtolower($vemail2)]=true;
    }
    if($qs!==''){ $rows=array_values(array_filter($rows,function($r) use($qs){ return strpos(mb_strtolower(je($r['d'])),$qs)!==false; })); }
  }
  $total=count($rows); $rows=array_slice($rows,$off,$lim);
  if(!empty($S['sens'])) audit('list',$col,null,['n'=>count($rows)],$u);
  return ['rows'=>$rows,'total'=>$total];
}
function a_get(array $in,array $u){
  $col=(string)($in['col']??''); $S=schema()[$col]??fail('Colección desconocida',404); $r=rec_get($col,(int)($in['id']??0));
  if(!$r||!can_see($col,$r,$u,read_scope($col,$u))) fail('Registro no encontrado',404);
  if(!empty($S['sens'])) audit('read',$col,$r['id'],null,$u);
  $d=project($col,$r,$u);
  if($col==='pagos'&&!empty($d['factura_id'])){ $fr=rec_get('facturas',(int)$d['factura_id']); $d['factura_estado']=$fr?(string)($fr['data']['estado']??''):'Anulada'; }
  return ['rec'=>out_rec($r,$d)];
}
function a_create(array $in,array $u){ return ['rec'=>rec_write((string)($in['col']??''),'create',null,(array)($in['d']??[]),$u)]; }
function a_update(array $in,array $u){ return ['rec'=>rec_write((string)($in['col']??''),'update',(int)($in['id']??0),array_merge((array)($in['d']??[]),['version'=>$in['version']??null]),$u)]; }
function a_delete(array $in,array $u){ rec_delete((string)($in['col']??''),(int)($in['id']??0),$u); return []; }
/* Núcleo de restauración desde la papelera, compartido por a_restore() y
   por la recuperación de socios huérfanos: restaura la ficha y replaya el
   rel_snapshot del borrado (usuarios, voluntarios, documentos, refs...),
   sin pisar relaciones que se hayan modificado después. Debe llamarse
   dentro de tx(). */
function restore_record(string $col,int $id,array $u):array{
    $row=q1('SELECT * FROM records WHERE col=? AND id=? AND deleted_at IS NOT NULL',[$col,$id]);
    if(!$row) fail('Registro no encontrado en la papelera',404);
    q('UPDATE records SET deleted_at=NULL,version=version+1,updated_at=? WHERE col=? AND id=?',[time(),$col,$id]);
    $rest=0; $noRest=0;
    $snapRow=q1("SELECT detail FROM audit WHERE action='delete' AND col=? AND rid=? ORDER BY id DESC LIMIT 1",[$col,$id]);
    $snap=$snapRow?jd($snapRow['detail']??''):null;
    $changes=is_array($snap['rel_snapshot']??null)?$snap['rel_snapshot']:[];
    foreach($changes as $ch){
      $t=$ch['t']??''; $cc=$ch['col']??''; $cid=(int)($ch['id']??0);
      if($t==='cascade_trash'){
        $tr=q1('SELECT id,deleted_at FROM records WHERE col=? AND id=?',[$cc,$cid]);
        if(!$tr){ $noRest++; continue; }
        if($tr['deleted_at']!==null) q('UPDATE records SET deleted_at=NULL,version=version+1,updated_at=? WHERE col=? AND id=?',[time(),$cc,$cid]);
        $rest++; continue;
      }
      if($t==='user_socio_clear'){
        $ur=q1('SELECT id,socio_id FROM users WHERE id=?',[$cid]);
        if(!$ur){ $noRest++; continue; }
        if($ur['socio_id']===null){ q('UPDATE users SET socio_id=? WHERE id=?',[(int)($ch['value']??0),$cid]); $rest++; }
        elseif((int)$ur['socio_id']===(int)($ch['value']??0)) $rest++; else $noRest++;
        continue;
      }
      $tgt=q1('SELECT * FROM records WHERE col=? AND id=?',[$cc,$cid]);
      if(!$tgt||$tgt['deleted_at']!==null){ $noRest++; continue; }
      $d=jd($tgt['data']??''); if(!is_array($d)){ $noRest++; continue; }
      if($t==='refs_remove'){
        $f=(string)($ch['field']??''); $v=(array)($d[$f]??[]); $val=(int)($ch['value']??0);
        if(!in_array($val,$v,true)){ $v[]=$val; $d[$f]=array_values($v); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),$cc,$cid]); }
        $rest++; continue;
      }
      if($t==='ref_clear'){
        $f=(string)($ch['field']??''); $val=(int)($ch['value']??0);
        if(($d[$f]??null)===null){ $d[$f]=$val; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),$cc,$cid]); $rest++; }
        elseif((int)$d[$f]===$val) $rest++; else $noRest++;
        continue;
      }
      if($t==='doc_unlink'){
        if(($d['entidad']??'')==='General'&&($d['entidad_id']??null)===null){ $d['entidad']=$ch['entidad']??'General'; $d['entidad_id']=(int)($ch['entidad_id']??0); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),$cc,$cid]); $rest++; }
        elseif(($d['entidad']??'')===($ch['entidad']??'')&&(int)($d['entidad_id']??0)===(int)($ch['entidad_id']??0)) $rest++; else $noRest++;
        continue;
      }
      $noRest++;
    }
    /* Pertenencias: al restaurar un socio o un grupo, la pertenencia vuelve a ser activa. */
    if($col==='socios'){ $sr=rec_get('socios',$id); if($sr) sync_pertenencias($id,(array)($sr['data']['grupos']??[]),$u); }
    if($col==='grupos'){ foreach(rec_all('socios') as $sr){ if(in_array($id,array_map('intval',(array)($sr['data']['grupos']??[])),true)) sync_pertenencias((int)$sr['id'],(array)($sr['data']['grupos']??[]),$u); } }
    audit('restore',$col,$id,['relaciones_restauradas'=>$rest,'relaciones_no_restauradas'=>$noRest],$u);
    return ['restaurado'=>true,'relaciones_restauradas'=>$rest,'relaciones_no_restauradas'=>$noRest];
}
function a_restore(array $in,array $u){
  need($u,['Admin']); $col=(string)($in['col']??''); if(!isset(schema()[$col])) fail('Colección desconocida',404);
  $id=(int)($in['id']??0);
  return tx(fn()=>restore_record($col,$id,$u));
}

/* ---------- Acciones de negocio ---------- */
/* ===== 15. Actividades y asistencia ===== */

function act_socios(array $a,?int $gid=null):array{
  $gr=$gid!==null?[$gid]:($a['data']['grupos']??[]); $o=[];
  foreach(rec_all('socios') as $s){ if(($s['data']['estado']??'')==='Baja') continue; if(array_intersect($s['data']['grupos']??[],$gr)) $o[$s['id']]=trim(($s['data']['nombre']??'').' '.($s['data']['apellidos']??'')); }
  return $o;
}
/* Voluntarios de una actividad, filtrados por grupo como act_socios().
   Un voluntario sin grupos asignados es de la actividad entera: se ve en
   todos sus grupos (compatibilidad con los voluntarios creados antes de
   que existiera la relación voluntario-grupo). El responsable de la
   actividad se añade aparte en asistencia. */
function act_voluntarios(array $a,?int $gid=null):array{
  $o=[];
  foreach((array)($a['data']['voluntarios']??[]) as $vid){
    $vr=rec_get('voluntarios',(int)$vid); if(!$vr) continue;
    if($gid!==null){
      $vg=array_map('intval',(array)($vr['data']['grupos']??[]));
      if($vg!==[]&&!in_array($gid,$vg,true)) continue;
    }
    $o[(int)$vid]=trim((string)($vr['data']['nombre']??''));
  }
  return $o;
}
function act_for(array $a,array $u):bool{
  if(is_priv($u)) return true;
  return strcasecmp((string)($a['data']['responsable_email']??''),$u['email'])===0||(bool)array_intersect($a['data']['grupos']??[],my_groups($u));
}
/* Sesiones de una actividad: días del grupo entre la fecha de inicio y la de fin.
   Sin días de grupo, todas las fechas del rango (máx. 400). */
function asis_fechas(array $a,?array $g):array{
  $ini=$a['data']['fecha']??date('Y-m-d'); $fin=$a['data']['fecha_fin']??$ini; if($fin<$ini) $fin=$ini;
  $map=['L'=>1,'M'=>2,'X'=>3,'J'=>4,'V'=>5,'S'=>6,'D'=>7]; $dias=[];
  foreach((array)($g['data']['dias']??[]) as $x) if(isset($map[$x])) $dias[]=$map[$x];
  $out=[]; $t=strtotime($ini); $end=strtotime($fin);
  while($t!==false&&$t<=$end&&count($out)<1200){ if(!$dias||in_array((int)date('N',$t),$dias,true)) $out[]=date('Y-m-d',$t); $t=strtotime('+1 day',$t); }
  return $out;
}
function asis_fecha_defecto(array $fechas):string{
  $hoy=date('Y-m-d'); if(in_array($hoy,$fechas,true)) return $hoy;
  foreach($fechas as $f) if($f>=$hoy) return $f;
  return end($fechas);
}
/* Presente / Ausente / Justificada. Acepta también booleanos antiguos. */
function asis_status($v):array{
  if($v===true||$v===1||$v==='1'||$v==='Presente') return [true,false];
  if($v==='Justificada') return [false,true];
  return [false,false];
}
function asis_estado(array $d):string{ return !empty($d['presente'])?'Presente':(!empty($d['justificada'])?'Justificada':'Ausente'); }
/* ===== Fase 1: capacidad, horas programadas y horas por persona ===== */
/* Socios en alta asignados al grupo. */
function grupo_ocupadas(int $gid):int{ $n=0; foreach(rec_all('socios') as $s){ if(($s['data']['estado']??'')==='Baja') continue; if(in_array($gid,array_map('intval',(array)($s['data']['grupos']??[])),true)) $n++; } return $n; }
/* Plazas del grupo; 0 = sin límite. */
function grupo_plazas(?array $g):int{ return $g?(int)($g['data']['plazas']??0):0; }
/* Minutos entre dos horas HH:MM (0 si falta alguna o la de fin no es posterior). */
function minutos_entre_horas($a,$b):int{ $a=(string)($a??''); $b=(string)($b??''); if(!preg_match('/^(\d{1,2}):(\d{2})/',$a,$ma)||!preg_match('/^(\d{1,2}):(\d{2})/',$b,$mb)) return 0; $d=((int)$mb[1]*60+(int)$mb[2])-((int)$ma[1]*60+(int)$ma[2]); return $d>0?$d:0; }
/* Duración de una actividad: el campo, o la diferencia entre sus horas. */
function actividad_duracion_min(array $a):int{ $d=(int)($a['data']['duracion_min']??0); return $d>0?$d:minutos_entre_horas($a['data']['hora_inicio']??'',$a['data']['hora_fin']??''); }
function a_asistencia_get(array $in,array $u){
  $a=rec_get('actividades',(int)($in['actividad_id']??0)); if(!$a) fail('Actividad no encontrada',404);
  /* Quién puede ver/pasar lista: regla_pasar_asistencia() (la misma que
     a_asistencia_save). Sin grupo_id no se puede operar sobre una
     actividad con grupos: un coordinador del grupo A vería/modificaría
     socios del grupo B. */
  $conGrupo=!empty($in['grupo_id']);
  if($r=regla_pasar_asistencia($a,null,$u,$conGrupo)) fail($r['msg'],$r['code']);
  $g=null; if($conGrupo){ $g=rec_get('grupos',(int)$in['grupo_id']); if(!$g) fail('Grupo no encontrado',404); if(!in_array((int)$g['id'],array_map('intval',(array)($a['data']['grupos']??[])),true)) fail('Ese grupo no pertenece a la actividad',422); if($r=regla_pasar_asistencia($a,$g,$u,true)) fail($r['msg'],$r['code']); }
  $fechas=asis_fechas($a,$g);
  $fecha=(string)($in['fecha']??''); if($fecha===''||!in_array($fecha,$fechas,true)) $fecha=$fechas?asis_fecha_defecto($fechas):'';
  $soc=[]; foreach(act_socios($a,$g?(int)$g['id']:null) as $id=>$n) $soc[]=['id'=>$id,'nombre'=>$n,'historico'=>false];
  $validIds=[]; foreach($soc as $s) $validIds[(int)$s['id']]=true;
  /* Voluntarios de la actividad filtrados por grupo (act_voluntarios), como los socios. */
  $vol=[]; $vids=[]; foreach(act_voluntarios($a,$g?(int)$g['id']:null) as $vid=>$n){ $vol[]=['id'=>$vid,'nombre'=>$n,'historico'=>false]; $vids[$vid]=true; }
  $resp=strtolower(trim((string)($a['data']['responsable_email']??''))); if($resp!==''){ foreach(rec_all('voluntarios') as $vr){ if(strcasecmp((string)($vr['data']['email']??''),$resp)===0&&empty($vids[(int)$vr['id']])){ $vol[]=['id'=>(int)$vr['id'],'nombre'=>trim((string)($vr['data']['nombre']??'')),'historico'=>false]; break; } } }
  /* Historial: personas con marca en ESTA sesión aunque ya no pertenezcan al
     grupo (baja, salida del grupo). Sin esto, su asistencia pasada desaparecía
     de la interfaz al dejar de ser miembros. Se marcan como históricas. */
  foreach(rec_all('asistencias') as $r){
    if((int)($r['data']['actividad_id']??0)!==$a['id']) continue;
    if(($r['data']['fecha']??$a['data']['fecha'])!==$fecha) continue;
    if($g!==null&&!empty($r['data']['grupo_id'])&&(int)$r['data']['grupo_id']!==(int)$g['id']) continue;
    if(!empty($r['data']['socio_id'])){ $sid=(int)$r['data']['socio_id']; if(!isset($validIds[$sid])){ $sr=rec_get('socios',$sid); $soc[]=['id'=>$sid,'nombre'=>$sr?trim(($sr['data']['nombre']??'').' '.($sr['data']['apellidos']??'')):('#'.$sid),'historico'=>true]; $validIds[$sid]=true; } }
    elseif(!empty($r['data']['voluntario_id'])){ $vid=(int)$r['data']['voluntario_id']; if(!isset($vids[$vid])){ $vr=rec_get('voluntarios',$vid); $vol[]=['id'=>$vid,'nombre'=>$vr?trim((string)($vr['data']['nombre']??'')):('#'.$vid),'historico'=>true]; $vids[$vid]=true; } }
  }
  $marks=[]; $vmarks=[]; foreach(rec_all('asistencias') as $r) if((int)($r['data']['actividad_id']??0)===$a['id']){
    /* Registros antiguos sin fecha: pertenecen a la fecha de inicio de la actividad. */
    if(($r['data']['fecha']??$a['data']['fecha'])!==$fecha) continue;
    if($g!==null&&!empty($r['data']['grupo_id'])&&(int)$r['data']['grupo_id']!==(int)$g['id']) continue;
    if(!empty($r['data']['voluntario_id'])){ if($g!==null&&!isset($vids[(int)$r['data']['voluntario_id']])) continue; $vmarks[(string)$r['data']['voluntario_id']]=asis_estado($r['data']); } elseif(!empty($r['data']['socio_id'])){ if($g!==null&&!isset($validIds[(int)$r['data']['socio_id']])) continue; $marks[(string)$r['data']['socio_id']]=asis_estado($r['data']); } }
  audit('read','asistencias',$a['id'],null,$u);
  return ['actividad'=>['id'=>$a['id'],'titulo'=>$a['data']['titulo'],'fecha'=>$a['data']['fecha'],'fecha_fin'=>$a['data']['fecha_fin']??$a['data']['fecha']],
    'grupo_id'=>$g?(int)$g['id']:null,'grupo_dias'=>$g?(array)($g['data']['dias']??[]):null,'grupo_nombre'=>$g?($g['data']['nombre']??''):null,
    'fechas'=>$fechas,'fecha'=>$fecha,'socios'=>$soc,'marks'=>(object)$marks,'voluntarios'=>$vol,'vmarks'=>(object)$vmarks];
}
/* Pasar lista: la regla de quién puede operar vive en
   regla_pasar_asistencia(); aquí solo se validan grupo, fechas y marcas.
   El grupo es obligatorio cuando la actividad tiene grupos y el usuario
   no es Admin/Editor ni responsable. */
function a_asistencia_save(array $in,array $u){
  $a=rec_get('actividades',(int)($in['actividad_id']??0)); if(!$a) fail('Actividad no encontrada',404);
  /* Quién puede pasar lista: regla_pasar_asistencia(). Sin grupo_id no se
     puede operar sobre una actividad con grupos: un coordinador del grupo
     A vería/modificaría socios del grupo B. Solo el responsable general o
     Admin/Editor pueden operar sin grupo. */
  $conGrupo=!empty($in['grupo_id']);
  if($r=regla_pasar_asistencia($a,null,$u,$conGrupo)) fail($r['msg'],$r['code']);
  $marks=$in['marks']??null; if(!is_array($marks)||count($marks)>500) fail('Marcas no válidas',422);
  $vmarks=$in['vmarks']??[]; if(!is_array($vmarks)||count($vmarks)>500) fail('Marcas no válidas',422);
  $g=null; if($conGrupo){ $g=rec_get('grupos',(int)$in['grupo_id']); if(!$g) fail('Grupo no encontrado',404); if(!in_array((int)$g['id'],array_map('intval',(array)($a['data']['grupos']??[])),true)) fail('Ese grupo no pertenece a la actividad',422); if($r=regla_pasar_asistencia($a,$g,$u,true)) fail($r['msg'],$r['code']); }
  $fechas=asis_fechas($a,$g);
  $fecha=(string)($in['fecha']??'');
  if($fecha===''||!in_array($fecha,$fechas,true)) fail('Esa fecha no es una sesión de esta actividad',422);
  if($fecha>date('Y-m-d')) fail('No se puede pasar lista de una sesión futura',422);
  $valid=act_socios($a,$g?(int)$g['id']:null);
  /* Voluntarios válidos: los de la actividad filtrados por grupo (act_voluntarios). */
  $validV=[]; foreach(act_voluntarios($a,$g?(int)$g['id']:null) as $vid=>$n) $validV[$vid]=true;
  $resp=strtolower(trim((string)($a['data']['responsable_email']??''))); if($resp!==''){ foreach(rec_all('voluntarios') as $vr){ if(strcasecmp((string)($vr['data']['email']??''),$resp)===0){ $validV[(int)$vr['id']]=true; break; } } }
  /* Histórico: quien tiene marca en esta sesión puede corregirse aunque ya no pertenezca. */
  foreach(rec_all('asistencias') as $r){
    if((int)($r['data']['actividad_id']??0)!==$a['id']) continue;
    if(($r['data']['fecha']??$a['data']['fecha'])!==$fecha) continue;
    if($conGrupo&&!empty($r['data']['grupo_id'])&&(int)$r['data']['grupo_id']!==(int)$g['id']) continue;
    if(!empty($r['data']['socio_id'])) $valid[(int)$r['data']['socio_id']]=true;
    elseif(!empty($r['data']['voluntario_id'])) $validV[(int)$r['data']['voluntario_id']]=true;
  }
  tx(function() use($a,$marks,$vmarks,$valid,$validV,$u,$fecha,$g,$conGrupo){
    $gid=$conGrupo?(int)$g['id']:null;
    $ex=[]; $exv=[]; foreach(rec_all('asistencias') as $r) if((int)($r['data']['actividad_id']??0)===$a['id']){
      if(($r['data']['fecha']??$a['data']['fecha'])!==$fecha) continue;
      /* Una fila con grupo_id pertenece a ese grupo: no la toca un guardado de otro grupo ni uno sin grupo. */
      if(!empty($r['data']['grupo_id'])&&($gid===null||(int)$r['data']['grupo_id']!==$gid)) continue;
      if(!empty($r['data']['voluntario_id'])) $exv[(int)$r['data']['voluntario_id']]=$r; elseif(!empty($r['data']['socio_id'])) $ex[(int)$r['data']['socio_id']]=$r; }
    foreach($marks as $sid=>$st){
      $sid=(int)$sid; if(!isset($valid[$sid])) fail('Una persona marcada no pertenece al grupo de la actividad',422);
      [$pres,$just]=asis_status($st);
      $d=['actividad_id'=>$a['id'],'grupo_id'=>$gid,'socio_id'=>$sid,'fecha'=>$fecha,'presente'=>$pres,'justificada'=>$just];
      if(isset($ex[$sid])){ if(!empty($ex[$sid]['data']['nota'])) $d['nota']=$ex[$sid]['data']['nota']; if(!empty($ex[$sid]['data']['presente'])!==$d['presente']||!empty($ex[$sid]['data']['justificada'])!==$d['justificada']||(($ex[$sid]['data']['grupo_id']??null)!==$gid)) q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'asistencias',$ex[$sid]['id']]); }
      else insert_rec('asistencias',$d,(int)$u['id']);
    }
    foreach($vmarks as $vid=>$st){
      $vid=(int)$vid; if(!isset($validV[$vid])) fail('Un voluntario marcado no está asignado a la actividad',422);
      [$pres,$just]=asis_status($st);
      $d=['actividad_id'=>$a['id'],'grupo_id'=>$gid,'voluntario_id'=>$vid,'fecha'=>$fecha,'presente'=>$pres,'justificada'=>$just];
      if(isset($exv[$vid])){ if(!empty($exv[$vid]['data']['nota'])) $d['nota']=$exv[$vid]['data']['nota']; if(!empty($exv[$vid]['data']['presente'])!==$d['presente']||!empty($exv[$vid]['data']['justificada'])!==$d['justificada']||(($exv[$vid]['data']['grupo_id']??null)!==$gid)) q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'asistencias',$exv[$vid]['id']]); }
      else insert_rec('asistencias',$d,(int)$u['id']);
    }
    audit('asistencia_save','actividades',$a['id'],['n'=>count($marks)+count($vmarks),'fecha'=>$fecha,'grupo_id'=>$gid],$u);
  });
  return [];
}
/* ---------- Pertenencias, plazas y lista de espera (fase 1) ---------- */
/* Ocupación real de un grupo: socios no de baja que lo tienen en sus grupos. */
function grupo_ocupacion(int $gid):int{
  $n=0; foreach(rec_all('socios') as $s){ if(($s['data']['estado']??'')==='Baja') continue; if(in_array($gid,array_map('intval',(array)($s['data']['grupos']??[])),true)) $n++; }
  return $n;
}
/* Estado Completo/Activo según plazas: se recalcula al cambiar la pertenencia. */
function grupo_refrescar_estado(int $gid,?array $u=null):void{
  $g=rec_get('grupos',$gid); if(!$g) return;
  $plazas=(int)($g['data']['plazas']??0); if($plazas<=0) return;
  $occ=grupo_ocupacion($gid); $est=(string)($g['data']['estado']??'Activo');
  $nuevo=$occ>=$plazas?'Completo':($est==='Completo'?'Activo':$est);
  if($nuevo===$est) return;
  $d=$g['data']; $d['estado']=$nuevo;
  q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'grupos',$gid]);
  if($u!==null) audit('update','grupos',$gid,['campo'=>'estado','estado'=>$nuevo,'ocupacion'=>$occ,'plazas'=>$plazas],$u);
}
/* Concilia las pertenencias de un socio con sus grupos actuales: alta si entra,
   baja si sale, y refresca el estado de los grupos tocados. */
function sync_pertenencias(int $socio_id,array $grupos_new,?array $u=null):void{
  $s=rec_get('socios',$socio_id); if(!$s) return;
  $today=date('Y-m-d');
  $new=array_values(array_unique(array_map('intval',$grupos_new)));
  $tocados=[];
  $activas=[]; foreach(rec_all('pertenencias') as $r){ if((int)($r['data']['socio_id']??0)!==$socio_id) continue; if(($r['data']['estado']??'')==='Activa') $activas[(int)($r['data']['grupo_id']??0)]=$r; }
  foreach($activas as $gid=>$r){ if(in_array($gid,$new,true)) continue; $d=$r['data']; $d['estado']='Finalizada'; if(empty($d['fecha_baja'])) $d['fecha_baja']=$today; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'pertenencias',(int)$r['id']]); $tocados[$gid]=true; }
  foreach($new as $gid){ if(isset($activas[$gid])) continue; $tuvo=false; foreach(rec_all('pertenencias') as $r){ if((int)($r['data']['socio_id']??0)===$socio_id&&(int)($r['data']['grupo_id']??0)===$gid){ $tuvo=true; break; } }
    $alta=$tuvo?$today:((string)($s['data']['fecha_alta']??'')!==''?(string)$s['data']['fecha_alta']:$today);
    insert_rec('pertenencias',['socio_id'=>$socio_id,'grupo_id'=>$gid,'fecha_alta'=>$alta,'estado'=>'Activa'],$u?(int)$u['id']:null); $tocados[$gid]=true; }
  foreach(array_keys($tocados) as $gid) grupo_refrescar_estado($gid,$u);
}
/* Finaliza las pertenencias activas de un socio y/o un grupo (borrado, anonimización). */
function pertenencias_finalizar(?int $socio_id,?int $grupo_id,?array $u=null,string $motivo=''):void{
  $today=date('Y-m-d');
  foreach(rec_all('pertenencias') as $r){
    if(($r['data']['estado']??'')!=='Activa') continue;
    if($socio_id!==null&&(int)($r['data']['socio_id']??0)!==$socio_id) continue;
    if($grupo_id!==null&&(int)($r['data']['grupo_id']??0)!==$grupo_id) continue;
    $d=$r['data']; $d['estado']='Finalizada'; if(empty($d['fecha_baja'])) $d['fecha_baja']=$today; if($motivo!=='') $d['motivo_baja']=$motivo;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'pertenencias',(int)$r['id']]);
  }
}
/* Sincronización grupo↔actividades en UNA transacción: si una actividad no puede
   asumir el grupo (ya tiene 2, o comparte coordinador), no se cambia ninguna. */
function a_grupo_sync_actividades(array $in,array $u){
  need($u,['Admin']);
  $gid=(int)($in['grupo_id']??0); $g=rec_get('grupos',$gid); if(!$g) fail('Grupo no encontrado',404);
  $wanted=array_values(array_unique(array_map('intval',(array)($in['actividad_ids']??[]))));
  foreach($wanted as $aid) if(!rec_get('actividades',$aid)) fail('Actividad no encontrada',404);
  $coord=strtolower(trim((string)($g['data']['coordinador_email']??'')));
  return tx(function() use($gid,$g,$wanted,$coord,$u){
    $n=0;
    foreach(rec_all('actividades') as $a){
      $gs=array_values(array_map('intval',(array)($a['data']['grupos']??[])));
      $has=in_array($gid,$gs,true); $want=in_array((int)$a['id'],$wanted,true);
      if($has===$want) continue;
      if($want){
        if(count($gs)>=2) fail('«'.($a['data']['titulo']??'Actividad').'» ya tiene 2 grupos',422);
        foreach($gs as $og){ $ogrec=rec_get('grupos',$og); if($ogrec){ $oc=strtolower(trim((string)($ogrec['data']['coordinador_email']??''))); if($coord!==''&&$oc===$coord) fail('«'.($a['data']['titulo']??'Actividad').'» y «'.($ogrec['data']['nombre']??'').'» tienen el mismo coordinador',422); } }
        $gs[]=$gid;
      } else {
        $gs=array_values(array_filter($gs,fn($x)=>$x!==$gid));
      }
      $d=$a['data']; $d['grupos']=$gs;
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'actividades',(int)$a['id']]);
      $n++;
    }
    audit('grupo_sync_actividades','grupos',$gid,['actividades'=>$wanted,'cambios'=>$n],$u);
    return ['sincronizadas'=>$n];
  });
}
/* Promoción controlada desde la lista de espera: comprueba plazas, inscribe y marca Admitido. */
function a_lista_espera_promover(array $in,array $u){
  need($u,['Admin']);
  $id=(int)($in['id']??0);
  return tx(function() use($id,$u){
    $e=rec_get('lista_espera',$id); if(!$e) fail('Entrada no encontrada',404);
    $est=(string)($e['data']['estado']??''); if(!in_array($est,['Pendiente','Contactado'],true)) fail('Esta entrada ya está '.$est,409);
    $g=rec_get('grupos',(int)($e['data']['grupo_id']??0)); if(!$g) fail('Grupo no encontrado',404);
    $sid=(int)($e['data']['socio_id']??0);
    if($sid<=0&&!empty($e['data']['email'])){ foreach(rec_all('socios') as $s){ if(strcasecmp((string)($s['data']['email']??''),(string)$e['data']['email'])===0){ $sid=(int)$s['id']; break; } } }
    if($sid<=0) fail('Esta entrada no está vinculada a un socio: vincúlala antes de promover',422);
    $s=rec_get('socios',$sid); if(!$s) fail('Socio no encontrado',404);
    if(($s['data']['estado']??'')==='Baja') fail('Este socio está de baja',422);
    $gs=array_values(array_map('intval',(array)($s['data']['grupos']??[])));
    $d=$e['data'];
    if(in_array((int)$g['id'],$gs,true)){ $d['estado']='Admitido'; if($sid!==(int)($e['data']['socio_id']??0)) $d['socio_id']=$sid; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'lista_espera',$id]); audit('lista_espera_promover','lista_espera',$id,['grupo_id'=>(int)$g['id'],'socio_id'=>$sid,'ya_miembro'=>true],$u); return ['admitido'=>true,'ya_miembro'=>true]; }
    $plazas=(int)($g['data']['plazas']??0); $occ=grupo_ocupacion((int)$g['id']);
    if($plazas>0&&$occ>=$plazas) fail('Grupo completo: '.$occ.' de '.$plazas.' plazas ocupadas',409);
    $gs[]=(int)$g['id'];
    $sd=$s['data']; $sd['grupos']=$gs;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($sd),time(),'socios',$sid]);
    sync_pertenencias($sid,$gs,$u);
    $d['estado']='Admitido'; if($sid!==(int)($e['data']['socio_id']??0)) $d['socio_id']=$sid;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'lista_espera',$id]);
    audit('lista_espera_promover','lista_espera',$id,['grupo_id'=>(int)$g['id'],'socio_id'=>$sid],$u);
    return ['admitido'=>true,'ocupacion'=>grupo_ocupacion((int)$g['id']),'plazas'=>$plazas];
  });
}
/* Backfill único: genera la pertenencia activa de cada socio en alta con grupo
   (fecha de alta = fecha de alta del socio). No duplica las que ya existen.
   Solo Admin, desde Actividad → Pertenencias → Generar historial actual. */
function a_pertenencias_backfill(array $in,array $u){
  need($u,['Admin']);
  return tx(function() use($u){
    $activas=[]; foreach(rec_all('pertenencias') as $r) if(($r['data']['estado']??'')==='Activa') $activas[(int)$r['data']['socio_id'].'|'.(int)$r['data']['grupo_id']]=true;
    $creadas=0; $ya=0; $omitidas=0;
    foreach(rec_all('socios') as $s){
      $gr=array_values(array_unique(array_map('intval',(array)($s['data']['grupos']??[]))));
      if(($s['data']['estado']??'')==='Baja'){ $omitidas+=count($gr); continue; }
      foreach($gr as $gid){
        if(!rec_get('grupos',$gid)){ $omitidas++; continue; }
        $k=(int)$s['id'].'|'.$gid; if(isset($activas[$k])){ $ya++; continue; }
        $alta=((string)($s['data']['fecha_alta']??'')!=='')?(string)$s['data']['fecha_alta']:date('Y-m-d');
        insert_rec('pertenencias',['socio_id'=>(int)$s['id'],'grupo_id'=>$gid,'fecha_alta'=>$alta,'estado'=>'Activa'],(int)$u['id']);
        $activas[$k]=true; $creadas++;
      }
    }
    audit('pertenencias_backfill','pertenencias',null,['creadas'=>$creadas,'ya_existian'=>$ya,'omitidas'=>$omitidas],$u);
    return ['creadas'=>$creadas,'ya_existian'=>$ya,'omitidas'=>$omitidas];
  });
}
/* ===== Fase 1: horas del grupo, inscripción y lista de espera ===== */
/* Horas de un grupo: por actividad, sesiones programadas (días del grupo
   entre la fecha de inicio y la de fin de la actividad) y horas programadas
   (duración × sesiones); sesiones realizadas (con al menos un presente) y
   horas realizadas. Horas por persona: duración × sesiones a las que asistió
   (Presente). Solo agregados: nunca nombres de terceros con sus marcas. */
function a_grupo_horas(array $in,array $u){
  $g=rec_get('grupos',(int)($in['grupo_id']??0)); if(!$g) fail('Grupo no encontrado',404);
  if(!can_see('grupos',$g,$u,read_scope('grupos',$u))) fail('Grupo no encontrado',404);
  $gid=(int)$g['id'];
  $acts=[]; foreach(rec_all('actividades') as $a) if(in_array($gid,array_map('intval',(array)($a['data']['grupos']??[])),true)) $acts[]=$a;
  $asis=[]; foreach(rec_all('asistencias') as $r){ $asis[(int)($r['data']['actividad_id']??0)][]=$r['data']; }
  $personas=[]; $actOut=[]; $totProg=0; $totReal=0; $totSes=0; $totSesReal=0;
  foreach($acts as $a){
    $aid=(int)$a['id']; $fechas=asis_fechas($a,$g); $dur=actividad_duracion_min($a);
    $porFecha=[]; foreach($fechas as $f) $porFecha[$f]=['presentes'=>0,'ausentes'=>0,'justificadas'=>0];
    $realizadas=[];
    foreach($asis[$aid]??[] as $d){
      $f=(string)($d['fecha']??$a['data']['fecha']);
      if(!isset($porFecha[$f])) $porFecha[$f]=['presentes'=>0,'ausentes'=>0,'justificadas'=>0];
      $st=asis_estado($d);
      if($st==='Presente'){ $porFecha[$f]['presentes']++; $realizadas[$f]=true; }
      elseif($st==='Justificada') $porFecha[$f]['justificadas']++; else $porFecha[$f]['ausentes']++;
      if($st==='Presente'){
        $esVol=!empty($d['voluntario_id']); $pid=(int)($esVol?$d['voluntario_id']:($d['socio_id']??0)); $k=($esVol?'v:':'s:').$pid;
        if(!isset($personas[$k])) $personas[$k]=['tipo'=>$esVol?'Voluntario':'Socio','id'=>$pid,'horas_min'=>0,'por_actividad'=>[]];
        $personas[$k]['horas_min']+=$dur;
        $personas[$k]['por_actividad'][$aid]=($personas[$k]['por_actividad'][$aid]??0)+$dur;
      }
    }
    $hp=$dur*count($fechas); $hr=$dur*count($realizadas);
    $totProg+=$hp; $totReal+=$hr; $totSes+=count($fechas); $totSesReal+=count($realizadas);
    $actOut[]=['id'=>$aid,'titulo'=>(string)($a['data']['titulo']??''),'duracion_min'=>$dur,'sesiones'=>count($fechas),'sesiones_realizadas'=>count($realizadas),
      'horas_programadas_min'=>$hp,'horas_realizadas_min'=>$hr,'fechas'=>$fechas,'asistencia_por_fecha'=>$porFecha,
      'voluntarios'=>array_values(act_voluntarios($a,$gid))];
  }
  /* Personas del grupo aunque tengan 0 horas: socios del grupo y voluntarios de sus actividades, más el coordinador. */
  foreach(act_socios($g,$gid) as $sid=>$nombre){ $k='s:'.$sid; if(!isset($personas[$k])) $personas[$k]=['tipo'=>'Socio','id'=>(int)$sid,'horas_min'=>0,'por_actividad'=>[]]; $personas[$k]['nombre']=$nombre; }
  foreach($acts as $a) foreach(act_voluntarios($a,$gid) as $vid=>$nombre){ $k='v:'.$vid; if(!isset($personas[$k])) $personas[$k]=['tipo'=>'Voluntario','id'=>(int)$vid,'horas_min'=>0,'por_actividad'=>[]]; $personas[$k]['nombre']=$nombre; }
  $coord=strtolower(trim((string)($g['data']['coordinador_email']??''))); if($coord!=='') foreach(rec_all('voluntarios') as $vr) if(strcasecmp((string)($vr['data']['email']??''),$coord)===0){ $k='v:'.(int)$vr['id']; if(!isset($personas[$k])) $personas[$k]=['tipo'=>'Voluntario','id'=>(int)$vr['id'],'horas_min'=>0,'por_actividad'=>[]]; $personas[$k]['nombre']=trim((string)($vr['data']['nombre']??'')); break; }
  foreach($personas as $k=>&$pr){ if(!empty($pr['nombre'])) continue; if($pr['tipo']==='Socio'){ $rr=rec_get('socios',$pr['id']); $pr['nombre']=$rr?trim((string)($rr['data']['nombre']??'').' '.(string)($rr['data']['apellidos']??'')):'Socio #'.$pr['id']; } else { $rr=rec_get('voluntarios',$pr['id']); $pr['nombre']=$rr?trim((string)($rr['data']['nombre']??'')):'Voluntario/a #'.$pr['id']; } } unset($pr);
  usort($personas,fn($a,$b)=>($b['horas_min']<=>$a['horas_min'])?:strcasecmp((string)($a['nombre']??''),(string)($b['nombre']??'')));
  $pl=grupo_plazas($g); $oc=grupo_ocupadas($gid);
  $espera=0; foreach(rec_all('lista_espera') as $r) if((int)($r['data']['grupo_id']??0)===$gid&&in_array($r['data']['estado']??'',['Pendiente','Contactado'],true)) $espera++;
  /* Desglose por persona: solo Admin/Editor o el coordinador del grupo. El resto ve solo agregados. */
  $vePersonas=is_priv($u)||strcasecmp((string)($g['data']['coordinador_email']??''),(string)($u['email']??''))===0;
  return ['grupo'=>['id'=>$gid,'nombre'=>(string)($g['data']['nombre']??''),'plazas'=>$pl,'ocupadas'=>$oc,'libres'=>$pl>0?max(0,$pl-$oc):null,'en_espera'=>$espera],
    'actividades'=>$actOut,'totales'=>['horas_programadas_min'=>$totProg,'horas_realizadas_min'=>$totReal,'sesiones'=>$totSes,'sesiones_realizadas'=>$totSesReal],
    'personas'=>$vePersonas?array_values($personas):[]];
}
/* Inscribir un socio en un grupo. Si el grupo está completo, el socio queda
   en la lista de espera (el hook asigna la posición y evita duplicados). */
function a_grupo_inscribir(array $in,array $u){
  need($u,['Admin']);
  $g=rec_get('grupos',(int)($in['grupo_id']??0)); if(!$g) fail('Grupo no encontrado',404);
  $s=rec_get('socios',(int)($in['socio_id']??0)); if(!$s) fail('Socio no encontrado',404);
  $gid=(int)$g['id']; $gr=array_map('intval',(array)($s['data']['grupos']??[]));
  if(in_array($gid,$gr,true)) fail('El socio ya está en este grupo',409);
  if(($s['data']['estado']??'')==='Baja') fail('El socio está de baja',422);
  $pl=grupo_plazas($g);
  if($pl>0&&grupo_ocupadas($gid)>=$pl){
    $d=['grupo_id'=>$gid,'nombre'=>trim((string)($s['data']['nombre']??'').' '.(string)($s['data']['apellidos']??'')),'email'=>(string)($s['data']['email']??''),'telefono'=>(string)($s['data']['telefono']??''),'estado'=>'Pendiente','notas'=>'Inscripción desde la ficha del grupo: grupo completo.'];
    $res=rec_write('lista_espera','create',null,$d,$u);
    audit('grupo_inscribir_espera','grupos',$gid,['socio_id'=>(int)$s['id'],'lista_espera_id'=>$res['id']??null],$u);
    return ['en_espera'=>true,'posicion'=>$res['d']['posicion']??null,'lista_espera_id'=>$res['id']??null];
  }
  $gr[]=$gid;
  rec_write('socios','update',(int)$s['id'],['grupos'=>$gr,'version'=>(int)$s['version']],$u);
  audit('grupo_inscribir','grupos',$gid,['socio_id'=>(int)$s['id']],$u);
  return ['en_espera'=>false];
}
/* Admitir a una persona de la lista de espera: necesita ser socio (con ese
   correo) y que el grupo tenga plaza libre. */
function a_grupo_admitir_espera(array $in,array $u){
  need($u,['Admin']);
  $e=rec_get('lista_espera',(int)($in['id']??0)); if(!$e) fail('Registro de la lista de espera no encontrado',404);
  if(!in_array($e['data']['estado']??'',['Pendiente','Contactado'],true)) fail('Esta persona ya no está en espera',409);
  $g=rec_get('grupos',(int)($e['data']['grupo_id']??0)); if(!$g) fail('Grupo no encontrado',404);
  $gid=(int)$g['id']; $pl=grupo_plazas($g);
  if($pl>0&&grupo_ocupadas($gid)>=$pl) fail('Grupo completo: no hay plazas libres',409,['code'=>'grupo_completo','grupo_id'=>$gid]);
  $s=null; $em=trim((string)($e['data']['email']??''));
  if($em!=='') foreach(rec_all('socios') as $r) if(strcasecmp((string)($r['data']['email']??''),$em)===0){ $s=$r; break; }
  if(!$s) fail('Primero crea la ficha del socio con este correo para poder admitirlo',422,['code'=>'sin_socio']);
  $gr=array_map('intval',(array)($s['data']['grupos']??[]));
  if(!in_array($gid,$gr,true)){ $gr[]=$gid; rec_write('socios','update',(int)$s['id'],['grupos'=>$gr,'version'=>(int)$s['version']],$u); }
  rec_write('lista_espera','update',(int)$e['id'],['estado'=>'Admitido','version'=>(int)$e['version']],$u);
  audit('grupo_admitir_espera','grupos',$gid,['socio_id'=>(int)$s['id'],'lista_espera_id'=>(int)$e['id']],$u);
  return ['socio_id'=>(int)$s['id']];
}
/* ===== 16. Horas, entradas, cuotas e importación ===== */

function a_hora_validar(array $in,array $u){
  need($u,PRIV); $est=(string)($in['estado']??''); if(!in_array($est,['Validada','Rechazada'],true)) fail('Estado no válido',422);
  $motivo=mb_substr(trim((string)($in['motivo']??'')),0,200); if($est==='Rechazada'&&$motivo==='') fail('Indica el motivo del rechazo',422);
  tx(function() use($in,$u,$est,$motivo){
    $r=rec_get('horas',(int)($in['id']??0)); if(!$r) fail('Registro no encontrado',404);
    if(strcasecmp((string)$r['data']['persona_email'],$u['email'])===0) fail('No puedes validar tus propias horas',403);
    if(($r['data']['estado']??'')!=='Pendiente') fail('Estas horas ya fueron revisadas',409);
    $d=$r['data']; $d['estado']=$est; $d['validada_por']=$u['email']; $d['validada_el']=date('Y-m-d'); if($motivo!=='') $d['motivo']=$motivo;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'horas',$r['id']]);
    audit('hora_'.strtolower($est),'horas',$r['id'],null,$u);
  });
  return [];
}
function a_entrada_emitir(array $in,array $u){
  need($u,PRIV); $F=schema()['entradas']['f'];
  $titular=vfield($F['titular'],$in['titular']??null); $email=vfield($F['email'],$in['email']??null);
  return tx(function() use($in,$u,$titular,$email){
    $ev=rec_get('eventos',(int)($in['evento_id']??0)); if(!$ev) fail('Evento no encontrado',404);
    if(!in_array($ev['data']['estado']??'',['Abierto','Planificado'],true)) fail('El evento no admite más entradas',422);
    $n=0; $codes=[]; foreach(rec_all('entradas') as $r){ $codes[$r['data']['codigo']??'']=1; if((int)($r['data']['evento_id']??0)===$ev['id']) $n++; }
    if(!empty($ev['data']['aforo'])&&$n>=(int)$ev['data']['aforo']) fail('Aforo completo',409);
    $al='ABCDEFGHJKMNPQRSTVWXYZ23456789';
    do{ $code=''; for($i=0;$i<10;$i++) $code.=$al[random_int(0,strlen($al)-1)]; }while(isset($codes[$code]));
    $d=['evento_id'=>$ev['id'],'codigo'=>$code,'titular'=>$titular,'estado'=>'Emitida']; if($email) $d['email']=$email;
    $id=insert_rec('entradas',$d,(int)$u['id']); audit('entrada_emitir','entradas',$id,null,$u);
    return ['entrada'=>['id'=>$id,'codigo'=>$code,'titular'=>$titular,'evento'=>$ev['data']['nombre']]];
  });
}
function a_entrada_validar(array $in,array $u){
  need($u,['Admin','Editor','Voluntario']);
  $code=strtoupper(preg_replace('/[^A-Za-z0-9]/','',(string)($in['codigo']??''))); if(strlen($code)<8) fail('Código no válido',422);
  $k='ent:'.$u['id']; if(rl_hits('ent',$k,60)>=60) fail('Demasiadas validaciones por minuto',429); rl_add('ent',$k);
  return tx(function() use($code,$u){
    foreach(rec_all('entradas') as $r){
      if(!hash_equals((string)($r['data']['codigo']??''),$code)) continue;
      $d=$r['data']; $ev=rec_get('eventos',(int)($d['evento_id']??0));
      if(($d['estado']??'')==='Usada') fail('Entrada ya utilizada el '.($d['usada_el']??'?'),409,['code'=>'used','titular'=>$d['titular']??'']);
      $d['estado']='Usada'; $d['usada_el']=date('Y-m-d H:i'); $d['validada_por']=$u['email'];
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'entradas',$r['id']]);
      audit('entrada_validar','entradas',$r['id'],null,$u);
      return ['entrada'=>['titular'=>$d['titular'],'evento'=>$ev?$ev['data']['nombre']:'']];
    }
    fail('Código no encontrado',404);
  });
}
/* Factura rectificativa (R1-R5): crea una factura nueva que referencia la
   original, con su tipo, motivo y base (puede ser negativa). Al crearla,
   el hook genera su propio registro de alta VERI*FACTU con el tipo R y su
   movimiento económico (Gasto si la base es negativa). No se rectifica
   una rectificativa ni una factura anulada. */
function a_factura_rectificar(array $in,array $u){
  need($u,PRIV);
  $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  $tipo=(string)($in['tipo_rectificativa']??'');
  if(!in_array($tipo,['R1','R2','R3','R4','R5'],true)) fail('Tipo de rectificativa no válido (R1-R5)',422);
  $motivo=trim((string)($in['motivo']??''));
  if($motivo==='') fail('Indica el motivo de la rectificación',422);
  /* Clase S/I: independiente de R1-R5. La elige quien rectifica. */
  $clase=(string)($in['clase_rectificativa']??'');
  if(!in_array($clase,['S','I'],true)) fail('Indica la clase de rectificativa: S por sustitución o I por diferencias',422);
  $base=(float)($in['base']??0);
  if($base===0.0) fail('Indica la base de la rectificativa (puede ser negativa)',422);
  /* Auditoría 2.4.3 (atomicidad): toda la operación R2 (crear la
     rectificativa con rec_write, marcar la original con
     sustituida_por y registrar la auditoría) corre en esta única
     tx(). El rec_write() interior llama a tx(), pero tx() anida
     con el contador $GLOBALS['gg_tx'] y no emite un segundo
     BEGIN (es el único sitio con exec('BEGIN')): si falla
     cualquier paso, el ROLLBACK deshace todo y no queda una
     rectificativa sin relación ni auditoría. */
  return tx(function() use($fid,$tipo,$motivo,$base,$clase,$u){
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404);
    $d=$f['data'];
    if(($d['tipo']??'')!=='Emitida') fail('Solo se pueden rectificar facturas emitidas',422);
    if(($d['estado']??'')==='Anulada') fail('La factura original está anulada',422);
    if(!empty($d['tipo_rectificativa'])) fail('No se puede rectificar una factura rectificativa',422);
    if(!empty($d['sustituida_por'])) fail('La factura ya fue sustituida por la rectificativa R2 nº '.($d['sustituida_por']??'').': rectifica la sustituta, no la original',422);
    if($tipo==='R2'&&(float)$base<=0) fail('R2 es por sustitución: la rectificativa sustituye la factura original completa, así que su base debe ser mayor que cero (una base cero o negativa no sustituye nada)',422);
    /* Auditoría 2.4.1: R2 es POR SUSTITUCIÓN (la base es el importe
       TOTAL corregido, no una diferencia). La correspondencia económica
       queda registrada: total original, total corregido y diferencia van
       a las notas de la rectificativa y a la auditoría. */
    $pctOrig=(float)($d['iva_pct']??21);
    $totalOrig=(float)($d['total']??0);
    $ivaNuevo=round($base*$pctOrig/100,2); $totalNuevo=round($base+$ivaNuevo,2);
    $deltaTotal=round($totalNuevo-$totalOrig,2);
    $notasR2=$tipo==='R2'?'Sustituye a '.($d['serie']??'A').'/'.($d['numero']??'').'. Total original: '.number_format($totalOrig,2,',','.').' €. Total corregido: '.number_format($totalNuevo,2,',','.').' €. Diferencia: '.($deltaTotal>=0?'+':'').number_format($deltaTotal,2,',','.').' €.':'';
    $nuevo=['tipo'=>'Emitida','serie'=>$d['serie']??'A','fecha'=>date('Y-m-d'),'proveedor_id'=>null,'socio_id'=>(int)($d['socio_id']??0),'cuenta_id'=>(int)($d['cuenta_id']??0),'cliente_nombre'=>(string)($d['cliente_nombre']??''),'cliente_dni'=>(string)($d['cliente_dni']??''),'concepto'=>'Rectificativa de '.($d['serie']??'A').'/'.($d['numero']??'').': '.$motivo,'base'=>$base,'iva_pct'=>(float)($d['iva_pct']??21),'estado'=>'Pendiente','notas'=>$notasR2,'rectifica_id'=>$fid,'tipo_rectificativa'=>$tipo,'clase_rectificativa'=>$clase,'motivo_rectificativa'=>$motivo];
    /* P0 auditoría: la rectificativa se crea por rec_write(), el mismo flujo que cualquier factura: hook() asigna número correlativo y totales, factura_sincronizar_movimiento() crea el movimiento económico y, si VERI*FACTU está activo, se genera el registro fiscal en la misma transacción. insert_rec() directo saltaba todo eso (factura sin número, sin movimiento y sin registro fiscal). */
    $GLOBALS['GG_RECTIFICAR_INTERNO']=true;
      try{ $creado=rec_write('facturas','create',null,$nuevo,$u); }
      finally{ unset($GLOBALS['GG_RECTIFICAR_INTERNO']); }
    $nid=(int)$creado['id'];
    /* R2: la original queda marcada como sustituida por esta rectificativa. */
    if($tipo==='R2'){ $d2=$d; $d2['sustituida_por']=$nid; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d2),time(),'facturas',$fid]); }
    /* Auditoría 2.4.2: trazabilidad económica de la sustitución. La
       rectificativa crea su propio movimiento Previsto; el de la
       original sigue Confirmado. Sin conciliar, marcar la sustituta
       como Pagada duplicaría el ingreso: los dos ids quedan en la
       auditoría para la conciliación. */
    $nueva=rec_get('facturas',$nid);
    audit('factura_rectificar','facturas',$nid,['original'=>$fid,'tipo'=>$tipo,'clase'=>$clase,'base'=>$base,'total_original'=>$totalOrig,'total_nuevo'=>$totalNuevo,'diferencia_total'=>$deltaTotal,'original_pagada'=>($d['estado']??'')==='Pagada','economia_id_original'=>(int)($d['economia_id']??0),'economia_id_rectificativa'=>(int)($nueva['data']['economia_id']??0)],$u);
    /* Si la original está Pagada, la sustituta queda Pendiente: se avisa
       para que se revise el cobro y no se duplique el ingreso. */
    $aviso=(($d['estado']??'')==='Pagada')?'La factura original está Pagada: la sustituta queda Pendiente y crea su propio movimiento económico Previsto. Concilia el movimiento de la original (id '.(int)($d['economia_id']??0).'): elimínalo o ajústalo; si marcas la sustituta como Pagada sin conciliar, el ingreso se duplicará.':'';
    return ['ok'=>true,'factura_id'=>$nid,'aviso'=>$aviso];
  });
}
/* Conciliación R2 (2.4.5). Automatiza el procedimiento manual de la
   sección 32 del manual: comprueba los dos movimientos del par,
   evita duplicar el ingreso, registra la relación y deja historial.
   Semántica: la R2 sustituye a la original por completo, así que
   después de conciliar solo queda UN movimiento vivo por el total
   corregido. Dos modos según si la original estaba Pagada:
   - Original NO Pagada ('neutraliza'): se neutraliza el movimiento
     de la original (importe 0, con nota) y el vivo es el de la
     rectificativa. Cuando el cliente pague, se confirma ese.
   - Original Pagada ('ajuste'): el dinero ya entró (total original),
     así que el movimiento de la original queda vivo, se crea un
     movimiento de ajuste por la diferencia (-delta: Gasto si hay
     que devolver, Ingreso si falta cobrar) y se neutraliza el de
     la rectificativa. Marcar la sustituta como Pagada después NO
     resucita su movimiento: la guarda de
     factura_sincronizar_movimiento() lo mantiene en 0.
   Si los importes no cuadran (un movimiento no coincide con el
   total de su factura, o no pertenece al par), no se cierra la
   conciliación: hay que corregir los movimientos primero. */
function a_factura_conciliar_r2(array $in,array $u){
  need($u,PRIV);
  $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  return tx(function() use($fid,$u){
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404);
    $d=$f['data'];
    /* El par se puede pedir desde la rectificativa R2 o desde la
       original sustituida: se resuelve en ambos sentidos. */
    if(($d['tipo_rectificativa']??'')==='R2'){ $rect=$f; $orig=rec_get('facturas',(int)($d['rectifica_id']??0)); }
    elseif(!empty($d['sustituida_por'])){ $orig=$f; $rect=rec_get('facturas',(int)$d['sustituida_por']); }
    else fail('Esta factura no forma parte de un par R2: ni es una rectificativa R2 ni una original sustituida',422);
    if(!$orig||!$rect) fail('Par R2 incompleto: falta la factura original o la rectificativa',422);
    $od=$orig['data']; $rd=$rect['data'];
    if(($rd['tipo_rectificativa']??'')!=='R2'||(int)($od['sustituida_por']??0)!==(int)$rect['id']) fail('La pareja no es un par R2 coherente (la original no apunta a esta rectificativa)',422);
    if(!empty($rd['conciliacion_r2'])||!empty($od['conciliacion_r2'])) fail('Este par R2 ya está conciliado',422);
    if(($rd['estado']??'')==='Anulada') fail('La rectificativa R2 está anulada: no hay nada que conciliar',422);
    if(($od['estado']??'')==='Anulada') fail('La factura original está anulada: no hay nada que conciliar',422);
    $totalOrig=(float)($od['total']??0); $totalNuevo=(float)($rd['total']??0);
    $delta=round($totalNuevo-$totalOrig,2);
    /* Movimientos: si falta alguno, se crea con la sincronización
       normal; después se comprueba que cuadran. */
    foreach([[$orig,$od],[$rect,$rd]] as [$fac,$fd]) if(empty($fd['economia_id'])) factura_sincronizar_movimiento($fd,(int)$fac['id'],(int)$u['id']);
    $orig=rec_get('facturas',(int)$orig['id']); $rect=rec_get('facturas',(int)$rect['id']); $od=$orig['data']; $rd=$rect['data'];
    $mOrig=rec_get('economia',(int)($od['economia_id']??0)); $mRect=rec_get('economia',(int)($rd['economia_id']??0));
    if(!$mOrig||!$mRect) fail('Falta el movimiento económico de la original o de la rectificativa',422);
    if((int)($mOrig['data']['factura_id']??0)!==(int)$orig['id']||(int)($mRect['data']['factura_id']??0)!==(int)$rect['id']) fail('Los movimientos económicos no pertenecen a este par R2: revisa los enlaces antes de conciliar',422);
    /* Los importes deben cuadrar: cada movimiento coincide con el
       total de su factura, y su estado con el estado de la factura
       (Pagada = Confirmado, resto = Previsto). Si no, no se cierra
       la conciliación: primero hay que corregir los movimientos. */
    $estOrig=($od['estado']??'')==='Pagada'?'Confirmado':'Previsto';
    $estRect=($rd['estado']??'')==='Pagada'?'Confirmado':'Previsto';
    if(abs((float)($mOrig['data']['importe']??0)-abs($totalOrig))>0.009||abs((float)($mRect['data']['importe']??0)-abs($totalNuevo))>0.009||($mOrig['data']['estado']??'')!==$estOrig||($mRect['data']['estado']??'')!==$estRect)
      fail('Los importes no cuadran: el movimiento de la original ('.number_format((float)($mOrig['data']['importe']??0),2,',','.').' €, '.($mOrig['data']['estado']??'').') no coincide con su factura ('.number_format($totalOrig,2,',','.').' €, '.($od['estado']??'').') o el de la rectificativa ('.number_format((float)($mRect['data']['importe']??0),2,',','.').' €, '.($mRect['data']['estado']??'').') no coincide con la suya ('.number_format($totalNuevo,2,',','.').' €, '.($rd['estado']??'').'). Corrige los movimientos antes de conciliar.',422);
    $origPagada=($od['estado']??'')==='Pagada';
    $modo=$origPagada?'ajuste':'neutraliza';
    $fecha=date('Y-m-d'); $marca='Conciliada · '.($modo==='ajuste'?'ajuste':'neutraliza original').' · '.$fecha;
    $idAjuste=0;
    if($modo==='ajuste'&&$delta!==0.0){
      /* El cliente ya pagó el total original: hay que devolver
         (delta negativo -> Gasto) o falta cobrar la diferencia
         (delta positivo -> Ingreso). El ajuste queda Previsto
         hasta que se haga efectivo. */
      $idAjuste=insert_rec('economia',['tipo'=>$delta<0?'Gasto':'Ingreso','fecha'=>$fecha,'concepto'=>'Ajuste conciliación R2: '.($od['serie']??'').'/'.($od['numero']??'').' → '.($rd['serie']??'').'/'.($rd['numero']??''),'importe'=>abs($delta),'cuenta_id'=>(int)($rd['cuenta_id']??0),'metodo'=>'Transferencia','estado'=>'Previsto','notas'=>'Conciliación R2: total original '.number_format($totalOrig,2,',','.').' €, total corregido '.number_format($totalNuevo,2,',','.').' €, diferencia '.number_format($delta,2,',','.').' €. El movimiento de la original queda vivo; el de la rectificativa queda en 0.','factura_id'=>(int)$rect['id']],(int)$u['id']);
    }
    if($modo==='neutraliza'){
      $md=$mOrig['data']; $md['importe']=0; $md['notas']='Conciliación R2 ('.$fecha.'): la original queda sustituida; su movimiento queda en 0 para no duplicar el ingreso. El movimiento vivo es el de la rectificativa '.($rd['serie']??'').'/'.($rd['numero']??'').' ('.number_format($totalNuevo,2,',','.').' €). Total original: '.number_format($totalOrig,2,',','.').' €.';
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($md),time(),'economia',(int)$mOrig['id']]);
    } else {
      $md=$mRect['data']; $md['importe']=0; $md['notas']='Conciliación R2 ('.$fecha.'): el ingreso queda en el movimiento de la original + el ajuste; este movimiento queda en 0 para no duplicarlo. Total original: '.number_format($totalOrig,2,',','.').' €, total corregido: '.number_format($totalNuevo,2,',','.').' €.';
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($md),time(),'economia',(int)$mRect['id']]);
    }
    foreach([[$orig,$od],[$rect,$rd]] as [$fac,$fd]){ $fd['conciliacion_r2']=$marca; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($fd),time(),'facturas',(int)$fac['id']]); }
    audit('factura_conciliar_r2','facturas',(int)$rect['id'],['original'=>(int)$orig['id'],'rectificativa'=>(int)$rect['id'],'total_original'=>$totalOrig,'total_nuevo'=>$totalNuevo,'diferencia_total'=>$delta,'modo'=>$modo,'original_pagada'=>$origPagada,'economia_id_original'=>(int)$mOrig['id'],'economia_id_rectificativa'=>(int)$mRect['id'],'economia_id_ajuste'=>$idAjuste],$u);
    $aviso=$modo==='ajuste'
      ?('Conciliación cerrada (modo ajuste): el movimiento de la original queda vivo ('.number_format($totalOrig,2,',','.').' €) y el de la rectificativa queda en 0.'.($idAjuste?' Se creó el ajuste por la diferencia ('.number_format($delta,2,',','.').' €, movimiento '.$idAjuste.'): '.($delta<0?'hay que devolver '.number_format(abs($delta),2,',','.').' € al cliente.':'falta cobrar '.number_format($delta,2,',','.').' € al cliente.').' Márcalo como Confirmado cuando se haga efectivo.':' Los totales eran iguales: no hizo falta ajuste.'))
      :'Conciliación cerrada (modo neutraliza): el movimiento de la original queda en 0 y el vivo es el de la rectificativa ('.number_format($totalNuevo,2,',','.').' €). Cuando el cliente pague, marca la rectificativa como Pagada.';
    return ['ok'=>true,'modo'=>$modo,'diferencia'=>$delta,'ajuste_id'=>$idAjuste,'aviso'=>$aviso];
  });
}
function a_factura_recalcular(array $in,array $u){
  need($u,PRIV);
  $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  $sum=0.0; $n=0; foreach(rec_all('factura_lineas') as $r){ if((int)($r['data']['factura_id']??0)===$fid){ $sum+=(float)($r['data']['importe']??0); $n++; } }
  if($n===0) return ['ok'=>false,'motivo'=>'sin líneas'];
  return tx(function() use($fid,$sum,$u){ factura_recalcular_valores($fid,$sum); audit('factura_recalcular','facturas',$fid,['base'=>$sum],$u); return ['ok'=>true]; });
}
/* Ver el IBAN completo: solo Admin/Editor, y deja rastro en auditoría
   (iban_visto, solo el id del registro). */
function a_iban_ver(array $in,array $u){
  need($u,PRIV);
  $col=(string)($in['col']??''); $id=(int)($in['id']??0);
  if(!in_array($col,['socios','proveedores','cuentas'],true)) fail('Colección no válida',422);
  $r=rec_get($col,$id); if(!$r) fail('Registro no encontrado',404);
  if(!can_see($col,$r,$u,read_scope($col,$u))) fail('Registro no encontrado',404);
  $iban=iban_descifrar($r['data']['iban']??null);
  audit('iban_visto',$col,$id,['id'=>$id],$u);
  return ['iban'=>$iban??''];
}

/* Recibos -> factura: agrupa recibos (pagos) del mismo socio en una
   factura emitida nueva, o los vincula a una existente no enviada.
   Un recibo facturado no se puede facturar otra vez (salvo que su
   factura este Anulada). La factura nace por rec_write: numeracion,
   movimiento economico y VERI*FACTU como cualquier otra, y entra en
   el ciclo de rectificativas. Lineas: una por recibo, importe=base. */
function a_recibos_facturar(array $in,array $u){
  need($u,PRIV);
  $ids=array_values(array_unique(array_map('intval',(array)($in['pagos']??[]))));
  $ids=array_filter($ids); if(!$ids) fail('Selecciona al menos un recibo',422);
  $facturaId=(int)($in['factura_id']??0);
  $ivaPct=max(0,min(100,(float)($in['iva_pct']??0)));
  return tx(function() use($ids,$facturaId,$ivaPct,$u){
    $recibos=[]; $socioId=0; $total=0.0; $todosPagados=true;
    foreach($ids as $pid){
      $r=rec_get('pagos',$pid); if(!$r) fail('Recibo '.$pid.' no encontrado',404);
      $x=$r['data'];
      if(!empty($x['factura_id'])){
        $fa=rec_get('facturas',(int)$x['factura_id']);
        if($fa&&($fa['data']['estado']??'')!=='Anulada') fail('El recibo '.$pid.' ya esta facturado en la factura '.($fa['data']['serie']??'').'/'.($fa['data']['numero']??''),422);
      }
      if(!in_array($x['estado']??'',['Pendiente','Pagado'],true)) fail('El recibo '.$pid.' esta '.($x['estado']??'').': solo se facturan recibos Pendiente o Pagado',422);
      if(($x['estado']??'')!=='Pagado') $todosPagados=false;
      $sid=(int)($x['socio_id']??0); if(!$sid) fail('El recibo '.$pid.' no tiene socio',422);
      if($socioId&&$sid!==$socioId) fail('Todos los recibos deben ser del mismo socio',422);
      $socioId=$sid; $total+=(float)($x['importe']??0); $recibos[]=['id'=>$pid,'d'=>$x];
    }
    if($total<=0) fail('El total de los recibos debe ser mayor que cero',422);
    $socioRec=rec_get('socios',$socioId); if(!$socioRec) fail('El socio de los recibos ya no existe',404);
    /* 2.6.1 TES-02: cobro ya contabilizado (movimiento de remesa). */
    $cobroPrevio=0.0;
    foreach($recibos as $r){ if(($r['d']['estado']??'')!=='Pagado') continue;
      if(!empty($r['d']['economia_id'])&&rec_get('economia',(int)$r['d']['economia_id'])){ $cobroPrevio+=(float)($r['d']['importe']??0); continue; }
      $remId=(int)($r['d']['remesa_id']??0);
      if($remId){ $rem=rec_get('remesas',$remId); if($rem&&($rem['data']['estado']??'')==='Cobrada'&&!empty($rem['data']['economia_id'])&&rec_get('economia',(int)$rem['data']['economia_id'])) $cobroPrevio+=(float)($r['d']['importe']??0); } }
    $cobroPrevio=round($cobroPrevio,2);
    if($facturaId){
      $f=rec_get('facturas',$facturaId); if(!$f) fail('Factura no encontrada',404);
      $fd=$f['data'];
      if(($fd['tipo']??'')!=='Emitida') fail('Solo se pueden vincular recibos a una factura emitida',422);
      if(!in_array($fd['estado']??'',['Pendiente','Vencida'],true)) fail('La factura esta '.($fd['estado']??'').': solo se vinculan recibos a facturas Pendiente o Vencida',422);
      if(!empty($fd['sepa_fichero'])) fail('La factura ya tiene un fichero SEPA generado/enviado: no se le pueden anadir recibos',422);
      if(!empty($fd['tipo_rectificativa'])||!empty($fd['sustituida_por'])||!empty($fd['conciliacion_r2'])) fail('No se pueden vincular recibos a una rectificativa, sustituida o conciliada',422);
      if((int)($fd['socio_id']??0)!==$socioId) fail('La factura es de otro socio',422);
      if(factura_tiene_registro_fiscal($facturaId)) fail('La factura ya tiene registro VERI*FACTU: no se le pueden anadir recibos porque cambiaria su importe fiscal. Genera una factura nueva o una rectificativa.',422);
      $fid=$facturaId;
    } else {
      $sd=$socioRec['data'];
      $conceptos=array_map(fn($r)=>(string)($r['d']['concepto']??'Recibo'),$recibos);
      $creada=rec_write('facturas','create',null,[
        'tipo'=>'Emitida','serie'=>'A','fecha'=>date('Y-m-d'),'socio_id'=>$socioId,
        'cliente_nombre'=>trim((string)($sd['nombre']??'').' '.(string)($sd['apellidos']??'')),
        'cliente_dni'=>(string)($sd['dni']??''),
        'concepto'=>mb_substr(implode('; ',$conceptos),0,200),
        'base'=>round($total,2),'iva_pct'=>$ivaPct,
        'estado'=>$todosPagados?'Pagada':'Pendiente','cobro_previo_importe'=>$cobroPrevio,
        'notas'=>'Generada desde recibos: '.implode(', ',$ids),
      ],$u);
      $fid=(int)$creada['id'];
    }
    if($facturaId){ $fx0=rec_get('facturas',$fid); $totalRes=(float)($fx0['data']['total']??0)+round($total*(1+(float)($fx0['data']['iva_pct']??0)/100),2);
      if(round((float)($fx0['data']['cobro_previo_importe']??0)+$cobroPrevio,2)>round($totalRes,2)+0.001) fail('El cobro previo acumulado superaria el total de la factura: revisa los recibos y sus movimientos',422); }
    if($facturaId&&$cobroPrevio>0){ $fx=rec_get('facturas',$fid); if($fx){ $fd3=$fx['data']; $fd3['cobro_previo_importe']=round((float)($fd3['cobro_previo_importe']??0)+$cobroPrevio,2); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($fd3),time(),'facturas',$fid]); } }
    $GLOBALS['GG_RECIBOS_FACTURAR']=true;
    try{ foreach($recibos as $r){
      rec_write('factura_lineas','create',null,[
        'factura_id'=>$fid,
        'descripcion'=>mb_substr('Recibo '.($r['d']['anio']??'').'-'.$r['id'].': '.(string)($r['d']['concepto']??''),0,200),
        'cantidad'=>1,'precio'=>round((float)($r['d']['importe']??0),2),
      ],$u);
      $pd=$r['d']; $pd['factura_id']=$fid;
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($pd),time(),'pagos',$r['id']]);
    } } finally{ unset($GLOBALS['GG_RECIBOS_FACTURAR']); }
    $f2=rec_get('facturas',$fid);
    if($f2) factura_sincronizar_movimiento($f2['data'],$fid,(int)$u['id']);
    audit('recibos_facturar','facturas',$fid,['recibos'=>$ids,'total'=>round($total,2),'vinculada'=>$facturaId>0],$u);
    $fd2=$f2?$f2['data']:[];
    return ['ok'=>true,'factura_id'=>$fid,'serie'=>$fd2['serie']??'A','numero'=>$fd2['numero']??null,'total'=>$fd2['total']??round($total,2),'recibos'=>count($ids)];
  });
}
function a_tesoreria(array $in,array $u){
  need($u,PRIV);
  /* ERP Fase 2: saldos calculados en vivo (sin saldo guardado que pueda desincronizarse). */
  $cuentas=[]; $sin=['ingresos'=>0.0,'gastos'=>0.0,'prev_ingresos'=>0.0,'prev_gastos'=>0.0];
  $movs=[]; foreach(rec_all('economia') as $e){ $movs[(int)$e['id']]=$e['data']; }
  foreach(rec_all('cuentas') as $r){
    $d=$r['data']; $id=(int)$r['id'];
    $ing=0.0; $gas=0.0; $ingPrev=0.0; $gasPrev=0.0;
    foreach($movs as $x){
      if((int)($x['cuenta_id']??0)!==$id) continue;
      $imp=(float)($x['importe']??0); $tipo=$x['tipo']??'Gasto'; $est=$x['estado']??'Confirmado';
      if($est==='Confirmado'){ if($tipo==='Ingreso') $ing+=$imp; else $gas+=$imp; }
      else { if($tipo==='Ingreso') $ingPrev+=$imp; else $gasPrev+=$imp; }
    }
    $cuentas[]=['id'=>$id,'nombre'=>$d['nombre']??'','tipo'=>$d['tipo']??'Banco','banco'=>$d['banco']??'','iban'=>iban_mascara($d['iban']??null),'activa'=>!empty($d['activa']),'saldo_inicial'=>(float)($d['saldo_inicial']??0),'ingresos'=>$ing,'gastos'=>$gas,'saldo'=>(float)($d['saldo_inicial']??0)+$ing-$gas,'prev_ingresos'=>$ingPrev,'prev_gastos'=>$gasPrev];
  }
  foreach($movs as $x){
    if(!empty($x['cuenta_id'])) continue;
    $imp=(float)($x['importe']??0); $tipo=$x['tipo']??'Gasto'; $est=$x['estado']??'Confirmado';
    if($est==='Confirmado'){ if($tipo==='Ingreso') $sin['ingresos']+=$imp; else $sin['gastos']+=$imp; }
    else { if($tipo==='Ingreso') $sin['prev_ingresos']+=$imp; else $sin['prev_gastos']+=$imp; }
  }
  $cuotasPend=0.0; $facEstados=[]; foreach(rec_all('facturas') as $fr) $facEstados[(int)$fr['id']]=(string)($fr['data']['estado']??'');
  foreach(rec_all('pagos') as $r){ if(($r['data']['estado']??'')!=='Pendiente') continue;
    /* 2.6.1 TES-01: recibo pendiente ya facturado cuenta en
       facturas_cobrar, no dos veces. Si su factura esta Anulada
       vuelve a contar como cuota pendiente. */
    $fidP=(int)($r['data']['factura_id']??0); if($fidP&&isset($facEstados[$fidP])&&$facEstados[$fidP]!=='Anulada') continue;
    $cuotasPend+=(float)($r['data']['importe']??0); }
  $facCobrar=0.0; $facPagar=0.0; foreach(rec_all('facturas') as $r){ $x=$r['data']; if(in_array($x['estado']??'', ['Pendiente','Vencida'], true)){ if(($x['tipo']??'Emitida')==='Emitida') $facCobrar+=(float)($x['total']??0); else $facPagar+=(float)($x['total']??0); } }
  $donPend=0.0; foreach(rec_all('donativos') as $r){ if(($r['data']['estado']??'')==='Pendiente') $donPend+=(float)($r['data']['importe']??0); }
  $saldoTotal=0.0; foreach($cuentas as $c) $saldoTotal+=$c['saldo'];
  /* Auditoria tesoreria 2.6.0: movimientos previstos para el saldo previsto
     global. Se excluyen los vinculados a factura (factura_id), ya contados
     en facturas_cobrar/pagar. Incluye los sin cuenta. */
  $prevMovIng=0.0; $prevMovGas=0.0;
  foreach($movs as $x){ if(($x['estado']??'Confirmado')==='Confirmado') continue; if(!empty($x['factura_id'])) continue; $imp=(float)($x['importe']??0); if(($x['tipo']??'Gasto')==='Ingreso') $prevMovIng+=$imp; else $prevMovGas+=$imp; }
  return ['cuentas'=>$cuentas,'sin_cuenta'=>$sin,'saldo_total'=>$saldoTotal,'cuotas_pendientes'=>$cuotasPend,'facturas_cobrar'=>$facCobrar,'facturas_pagar'=>$facPagar,'donativos_pendientes'=>$donPend,'prev_movimientos_ingresos'=>$prevMovIng,'prev_movimientos_gastos'=>$prevMovGas,'prev_movimientos_neto'=>$prevMovIng-$prevMovGas];
}
function a_remesa_crear(array $in,array $u){   need($u,PRIV);   $cuenta=(int)($in['cuenta_id']??0); if(!$cuenta) fail('Elige la cuenta destino',422);   $fecha=$in['fecha']??date('Y-m-d');
  /* P1 (carrera): selección y total dentro de la transacción (BEGIN
     IMMEDIATE). Dos remesas simultáneas con los mismos pagos ya no
     pueden calcular el total sobre recibos que la otra se lleva. */
  return tx(function() use($cuenta,$fecha,$u){
    $socios=[]; foreach(rec_all('socios') as $s) $socios[(int)$s['id']]=$s['data'];   $ids=[]; $total=0.0;   foreach(rec_all('pagos') as $r){     $x=$r['data'];     if(($x['estado']??'')!=='Pendiente') continue;     if(($x['metodo']??'')!=='Domiciliación') continue;     if(!empty($x['remesa_id'])) continue;     /* TES-07 */ if(!empty($x['factura_id'])){ $fx7=rec_get('facturas',(int)$x['factura_id']); if(!$fx7) fail('El recibo '.(int)$r['id'].' apunta a la factura '.(int)$x['factura_id'].', que ya no existe: corrige o desvincula ese recibo antes de preparar la remesa',422); if(in_array($fx7['data']['estado']??'',['Pagada','Anulada'],true)) continue; }     $s=$socios[(int)($x['socio_id']??0)]??null;     if(!$s||empty($s['iban'])||empty($s['domiciliacion'])) continue;     $ids[]=(int)$r['id']; $total+=(float)($x['importe']??0);   }   if(!$ids) fail('No hay cuotas pendientes para domiciliar con IBAN y autorización',422);
    $rid=insert_rec('remesas',['fecha'=>$fecha,'cuenta_id'=>$cuenta,'estado'=>'Preparada','total'=>round($total,2)],(int)$u['id']); $asig=0; $totalReal=0.0;
    foreach($ids as $pid){ $row=rec_get('pagos',$pid); if(!$row) continue; $d=$row['data']; if(($d['estado']??'')!=='Pendiente'||($d['metodo']??'')!=='Domiciliación'||!empty($d['remesa_id'])) continue; $d['remesa_id']=$rid; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'pagos',$pid]); $asig++; $totalReal+=(float)($d['importe']??0); }
    if($asig===0) fail('No hay cuotas pendientes para domiciliar con IBAN y autorización',422);
    /* Total y contador de los recibos realmente asignados. */
    if(abs($totalReal-$total)>0.001){ $rd=rec_get('remesas',$rid); if($rd){ $dd=$rd['data']; $dd['total']=round($totalReal,2); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'remesas',$rid]); } }
    audit('remesa_crear','remesas',$rid,['recibos'=>$asig,'total'=>round($totalReal,2)],$u);     return ['remesa_id'=>$rid,'recibos'=>$asig,'total'=>round($totalReal,2)];   }); } function sepa_remesa_estado(array $d):string{
  $e=(string)($d['estado']??'');
  if(in_array($e,['Cobrada','Devuelta','Anulada'],true)) return $e;
  $hist=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[];
  if($hist){ $last=end($hist); return (($last['estado']??'')==='enviado')?'Enviada':'Generada'; }
  if(!empty($d['sepa_fichero'])) return 'Generada';
  if($e==='Pendiente'||$e==='Enviada') return 'Preparada';
  if(in_array($e,['Preparada','Generada','Enviada'],true)) return $e;
  return 'Preparada';
}
function a_sepa_preaviso(array $in,array $u){
  need($u,PRIV); $rid=(int)($in['id']??0); if(!$rid) fail('Remesa no indicada',422);
  /* Dentro de tx() solo notificaciones y marca de preavisada; los correos
     salen después de confirmar, para no bloquear SQLite enviando mail. */
  $prep=tx(function() use($rid,$u){
    $rem=rec_get('remesas',$rid); if(!$rem) fail('Remesa no encontrada',404); $d=$rem['data'];
    if(in_array($d['estado']??'',['Cobrada','Devuelta','Anulada'],true)) fail('La remesa ya está cerrada',422);
    if(!empty($d['sepa_preavisada'])) fail('Esta remesa ya fue preavisada el '.$d['sepa_preavisada'],409);
    $ac=sepa_acreedor(); $fecha=(string)($d['fecha']??'');
    /* Agrupado por deudor: un único aviso por socio con sus recibos. */
    $porSocio=[];
    foreach(rec_all('pagos') as $p){ $pd=$p['data']; if((int)($pd['remesa_id']??0)!==$rid||($pd['estado']??'')!=='Pendiente') continue;
      $s=rec_get('socios',(int)($pd['socio_id']??0)); if(!$s) continue;
      $porSocio[(int)$s['id']]['socio']=$s; $porSocio[(int)$s['id']]['recibos'][]=$pd;
    }
    if(!$porSocio) fail('La remesa no tiene cuotas pendientes que preavisar',422);
    $correos=[]; $n=0;
    foreach($porSocio as $g){ $s=$g['socio']; $sd=$s['data'];
      $total=0.0; $lineas=[];
      foreach($g['recibos'] as $pd){ $total+=(float)($pd['importe']??0);
        $lineas[]='- '.number_format((float)($pd['importe']??0),2,',','.').' €'.(!empty($pd['concepto'])?' ('.$pd['concepto'].')':'').' · cobro el '.$fecha; }
      $cuerpo='Se le adeudará un total de '.number_format($total,2,',','.').' € el '.$fecha.".\nRecibos incluidos:\n".implode("\n",$lineas)
        ."\nReferencia del mandato: ".(string)($sd['mandato_ref']??'').'. Identificador del acreedor: '.$ac['id'].'.';
      $to=strtolower(trim((string)($sd['email']??'')));
      $nid=insert_rec('notificaciones',['titulo'=>'Preaviso de adeudo SEPA','cuerpo'=>$cuerpo,'para_rol'=>'Socio','para_socio_id'=>(int)$s['id'],'para_email'=>$to,'fecha'=>date('Y-m-d'),'remesa_id'=>$rid,'email_estado'=>filter_var($to,FILTER_VALIDATE_EMAIL)?'pendiente':'sin_email','email_intentos'=>0],(int)$u['id']); $n++;
      if(filter_var($to,FILTER_VALIDATE_EMAIL)) $correos[]=['to'=>$to,'cuerpo'=>$cuerpo,'nid'=>$nid];
    }
    $dias=max(0,min(30,(int)setting('sepa_preaviso_dias','14')));
    $aviso='';
    $fc=strtotime($fecha); $hoy=strtotime(date('Y-m-d'));
    if($fc!==false&&$fc<$hoy+$dias*86400) $aviso='No se cumple la antelación configurada ('.$dias.' días) hasta la fecha de cobro.';
    $d['sepa_preavisada']=date('Y-m-d');
    if($aviso!=='') $d['sepa_preaviso_aviso']=$aviso; else unset($d['sepa_preaviso_aviso']);
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'remesas',$rid]);
    audit('sepa_preaviso','remesas',$rid,['remesa_id'=>$rid,'avisos'=>$n],$u);
    return ['avisos'=>$n,'correos'=>$correos,'aviso'=>$aviso];
  });
  $from=(string)setting('mail_from',''); $app=(string)setting('app_url','');
  $puedeMail=filter_var($from,FILTER_VALIDATE_EMAIL)&&str_starts_with($app,'http');
  $emails=0; $fallos=0;
  foreach($prep['correos'] as $c){
    if(!$puedeMail||rl_hits('mail','u:'.$u['id'],3600)>=50){ $fallos++; sepa_aviso_estado((int)$c['nid'],'fallido',!$puedeMail?'configuracion':'limite'); continue; }
    $h="From: $from\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nX-Mailer: GestGam";
    $ok=@mail($c['to'],'=?UTF-8?B?'.base64_encode('Preaviso de adeudo SEPA').'?=',wordwrap($c['cuerpo']."\n".$app,70,"\n",false),$h);
    if($ok){ $emails++; rl_add('mail','u:'.$u['id']); } else $fallos++;
    sepa_aviso_estado((int)$c['nid'],$ok?'enviado':'fallido',$ok?'':'mail');
  }
  $out=['ok'=>true,'avisos'=>$prep['avisos'],'emails'=>$emails,'emails_fallidos'=>$fallos];
  if($prep['aviso']!=='') $out['aviso']=$prep['aviso'];
  return $out;
}
function sepa_aviso_estado(int $nid,string $estado,string $motivo=''):void{
  tx(function() use($nid,$estado,$motivo){ $r=rec_get('notificaciones',$nid); if(!$r) return; $d=$r['data'];
    $d['email_estado']=$estado; $d['email_intentos']=(int)($d['email_intentos']??0)+1;
    $d['email_motivo']=$motivo; unset($d['email_reserva']);
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'notificaciones',$nid]); });
}
function a_sepa_preaviso_reintentar(array $in,array $u){
  need($u,PRIV); $rid=(int)($in['id']??0); if(!$rid) fail('Remesa no indicada',422);
  /* Reserva atómica dentro de tx() (BEGIN IMMEDIATE): cada aviso pasa a
     'enviando' antes de mail(), así dos reintentos simultáneos no leen
     el mismo aviso como fallido. Una reserva de más de 10 minutos se
     considera interrumpida y puede recuperarse. */
  $pend=tx(function() use($rid){
    $rem=rec_get('remesas',$rid); if(!$rem) fail('Remesa no encontrada',404);
    if(in_array($rem['data']['estado']??'',['Cobrada','Devuelta','Anulada'],true))
      fail('La remesa ya está finalizada: no se reenvía el preaviso',422);
    $out=[]; $ahora=time();
    foreach(rec_all('notificaciones') as $r){ $d=$r['data'];
      if((int)($d['remesa_id']??0)!==$rid) continue;
      $est=$d['email_estado']??'';
      $recuperable=$est==='enviando'&&(int)($d['email_reserva']??0)<$ahora-600;
      if(!in_array($est,['pendiente','fallido'],true)&&!$recuperable) continue;
      if(!filter_var((string)($d['para_email']??''),FILTER_VALIDATE_EMAIL)) continue;
      $d['email_estado']='enviando'; $d['email_reserva']=$ahora;
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'notificaciones',(int)$r['id']]);
      $out[]=['nid'=>(int)$r['id'],'to'=>strtolower(trim((string)$d['para_email'])),'cuerpo'=>(string)($d['cuerpo']??'')];
    }
    return $out;
  });
  if(!$pend) fail('No hay correos de preaviso pendientes ni fallidos en esta remesa',422);
  $from=(string)setting('mail_from',''); $app=(string)setting('app_url','');
  $puedeMail=filter_var($from,FILTER_VALIDATE_EMAIL)&&str_starts_with($app,'http');
  $emails=0; $fallos=0; $motivos=[];
  foreach($pend as $c){
    if(!$puedeMail||rl_hits('mail','u:'.$u['id'],3600)>=50){
      $motivo=!$puedeMail?'configuracion':'limite'; $fallos++; $motivos[$motivo]=($motivos[$motivo]??0)+1;
      sepa_aviso_estado($c['nid'],'fallido',$motivo); continue;
    }
    $h="From: $from\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nX-Mailer: GestGam";
    $ok=@mail($c['to'],'=?UTF-8?B?'.base64_encode('Preaviso de adeudo SEPA').'?=',wordwrap($c['cuerpo']."\n".$app,70,"\n",false),$h);
    if($ok){ $emails++; rl_add('mail','u:'.$u['id']); }
    else{ $fallos++; $motivos['mail']=($motivos['mail']??0)+1; }
    sepa_aviso_estado($c['nid'],$ok?'enviado':'fallido',$ok?'':'mail');
  }
  tx(function() use($rid,$emails,$fallos,$motivos,$u){ audit('sepa_preaviso_reintento','remesas',$rid,['remesa_id'=>$rid,'enviados'=>$emails,'fallidos'=>$fallos,'motivos'=>$motivos],$u); });
  return ['ok'=>true,'emails'=>$emails,'emails_fallidos'=>$fallos,'motivos'=>$motivos];
}
function a_remesa_sepa_enviado(array $in,array $u){
  need($u,PRIV); $rid=(int)($in['id']??0); if(!$rid) fail('Remesa no indicada',422);
  return tx(function() use($rid,$u){
    $rem=rec_get('remesas',$rid); if(!$rem) fail('Remesa no encontrada',404); $d=$rem['data']; $d['estado']=sepa_remesa_estado($d);
    if($d['estado']!=='Generada') fail('La remesa debe estar Generada para marcarla como enviada (genera primero el fichero SEPA)',422);
    $hist=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[]; if(!$hist) fail('La remesa no tiene generaciones SEPA',422);
    $last=&$hist[count($hist)-1]; if(($last['estado']??'')!=='generado') fail('La última generación ya está marcada como '.($last['estado']??''),422);
    $last['estado']='enviado'; $d['sepa_historial']=$hist; /* P1 (auditoría 67309ac): Marcar como enviada es la transición a Enviada. */
    $d['estado']='Enviada';
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'remesas',$rid]);
    audit('remesa_sepa_enviado','remesas',$rid,['generacion'=>$last['gen']??null,'msgid'=>$last['msgid']??''],$u);
    return ['ok'=>true];
  });
}
function a_factura_sepa_enviado(array $in,array $u){
  need($u,PRIV); $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  return tx(function() use($fid,$u){
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404); $d=$f['data'];
    $hist=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[]; if(!$hist) fail('La factura no tiene generaciones SEPA',422);
    $last=&$hist[count($hist)-1]; if(($last['estado']??'')!=='generado') fail('La última generación ya está marcada como '.($last['estado']??''),422);
    $last['estado']='enviado'; $d['sepa_historial']=$hist;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'facturas',$fid]);
    audit('factura_sepa_enviado','facturas',$fid,['generacion'=>$last['gen']??null,'msgid'=>$last['msgid']??''],$u);
    return ['ok'=>true];
  });
}


/* FINAL4 (SEPA-02): confirmación explícita del cobro de una factura individual por SEPA.
   Marcar la factura como Pagada NO basta: solo esta acción (o el cobro de una remesa)
   marca el mandato como cobrado, para que el siguiente adeudo salga RCUR.
   Requiere la última generación marcada como enviada, salvo cobro manual con motivo.
   Si la factura ya consta como Pagada (cobro anterior a este flag o por otro medio),
   solo se admite la confirmación manual con motivo: es la vía para confirmar los
   cobros SEPA anteriores al flag. Primero se guarda la factura y después se
   sincroniza el movimiento (factura_sincronizar_movimiento() relee la factura
   y conserva los campos de cobro al crear el movimiento). */
function a_factura_sepa_cobrar(array $in,array $u){
  need($u,PRIV); $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  return tx(function() use($fid,$in,$u){
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404); $d=$f['data'];
    if(!empty($d['sepa_cobro_confirmado'])) fail('El cobro SEPA de esta factura ya está confirmado',422);
    if(empty($d['sepa_fichero'])||empty($d['sepa_mandato_huella'])) fail('La factura no tiene un adeudo SEPA generado',422);
    $manual=!empty($in['manual']); $motivo=trim((string)($in['motivo']??''));
    $hist=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[]; $last=$hist?end($hist):null;
    if(($d['estado']??'')==='Pagada'&&!$manual) fail('La factura ya consta como Pagada: si el cobro fue por SEPA, confírmalo con el cobro manual y el motivo.',422);
    if(!$manual&&(!$last||($last['estado']??'')!=='enviado')) fail('La última generación SEPA debe estar marcada como enviada al banco para confirmar el cobro (o usa el cobro manual con motivo)',422);
    if($manual&&$motivo==='') fail('El cobro manual exige un motivo (confirmación del banco, extracto, incidencia, etc.)',422);
    $origen=$manual?'factura_sepa_cobrar_manual':'factura_sepa_cobrar_bancaria';
    $huella=(string)$d['sepa_mandato_huella'];
    sepa_mandato_marcar($huella,true,$origen);
    $d['sepa_cobro_confirmado']='1'; $d['sepa_cobro_origen']=$origen; $d['sepa_cobro_fecha']=date('Y-m-d'); if($manual) $d['sepa_cobro_motivo']=$motivo;
    $d['estado']='Pagada';
    if($hist){ $hist[count($hist)-1]['estado']='cobrado'; $hist[count($hist)-1]['cobro_origen']=$origen; if($manual) $hist[count($hist)-1]['cobro_motivo']=$motivo; $d['sepa_historial']=$hist; }
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'facturas',$fid]);
    factura_sincronizar_movimiento($d,$fid,(int)$u['id']);
    audit('factura_sepa_cobrar','facturas',$fid,['huella'=>$huella,'origen'=>$origen,'motivo'=>$manual?$motivo:''],$u);
    return ['ok'=>true,'huella'=>$huella,'origen'=>$origen];
  });
}
/* FINAL4 (SEPA-02): devolución del cobro de una factura individual.
   Limpia el flag de cobro, la factura vuelve a Pendiente (su movimiento
   vuelve a Previsto) y el mandato se revierte si ya no queda ningún cobro
   confirmado con esa huella. */
function a_factura_sepa_devolver(array $in,array $u){
  need($u,PRIV); $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  $motivo=trim((string)($in['motivo']??'')); if($motivo==='') fail('La devolución exige un motivo',422);
  return tx(function() use($fid,$motivo,$u){
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404); $d=$f['data'];
    if(empty($d['sepa_cobro_confirmado'])) fail('El cobro SEPA de esta factura no está confirmado',422);
    $sid=(int)($d['socio_id']??0); $huella=(string)($d['sepa_mandato_huella']??'');
    $d['sepa_cobro_confirmado']=''; $d['sepa_cobro_origen']=''; $d['sepa_cobro_fecha']=''; $d['sepa_cobro_motivo']='';
    $d['estado']='Pendiente';
    $hist=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[];
    if($hist){ $hist[count($hist)-1]['estado']='devuelto'; $hist[count($hist)-1]['devolucion_motivo']=$motivo; $d['sepa_historial']=$hist; }
    $dev=is_array($d['sepa_devoluciones']??null)?$d['sepa_devoluciones']:[]; $dev[]=['fecha'=>date('Y-m-d H:i:s'),'usuario'=>(string)($u['email']??('Usuario '.(int)($u['id']??0))),'motivo'=>$motivo]; $d['sepa_devoluciones']=$dev;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'facturas',$fid]);
    factura_sincronizar_movimiento($d,$fid,(int)$u['id']);
    if($sid&&$huella!=='') sepa_mandato_revertir_si_sin_cobros($sid,$huella,0);
    audit('factura_sepa_devolver','facturas',$fid,['motivo'=>$motivo,'huella'=>$huella],$u);
    return ['ok'=>true];
  });
}

/* FINAL5: dar de baja en lugar de eliminar. La actividad pasa a
   Cancelada y el grupo a Inactivo, conservando todas sus vinculaciones
   (grupos, asistencias, reservas, pertenencias, etc.). Dar de baja un
   grupo finaliza sus pertenencias activas con fecha de hoy, como hace
   el borrado, pero sin borrar el grupo ni limpiar ninguna referencia. */
function a_actividad_dar_baja(array $in,array $u){
  need($u,['Admin']); $id=(int)($in['id']??0); if(!$id) fail('Actividad no indicada',422);
  return tx(function() use($id,$u){
    $f=rec_get('actividades',$id); if(!$f) fail('Actividad no encontrada',404); $d=$f['data']; $prev=(string)($d['estado']??'');
    if($prev==='Cancelada') fail('La actividad ya está dada de baja (Cancelada)',422);
    $d['estado']='Cancelada';
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'actividades',$id]);
    audit('actividad_dar_baja','actividades',$id,['estado_anterior'=>$prev,'estado'=>'Cancelada'],$u);
    return ['ok'=>true];
  });
}
function a_grupo_dar_baja(array $in,array $u){
  need($u,['Admin']); $id=(int)($in['id']??0); if(!$id) fail('Grupo no indicado',422);
  return tx(function() use($id,$u){
    $g=rec_get('grupos',$id); if(!$g) fail('Grupo no encontrado',404); $d=$g['data']; $prev=(string)($d['estado']??'');
    if($prev==='Inactivo') fail('El grupo ya está dado de baja (Inactivo)',422);
    $d['estado']='Inactivo';
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'grupos',$id]);
    pertenencias_finalizar(null,$id,$u,'Baja del grupo');
    audit('grupo_dar_baja','grupos',$id,['estado_anterior'=>$prev,'estado'=>'Inactivo'],$u);
    return ['ok'=>true];
  });
}
function a_remesa_sepa(array $in,array $u){
  need($u,PRIV); $rid=(int)($in['id']??0); if(!$rid) fail('Remesa no indicada',422);
  $ac=sepa_acreedor(); if($ac['id']===''||$ac['nombre']===''||!sepa_validar_iban($ac['iban'])) fail('Configura los datos del acreedor SEPA en Ajustes (identificador, nombre e IBAN)',422);
  return tx(function() use($rid,$ac,$u){
    $rem=rec_get('remesas',$rid); if(!$rem) fail('Remesa no encontrada',404); $d=$rem['data']; $d['estado']=sepa_remesa_estado($d);
    if(in_array($d['estado']??'', ['Cobrada','Devuelta','Anulada'], true)) fail('La remesa ya está cerrada',422);
    /* P1 (auditoría 67309ac): no regenerar tras el envío.
       Si la última generación ya se marcó como enviada al
       banco, regenerar crearía una segunda presentación y
       podría duplicar el cobro. Solo se regenera como
       operación excepcional con el motivo (qué pasó con el
       envío anterior: cancelación bancaria, incidencia, etc.). */
    $motivo='';
    $histPrev=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[];
    $lastPrev=$histPrev?end($histPrev):null;
    if($lastPrev&&($lastPrev['estado']??'')==='enviado'&&empty($in['excepcional'])) fail('SEPA_YA_ENVIADO: la última generación ya se marcó como enviada al banco (mensaje '.($lastPrev['msgid']??'—').'). Regenerar crearía una segunda presentación y podría duplicar el cobro. Solo regenera si el banco confirma que la anterior no se tramitó, con la regeneración excepcional y el motivo.',422);
    if(!empty($in['excepcional'])){
      $motivo=trim((string)($in['motivo']??''));
      if(mb_strlen($motivo,'UTF-8')<10) fail('La regeneración excepcional requiere el motivo (qué pasó con el envío anterior: cancelación bancaria, incidencia, etc.)',422);
      $inc=is_array($d['sepa_incidencias']??null)?$d['sepa_incidencias']:[];
      $inc[]=['fecha'=>date('Y-m-d H:i:s'),'usuario'=>(string)($u['email']??('Usuario '.(int)($u['id']??0))),'generacion_anterior'=>$lastPrev['gen']??null,'msgid_anterior'=>$lastPrev['msgid']??'','motivo'=>$motivo];
      $d['sepa_incidencias']=$inc;
    }
    /* P1 (idempotencia): un fichero ya generado no se regenera sin operación explícita. Dos XML distintos para los mismos adeudos podrían presentarse al banco y duplicar cobros. */
    if(!empty($d['sepa_fichero'])&&empty($in['regenerar'])) fail('SEPA_YA_GENERADO: la remesa ya tiene un fichero SEPA generado ('.($d['sepa_fichero']??'').', mensaje '.($d['sepa_msgid']??'—').', '.($d['sepa_fecha']??'').'). Para regenerarlo, usa la regeneración explícita.',422);
    $txs=[]; $errores=[]; $huellas=[];
    foreach(rec_all('pagos') as $r){ $x=$r['data']; if((int)($x['remesa_id']??0)!==$rid) continue; if(($x['estado']??'')!=='Pendiente') continue;
      $s=rec_get('socios',(int)($x['socio_id']??0)); if(!$s){ $errores[]='Cuota '.(int)$r['id'].': socio no encontrado'; continue; }
      try{ $m=sepa_preparar_deudor($s['data'],(int)$s['id']); }catch(Exception $e){ $errores[]='Socio '.trim((string)($s['data']['nombre']??'').' '.(string)($s['data']['apellidos']??'')).': '.$e->getMessage(); continue; }
      $huellas[(int)$r['id']]=(string)($m['huella']??'');
      $txs[]=['amend'=>$m['amend']??null,'mandato'=>$m['mandato'],'fecha'=>$m['fecha'],'primer'=>$m['primer'],'esquema'=>$m['esquema'],'nombre'=>trim((string)($s['data']['nombre']??'').' '.(string)($s['data']['apellidos']??'')),'iban'=>$m['iban'],'bic'=>$m['bic'],'importe'=>(float)($x['importe']??0),'concepto'=>(string)($x['concepto']??'Cuota')]; }
    if($errores) fail('No se puede generar el fichero SEPA: '.implode('; ',$errores),422);
    if(!$txs) fail('La remesa no tiene recibos pendientes',422);
    /* Política de regeneración: cada regeneración explícita es una
       PRESENTACIÓN NUEVA, no una recuperación del mismo envío. Por eso
       lleva un contador de generación: la primera generación usa la
       base R1 (identificadores GG-PR1-…), las siguientes usan
       R1-G2, R1-G3… (identificadores GG-PR1-G2-…). Un fichero
       generado antes de este cambio (sin contador) cuenta como
       generación 1, así que su regeneración es la 2.
       Sube al banco SOLO el último fichero generado; descarta los
       anteriores (tienen identificadores distintos y se cobrarían
       dos veces). */
    $prev=(int)($d['sepa_generacion']??0); if(!$prev&&!empty($d['sepa_fichero'])) $prev=1; $gen=$prev+1;
    $base='R'.$rid.($gen>1?'-G'.$gen:'');
    /* MsgId único por generación: la generación + 8 bytes
       aleatorios (64 bits). La generación garantiza que dos
       generaciones no compartan MsgId; el aleatorio evita
       colisiones incluso tras restaurar una copia. No es una
       garantía matemática, pero con 64 bits la probabilidad
       de colisión es despreciable. */
    $msgId='GG-R'.$rid.($gen>1?'-G'.$gen:'').'-'.bin2hex(random_bytes(8)); $xml=sepa_pain008($ac,$txs,$msgId,(string)($d['fecha']??date('Y-m-d')),$base);
    $fn='sepa-remesa-'.$rid.($gen>1?'-G'.$gen:'').'-'.date('Y-m-d').'.xml'; $d['sepa_fichero']=$fn; $d['sepa_msgid']=$msgId; $d['sepa_fecha']=date('Y-m-d'); $d['sepa_generacion']=$gen; /* P1 (auditoría 67309ac): generar deja la remesa Generada, no Enviada. Enviada es la transición de Marcar como enviada. */ $d['estado']='Generada';
    /* Historial de generaciones: la anterior (si no se envió) queda
       sustituida. La enviada se conserva como enviada. */
    $hist=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[]; foreach($hist as &$h){ if(($h['estado']??'')==='generado') $h['estado']='sustituido'; } unset($h);
    $hist[]=['gen'=>$gen,'fecha'=>date('Y-m-d H:i:s'),'usuario'=>(string)($u['email']??('Usuario '.(int)($u['id']??0))),'msgid'=>$msgId,'fichero'=>$fn,'sha256'=>hash('sha256',$xml),'xml'=>$xml,'estado'=>'generado']; $d['sepa_historial']=$hist;
    /* Auditoria tesoreria 2.6.0: huella usada en ESTA generacion guardada en cada recibo. */
    foreach($huellas as $pid=>$hh){ if($hh==='') continue; $pr=rec_get('pagos',$pid); if(!$pr) continue; $pd=$pr['data']; $pd['sepa_mandato_huella']=$hh; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($pd),time(),'pagos',$pid]); }
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'remesas',$rid]);
    audit('remesa_sepa','remesas',$rid,['fichero'=>$fn,'recibos'=>count($txs),'regenerar'=>!empty($in['regenerar']),'msgid'=>$msgId,'generacion'=>$gen,'sha256'=>hash('sha256',$xml),'excepcional'=>!empty($in['excepcional']),'motivo'=>$motivo],$u);
    return ['fichero'=>$fn,'xml'=>$xml,'recibos'=>count($txs)];
  });
}
function a_factura_sepa(array $in,array $u){
  need($u,PRIV); $fid=(int)($in['id']??0); if(!$fid) fail('Factura no indicada',422);
  $ac=sepa_acreedor(); if($ac['id']===''||$ac['nombre']===''||!sepa_validar_iban($ac['iban'])) fail('Configura los datos del acreedor SEPA en Ajustes (identificador, nombre e IBAN)',422);
  return tx(function() use($fid,$ac,$u){
    $f=rec_get('facturas',$fid); if(!$f) fail('Factura no encontrada',404); $d=$f['data'];
    if(($d['tipo']??'')!=='Emitida') fail('Solo se pueden domiciliar facturas emitidas',422);
    if(!in_array($d['estado']??'', ['Pendiente','Vencida'], true)) fail('La factura está '.($d['estado']??''),422);
    /* P1 (auditoría 67309ac): no regenerar tras el envío
       (igual que en remesas: una segunda presentación
       podría duplicar el cobro). Solo como operación
       excepcional con el motivo. */
    $motivo='';
    $histPrev=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[];
    $lastPrev=$histPrev?end($histPrev):null;
    if($lastPrev&&($lastPrev['estado']??'')==='enviado'&&empty($in['excepcional'])) fail('SEPA_YA_ENVIADO: la última generación ya se marcó como enviada al banco (mensaje '.($lastPrev['msgid']??'—').'). Regenerar crearía una segunda presentación y podría duplicar el cobro. Solo regenera si el banco confirma que la anterior no se tramitó, con la regeneración excepcional y el motivo.',422);
    if(!empty($in['excepcional'])){
      $motivo=trim((string)($in['motivo']??''));
      if(mb_strlen($motivo,'UTF-8')<10) fail('La regeneración excepcional requiere el motivo (qué pasó con el envío anterior: cancelación bancaria, incidencia, etc.)',422);
      $inc=is_array($d['sepa_incidencias']??null)?$d['sepa_incidencias']:[];
      $inc[]=['fecha'=>date('Y-m-d H:i:s'),'usuario'=>(string)($u['email']??('Usuario '.(int)($u['id']??0))),'generacion_anterior'=>$lastPrev['gen']??null,'msgid_anterior'=>$lastPrev['msgid']??'','motivo'=>$motivo];
      $d['sepa_incidencias']=$inc;
    }
    /* P1 (idempotencia): igual que en remesas, no regenerar sin operación explícita. */
    if(!empty($d['sepa_fichero'])&&empty($in['regenerar'])) fail('SEPA_YA_GENERADO: la factura ya tiene un fichero SEPA generado ('.($d['sepa_fichero']??'').', mensaje '.($d['sepa_msgid']??'—').', '.($d['sepa_fecha']??'').'). Para regenerarlo, usa la regeneración explícita.',422);
    $s=rec_get('socios',(int)($d['socio_id']??0)); if(!$s) fail('La factura no tiene socio con mandato SEPA',422);
    $m=sepa_preparar_deudor($s['data'],(int)$s['id']);
    $num=(string)($d['serie']??'').(string)($d['numero']??'');
    $tx=[['amend'=>$m['amend']??null,'mandato'=>$m['mandato'],'fecha'=>$m['fecha'],'primer'=>$m['primer'],'esquema'=>$m['esquema'],'nombre'=>trim((string)($s['data']['nombre']??'').' '.(string)($s['data']['apellidos']??'')),'iban'=>$m['iban'],'bic'=>$m['bic'],'importe'=>(float)($d['total']??0),'concepto'=>'Factura '.$num]];
    /* P1 (auditoría del commit 3d9a7ce): la fecha de cobro es la que elige el
       usuario junto al botón (fecha_cobro, hoy por defecto), NO la fecha de
       emisión de la factura: una factura emitida hace días no podría generar
       su XML si se usara su fecha de emisión, porque el generador rechaza
       fechas pasadas. Se valida y se guarda (sepa_fecha_cobro). */
    $fc=(string)($in['fecha_cobro']??''); if($fc==='') $fc=date('Y-m-d');
    $dtfc=DateTime::createFromFormat('Y-m-d',$fc); if(!$dtfc||$dtfc->format('Y-m-d')!==$fc) fail('Fecha de cobro no válida (AAAA-MM-DD)',422);
    if($fc<date('Y-m-d')) fail('La fecha de cobro ('.$fc.') es anterior a hoy; elige hoy o una fecha futura',422);
    $em=(string)($d['fecha']??''); if($em!==''&&$fc<$em) fail('La fecha de cobro ('.$fc.') es anterior a la fecha de emisión de la factura ('.$em.')',422);
    /* Política de regeneración: igual que en remesas (ver a_remesa_sepa):
       cada regeneración es una presentación nueva con identificadores
       distintos (F7, F7-G2, F7-G3…). Sube al banco solo el último. */
    $prev=(int)($d['sepa_generacion']??0); if(!$prev&&!empty($d['sepa_fichero'])) $prev=1; $gen=$prev+1;
    $base='F'.$fid.($gen>1?'-G'.$gen:'');
    /* MsgId único por generación (igual que en remesas:
       generación + 8 bytes aleatorios, 64 bits). */
    $msgId='GG-F'.$fid.($gen>1?'-G'.$gen:'').'-'.bin2hex(random_bytes(8)); $xml=sepa_pain008($ac,$tx,$msgId,$fc,$base);
    $fn='sepa-factura-'.$fid.($gen>1?'-G'.$gen:'').'-'.date('Y-m-d').'.xml'; $d['sepa_fichero']=$fn; $d['sepa_msgid']=$msgId; $d['sepa_fecha']=date('Y-m-d'); $d['sepa_generacion']=$gen; $d['sepa_fecha_cobro']=$fc; $d['sepa_mandato_huella']=$m['huella'];
    $hist=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[]; foreach($hist as &$h){ if(($h['estado']??'')==='generado') $h['estado']='sustituido'; } unset($h);
    $hist[]=['gen'=>$gen,'fecha'=>date('Y-m-d H:i:s'),'usuario'=>(string)($u['email']??('Usuario '.(int)($u['id']??0))),'msgid'=>$msgId,'fichero'=>$fn,'sha256'=>hash('sha256',$xml),'xml'=>$xml,'estado'=>'generado']; $d['sepa_historial']=$hist;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'facturas',$fid]);
    audit('factura_sepa','facturas',$fid,['fichero'=>$fn,'regenerar'=>!empty($in['regenerar']),'msgid'=>$msgId,'fecha_cobro'=>$fc,'generacion'=>$gen,'sha256'=>hash('sha256',$xml),'excepcional'=>!empty($in['excepcional']),'motivo'=>$motivo],$u);
    return ['fichero'=>$fn,'xml'=>$xml,'recibos'=>1];
  });
}
function a_remesa_cobrar(array $in,array $u){
  need($u,PRIV);
  $rid=(int)($in['id']??0); if(!$rid) fail('Remesa no indicada',422);
  return tx(function() use($rid,$u){
    $rem=rec_get('remesas',$rid); if(!$rem) fail('Remesa no encontrada',404);
    $d=$rem['data']; $d['estado']=sepa_remesa_estado($d); if(in_array($d['estado']??'', ['Cobrada','Devuelta','Anulada'], true)) fail('La remesa ya está cerrada',422);
    /* P1 (auditoría 67309ac): solo se cobra una remesa
       Enviada cuya última generación está marcada como
       enviada al banco, salvo cobro manual explícito (auditado). */
    $manual=!empty($in['manual']);
    /* FINAL4 (SEPA-05): el cobro manual exige motivo y queda distinguido
       del bancario en la remesa y la auditoría. */
    $motivoCobro=trim((string)($in['motivo']??''));
    if($manual&&$motivoCobro==='') fail('El cobro manual de una remesa exige un motivo (confirmación del banco, extracto, incidencia, etc.)',422);
    if(!$manual){
      if(($d['estado']??'')!=='Enviada') fail('La remesa debe estar Enviada para marcarla cobrada (genera el fichero SEPA y márcalo como enviado, o usa el cobro manual explícito)',422);
      $histCob=is_array($d['sepa_historial']??null)?$d['sepa_historial']:[];
      $lastCob=$histCob?end($histCob):null;
      if(!$lastCob||($lastCob['estado']??'')!=='enviado') fail('La última generación SEPA debe estar marcada como enviada al banco para marcar la remesa cobrada',422);
    }
    $n=0; $total=0.0; $totalMov=0.0; $today=date('Y-m-d'); $sids=[]; $idsMov=[]; $cobroFact=[];
    foreach(rec_all('pagos') as $r){ $x=$r['data']; if((int)($x['remesa_id']??0)!==$rid) continue; if(($x['estado']??'')!=='Pendiente') continue; $x['estado']='Pagado'; $x['fecha_pago']=$today; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($x),time(),'pagos',(int)$r['id']]); $n++; $total+=(float)($x['importe']??0); $sids[(int)($x['socio_id']??0)]=1;
      /* 2.6.1 TES-06: recibo facturado antes del cobro: entra en el
         movimiento de la remesa y se concilia en su factura. */
      $totalMov+=(float)($x['importe']??0); $idsMov[]=(int)$r['id'];
      if(!empty($x['factura_id'])) $cobroFact[(int)$x['factura_id']]=($cobroFact[(int)$x['factura_id']]??0)+(float)($x['importe']??0); }
    if($n===0) fail('La remesa no tiene recibos pendientes',422);
    /* Primer cobro real POR MANDATO: solo un cobro SEPA confirmado marca el mandato. Se guarda la huella en cada recibo para que una devolución posterior sepa qué mandato revertir. */
    foreach(rec_all('pagos') as $pp){ if((int)($pp['data']['remesa_id']??0)!==$rid) continue; if(($pp['data']['estado']??'')!=='Pagado') continue; $sid2=(int)($pp['data']['socio_id']??0); if(!$sid2) continue; $s2=rec_get('socios',$sid2); if(!$s2) continue; $h2=(string)($pp['data']['sepa_mandato_huella']??''); if($h2===''){ $esq2=strtoupper((string)($s2['data']['mandato_tipo']??'CORE')); $h2=sepa_mandato_huella($sid2,$s2['data'],$esq2); } $pd=$pp['data']; $pd['sepa_mandato_huella']=$h2; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($pd),time(),'pagos',(int)$pp['id']]); sepa_mandato_marcar($h2,true,$manual?'remesa_cobrar_manual':'remesa_cobrar_bancaria'); }
    $movId=insert_rec('economia',['tipo'=>'Ingreso','fecha'=>$today,'concepto'=>'Remesa '.($d['fecha']??'').' ('.$n.' recibos)','importe'=>round($totalMov,2),'cuenta_id'=>(int)($d['cuenta_id']??0),'metodo'=>'Transferencia','estado'=>'Confirmado','notas'=>'Cobro de remesa SEPA'.($cobroFact?' (incluye recibos facturados, conciliados en su factura)':'')],(int)$u['id']);
    foreach($idsMov as $pidMov){ $pr=rec_get('pagos',$pidMov); if($pr){ $pd2=$pr['data']; $pd2['economia_id']=$movId; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($pd2),time(),'pagos',$pidMov]); } }
    $facCobradas=remesa_cobro_conciliar_facturas($cobroFact,(int)$u['id']);
    $d['estado']='Cobrada'; $d['total']=round($total,2); $d['economia_id']=$movId; $d['fecha_cobro']=$today; $d['sepa_cobro_origen']=$manual?'manual':'bancaria'; if($manual) $d['sepa_cobro_motivo']=$motivoCobro;
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'remesas',$rid]);
    audit('remesa_cobrar','remesas',$rid,['recibos'=>$n,'total'=>$total,'facturas_conciliadas'=>$facCobradas,'manual'=>$manual,'origen'=>$manual?'manual':'bancaria','motivo'=>$manual?$motivoCobro:''],$u);
    return ['ok'=>true,'recibos'=>$n,'total'=>round($total,2)];
  });
}
/* P1 auditoría: devolución de una remesa cobrada (el banco la devuelve o la rechaza).
   El cobro no llegó, así que se revierte todo lo que hizo el cobro: los recibos
   vuelven a Pendiente SIN remesa (si no, a_remesa_crear los ignoraría para siempre),
   se borra el movimiento de ingreso (queda constancia en auditoría con su id) y el
   flag sepa_primer_cobro se revierte para los mandatos que ya no tienen ningún
   cobro confirmado (otra remesa cobrada con recibos pagados, o una factura
   pagada con SEPA). La remesa queda en estado Devuelta (cerrada). */

/* 2.6.1 TES-03: al devolver recibos facturados, la factura no
   puede seguir Pagada ni contabilizada por un cobro devuelto.
   $dev: lista de ['factura_id'=>,'importe'=>,'contabilizado'=>bool]
   contabilizado = el cobro estaba en el movimiento de la remesa
   (recibo con economia_id), luego forma parte de cobro_previo. */
/* 2.6.1 TES-06/TES-07: conciliacion al cobrar remesa. */
function remesa_cobro_conciliar_facturas(array $porFactura,int $uid):array{
  $afectadas=[];
  foreach($porFactura as $fid=>$importe){
    $f=rec_get('facturas',(int)$fid); if(!$f) fail('La factura '.(int)$fid.' de un recibo de la remesa ya no existe',422);
    $fd=$f['data'];
    if(($fd['estado']??'')==='Anulada') fail('Un recibo de la remesa esta facturado en una factura Anulada: revisalo antes de cobrar',422);
    if(($fd['estado']??'')==='Pagada') fail('La factura '.($fd['serie']??'').'/'.($fd['numero']??'').' ya esta Pagada y un recibo suyo sigue pendiente en esta remesa: no se cobra dos veces. Revisa el recibo y la factura antes de cobrar la remesa.',422);
    $nuevo=round((float)($fd['cobro_previo_importe']??0)+(float)$importe,2);
    if($nuevo>round((float)($fd['total']??0),2)+0.005) fail('El cobro de la remesa superaria el total de la factura '.($fd['serie']??'').'/'.($fd['numero']??'').': revisa recibos y cobros previos',422);
    $fd['cobro_previo_importe']=$nuevo;
    if($nuevo>=round((float)($fd['total']??0),2)-0.005) $fd['estado']='Pagada';
    $fd['notas']=trim((string)($fd['notas']??'')."\n".'Cobro de remesa '.date('Y-m-d').': '.number_format((float)$importe,2,',','.').' EUR de recibos facturados conciliados.');
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($fd),time(),'facturas',(int)$fid]);
    factura_sincronizar_movimiento($fd,(int)$fid,$uid);
    $afectadas[]=(int)$fid;
  }
  return $afectadas;
}
function remesa_devolucion_conciliar_facturas(array $dev,int $uid):array{
  $porFactura=[];
  foreach($dev as $x){ $fid=(int)($x['factura_id']??0); if(!$fid) continue;
    if(!isset($porFactura[$fid])) $porFactura[$fid]=['importe'=>0.0,'contabilizado'=>0.0];
    $porFactura[$fid]['importe']+=(float)($x['importe']??0);
    if(!empty($x['contabilizado'])) $porFactura[$fid]['contabilizado']+=(float)($x['importe']??0); }
  $afectadas=[];
  foreach($porFactura as $fid=>$sum){
    $f=rec_get('facturas',$fid); if(!$f) continue; $fd=$f['data'];
    if(($fd['estado']??'')==='Anulada') continue;
    $fd['cobro_previo_importe']=max(0,round((float)($fd['cobro_previo_importe']??0)-$sum['contabilizado'],2));
    if(($fd['estado']??'')==='Pagada'&&$sum['contabilizado']>0&&$fd['cobro_previo_importe']<round((float)($fd['total']??0),2)-0.005) $fd['estado']='Pendiente';
    $fd['notas']=trim((string)($fd['notas']??'')."\n".'Devolucion de remesa '.date('Y-m-d').': '.number_format($sum['importe'],2,',','.').' EUR de recibos devueltos; la factura vuelve a Pendiente.');
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($fd),time(),'facturas',$fid]);
    factura_sincronizar_movimiento($fd,$fid,$uid);
    $afectadas[]=$fid;
  }
  return $afectadas;
}
function a_remesa_devolver(array $in,array $u){   need($u,PRIV);
  $rid=(int)($in['id']??0); if(!$rid) fail('Remesa no indicada',422);
  return tx(function() use($rid,$u){
    $rem=rec_get('remesas',$rid); if(!$rem) fail('Remesa no encontrada',404);
    $d=$rem['data']; if(($d['estado']??'')!=='Cobrada') fail('Solo se puede devolver una remesa cobrada',422);
    $n=0; $total=0.0; $sids=[]; $huellasDev=[]; $devFact=[];
    foreach(rec_all('pagos') as $r){ $x=$r['data']; if((int)($x['remesa_id']??0)!==$rid) continue; if(($x['estado']??'')!=='Pagado') continue; if(!empty($x['factura_id'])) $devFact[]=['factura_id'=>(int)$x['factura_id'],'importe'=>(float)($x['importe']??0),'contabilizado'=>!empty($x['economia_id'])]; if(!empty($x['sepa_mandato_huella'])) $huellasDev[(int)($x['socio_id']??0)]=(string)$x['sepa_mandato_huella']; $x['estado']='Devuelto'; unset($x['fecha_pago']); unset($x['remesa_id']); unset($x['economia_id']); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($x),time(),'pagos',(int)$r['id']]); $n++; $total+=(float)($x['importe']??0); $sids[(int)($x['socio_id']??0)]=1; }
    $movId=(int)($d['economia_id']??0); $movBorrado=false;
    if($movId){ $m=rec_get('economia',$movId); if($m){ q('UPDATE records SET deleted_at=?,version=version+1,updated_at=? WHERE col=? AND id=? AND deleted_at IS NULL',[time(),time(),'economia',$movId]); $movBorrado=true; } }
    foreach(array_keys($sids) as $sid){ if(!$sid) continue; $sigue=false;
      foreach(rec_all('remesas') as $rr){ if((int)$rr['id']===$rid) continue; if(($rr['data']['estado']??'')!=='Cobrada') continue;
        foreach(rec_all('pagos') as $pp){ if((int)($pp['data']['remesa_id']??0)===(int)$rr['id']&&(int)($pp['data']['socio_id']??0)===$sid&&($pp['data']['estado']??'')==='Pagado'){ $sigue=true; break 2; } } }
      if(!$sigue) foreach(rec_all('facturas') as $ff){ if((int)($ff['data']['socio_id']??0)===$sid&&($ff['data']['estado']??'')==='Pagada'&&!empty($ff['data']['sepa_fichero'])){ $sigue=true; break; } }
      if(!$sigue){ $s=rec_get('socios',$sid); if($s&&!empty($s['data']['sepa_primer_cobro'])){ $sd=$s['data']; unset($sd['sepa_primer_cobro']); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($sd),time(),'socios',$sid]); } } $h2=$huellasDev[$sid]??''; if($h2===''){ $s2=rec_get('socios',$sid); if($s2) $h2=sepa_mandato_huella($sid,$s2['data'],strtoupper((string)($s2['data']['mandato_tipo']??'CORE'))); } if($h2!=='') sepa_mandato_revertir_si_sin_cobros($sid,$h2,$rid); }
    $facAfectadas=remesa_devolucion_conciliar_facturas($devFact,(int)$u['id']);
    $d['estado']='Devuelta';
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'remesas',$rid]);
    audit('remesa_devolver','remesas',$rid,['recibos'=>$n,'total'=>$total,'economia_borrado'=>$movBorrado,'economia_id'=>$movId,'facturas_conciliadas'=>$facAfectadas],$u);
    return ['ok'=>true,'recibos'=>$n,'total'=>round($total,2),'economia_borrado'=>$movBorrado,'facturas_conciliadas'=>$facAfectadas];
  }); }
/* Devolución parcial de una remesa cobrada: solo los recibos elegidos
   vuelven a Pendiente y se desvinculan de la remesa; los demás quedan
   pagados. Como parte de la remesa sigue cobrada, el ingreso original NO
   se borra: se crea un movimiento compensatorio de Gasto por el total
   devuelto. Si no queda ningún recibo pagado, la remesa pasa a Devuelta.
   El flag sepa_primer_cobro se revierte con la misma regla que la
   devolución total. */
function a_remesa_devolver_parcial(array $in,array $u){
  need($u,PRIV);
  $rid=(int)($in['id']??0); if(!$rid) fail('Remesa no indicada',422);
  $pids=(array)($in['pagos']??[]);
  if(!$pids) fail('Indica los recibos a devolver',422);
  return tx(function() use($rid,$pids,$u){
    $rem=rec_get('remesas',$rid); if(!$rem) fail('Remesa no encontrada',404);
    $d=$rem['data']; $d['estado']=sepa_remesa_estado($d);
    if($d['estado']!=='Cobrada') fail('Solo se devuelven recibos de una remesa cobrada',422);
    $n=0; $total=0.0; $totalComp=0.0; $sids=[]; $devueltos=[]; $huellasDev=[]; $devFact=[];
    foreach($pids as $pid){
      $pr=rec_get('pagos',(int)$pid); if(!$pr) fail('Recibo '.(int)$pid.' no encontrado',404);
      $x=$pr['data'];
      if((int)($x['remesa_id']??0)!==$rid) fail('El recibo '.(int)$pid.' no pertenece a esta remesa',422);
      if(($x['estado']??'')!=='Pagado') fail('El recibo '.(int)$pid.' no está pagado',422);
      if(!empty($x['sepa_mandato_huella'])) $huellasDev[(int)($x['socio_id']??0)]=(string)$x['sepa_mandato_huella'];
      if(!empty($x['factura_id'])) $devFact[]=['factura_id'=>(int)$x['factura_id'],'importe'=>(float)($x['importe']??0),'contabilizado'=>!empty($x['economia_id'])];
      if(empty($x['factura_id'])||!empty($x['economia_id'])) $totalComp+=(float)($x['importe']??0);
      $x['estado']='Devuelto'; unset($x['fecha_pago']); unset($x['remesa_id']); unset($x['economia_id']);
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($x),time(),'pagos',(int)$pid]);
      $n++; $total+=(float)($x['importe']??0); $sids[(int)($x['socio_id']??0)]=1; $devueltos[]=(int)$pid;
    }
    $movId=null;
    if($totalComp>0) $movId=insert_rec('economia',['tipo'=>'Gasto','fecha'=>date('Y-m-d'),'concepto'=>'Devolución parcial de la remesa '.($d['sepa_fichero']??('nº '.$rid)).' ('.$n.' recibos)','importe'=>round($totalComp,2),'cuenta_id'=>(int)($d['cuenta_id']??0),'metodo'=>'Transferencia','estado'=>'Confirmado','notas'=>'Recibos devueltos: '.implode(',',$devueltos),'remesa_id'=>$rid],(int)$u['id']);
    foreach(array_keys($sids) as $sid){
      if(!$sid) continue; $sigue=false;
      foreach(rec_all('remesas') as $rr){
        if((int)$rr['id']===$rid) continue; if(($rr['data']['estado']??'')!=='Cobrada') continue;
        foreach(rec_all('pagos') as $pp){ if((int)($pp['data']['remesa_id']??0)===(int)$rr['id']&&(int)($pp['data']['socio_id']??0)===$sid&&($pp['data']['estado']??'')==='Pagado'){ $sigue=true; break 2; } }
      }
      if(!$sigue) foreach(rec_all('facturas') as $ff){ if((int)($ff['data']['socio_id']??0)===$sid&&($ff['data']['estado']??'')==='Pagada'&&!empty($ff['data']['sepa_fichero'])){ $sigue=true; break; } }
      if(!$sigue){ $s=rec_get('socios',$sid); if($s&&!empty($s['data']['sepa_primer_cobro'])){ $sd=$s['data']; unset($sd['sepa_primer_cobro']); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($sd),time(),'socios',$sid]); } } $h2=$huellasDev[$sid]??''; if($h2===''){ $s2=rec_get('socios',$sid); if($s2) $h2=sepa_mandato_huella($sid,$s2['data'],strtoupper((string)($s2['data']['mandato_tipo']??'CORE'))); } if($h2!=='') sepa_mandato_revertir_si_sin_cobros($sid,$h2,$rid);
    }
    $dev=is_array($d['sepa_devoluciones']??null)?$d['sepa_devoluciones']:[];
    $facAfectadas=remesa_devolucion_conciliar_facturas($devFact,(int)$u['id']);
    $dev[]=['fecha'=>date('Y-m-d H:i:s'),'usuario'=>(string)($u['email']??('Usuario '.(int)($u['id']??0))),'pagos'=>$devueltos,'total'=>round($total,2),'economia_id'=>$movId,'facturas_conciliadas'=>$facAfectadas];
    $d['sepa_devoluciones']=$dev;
    $quedan=false;
    foreach(rec_all('pagos') as $r){ if((int)($r['data']['remesa_id']??0)===$rid&&($r['data']['estado']??'')==='Pagado'){ $quedan=true; break; } }
    if(!$quedan) $d['estado']='Devuelta';
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'remesas',$rid]);
    audit('remesa_devolver_parcial','remesas',$rid,['recibos'=>$n,'total'=>round($total,2),'pagos'=>$devueltos,'economia_id'=>$movId,'facturas_conciliadas'=>$facAfectadas],$u);
    return ['ok'=>true,'recibos'=>$n,'total'=>round($total,2),'estado'=>$d['estado'],'facturas_conciliadas'=>$facAfectadas];
  });
}
function a_remesa_anular(array $in,array $u){
  need($u,PRIV);
  $rid=(int)($in['id']??0); if(!$rid) fail('Remesa no indicada',422);
  return tx(function() use($rid,$u){
    $rem=rec_get('remesas',$rid); if(!$rem) fail('Remesa no encontrada',404);
    $d=$rem['data']; if(in_array($d['estado']??'', ['Cobrada','Devuelta','Anulada'], true)) fail('La remesa ya está cerrada',422);
    foreach(rec_all('pagos') as $r){ $x=$r['data']; if((int)($x['remesa_id']??0)!==$rid) continue; unset($x['remesa_id']); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($x),time(),'pagos',(int)$r['id']]); }
    $d['estado']='Anulada';
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'remesas',$rid]);
    audit('remesa_anular','remesas',$rid,[],$u);
    return ['ok'=>true];
  });
}
function a_certificados_generar(array $in,array $u){
  need($u,PRIV);
  $anio=(int)($in['anio']??date('Y')); if($anio<2000||$anio>2100) fail('Año no válido',422);
  return tx(function() use($anio,$u){
    $n=0; $total=0.0; $today=date('Y-m-d');
    foreach(rec_all('donativos') as $r){
      $x=$r['data'];
      if(($x['estado']??'')!=='Recibido') continue;
      if(substr((string)($x['fecha']??''),0,4)!==(string)$anio) continue;
      if(!empty($x['certificado'])) continue;
      $x['certificado']=true; $x['certificado_fecha']=$today;
      /* Correlativo por año sin huecos: misma secuencia que hook() (certAAAA). */
      if(empty($x['num_certificado'])) $x['num_certificado']=$anio.'-'.str_pad((string)next_id('cert'.$anio),4,'0',STR_PAD_LEFT);
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($x),time(),'donativos',(int)$r['id']]);
      $n++; $total+=(float)($x['importe']??0);
    }
    audit('certificados_generar','donativos',null,['anio'=>$anio,'count'=>$n,'total'=>$total],$u);
    return ['ok'=>true,'anio'=>$anio,'count'=>$n,'total'=>round($total,2)];
  });
}
function a_cuotas_generar(array $in,array $u){
  need($u,PRIV); $y=(int)($in['anio']??date('Y')); if($y<2000||$y>2100) fail('Año no válido',422); $con='Cuota socio '.$y;
  return tx(function() use($y,$con,$u){
    $have=[]; foreach(rec_all('pagos') as $r){ $x=$r['data']; if(($x['concepto']??'')===$con&&($x['estado']??'')!=='Anulado') $have[(int)$x['socio_id']]=1; }
    $c=0; $s=0;
    foreach(rec_all('socios') as $r){ $x=$r['data'];
      if(($x['estado']??'')!=='Alta'||($x['periodicidad']??'Anual')!=='Anual'||empty($x['cuota'])) continue;
      if(isset($have[$r['id']])){ $s++; continue; }
      insert_rec('pagos',['socio_id'=>$r['id'],'concepto'=>$con,'anio'=>$y,'importe'=>(float)$x['cuota'],'estado'=>'Pendiente','vencimiento'=>$y.'-03-31'],(int)$u['id']); $c++;
    }
    audit('cuotas_generar','pagos',null,['anio'=>$y,'creadas'=>$c,'omitidas'=>$s],$u);
    return ['creadas'=>$c,'omitidas'=>$s];
  });
}
function a_importar_socios(array $in,array $u){
  need($u,PRIV); $rows=$in['rows']??null; if(!is_array($rows)||count($rows)<1||count($rows)>1000) fail('Envía entre 1 y 1000 filas',422);
  $S=schema()['socios']; $errs=[]; $ok=[]; $seenD=[]; $seenE=[]; $today=date('Y-m-d');
  foreach(rec_all('socios') as $r){ if(!empty($r['data']['dni'])) $seenD[$r['data']['dni']]=1; if(!empty($r['data']['email'])) $seenE[$r['data']['email']]=1; }
  foreach($rows as $i=>$row){
    if(!is_array($row)){ $errs[]=['fila'=>$i+1,'error'=>'Fila no válida']; continue; }
    try{
      $raw=['estado'=>'Alta','periodicidad'=>'Anual','tipo_deudor'=>'Persona'];
      foreach(['nombre','apellidos','dni','email','telefono','direccion','cp','poblacion','fecha_alta','cuota','tipo_deudor','iban','bic','mandato_ref','mandato_fecha','mandato_tipo'] as $k) if(isset($row[$k])) $raw[$k]=$row[$k];
      /* El CSV es texto libre: 'empresa', 'EMPRESA' o 'Empresa' valen.
         Un valor que no sea Persona/Empresa lo rechaza build_data. */
      $raw['tipo_deudor']=ucfirst(strtolower(trim((string)($raw['tipo_deudor']??'Persona'))));
      $raw['consentimiento']=in_array(strtolower(trim((string)($row['consentimiento']??''))),['1','si','sí','true','x'],true);
      /* Domiciliación SEPA del CSV: 'domiciliacion' = sí/no en texto
         texto libre. Un mandato sin IBAN no vale (la remesa lo
         rechazaría después); un IBAN inválido se rechaza ya aquí.
         El IBAN se cifra antes de guardar (insert_rec no pasa por
         el hook que lo cifraría en el alta manual). */
      $raw['domiciliacion']=in_array(strtolower(trim((string)($row['domiciliacion']??''))),['1','si','sí','true','x'],true);
      if(!empty($raw['domiciliacion'])&&empty($raw['iban'])) fail('Domiciliación sin IBAN',422);
      if(!empty($raw['iban'])){
        $raw['iban']=sepa_normalizar_iban((string)$raw['iban']);
        if(!sepa_validar_iban($raw['iban'])) fail('IBAN no válido',422);
      }
      if(!empty($raw['mandato_tipo'])){
        $raw['mandato_tipo']=strtoupper(trim((string)$raw['mandato_tipo']));
        if(!in_array($raw['mandato_tipo'],['CORE','B2B'],true)) fail('Tipo de mandato no válido (CORE/B2B)',422);
        if($raw['mandato_tipo']==='B2B'&&($raw['tipo_deudor']??'Persona')!=='Empresa') fail('El mandato B2B exige tipo de deudor Empresa',422);
      }
      if(!empty($raw['mandato_tipo'])&&empty($raw['mandato_ref'])) fail('El mandato SEPA necesita la referencia',422);
      $d=build_data($S,$raw);
      if(!empty($d['dni'])){ if(isset($seenD[$d['dni']])) fail('DNI/NIE/CIF duplicado',409); $seenD[$d['dni']]=1; }
      if(!empty($d['email'])){ if(isset($seenE[$d['email']])) fail('Email duplicado',409); $seenE[$d['email']]=1; }
      if(!empty($d['consentimiento'])) $d['consentimiento_fecha']=$today;
      if(!empty($d['iban'])) $d['iban']=iban_cifrar(sepa_normalizar_iban((string)$d['iban']));
      $ok[]=$d;
    }catch(ApiError $e){ $errs[]=['fila'=>$i+1,'error'=>$e->getMessage()]; }
  }
  $n=0;
  if(empty($in['dry'])&&(!$errs||!empty($in['omitir_errores']))){
    tx(function() use($ok,$u,&$n){ foreach($ok as $d){ insert_rec('socios',$d,(int)$u['id']); $n++; } audit('importar_socios','socios',null,['n'=>$n],$u); });
  }
  return ['validas'=>count($ok),'importados'=>$n,'errores'=>$errs];
}
/* Proyección RGPD para la exportación: solo salen los datos propios del socio.
   Nunca el email del voluntario (dato de un tercero) ni el objetivo, la
   frecuencia o los resúmenes (información interna / de seguimiento).
   Se aplica también al Admin: la exportación es un documento para la
   persona interesada; en la interfaz el Admin sigue viendo el registro
   completo. */
/* ===== 17. RGPD ===== */

function gdpr_project(string $col,array $r):array{
  $allow=['acompanamientos'=>['fecha_inicio','estado'],'acompanamiento_sesiones'=>['fecha','duracion_min','horas']];
  return array_intersect_key($r['data'],array_flip($allow[$col]??[]));
}
function a_socio_export(array $in,array $u){
  $id=(int)($in['id']??0); $r=rec_get('socios',$id); if(!$r) fail('Socio no encontrado',404);
  if(!is_priv($u)&&!is_own('socios',$r,$u)) fail('No tienes permiso',403);
  $em=strtolower((string)($r['data']['email']??'')); $o=['generado'=>date('c'),'socio'=>project('socios',$r,$u),'pagos'=>[],'asistencias'=>[],'reservas'=>[],'lista_espera'=>[],'donativos'=>[],'acompanamientos'=>[],'sesiones'=>[]];
  foreach(rec_all('pagos') as $x) if((int)($x['data']['socio_id']??0)===$id) $o['pagos'][]=project('pagos',$x,$u);
  foreach(rec_all('asistencias') as $x) if((int)($x['data']['socio_id']??0)===$id) $o['asistencias'][]=project('asistencias',$x,$u);
  foreach(rec_all('acompanamientos') as $x) if((int)($x['data']['socio_id']??0)===$id){ $o['acompanamientos'][]=gdpr_project('acompanamientos',$x);
    foreach(rec_all('acompanamiento_sesiones') as $s) if((int)($s['data']['acompanamiento_id']??0)===$x['id']) $o['sesiones'][]=gdpr_project('acompanamiento_sesiones',$s); }
  if($em!==''){
    foreach(rec_all('reservas') as $x) if(strtolower((string)($x['data']['email']??''))===$em) $o['reservas'][]=project('reservas',$x,$u);
    foreach(rec_all('lista_espera') as $x) if(strtolower((string)($x['data']['email']??''))===$em) $o['lista_espera'][]=project('lista_espera',$x,$u);
    foreach(rec_all('donativos') as $x) if(strtolower((string)($x['data']['donante_email']??''))===$em) $o['donativos'][]=project('donativos',$x,$u);
  }
  audit('socio_export','socios',$id,null,$u); return ['export'=>$o];
}
/* Detección de socios huérfanos: referencias vivas a un id de socio sin
   ficha viva. Las colecciones a revisar salen del esquema (todo campo
   ref/refs a socios), no de una lista a mano: es un control de integridad
   sobre todas las referencias, no la política de borrado de
   refs_historicas(), que solo decide qué se conserva al borrar. Incluye asistencias, pagos y
   economia (las históricas que sí guardan socio_id) y también facturas,
   voluntarios, pertenencias, acompanamientos, lista_espera, proveedores,
   notificaciones, documentos y users.socio_id, por si la ficha nunca
   existió o se perdió fuera del borrado normal. */
/* Primer valor no vacío tras trim(): ?? no basta, porque una cadena
   vacía en la primera fuente taparía el dato bueno de la siguiente. */
function primer_no_vacio(array $vals):string{
  foreach($vals as $v){ $s=trim((string)($v??'')); if($s!=='') return $s; }
  return '';
}
/* Datos para reconstruir una ficha provisional a partir de TODAS las
   muestras (voluntarios, facturas, users), no de una sola: si las fuentes
   coinciden se usa el valor; si se contradicen en nombre, email, DNI o
   teléfono, el campo queda vacío y la discrepancia se devuelve para
   enseñarla en la vista previa y anotarla en la ficha. Nunca se elige
   automáticamente entre datos contradictorios. */
function huerfano_datos(array $muestraSid):array{
  /* Cada candidato lleva su fuente para poder registrar en notas y
     auditoría qué campos discrepan y de dónde salen, sin duplicar los
     valores personales (minimización de datos). Los valores solo se
     enseñan en la vista previa al Admin que va a confirmar. */
  $candidatos=['nombre'=>[],'email'=>[],'dni'=>[],'telefono'=>[]];
  foreach($muestraSid['voluntarios']??[] as $v){
    $candidatos['nombre'][]=[trim(trim((string)($v['nombre']??'')).' '.trim((string)($v['apellidos']??''))),'voluntarios'];
    $candidatos['email'][]=[$v['email']??'','voluntarios']; $candidatos['dni'][]=[$v['dni']??'','voluntarios']; $candidatos['telefono'][]=[$v['telefono']??'','voluntarios'];
  }
  foreach($muestraSid['facturas']??[] as $fa){
    $candidatos['nombre'][]=[$fa['cliente_nombre']??'','facturas']; $candidatos['dni'][]=[$fa['cliente_dni']??'','facturas'];
  }
  foreach($muestraSid['users']??[] as $us){
    $candidatos['nombre'][]=[$us['nombre']??'','users']; $candidatos['email'][]=[$us['email']??'','users'];
  }
  $datos=[]; $discrepancias=[]; $discFuentes=[];
  foreach($candidatos as $campo=>$vals){
    $unicos=[]; $fuentesCampo=[];
    foreach($vals as [$v,$fuente]){ $s=trim((string)($v??'')); if($s!==''){ $unicos[mb_strtolower($s)]=$s; $fuentesCampo[$fuente]=true; } }
    if(count($unicos)>1){ $discrepancias[$campo]=array_values($unicos); $discFuentes[$campo]=array_keys($fuentesCampo); $datos[$campo]=''; }
    else $datos[$campo]=primer_no_vacio(array_values($unicos));
  }
  return ['datos'=>$datos,'discrepancias'=>$discrepancias,'discrepancias_fuentes'=>$discFuentes];
}
function socios_huerfanos_detectar():array{
  $vivos=[]; foreach(qa("SELECT id FROM records WHERE col='socios' AND deleted_at IS NULL") as $r) $vivos[(int)$r['id']]=true;
  $papelera=[]; foreach(qa("SELECT id FROM records WHERE col='socios' AND deleted_at IS NOT NULL") as $r) $papelera[(int)$r['id']]=true;
  $fuentes=[]; $muestra=[];
  $add=function(int $sid,string $col,?array $d=null) use(&$fuentes,&$muestra,$vivos){
    if($sid<=0||isset($vivos[$sid])) return;
    $fuentes[$sid][$col]=($fuentes[$sid][$col]??0)+1;
    if($d!==null) $muestra[$sid][$col][]=$d;
  };
  foreach(schema() as $col=>$def){
    if($col==='socios') continue;
    foreach($def['f'] as $field=>$sp){
      if(($sp['c']??'')!=='socios') continue;
      $t=$sp['t']??''; if($t!=='ref'&&$t!=='refs') continue;
      /* Prefiltro LIKE para no decodificar la colección entera; el campo
         exacto se comprueba al decodificar. */
      foreach(qa('SELECT data FROM records WHERE col=? AND deleted_at IS NULL AND data LIKE ?',[$col,'%"'.$field.'":%']) as $r){
        $d=jd($r['data']??''); if(!is_array($d)) continue;
        $vals=$t==='refs'?(array)($d[$field]??[]):[$d[$field]??null];
        foreach($vals as $v) $add((int)$v,$col,in_array($col,['voluntarios','facturas'],true)?$d:null);
      }
    }
  }
  foreach(qa('SELECT data FROM records WHERE col=? AND deleted_at IS NULL AND data LIKE ?',['documentos','%"entidad":"Socio"%']) as $r){
    $d=jd($r['data']??''); if(is_array($d)&&($d['entidad']??'')==='Socio') $add((int)($d['entidad_id']??0),'documentos');
  }
  foreach(qa('SELECT nombre,email,socio_id FROM users WHERE socio_id IS NOT NULL') as $uu)
    $add((int)$uu['socio_id'],'users',['nombre'=>$uu['nombre']??'','email'=>$uu['email']??'']);
  $out=[];
  foreach($fuentes as $sid=>$f){
    $enPapelera=isset($papelera[$sid]);
    $nombre=''; $estadoAntes=null;
    if($enPapelera){
      $sr=rec_get('socios',$sid,true);
      if($sr){ $nombre=trim(($sr['data']['nombre']??'').' '.($sr['data']['apellidos']??'')); $estadoAntes=$sr['data']['estado']??null; }
    }
    /* En papelera se restaura la ficha original con restore_record():
       no se reconstruye nada, así que no se calculan datos ni
       discrepancias, para no enseñar falsas advertencias. */
    $hd=$enPapelera
      ?['datos'=>['nombre'=>'','email'=>'','dni'=>'','telefono'=>''],'discrepancias'=>[],'discrepancias_fuentes'=>[]]
      :huerfano_datos($muestra[$sid]??[]);
    if($nombre==='') $nombre=$hd['datos']['nombre'];
    $out[]=['id'=>$sid,'via'=>$enPapelera?'papelera':'recreada','nombre'=>$nombre,'fuentes'=>$f,'estado_antes'=>$estadoAntes,
      'datos'=>$hd['datos'],'discrepancias'=>$hd['discrepancias'],'discrepancias_fuentes'=>$hd['discrepancias_fuentes']];
  }
  usort($out,fn($a,$b)=>$a['id']<=>$b['id']);
  return ['huerfanos'=>$out,'muestra'=>$muestra];
}
/* Recuperación de socios huérfanos en tres fases: vista previa (preview),
   confirmación explícita con reautenticación (confirmar + contraseña) y
   ejecución transaccional con auditoría detallada. Si la ficha está en la
   papelera se restaura con restore_record(), relaciones incluidas. Si no
   existe, se crea una ficha PROVISIONAL en Pendiente, sin fecha de alta,
   exenta y sin roles: recuperar la historia no reactiva a nadie; un Admin
   confirma estado, fecha de alta y periodicidad en la ficha. */
function a_socios_recuperar_huerfanos(array $in,array $u){
  need($u,['Admin']);
  $det=socios_huerfanos_detectar();
  $lista=$det['huerfanos'];
  if(!empty($in['preview'])){
    return ['preview'=>true,'total'=>count($lista),'detalle'=>array_map(fn($h)=>[
      'id'=>$h['id'],'via'=>$h['via'],'nombre'=>$h['nombre'],'fuentes'=>$h['fuentes'],
      'estado_antes'=>$h['estado_antes'],
      'estado_resultante'=>$h['via']==='papelera'?$h['estado_antes']:'Pendiente',
      'datos'=>$h['datos'],'discrepancias'=>$h['discrepancias'],'discrepancias_fuentes'=>$h['discrepancias_fuentes'],
    ],$lista)];
  }
  if(empty($in['confirmar']))
    fail('Esta acción ahora pide vista previa y confirmación con tu contraseña. Actualiza también index.html.',422);
  reauth($u,$in);
  if(isset($in['ids'])&&is_array($in['ids'])){
    $ids=array_map('intval',$in['ids']);
    $lista=array_values(array_filter($lista,fn($h)=>in_array($h['id'],$ids,true)));
  }
  return tx(function() use($lista,$det,$u){
    $detalle=[]; $detalleAudit=[];
    foreach($lista as $h){
      $sid=(int)$h['id'];
      /* Recomprobar dentro de la transacción: otra ejecución pudo
         recuperarlo ya (dos ejecuciones seguidas no duplican nada). */
      if(rec_get('socios',$sid)) continue;
      if($h['via']==='papelera'){
        $r=restore_record('socios',$sid,$u);
        $sr=rec_get('socios',$sid);
        $detalle[]=['id'=>$sid,'via'=>'papelera','nombre'=>$h['nombre'],'fuentes'=>$h['fuentes'],
          'estado_antes'=>$h['estado_antes'],'estado_despues'=>$sr['data']['estado']??null,
          'relaciones_restauradas'=>$r['relaciones_restauradas'],
          'relaciones_no_restauradas'=>$r['relaciones_no_restauradas']];
        /* Auditoría minimizada: ids, vía, fuentes, estados y nombres de
           campo; nunca nombre ni otros datos personales. */
        $detalleAudit[]=['id'=>$sid,'via'=>'papelera','fuentes'=>array_keys((array)$h['fuentes']),
          'estado_antes'=>$h['estado_antes'],'estado_despues'=>$sr['data']['estado']??null,'discrepancias'=>[]];
        continue;
      }
      $datos=$h['datos']; $disc=$h['discrepancias']; $discF=$h['discrepancias_fuentes']??[];
      $partes=preg_split('/\s+/',$datos['nombre'],2);
      $notaDisc='';
      /* Minimización: en la nota solo campos y fuentes, sin valores. */
      if($disc){ $notaDisc=' Datos contradictorios sin rellenar en: '.implode('; ',array_map(fn($k)=>$k.' (fuentes: '.implode(', ',$discF[$k]??[]).')',array_keys($disc))).'. Revisa las fuentes originales.'; }
      /* Validación con los tipos del esquema de socios antes de insertar:
         lo que no valida o ya está en otro socio vivo queda vacío y se
         anota solo el nombre del campo. */
      $S=schema()['socios']['f']; $notaVal='';
      $val=function(string $campo,$v) use($S,&$notaVal){
        if($v===null||$v==='') return '';
        try{ $r=vfield($S[$campo],$v); return $r===null?'':$r; }
        catch(Throwable $e){ $notaVal.=' Campo '.$campo.' no válido en las fuentes, sin rellenar.'; return ''; }
      };
      $nombreV=$val('nombre',$partes[0]??''); $apellidosV=$val('apellidos',$partes[1]??'');
      $emailV=$val('email',$datos['email']); $telefonoV=$val('telefono',$datos['telefono']); $dniV=$val('dni',$datos['dni']);
      foreach(rec_all('socios') as $otro){ if((int)$otro['id']===$sid) continue; $od=$otro['data'];
        if($emailV!==''&&strcasecmp((string)($od['email']??''),$emailV)===0){ $emailV=''; $notaVal.=' Campo email coincide con otra ficha, sin rellenar.'; }
        if($dniV!==''&&strtoupper(str_replace([' ','-'],'',(string)($od['dni']??'')))===$dniV){ $dniV=''; $notaVal.=' Campo dni coincide con otra ficha, sin rellenar.'; }
      }
      $d=['nombre'=>$nombreV!==''?$nombreV:'Socio recuperado',
          'apellidos'=>$apellidosV!==''?$apellidosV:'(pendiente de revisión)',
          'email'=>$emailV,'telefono'=>$telefonoV,'dni'=>$dniV,
          'estado'=>'Pendiente','fecha_alta'=>null,'periodicidad'=>'Exento','roles'=>[],
          'notas'=>'Ficha provisional recuperada automáticamente: existían referencias históricas a este id sin ficha de socio. Pendiente de revisión: confirma estado, fecha de alta y periodicidad.'.$notaDisc.$notaVal];
      q('INSERT INTO records(col,id,data,owner_id,version,created_at,updated_at,deleted_at) VALUES(?,?,?,?,1,?,?,NULL)',
        ['socios',$sid,je($d),(int)$u['id'],time(),time()]);
      q('INSERT OR IGNORE INTO seq(col,n) VALUES(?,0)',['socios']);
      q('UPDATE seq SET n=MAX(n,?) WHERE col=?',[$sid,'socios']);
      $detalle[]=['id'=>$sid,'via'=>'recreada','nombre'=>trim($d['nombre'].' '.$d['apellidos']),'fuentes'=>$h['fuentes'],
        'estado_antes'=>null,'estado_despues'=>'Pendiente','discrepancias'=>$discF];
      $detalleAudit[]=['id'=>$sid,'via'=>'recreada','fuentes'=>array_keys((array)$h['fuentes']),
        'estado_antes'=>null,'estado_despues'=>'Pendiente','discrepancias'=>array_keys($discF)];
    }
    if($detalle) audit('socios_recuperados','socios',null,['total'=>count($detalleAudit),'detalle'=>$detalleAudit],$u);
    return ['recuperados'=>count($detalle),'detalle'=>$detalle];
  });
}
function a_socio_anonimizar(array $in,array $u){
  need($u,['Admin']); reauth($u,$in); $id=(int)($in['id']??0);
  tx(function() use($id,$u){
    $r=rec_get('socios',$id); if(!$r) fail('Socio no encontrado',404); $old=$r['data']; $em=strtolower((string)($old['email']??''));
    /* No anonimizar la propia ficha: quien pide el borrado de sus datos no
       puede ser quien lo ejecuta (lo haría otro administrador). */
    if((int)($u['socio_id']??0)===$id) fail('No puedes anonimizar tu propia ficha de socio: pídelo a otro administrador',422);
    $d=['nombre'=>'Anonimizado','apellidos'=>'#'.$id,'estado'=>'Baja','fecha_baja'=>$old['fecha_baja']??date('Y-m-d'),'periodicidad'=>'Exento','consentimiento'=>false,'anonimizado'=>true];
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'socios',$id]);
    pertenencias_finalizar($id,null,$u);
    if($em!==''){
      foreach(['reservas','lista_espera'] as $col) foreach(rec_all($col) as $x){ if(strtolower((string)($x['data']['email']??''))!==$em) continue; $dd=$x['data']; $dd['nombre']='Anonimizado'; unset($dd['email'],$dd['telefono'],$dd['notas']); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),$col,$x['id']]); }
      foreach(rec_all('donativos') as $x){ if(strtolower((string)($x['data']['donante_email']??''))!==$em) continue; $dd=$x['data']; $dd['donante_nombre']='Anonimizado'; unset($dd['donante_email'],$dd['donante_dni']); q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'donativos',$x['id']]); }
      /* El email es el identificador de la persona en mensajes, avisos, tareas
         y entradas: se borra (el contenido queda, sin a quién). En mensajes el
         destinatario es obligatorio, así que se sustituye por un buzón neutro. */
      foreach(rec_all('mensajes') as $x){ $dd=$x['data']; $c=false; if(strtolower((string)($dd['para_email']??''))===$em){ $dd['para_email']='anonimizado@anonimizado.local'; $c=true; } if(strtolower((string)($dd['de_email']??''))===$em){ $dd['de_email']=null; $c=true; } if($c) q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'mensajes',$x['id']]); }
      foreach(rec_all('notificaciones') as $x){ if(strtolower((string)($x['data']['para_email']??''))!==$em) continue; $dd=$x['data']; $dd['para_email']=null; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'notificaciones',$x['id']]); }
      foreach(rec_all('tareas') as $x){ if(strtolower((string)($x['data']['asignado_email']??''))!==$em) continue; $dd=$x['data']; $dd['asignado_email']=null; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'tareas',$x['id']]); }
      foreach(rec_all('entradas') as $x){ if(strtolower((string)($x['data']['email']??''))!==$em) continue; $dd=$x['data']; $dd['email']=null; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'entradas',$x['id']]); }
      foreach(rec_all('horas') as $x){ if(strtolower((string)($x['data']['persona_email']??''))!==$em) continue; $dd=$x['data']; $dd['persona_email']='anonimizado@anonimizado.local'; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'horas',$x['id']]); }
      foreach(rec_all('acompanamientos') as $x){ if(strtolower((string)($x['data']['voluntario_email']??''))!==$em) continue; $dd=$x['data']; $dd['voluntario_email']='anonimizado@anonimizado.local'; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'acompanamientos',$x['id']]); }
    }
    /* Cuenta de usuario vinculada: se bloquea y se anonimiza (nombre, email,
       contraseña, 2FA, tokens). Se conserva el id y las entradas de
       auditoría, que siguen apuntando a una fila existente. Sus sesiones
       se cierran. El email neutro lleva el id de usuario: único. */
    foreach(qa('SELECT id FROM users WHERE socio_id=?',[$id]) as $uu){ $uid=(int)$uu['id'];
      q('DELETE FROM sessions WHERE user_id=?',[$uid]);
      q("UPDATE users SET socio_id=NULL,nombre='Anonimizado',email=?,pass_hash=NULL,totp_secret=NULL,totp_pending=NULL,totp_last_step=0,recovery=NULL,token_hash=NULL,token_exp=NULL,estado='Bloqueado' WHERE id=?",['anonimizado-'.$id.'-u'.$uid.'@anonimizado.local',$uid]); }
    /* Política RGPD por colección: acompañamientos se desvinculan y se borra el
       objetivo (puede identificar); sus sesiones pierden el resumen y conservan
       fecha/horas para estadísticas. La ficha de voluntario de la misma persona
       se anonimiza; los documentos se desvinculan y conservan su archivo.
       Pagos y asistencias se conservan por obligación
       contable/estadística: apuntan a una ficha ya anonimizada. Las horas
       conservan fecha e importe con el email neutralizado; el email del
       voluntario de un acompañamiento se neutraliza si es la misma persona. */
    foreach(rec_all('acompanamientos') as $x){ if((int)($x['data']['socio_id']??0)!==$id) continue; $dd=$x['data']; $dd['socio_id']=null; unset($dd['objetivo']);
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'acompanamientos',$x['id']]);
      foreach(rec_all('acompanamiento_sesiones') as $s){ if((int)($s['data']['acompanamiento_id']??0)!==$x['id']) continue; $ss=$s['data']; unset($ss['resumen']);
        q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($ss),time(),'acompanamiento_sesiones',$s['id']]); } }
    foreach(rec_all('voluntarios') as $x){ if((int)($x['data']['socio_id']??0)!==$id) continue; $dd=$x['data']; $dd['socio_id']=null;
      /* La ficha de voluntario es la misma persona (enlace por socio_id): se
         anonimiza también (nombre, email, teléfono). El buzón neutro mantiene
         la ficha editable (el email es obligatorio en voluntarios). */
      $dd['nombre']='Anonimizado'; $dd['email']='anonimizado-'.$id.'@anonimizado.local'; $dd['telefono']='';
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'voluntarios',$x['id']]); }
    foreach(rec_all('documentos') as $x){ if(($x['data']['entidad']??'')!=='Socio'||(int)($x['data']['entidad_id']??0)!==$id) continue; $dd=$x['data']; $dd['entidad']='General'; $dd['entidad_id']=null;
      q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($dd),time(),'documentos',$x['id']]); }
    audit('socio_anonimizar','socios',$id,null,$u);
  });
  return [];
}
function a_retencion_lista(array $in,array $u){
  need($u,['Admin']); $lim=date('Y-m-d',strtotime('-'.(int)setting('retencion_anios','5').' years')); $o=[];
  foreach(rec_all('socios') as $r){ $d=$r['data']; if(($d['estado']??'')==='Baja'&&empty($d['anonimizado'])&&!empty($d['fecha_baja'])&&$d['fecha_baja']<$lim) $o[]=['id'=>$r['id'],'nombre'=>trim(($d['nombre']??'').' '.($d['apellidos']??'')),'fecha_baja'=>$d['fecha_baja']]; }
  return ['socios'=>$o,'limite'=>$lim];
}
/* ===== 18. Búsqueda, panel e informes ===== */

function title_of(string $col,array $d):string{ $p=[]; foreach(schema()[$col]['title']??[] as $k) if(isset($d[$k])) $p[]=(string)$d[$k]; return $p?implode(' ',$p):'#'; }
function a_search(array $in,array $u){
  $qs=mb_strtolower(trim((string)($in['q']??''))); if(mb_strlen($qs)<2) return ['results'=>[]];
  $out=[]; audit('search',null,null,['len'=>mb_strlen($qs)],$u);
  foreach(['socios','grupos','actividades','proyectos','voluntarios','contactos','entidades','documentos','eventos','contenidos'] as $col){
    $sc=read_scope($col,$u); if($sc==='') continue; $n=0;
    foreach(rec_all($col) as $r){ if(!can_see($col,$r,$u,$sc)) continue; $d=project($col,$r,$u); if(strpos(mb_strtolower(je($d)),$qs)===false) continue; $out[]=['col'=>$col,'id'=>$r['id'],'label'=>title_of($col,$d)]; if(++$n>=8) break; }
  }
  return ['results'=>$out];
}
function a_dashboard(array $in,array $u){
  $t=date('Y-m-d'); $act=[];
  foreach(rec_all('actividades') as $r){ $d=$r['data']; if(($d['estado']??'')==='Planificada'&&($d['fecha']??'')>=$t) $act[]=['id'=>$r['id'],'titulo'=>$d['titulo'],'fecha'=>$d['fecha'],'hora'=>$d['hora_inicio']??'']; }
  usort($act,fn($a,$b)=>strcmp($a['fecha'].$a['hora'],$b['fecha'].$b['hora']));
  $o=['proximas'=>array_slice($act,0,6),'kpi'=>[]];
  if(is_priv($u)){
    $s=0;$g=0;$h=0;$p=0;
    foreach(rec_all('socios') as $r) if(($r['data']['estado']??'')==='Alta') $s++;
    foreach(rec_all('grupos') as $r) if(($r['data']['estado']??'')!=='Inactivo') $g++;
    foreach(rec_all('horas') as $r) if(($r['data']['estado']??'')==='Pendiente') $h++;
    foreach(rec_all('pagos') as $r) if(($r['data']['estado']??'')==='Pendiente') $p++;
    $o['kpi']=['Socios en alta'=>$s,'Grupos activos'=>$g,'Horas por validar'=>$h,'Cuotas pendientes'=>$p];
  } else {
    $tp=0;$hp=0;
    foreach(rec_all('tareas') as $r) if(can_see('tareas',$r,$u,read_scope('tareas',$u))&&($r['data']['estado']??'')!=='Hecha') $tp++;
    foreach(rec_all('horas') as $r) if(is_own('horas',$r,$u)&&($r['data']['estado']??'')==='Pendiente') $hp++;
    $o['kpi']=['Mis tareas abiertas'=>$tp,'Mis horas pendientes de validar'=>$hp];
  }
  return $o;
}
function a_informe(array $in,array $u){
  need($u,array_merge(PRIV,['Junta'])); /* Junta: el informe es agregado y de solo lectura */ $y=(int)($in['anio']??date('Y')); if($y<2000||$y>2100) fail('Año no válido',422); $ys=(string)$y;
  $desde=(string)($in['desde']??''); $hasta=(string)($in['hasta']??'');
  foreach(['desde'=>$desde,'hasta'=>$hasta] as $k=>$v) if($v!==''&&!preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)) fail("El campo $k debe ser una fecha AAAA-MM-DD",422);
  if($desde!==''&&$hasta!==''&&$desde>$hasta) fail('La fecha Desde no puede ser posterior a Hasta',422);
  $inR=function(string $f) use($y,$ys,$desde,$hasta){ if($f==='') return false; if($desde!==''||$hasta!==''){ if($desde!==''&&$f<$desde) return false; if($hasta!==''&&$f>$hasta) return false; return true; } return substr($f,0,4)===$ys; };
  $r=['anio'=>$y,'desde'=>$desde,'hasta'=>$hasta,'socios'=>['en_alta'=>0,'altas_anio'=>0,'bajas_anio'=>0],'actividades'=>['realizadas'=>0,'canceladas'=>0,'asistentes'=>0],'voluntariado'=>['horas_validadas'=>0.0,'horas_pendientes'=>0.0,'por_persona'=>[]],
     'economia'=>['ingresos'=>0.0,'gastos'=>0.0,'balance'=>0.0],'cuotas'=>['cobradas'=>0.0,'pendientes'=>0.0],'donativos'=>['recibidos'=>0.0,'n'=>0],'subvenciones'=>['solicitadas'=>0.0,'concedidas'=>0.0,'justificado'=>0.0,'pendiente_justificar'=>0.0,'n'=>0]];
  foreach(rec_all('socios') as $x){ $d=$x['data']; if(($d['estado']??'')==='Alta') $r['socios']['en_alta']++; if($inR($d['fecha_alta']??'')) $r['socios']['altas_anio']++; if($inR($d['fecha_baja']??'')) $r['socios']['bajas_anio']++; }
  $afecha=[]; foreach(rec_all('actividades') as $x){ $d=$x['data']; if(!$inR($d['fecha']??'')) continue; $afecha[$x['id']]=1; if(($d['estado']??'')==='Realizada') $r['actividades']['realizadas']++; if(($d['estado']??'')==='Cancelada') $r['actividades']['canceladas']++; }
  foreach(rec_all('asistencias') as $x) if(!empty($x['data']['presente'])&&isset($afecha[(int)($x['data']['actividad_id']??0)])) $r['actividades']['asistentes']++;
  foreach(rec_all('horas') as $x){ $d=$x['data']; if(!$inR($d['fecha']??'')) continue; $h=(float)$d['horas'];
    if(($d['estado']??'')==='Validada'){ $r['voluntariado']['horas_validadas']+=$h; $r['voluntariado']['por_persona'][$d['persona_email']]=($r['voluntariado']['por_persona'][$d['persona_email']]??0)+$h; }
    elseif(($d['estado']??'')==='Pendiente') $r['voluntariado']['horas_pendientes']+=$h; }
  $justPorSub=[]; foreach(rec_all('economia') as $x){ $d=$x['data']; if(!$inR($d['fecha']??'')||($d['estado']??'')!=='Confirmado') continue; if(($d['tipo']??'')==='Ingreso') $r['economia']['ingresos']+=(float)$d['importe']; else { $r['economia']['gastos']+=(float)$d['importe']; if(!empty($d['subvencion_id'])) $justPorSub[(int)$d['subvencion_id']]=($justPorSub[(int)$d['subvencion_id']]??0)+(float)$d['importe']; } }
  $r['economia']['balance']=round($r['economia']['ingresos']-$r['economia']['gastos'],2);
  foreach(rec_all('pagos') as $x){ $d=$x['data']; if(!$inR($d['fecha_pago']??((string)($d['anio']??$y).'-01-01'))) continue; if(($d['estado']??'')==='Pagado') $r['cuotas']['cobradas']+=(float)$d['importe']; elseif(($d['estado']??'')==='Pendiente') $r['cuotas']['pendientes']+=(float)$d['importe']; }
  foreach(rec_all('donativos') as $x){ $d=$x['data']; if(!$inR($d['fecha']??'')||($d['estado']??'')!=='Recibido') continue; $r['donativos']['recibidos']+=(float)$d['importe']; $r['donativos']['n']++; }
  foreach(rec_all('subvenciones') as $x){ $d=$x['data']; if(!$inR($d['fecha_solicitud']??'')) continue; $r['subvenciones']['solicitadas']+=(float)($d['importe_solicitado']??0); if(in_array($d['estado']??'',['Concedida','Justificada'],true)) $r['subvenciones']['concedidas']+=(float)($d['importe_concedido']??0); $r['subvenciones']['justificado']+=($justPorSub[$x['id']]??0); $r['subvenciones']['n']++; }
  $r['subvenciones']['pendiente_justificar']=round($r['subvenciones']['concedidas']-$r['subvenciones']['justificado'],2);
  if(!is_priv($u)) $r['voluntariado']['por_persona']=[]; /* Junta: informe agregado, sin desglose por persona. */
  audit('informe',null,null,['anio'=>$y,'desde'=>$desde,'hasta'=>$hasta],$u); return ['informe'=>$r];
}

/* Informes por categoría: Económico, Usuarios, Voluntarios, Gastos, Actividades,
   Acompañamientos, Subvenciones y Documentos. Filtros: año, rango de fechas y
   grupo. Cada registro pasa por can_see con el alcance del usuario. */
function a_informe_categoria(array $in,array $u){
  need($u,array_merge(PRIV,['Junta']));
  $junta=!is_priv($u); /* Junta: solo agregados — sin campos restringidos, sin estadísticas derivadas de ellos y sin listados por persona. */
  $cats=['economico','socios','voluntarios','gastos','actividades','acompanamientos','subvenciones','documentos'];
  $cat=(string)($in['categoria']??'');
  if(!in_array($cat,$cats,true)) fail('Categoría no válida',422);
  $y=(int)($in['anio']??date('Y')); if($y<2000||$y>2100) fail('Año no válido',422); $ys=(string)$y;
  $desde=(string)($in['desde']??''); $hasta=(string)($in['hasta']??'');
  foreach(['desde'=>$desde,'hasta'=>$hasta] as $k=>$v) if($v!==''&&!preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)) fail("El campo $k debe ser una fecha AAAA-MM-DD",422);
  if($desde!==''&&$hasta!==''&&$desde>$hasta) fail('La fecha Desde no puede ser posterior a Hasta',422);
  $inR=function(string $f) use($y,$ys,$desde,$hasta){ if($f==='') return false; if($desde!==''||$hasta!==''){ if($desde!==''&&$f<$desde) return false; if($hasta!==''&&$f>$hasta) return false; return true; } return substr($f,0,4)===$ys; };
  $gid=(int)($in['grupo_id']??0);
  if($gid>0){ $gr=rec_get('grupos',$gid); if(!$gr||!can_see('grupos',$gr,$u,read_scope('grupos',$u))) fail('Grupo no encontrado',404); }
  $vis=function(string $c,array $r) use($u){ return can_see($c,$r,$u,read_scope($c,$u)); };
  $all=function(string $c) use($vis){ $o=[]; foreach(rec_all($c) as $r) if($vis($c,$r)) $o[]=$r; return $o; };
  $prow=function(string $c,array $r) use($u){ return project($c,$r,$u); };
  $mk=function(string $c,array $keys) use($all,$prow){ $m=[]; foreach($all($c) as $r){ $dd=$prow($c,$r); $p=[]; foreach($keys as $k) if(!empty($dd[$k])) $p[]=(string)$dd[$k]; $m[$r['id']]=implode(' ',$p)?:('#'.$r['id']); } return $m; };
  $gN=$mk('grupos',['nombre']); $sN=$mk('socios',['nombre','apellidos']); $subN=$mk('subvenciones',['nombre']); $pN=$mk('proyectos',['titulo']);
  $inIds=function($v,int $id){ foreach((array)($v??[]) as $x) if((int)$x===$id) return true; return false; };
  $sec=function(string $t,array $cols,array $rows,array $res=[]){ return ['titulo'=>$t,'cols'=>$cols,'rows'=>$rows,'resumen'=>$res]; };
  $eur=function(float $x){ return number_format($x,2,',','.').' €'; };
  $miembros=[]; if($gid>0) foreach($all('socios') as $r) if($inIds($r['data']['grupos']??[],$gid)) $miembros[]=$r['id'];
  $periodo=$desde!==''||$hasta!==''?('del '.($desde?:'inicio').' al '.($hasta?:'hoy')):('año '.$ys);
  $gn=$gid>0?(' · Grupo: '.($gN[$gid]??'')):'';
  $tit=''; $sub=''; $res=[]; $secs=[];
  if($cat==='economico'){
    $tit='Informe económico'; $sub='Ingresos, gastos, cuotas, donativos y subvenciones '.$periodo.$gn.'. Solo movimientos confirmados.';
    $ing=0.0; $gas=0.0; $porMes=[]; $porCat=[]; $porProy=[]; $porGru=[]; $justSub=[];
    $ag=function(array &$a,$k,$imp,$esIng){ if(!isset($a[$k])) $a[$k]=['ing'=>0.0,'gas'=>0.0]; if($esIng) $a[$k]['ing']+=$imp; else $a[$k]['gas']+=$imp; };
    foreach($all('economia') as $r){ $dd=$r['data']; if(!$inR($dd['fecha']??'')||($dd['estado']??'')!=='Confirmado') continue; if($gid>0&&(int)($dd['grupo_id']??0)!==$gid) continue;
      $imp=(float)($dd['importe']??0); $esIng=(($dd['tipo']??'')==='Ingreso'); $c=$dd['categoria']??''; $c=$c===''?'Sin categoría':$c;
      if($esIng) $ing+=$imp; else { $gas+=$imp; if(!empty($dd['subvencion_id'])) $justSub[(int)$dd['subvencion_id']]=($justSub[(int)$dd['subvencion_id']]??0.0)+$imp; }
      $ag($porMes,substr($dd['fecha']??'',0,7),$imp,$esIng); $ag($porCat,$c,$imp,$esIng); $ag($porProy,(int)($dd['proyecto_id']??0),$imp,$esIng); $ag($porGru,(int)($dd['grupo_id']??0),$imp,$esIng); }
    $cob=0.0; $pen=0.0; $porAnio=[];
    foreach($all('pagos') as $r){ $dd=$r['data']; if($gid>0&&!in_array((int)($dd['socio_id']??0),$miembros,true)) continue; if(!$inR($dd['fecha_pago']??((string)($dd['anio']??$y).'-01-01'))) continue; $imp=(float)($dd['importe']??0); $a=(string)($dd['anio']??$y); if(!isset($porAnio[$a])) $porAnio[$a]=['cob'=>0.0,'pen'=>0.0]; if(($dd['estado']??'')==='Pagado'){ $cob+=$imp; $porAnio[$a]['cob']+=$imp; } elseif(($dd['estado']??'')==='Pendiente'){ $pen+=$imp; $porAnio[$a]['pen']+=$imp; } }
    $don=0.0; $ndon=0; if($gid===0) foreach($all('donativos') as $r){ $dd=$r['data']; if(!$inR($dd['fecha']??'')||($dd['estado']??'')!=='Recibido') continue; $don+=(float)($dd['importe']??0); $ndon++; }
    $sol=0.0; $con=0.0; foreach($all('subvenciones') as $r){ $dd=$r['data']; if(!$inR($dd['fecha_solicitud']??'')) continue; if($gid>0&&(int)($dd['grupo_id']??0)!==$gid) continue; $sol+=(float)($dd['importe_solicitado']??0); if(in_array($dd['estado']??'',['Concedida','Justificada'],true)) $con+=(float)($dd['importe_concedido']??0); }
    $just=0.0; foreach($justSub as $v) $just+=$v;
    $res=[['Ingresos',$eur($ing)],['Gastos',$eur($gas)],['Balance',$eur($ing-$gas)],['Cuotas cobradas',$eur($cob)],['Cuotas pendientes',$eur($pen)],['Donativos recibidos',$gid>0?'— (sin asignar a grupo)':$eur($don).' ('.$ndon.')'],['Subvenciones solicitadas',$eur($sol)],['Subvenciones concedidas',$eur($con)],['Subvenciones justificadas',$eur($just)]];
    $rowsMes=[]; ksort($porMes); foreach($porMes as $k=>$v) $rowsMes[]=[$k,$eur($v['ing']),$eur($v['gas']),$eur($v['ing']-$v['gas'])];
    $secs[]=$sec('Por mes',['Mes','Ingresos','Gastos','Balance'],$rowsMes);
    $rowsCat=[]; foreach($porCat as $k=>$v) $rowsCat[]=[$k,$eur($v['ing']),$eur($v['gas']),$eur($v['ing']-$v['gas'])];
    $secs[]=$sec('Por categoría',['Categoría','Ingresos','Gastos','Balance'],$rowsCat);
    $rowsProy=[]; foreach($porProy as $k=>$v) $rowsProy[]=[$k>0?($pN[$k]??'—'):'Sin proyecto',$eur($v['ing']),$eur($v['gas']),$eur($v['ing']-$v['gas'])];
    $secs[]=$sec('Por proyecto',['Proyecto','Ingresos','Gastos','Balance'],$rowsProy);
    $rowsGru=[]; foreach($porGru as $k=>$v) $rowsGru[]=[$k>0?($gN[$k]??'—'):'Sin grupo',$eur($v['ing']),$eur($v['gas']),$eur($v['ing']-$v['gas'])];
    $secs[]=$sec('Por grupo',['Grupo','Ingresos','Gastos','Balance'],$rowsGru);
    $rowsCuo=[]; ksort($porAnio); foreach($porAnio as $k=>$v) $rowsCuo[]=[$k,$eur($v['cob']),$eur($v['pen'])];
    $secs[]=$sec('Cuotas por año',['Año','Cobradas','Pendientes'],$rowsCuo);
  } elseif($cat==='socios'){
    $tit='Informe de usuarios (socios)'; $sub=($junta?'Socios en alta y reparto por grupo y periodicidad, ':'Altas, bajas, socios en alta y reparto por grupo y periodicidad, ').$periodo.$gn.'.';
    $enAlta=0; $altas=0; $bajas=0; $tot=0; $porPer=[]; $porMes=[]; $rows=[];
    foreach($all('socios') as $r){ $dd=$r['data']; if($gid>0&&!$inIds($dd['grupos']??[],$gid)) continue; $tot++;
      if(($dd['estado']??'')==='Alta') $enAlta++;
      $pdd=$prow('socios',$r);
      /* Las fechas de alta/baja están ocultas para Junta, así que sus
         estadísticas temporales tampoco se calculan: no se revela ni
         siquiera el agregado. */
      if(!$junta){
        if($inR($pdd['fecha_alta']??'')){ $altas++; $m=substr($pdd['fecha_alta']??'',0,7); $porMes[$m]=($porMes[$m]??0)+1; }
        if($inR($pdd['fecha_baja']??'')) $bajas++;
      }
      /* Agregados desde los datos proyectados: si un campo está oculto
         para el rol (p. ej. la cuota para Junta), tampoco aparece en
         las sumas ni en los desgloses. */
      $per=$pdd['periodicidad']??''; $per=$per===''?'Sin periodicidad':$per; if(!isset($porPer[$per])) $porPer[$per]=['n'=>0,'cuota'=>0.0,'has'=>false]; $porPer[$per]['n']++; if(isset($pdd['cuota'])){ $porPer[$per]['cuota']+=(float)$pdd['cuota']; $porPer[$per]['has']=true; }
      $fila=[$sN[$r['id']]??'—',$pdd['email']??'',$pdd['telefono']??'',$pdd['estado']??''];
      if(!$junta) $fila[]=$pdd['fecha_alta']??'';
      $fila[]=implode(', ',array_map(function($x) use($gN){ return $gN[$x]??('#'.$x); },(array)($pdd['grupos']??[])));
      $fila[]=isset($pdd['cuota'])?$eur((float)$pdd['cuota']):'—';
      $rows[]=$fila; }
    $rowsGru=[]; foreach($all('grupos') as $gr){ if($gid>0&&$gr['id']!==$gid) continue; $c=0; foreach($all('socios') as $r) if($inIds($r['data']['grupos']??[],$gr['id'])) $c++; if($c>0) $rowsGru[]=[$gr['data']['nombre']??'—',$c]; }
    $res=[['Socios en alta',$enAlta]];
    if(!$junta){ $res[]=['Altas en el periodo',$altas]; $res[]=['Bajas en el periodo',$bajas]; }
    $res[]=['Total socios',$tot];
    $secs[]=$sec('Por grupo',['Grupo','Socios'],$rowsGru);
    $rowsPer=[]; foreach($porPer as $k=>$v) $rowsPer[]=[$k,$v['n'],$v['has']?$eur($v['cuota']):'—'];
    $secs[]=$sec('Por periodicidad',['Periodicidad','Socios','Cuotas (total)'],$rowsPer);
    if(!$junta){ $rowsMes=[]; ksort($porMes); foreach($porMes as $k=>$v) $rowsMes[]=[$k,$v];
      $secs[]=$sec('Altas por mes',['Mes','Altas'],$rowsMes); }
    usort($rows,function($a,$b){ return strcmp($a[0],$b[0]); });
    $colsSocios=['Nombre','Email','Teléfono','Estado']; if(!$junta) $colsSocios[]='Fecha de alta'; $colsSocios[]='Grupos'; $colsSocios[]='Cuota';
    if(!$junta) $secs[]=$sec('Listado de socios',$colsSocios,$rows);
  } elseif($cat==='voluntarios'){
    $tit='Informe de voluntarios'; $sub='Horas, acompañamientos y voluntarios/as, '.$periodo.$gn.'.';
    $hv=0.0; $hp=0.0; $porPer=[]; $porTipo=[]; $porMes=[];
    $volEmail=[]; foreach($all('voluntarios') as $r){ $dd=$r['data']; if($gid>0&&!in_array((int)($dd['socio_id']??0),$miembros,true)) continue; $volEmail[strtolower((string)($dd['email']??''))]=1; }
    foreach($all('horas') as $r){ $dd=$r['data']; if(!$inR($dd['fecha']??'')) continue; if($gid>0&&!isset($volEmail[strtolower((string)($dd['persona_email']??''))])) continue;
      $h=(float)($dd['horas']??0); $em=strtolower((string)($dd['persona_email']??'')); $tp=$dd['tipo']??''; $tp=$tp===''?'Sin tipo':$tp; $m=substr($dd['fecha']??'',0,7);
      if(!isset($porPer[$em])) $porPer[$em]=['v'=>0.0,'p'=>0.0]; if(!isset($porTipo[$tp])) $porTipo[$tp]=['v'=>0.0,'p'=>0.0]; if(!isset($porMes[$m])) $porMes[$m]=['v'=>0.0,'p'=>0.0];
      if(($dd['estado']??'')==='Validada'){ $hv+=$h; $porPer[$em]['v']+=$h; $porTipo[$tp]['v']+=$h; $porMes[$m]['v']+=$h; } elseif(($dd['estado']??'')==='Pendiente'){ $hp+=$h; $porPer[$em]['p']+=$h; $porTipo[$tp]['p']+=$h; $porMes[$m]['p']+=$h; } }
    $accAct=0; $accTot=0; $rowsAcc=[];
    foreach($all('acompanamientos') as $r){ $dd=$r['data']; if($gid>0&&!in_array((int)($dd['socio_id']??0),$miembros,true)) continue; $accTot++; if(($dd['estado']??'')==='Activo') $accAct++; $pdd=$prow('acompanamientos',$r); $rowsAcc[]=[$sN[(int)($pdd['socio_id']??0)]??'—',$pdd['voluntario_email']??'',$pdd['fecha_inicio']??'',$pdd['estado']??'',$pdd['frecuencia']??'']; }
    $rowsVol=[]; foreach($all('voluntarios') as $r){ $dd=$r['data']; if($gid>0&&!in_array((int)($dd['socio_id']??0),$miembros,true)) continue; $pdd=$prow('voluntarios',$r); $rowsVol[]=[$pdd['nombre']??'',$pdd['email']??'',$pdd['areas']??'',$pdd['estado']??'',$pdd['fecha_alta']??'']; }
    $res=[['Horas validadas',number_format($hv,2,',','.')],['Horas pendientes',number_format($hp,2,',','.')],['Acompañamientos activos',$accAct],['Acompañamientos (total)',$accTot],['Voluntarios/as',count($rowsVol)]];
    $rowsPer=[]; foreach($porPer as $k=>$v) $rowsPer[]=[$k,number_format($v['v'],2,',','.'),number_format($v['p'],2,',','.'),number_format($v['v']+$v['p'],2,',','.')];
    if(!$junta) $secs[]=$sec('Horas por persona',['Persona','Validadas','Pendientes','Total'],$rowsPer);
    $rowsTipo=[]; foreach($porTipo as $k=>$v) $rowsTipo[]=[$k,number_format($v['v'],2,',','.'),number_format($v['p'],2,',','.'),number_format($v['v']+$v['p'],2,',','.')];
    $secs[]=$sec('Horas por tipo',['Tipo','Validadas','Pendientes','Total'],$rowsTipo);
    $rowsMes=[]; ksort($porMes); foreach($porMes as $k=>$v) $rowsMes[]=[$k,number_format($v['v'],2,',','.'),number_format($v['p'],2,',','.'),number_format($v['v']+$v['p'],2,',','.')];
    $secs[]=$sec('Horas por mes',['Mes','Validadas','Pendientes','Total'],$rowsMes);
    if(!$junta) $secs[]=$sec('Acompañamientos',['Persona acompañada','Voluntario/a','Inicio','Estado','Frecuencia'],$rowsAcc);
    if(!$junta) $secs[]=$sec('Listado de voluntarios',['Nombre','Email','Áreas','Estado','Fecha de alta'],$rowsVol);
  } elseif($cat==='gastos'){
    $tit='Informe de gastos'; $sub='Movimientos de gasto confirmados, '.$periodo.$gn.'.';
    $tot=0.0; $n=0; $mayor=0.0; $porCat=[]; $porMes=[]; $porProy=[]; $porGru=[]; $porSub=[]; $rows=[];
    foreach($all('economia') as $r){ $dd=$r['data']; if(!$inR($dd['fecha']??'')||($dd['estado']??'')!=='Confirmado'||($dd['tipo']??'')==='Ingreso') continue; if($gid>0&&(int)($dd['grupo_id']??0)!==$gid) continue;
      $imp=(float)($dd['importe']??0); $tot+=$imp; $n++; if($imp>$mayor) $mayor=$imp;
      $c=$dd['categoria']??''; $c=$c===''?'Sin categoría':$c; $m=substr($dd['fecha']??'',0,7); $pr=(int)($dd['proyecto_id']??0); $gr=(int)($dd['grupo_id']??0); $sb=(int)($dd['subvencion_id']??0);
      $porCat[$c]=($porCat[$c]??0.0)+$imp; $porMes[$m]=($porMes[$m]??0.0)+$imp; $porProy[$pr]=($porProy[$pr]??0.0)+$imp; $porGru[$gr]=($porGru[$gr]??0.0)+$imp; if($sb>0) $porSub[$sb]=($porSub[$sb]??0.0)+$imp;
      $pdd=$prow('economia',$r);
      $rows[]=[$pdd['fecha']??'',$pdd['concepto']??'',($pdd['categoria']??'')===''?'Sin categoría':$pdd['categoria'],$pr>0?($pN[$pr]??'—'):'—',isset($pdd['importe'])?$eur((float)$pdd['importe']):'—']; }
    usort($rows,function($a,$b){ return strcmp($b[0],$a[0]); });
    $res=[['Total gastos',$eur($tot)],['Nº de movimientos',$n],['Gasto medio',$eur($n>0?$tot/$n:0)],['Mayor gasto',$eur($mayor)]];
    $rowsCat=[]; foreach($porCat as $k=>$v) $rowsCat[]=[$k,$eur($v)];
    $secs[]=$sec('Por categoría',['Categoría','Importe'],$rowsCat);
    $rowsMes=[]; ksort($porMes); foreach($porMes as $k=>$v) $rowsMes[]=[$k,$eur($v)];
    $secs[]=$sec('Por mes',['Mes','Importe'],$rowsMes);
    $rowsProy=[]; foreach($porProy as $k=>$v) $rowsProy[]=[$k>0?($pN[$k]??'—'):'Sin proyecto',$eur($v)];
    $secs[]=$sec('Por proyecto',['Proyecto','Importe'],$rowsProy);
    $rowsGru=[]; foreach($porGru as $k=>$v) $rowsGru[]=[$k>0?($gN[$k]??'—'):'Sin grupo',$eur($v)];
    $secs[]=$sec('Por grupo',['Grupo','Importe'],$rowsGru);
    $rowsSub=[]; foreach($porSub as $k=>$v) $rowsSub[]=[$subN[$k]??'—',$eur($v)];
    $secs[]=$sec('Por subvención (justificado)',['Subvención','Importe'],$rowsSub);
    $secs[]=$sec('Listado de gastos',['Fecha','Concepto','Categoría','Proyecto','Importe'],$rows);
  } elseif($cat==='actividades'){
    $tit='Informe de actividades'; $sub='Actividades y asistencia, '.$periodo.$gn.'.';
    $rea=0; $can=0; $pla=0; $asisTot=0; $porTipo=[]; $porGru=[]; $porMes=[]; $rows=[]; $asisPorAct=[];
    $actIds=[]; foreach($all('actividades') as $r){ $dd=$r['data']; if(!$inR($dd['fecha']??'')) continue; if($gid>0&&!$inIds($dd['grupos']??[],$gid)) continue; $actIds[$r['id']]=1; }
    $miembrosPorGrupo=[]; foreach($all('grupos') as $gr) foreach($all('socios') as $sr) if($inIds($sr['data']['grupos']??[],(int)$gr['id'])) $miembrosPorGrupo[(int)$gr['id']][(int)$sr['id']]=true;
    $volSocio=[]; foreach($all('voluntarios') as $vr) if(!empty($vr['data']['socio_id'])) $volSocio[(int)$vr['id']]=(int)$vr['data']['socio_id'];
    $asisPorActGrupo=[];
    foreach($all('asistencias') as $r){ $dd=$r['data']; if(!empty($dd['presente'])&&isset($actIds[(int)($dd['actividad_id']??0)])){ $aid=(int)($dd['actividad_id']??0); $asisPorAct[$aid]=($asisPorAct[$aid]??0)+1; $sid=!empty($dd['socio_id'])?(int)$dd['socio_id']:($volSocio[(int)($dd['voluntario_id']??0)]??0); if($sid>0) foreach($miembrosPorGrupo as $gg=>$mm) if(isset($mm[$sid])) $asisPorActGrupo[$aid][$gg]=($asisPorActGrupo[$aid][$gg]??0)+1; } }
    foreach($all('actividades') as $r){ $dd=$r['data']; if(!isset($actIds[$r['id']])) continue;
      $a=$gid>0?($asisPorActGrupo[$r['id']][$gid]??0):($asisPorAct[$r['id']]??0); $asisTot+=$a;
      if(($dd['estado']??'')==='Realizada') $rea++; elseif(($dd['estado']??'')==='Cancelada') $can++; elseif(($dd['estado']??'')==='Planificada') $pla++;
      $tp=$dd['tipo']??''; $tp=$tp===''?'Sin tipo':$tp; $m=substr($dd['fecha']??'',0,7);
      if(!isset($porTipo[$tp])) $porTipo[$tp]=['n'=>0,'a'=>0]; $porTipo[$tp]['n']++; $porTipo[$tp]['a']+=$a;
      if(!isset($porMes[$m])) $porMes[$m]=['n'=>0,'a'=>0]; $porMes[$m]['n']++; $porMes[$m]['a']+=$a;
      foreach((array)($dd['grupos']??[]) as $g){ if($gid>0&&(int)$g!==$gid) continue; if(!isset($porGru[(int)$g])) $porGru[(int)$g]=['n'=>0,'a'=>0]; $porGru[(int)$g]['n']++; $porGru[(int)$g]['a']+=($asisPorActGrupo[$r['id']][(int)$g]??0); }
      $pdd=$prow('actividades',$r);
      $rows[]=[$pdd['titulo']??'',$pdd['fecha']??'',($pdd['tipo']??'')===''?'Sin tipo':$pdd['tipo'],$pdd['estado']??'',$a]; }
    $res=[['Realizadas',$rea],['Canceladas',$can],['Planificadas',$pla],['Total actividades',count($rows)],['Asistentes (presentes)',$asisTot]];
    $rowsTipo=[]; foreach($porTipo as $k=>$v) $rowsTipo[]=[$k,$v['n'],$v['a']];
    $secs[]=$sec('Por tipo',['Tipo','Actividades','Asistentes'],$rowsTipo);
    $rowsGru=[]; foreach($porGru as $k=>$v) $rowsGru[]=[$gN[$k]??'—',$v['n'],$v['a']];
    $secs[]=$sec('Por grupo',['Grupo','Actividades','Asistentes'],$rowsGru);
    $rowsMes=[]; ksort($porMes); foreach($porMes as $k=>$v) $rowsMes[]=[$k,$v['n'],$v['a']];
    $secs[]=$sec('Por mes',['Mes','Actividades','Asistentes'],$rowsMes);
    usort($rows,function($a,$b){ return strcmp($b[1],$a[1]); });
    $secs[]=$sec('Listado',['Título','Fecha','Tipo','Estado','Asistentes'],$rows);
  } elseif($cat==='acompanamientos'){
    $tit='Informe de acompañamientos'; $sub='Acompañamientos y sesiones, '.$periodo.$gn.'.';
    $accMap=[]; $porEst=[]; $rows=[]; $accTot=0;
    foreach($all('acompanamientos') as $r){ $dd=$r['data']; if($gid>0&&!in_array((int)($dd['socio_id']??0),$miembros,true)) continue; $accMap[$r['id']]=$r; $accTot++; $e=$dd['estado']??''; $e=$e===''?'Sin estado':$e; $porEst[$e]=($porEst[$e]??0)+1; $pdd=$prow('acompanamientos',$r); $rows[]=[$sN[(int)($pdd['socio_id']??0)]??'—',$pdd['voluntario_email']??'',$pdd['fecha_inicio']??'',$pdd['estado']??'',$pdd['frecuencia']??'',$pdd['proxima_cita']??'']; }
    $sesTot=0; $horTot=0.0; $durTot=0; $porMes=[]; $rowsSes=[];
    foreach($all('acompanamiento_sesiones') as $r){ $dd=$r['data']; if(!$inR($dd['fecha']??'')) continue; if(!isset($accMap[(int)($dd['acompanamiento_id']??0)])) continue; $sesTot++; $horTot+=(float)($dd['horas']??0); $durTot+=(int)($dd['duracion_min']??0); $m=substr($dd['fecha']??'',0,7); if(!isset($porMes[$m])) $porMes[$m]=['n'=>0,'h'=>0.0]; $porMes[$m]['n']++; $porMes[$m]['h']+=(float)($dd['horas']??0); $acc=$accMap[(int)($dd['acompanamiento_id']??0)]; $pdd=$prow('acompanamiento_sesiones',$r); $rowsSes[]=[$pdd['fecha']??'',$sN[(int)($acc['data']['socio_id']??0)]??'—',(string)($pdd['duracion_min']??''),number_format((float)($pdd['horas']??0),2,',','.'),$pdd['resumen']??'']; }
    $res=[['Acompañamientos (total)',$accTot],['Sesiones en el periodo',$sesTot],['Horas de sesiones',number_format($horTot,2,',','.')],['Duración total (min)',$durTot]];
    $rowsEst=[]; foreach($porEst as $k=>$v) $rowsEst[]=[$k,$v];
    $secs[]=$sec('Por estado',['Estado','Acompañamientos'],$rowsEst);
    $rowsMes=[]; ksort($porMes); foreach($porMes as $k=>$v) $rowsMes[]=[$k,$v['n'],number_format($v['h'],2,',','.')];
    $secs[]=$sec('Sesiones por mes',['Mes','Sesiones','Horas'],$rowsMes);
    if(!$junta) $secs[]=$sec('Listado de acompañamientos',['Persona acompañada','Voluntario/a','Inicio','Estado','Frecuencia','Próxima cita'],$rows);
    if(!$junta) $secs[]=$sec('Sesiones',['Fecha','Persona acompañada','Duración (min)','Horas','Resumen'],$rowsSes);
  } elseif($cat==='subvenciones'){
    $tit='Informe de subvenciones'; $sub='Solicitadas, concedidas y justificadas, '.$periodo.$gn.'.';
    $sol=0.0; $con=0.0; $n=0; $porEst=[]; $rows=[]; $justSub=[];
    foreach($all('economia') as $r){ $dd=$r['data']; if(!$inR($dd['fecha']??'')||($dd['estado']??'')!=='Confirmado'||($dd['tipo']??'')==='Ingreso') continue; if(!empty($dd['subvencion_id'])) $justSub[(int)$dd['subvencion_id']]=($justSub[(int)$dd['subvencion_id']]??0.0)+(float)($dd['importe']??0); }
    foreach($all('subvenciones') as $r){ $dd=$r['data']; if(!$inR($dd['fecha_solicitud']??'')) continue; if($gid>0&&(int)($dd['grupo_id']??0)!==$gid) continue; $n++; $sol+=(float)($dd['importe_solicitado']??0); $conc=(float)($dd['importe_concedido']??0); if(in_array($dd['estado']??'',['Concedida','Justificada'],true)) $con+=$conc; $e=$dd['estado']??''; $e=$e===''?'Sin estado':$e; if(!isset($porEst[$e])) $porEst[$e]=['n'=>0,'sol'=>0.0,'con'=>0.0]; $porEst[$e]['n']++; $porEst[$e]['sol']+=(float)($dd['importe_solicitado']??0); $porEst[$e]['con']+=in_array($dd['estado']??'',['Concedida','Justificada'],true)?$conc:0.0; $just=$justSub[$r['id']]??0.0; $pdd=$prow('subvenciones',$r); $rows[]=[$pdd['nombre']??'',$pdd['entidad']??'',$pdd['estado']??'',isset($pdd['importe_solicitado'])?$eur((float)$pdd['importe_solicitado']):'—',isset($pdd['importe_concedido'])?$eur((float)$pdd['importe_concedido']):'—',$eur($just),$eur($conc-$just),$pdd['fecha_limite']??'']; }
    $justTot=0.0; foreach($justSub as $v) $justTot+=$v;
    $res=[['Subvenciones',$n],['Solicitadas',$eur($sol)],['Concedidas',$eur($con)],['Justificadas',$eur($justTot)],['Pendiente de justificar',$eur($con-$justTot)]];
    $rowsEst=[]; foreach($porEst as $k=>$v) $rowsEst[]=[$k,$v['n'],$eur($v['sol']),$eur($v['con'])];
    $secs[]=$sec('Por estado',['Estado','Nº','Solicitado','Concedido'],$rowsEst);
    $secs[]=$sec('Listado',['Nombre','Entidad','Estado','Solicitado','Concedido','Justificado','Pendiente','Fecha límite'],$rows);
  } else { /* documentos */
    $tit='Informe de documentos'; $sub='Documentos subidos, '.$periodo.$gn.'.';
    $tot=0; $pub=0; $conArch=0; $porCat=[]; $porEnt=[]; $rows=[];
    $actGrupo=[]; if($gid>0) foreach($all('actividades') as $r) if($inIds($r['data']['grupos']??[],$gid)) $actGrupo[$r['id']]=1;
    foreach($all('documentos') as $r){ $dd=$r['data']; if(!$inR($dd['fecha']??'')) continue;
      if($gid>0){ $ent=$dd['entidad']??''; $eid=(int)($dd['entidad_id']??0); $ok=false; if($ent==='Grupo'&&$eid===$gid) $ok=true; elseif($ent==='Actividad'&&isset($actGrupo[$eid])) $ok=true; elseif($ent==='Socio'&&in_array($eid,$miembros,true)) $ok=true; if(!$ok) continue; }
      $tot++; if(!empty($dd['publico'])) $pub++; if(!empty($dd['archivo'])) $conArch++;
      $c=$dd['categoria']??''; $c=$c===''?'Sin categoría':$c; $porCat[$c]=($porCat[$c]??0)+1;
      $e=$dd['entidad']??''; $e=$e===''?'Sin entidad':$e; $porEnt[$e]=($porEnt[$e]??0)+1;
      $pdd=$prow('documentos',$r);
      $rows[]=[$pdd['titulo']??'',$c,$e,$pdd['fecha']??'',!empty($pdd['publico'])?'Sí':'No']; }
    $res=[['Documentos',$tot],['Públicos',$pub],['Con archivo',$conArch]];
    $rowsCat=[]; foreach($porCat as $k=>$v) $rowsCat[]=[$k,$v];
    $secs[]=$sec('Por categoría',['Categoría','Documentos'],$rowsCat);
    $rowsEnt=[]; foreach($porEnt as $k=>$v) $rowsEnt[]=[$k,$v];
    $secs[]=$sec('Por entidad',['Entidad','Documentos'],$rowsEnt);
    $secs[]=$sec('Listado',['Título','Categoría','Entidad','Fecha','Público'],$rows);
  }
  audit('informe_categoria',null,null,['categoria'=>$cat,'anio'=>$y,'desde'=>$desde,'hasta'=>$hasta,'grupo_id'=>$gid],$u);
  return ['informe_categoria'=>['titulo'=>$tit,'subtitulo'=>$sub,'resumen'=>$res,'secciones'=>$secs]];
}


/* Estadísticas: agregados para gráficos (socios, actividades, voluntariado, economía, proyectos). */
function a_estadisticas(array $in,array $u){
  need($u,array_merge(PRIV,['Junta'])); /* Junta: informe agregado y de solo lectura */
  $y=(int)($in['anio']??date('Y')); if($y<2000||$y>2100) fail('Año no válido',422);
  $ys=(string)$y;
  $inY=function(string $f) use($ys){ return $f!==''&&substr($f,0,4)===$ys; };
  $meses=[]; for($m=1;$m<=12;$m++) $meses[]=sprintf('%04d-%02d',$y,$m);
  $etqMes=['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];
  $socios=[]; $sociosAlta=0; $altasMes=array_fill_keys($meses,0); $asisSocio=[];
  foreach(rec_all('socios') as $x){ $d=$x['data']; $socios[$x['id']]=$d; if(($d['estado']??'')==='Alta') $sociosAlta++; $m=substr($d['fecha_alta']??'',0,7); if(isset($altasMes[$m])) $altasMes[$m]++; }
  $asisAct=[]; $actInfo=[]; $actMes=array_fill_keys($meses,0); $actReal=0; $actCanc=0; $actTot=0;
  foreach(rec_all('actividades') as $x){ $d=$x['data']; $actInfo[$x['id']]=$d; $actTot++; if($inY($d['fecha']??'')){ $m=substr($d['fecha'],0,7); if(isset($actMes[$m])) $actMes[$m]++; if(($d['estado']??'')==='Realizada') $actReal++; if(($d['estado']??'')==='Cancelada') $actCanc++; } }
  foreach(rec_all('asistencias') as $x){ $d=$x['data']; if(empty($d['presente'])) continue; $sid=(int)($d['socio_id']??0); if($sid>0) $asisSocio[$sid]=($asisSocio[$sid]??0)+1; $aid=(int)($d['actividad_id']??0); if($aid>0) $asisAct[$aid]=($asisAct[$aid]??0)+1; }
  arsort($asisSocio); $topSocios=[];
  foreach(array_slice($asisSocio,0,10,true) as $sid=>$n){ $d=$socios[$sid]??null; if(!$d) continue; $topSocios[]=['nombre'=>trim(($d['nombre']??'').' '.($d['apellidos']??'')),'asistencias'=>$n]; }
  arsort($asisAct); $topAct=[];
  foreach(array_slice($asisAct,0,10,true) as $aid=>$n){ $d=$actInfo[$aid]??null; if(!$d) continue; $topAct[]=['titulo'=>$d['titulo']??'','fecha'=>$d['fecha']??'','asistencias'=>$n]; }
  $horVal=0.0; $horPen=0.0; $horVol=[];
  foreach(rec_all('horas') as $x){ $d=$x['data']; if(!$inY($d['fecha']??'')) continue; $h=(float)($d['horas']??0); $em=$d['persona_email']??''; if(($d['estado']??'')==='Validada'){ $horVal+=$h; $horVol[$em]=($horVol[$em]??0)+$h; } elseif(($d['estado']??'')==='Pendiente') $horPen+=$h; }
  $volNom=[]; foreach(rec_all('voluntarios') as $x){ $volNom[$x['data']['email']??'']=$x['data']['nombre']??''; }
  arsort($horVol); $topVol=[];
  foreach(array_slice($horVol,0,10,true) as $em=>$h){ $topVol[]=['nombre'=>$volNom[$em]??$em,'horas'=>$h]; }
  $ingMes=array_fill_keys($meses,0.0); $gasMes=array_fill_keys($meses,0.0); $porCat=[]; $porProyEco=[];
  $gasTot=0.0; $ingTot=0.0;
  foreach(rec_all('economia') as $x){ $d=$x['data']; if(!$inY($d['fecha']??'')||($d['estado']??'')!=='Confirmado') continue; $imp=(float)($d['importe']??0); $m=substr($d['fecha'],0,7); $esIng=($d['tipo']??'')==='Ingreso'; if($esIng){ $ingTot+=$imp; if(isset($ingMes[$m])) $ingMes[$m]+=$imp; } else { $gasTot+=$imp; if(isset($gasMes[$m])) $gasMes[$m]+=$imp; } $c=($d['categoria']??'')===''?'Sin categoría':$d['categoria']; $porCat[$c]=($porCat[$c]??0.0)+($esIng?$imp:-$imp); $pid=(int)($d['proyecto_id']??0); if(!isset($porProyEco[$pid])) $porProyEco[$pid]=['ing'=>0.0,'gas'=>0.0]; $porProyEco[$pid][$esIng?'ing':'gas']+=$imp; }
  $prevIng=0.0; $prevGas=0.0;
  foreach(rec_all('presupuestos') as $x){ $d=$x['data']; if((int)($d['anio']??0)!==$y) continue; if(($d['tipo']??'')==='Ingreso') $prevIng+=(float)($d['importe_previsto']??0); else $prevGas+=(float)($d['importe_previsto']??0); }
  $fasesPorProy=[]; foreach(rec_all('fases') as $f){ $pid=(int)($f['data']['proyecto_id']??0); if(!isset($fasesPorProy[$pid])) $fasesPorProy[$pid]=['total'=>0,'ok'=>0]; $fasesPorProy[$pid]['total']++; if(($f['data']['estado']??'')==='Completada') $fasesPorProy[$pid]['ok']++; }
  $proyEstado=[]; $avanceSum=0.0; $avanceN=0; $proyTabla=[];
  foreach(rec_all('proyectos') as $x){ $d=$x['data']; $e=$d['estado']??'Planificado'; $proyEstado[$e]=($proyEstado[$e]??0)+1; if(isset($d['avance'])&&$d['avance']!==''){ $avanceSum+=(float)$d['avance']; $avanceN++; } $eco=$porProyEco[$x['id']]??['ing'=>0.0,'gas'=>0.0]; $fp=$fasesPorProy[$x['id']]??['total'=>0,'ok'=>0]; $proyTabla[]=['titulo'=>$d['titulo']??'','estado'=>$e,'presupuesto'=>(float)($d['presupuesto']??0),'gastado'=>$eco['gas'],'ingresado'=>$eco['ing'],'balance'=>$eco['ing']-$eco['gas'],'avance'=>isset($d['avance'])&&$d['avance']!==''?(float)$d['avance']:null,'fases'=>$fp['total'],'fases_completadas'=>$fp['ok']]; }
  /* Junta: solo cifras agregadas, sin nombres de socios ni de voluntarios. */
  if(!is_priv($u)&&has_role($u,['Junta'])){
    $topSocios=array_map(fn($t)=>['asistencias'=>$t['asistencias']],$topSocios);
    $topVol=array_map(fn($t)=>['horas'=>$t['horas']],$topVol);
  }
  audit('estadisticas',null,null,['anio'=>$y],$u);
  return ['estadisticas'=>[
    'anio'=>$y,'meses'=>$meses,'etq_mes'=>$etqMes,
    'socios'=>['total'=>count($socios),'en_alta'=>$sociosAlta,'altas_por_mes'=>array_values($altasMes),'top_activos'=>$topSocios],
    'actividades'=>['total'=>$actTot,'realizadas'=>$actReal,'canceladas'=>$actCanc,'por_mes'=>array_values($actMes),'top'=>$topAct],
    'voluntariado'=>['horas_validadas'=>$horVal,'horas_pendientes'=>$horPen,'top'=>$topVol],
    'economia'=>['ingresos'=>$ingTot,'gastos'=>$gasTot,'balance'=>$ingTot-$gasTot,'ingresos_por_mes'=>array_values($ingMes),'gastos_por_mes'=>array_values($gasMes),'por_categoria'=>$porCat,'presupuesto_previsto_ingresos'=>$prevIng,'presupuesto_previsto_gastos'=>$prevGas],
    'proyectos'=>['por_estado'=>$proyEstado,'avance_medio'=>$avanceN>0?round($avanceSum/$avanceN,1):null,'tabla'=>$proyTabla],
  ]];
}

/* FASE 8 — Calendario: actividades, eventos y tareas del mes, con los permisos de cada colección (can_see). */
function a_calendario(array $in,array $u){
  $y=(int)($in['anio']??date('Y')); if($y<2000||$y>2100) fail('Año no válido',422);
  $m=(int)($in['mes']??date('n')); if($m<1||$m>12) fail('Mes no válido',422);
  $desde=sprintf('%04d-%02d-01',$y,$m); $hasta=date('Y-m-t',strtotime($desde));
if(!empty($in['desde'])&&preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$in['desde'])&&!empty($in['hasta'])&&preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$in['hasta'])&&$in['desde']<=$in['hasta']){ $desde=(string)$in['desde']; $hasta=(string)$in['hasta']; if(strtotime($hasta)-strtotime($desde)>1830*86400) fail('Rango demasiado amplio: máximo 5 años',422); }
  $ev=[];
  $cols=['actividades'=>['fecha','titulo','hora_inicio','hora_fin','estado','Actividad'],
         'eventos'=>['fecha','nombre','','','estado','Evento'],
         'tareas'=>['vence','titulo','','','estado','Tarea'],
         'subvenciones'=>['fecha_limite','nombre','','','estado','Límite de justificación']];
  foreach($cols as $col=>[$fc,$ft,$fh1,$fh2,$fe,$tipo]){
    $scope=read_scope($col,$u); if($scope==='') continue;
    foreach(rec_all($col) as $r){
      if(!can_see($col,$r,$u,$scope)) continue;
      $d=$r['data']; $f=(string)($d[$fc]??'');
      $fin=($col==='actividades'&&!empty($d['fecha_fin']))?(string)$d['fecha_fin']:$f;
      if($fin<$desde||$f>$hasta) continue;
      // Actividad de varios días: un evento por cada día del rango dentro del mes.
      $t=strtotime(max($f,$desde)); $lim=strtotime(min($fin,$hasta)); $ndias=0;
      while($t&&$t<=$lim&&$ndias<400){ $f2=date('Y-m-d',$t);
        $ev[]=['col'=>$col,'id'=>$r['id'],'titulo'=>(string)($d[$ft]??'#'),'fecha'=>$f2,
               'hora_inicio'=>($f2===$f)?(string)($d[$fh1]??''):'','hora_fin'=>($f2===$f)?(string)($d[$fh2]??''):'',
               'estado'=>(string)($d[$fe]??''),'tipo'=>$tipo,'color'=>(string)($d['color']??'')];
        $t=strtotime('+1 day',$t); $ndias++;
      }
    }
  }
  // Grupos: un evento por cada día de la semana marcado, dentro del rango pedido (día, semana o mes).
$scopeG=read_scope('grupos',$u);
if($scopeG!==''){ $diasSem=['L','M','X','J','V','S','D']; foreach(rec_all('grupos') as $r){ if(!can_see('grupos',$r,$u,$scopeG)) continue; $d=$r['data']; $dias=is_array($d['dias']??null)?$d['dias']:[]; if(!$dias) continue; $fi=(string)($d['fecha_inicio']??''); $ff=(string)($d['fecha_fin']??''); $t=strtotime(max($fi==='' ? $desde : $fi,$desde)); $lim=strtotime(min($ff==='' ? $hasta : $ff,$hasta)); $nd=0; while($t&&$t<=$lim&&$nd<2000){ $f2=date('Y-m-d',$t); if(in_array($diasSem[(int)date('N',$t)-1],$dias,true)) $ev[]=['col'=>'grupos','id'=>$r['id'],'titulo'=>(string)($d['nombre']??'#'),'fecha'=>$f2,'hora_inicio'=>(string)($d['hora_inicio']??''),'hora_fin'=>(string)($d['hora_fin']??''),'estado'=>(string)($d['estado']??''),'tipo'=>'Grupo','color'=>(string)($d['color']??'')]; $t=strtotime('+1 day',$t); $nd++; } } }
usort($ev,function($a,$b){ return [$a['fecha'],$a['hora_inicio'],$a['titulo']]<=>[$b['fecha'],$b['hora_inicio'],$b['titulo']]; });
  return ['calendario'=>['anio'=>$y,'mes'=>$m,'eventos'=>$ev]];
}
/* ===== 19. Público, archivos, email y usuarios ===== */

function a_public(array $in,$u0){
  $ip=client_ip(); if(rl_hits('pub','ip:'.$ip,300)>=60) fail('Demasiadas peticiones. Inténtalo en unos minutos.',429); rl_add('pub','ip:'.$ip);
  $t=date('Y-m-d'); $o=['org'=>setting('org_nombre','Asociación'),'actividades'=>[],'eventos'=>[],'contenidos'=>[]];
  foreach(rec_all('actividades') as $r){ $d=$r['data']; if(!empty($d['publica'])&&($d['estado']??'')==='Planificada'&&($d['fecha']??'')>=$t) $o['actividades'][]=['titulo'=>$d['titulo'],'tipo'=>$d['tipo']??'','fecha'=>$d['fecha'],'hora_inicio'=>$d['hora_inicio']??'','hora_fin'=>$d['hora_fin']??'','descripcion'=>$d['descripcion']??'']; }
  foreach(rec_all('eventos') as $r){ $d=$r['data']; if(!empty($d['publico'])&&in_array($d['estado']??'',['Planificado','Abierto'],true)&&($d['fecha']??'')>=$t) $o['eventos'][]=['nombre'=>$d['nombre'],'fecha'=>$d['fecha'],'lugar'=>$d['lugar']??'','precio'=>$d['precio']??0,'descripcion'=>$d['descripcion']??'']; }
  $n=0; foreach(rec_all('contenidos') as $r){ $d=$r['data']; if(empty($d['publicado'])) continue; $o['contenidos'][]=['titulo'=>$d['titulo'],'tipo'=>$d['tipo']??'','cuerpo'=>$d['cuerpo']??'','fecha'=>$d['fecha']??'']; if(++$n>=50) break; }
  usort($o['actividades'],fn($a,$b)=>strcmp($a['fecha'].$a['hora_inicio'],$b['fecha'].$b['hora_inicio']));
  return $o;
}

/* ---------- Archivos adjuntos (fuera del web root, descarga autenticada) ---------- */
/* Límites de subida: 30 archivos/hora y 100/día por usuario, cuota de
   100 MB por usuario y 500 MB en total (archivos que siguen en disco).
   La subida se produce antes del alta del registro, así que para el
   coordinador se valida el destino ANTES de guardar el archivo: debe
   coordinar el grupo o la actividad a la que va el archivo. */
/* Uso real de archivos en disco: lo que cuenta para la cuota (un
   registro sin fichero en disco no cuenta). Devuelve [nº, bytes].
   Con $owner, solo los de ese usuario. Lo usan a_upload() (cuotas) y
   a_health() (contador visible). */
function uploads_uso(?int $owner=null):array{
  $dir=data_dir().'/uploads'; $t=0; $n=0;
  $rows=$owner===null?qa('SELECT path,size FROM files'):qa('SELECT path,size FROM files WHERE owner_id=?',[$owner]);
  foreach($rows as $ff){ $p=$dir.'/'.basename((string)$ff['path']); if(is_file($p)){ $t+=(int)$ff['size']; $n++; } }
  return [$n,$t];
}

/* Subida de archivos: el destino se valida ANTES de guardar el archivo
   (can() + coord_can_add()). Después, el archivo sube a un nombre
   temporal (.staging); ritmo (30/h, 100/día) y cuotas (100 MB por
   usuario, 500 MB en total) se comprueban DENTRO de la transacción
   (BEGIN IMMEDIATE), así dos subidas concurrentes no pueden superar
   la cuota. Si algo falla, se borra el temporal o el registro: nunca
   queda un archivo sin registro ni un registro sin archivo. Solo
   PDF/PNG/JPG de 5 MB. Los temporales sin publicar se eliminan a las
   24 h (cleanup()). */
function a_upload(array $in,array $u){
  $col=(string)($_POST['col']??''); if(!in_array($col,['documentos','economia','subvenciones'],true)) fail('Destino no válido',422);
  if(!is_priv($u)&&!has_role($u,['Voluntario'])) fail('No puedes subir archivos',403);
  /* Destino: can() es la única puerta (los privados ya pueden subir a
     cualquier destino; el coordinador, solo a los suyos). */
  $dest=null;
  if(!is_priv($u)){
    if($col==='documentos') $dest=['entidad'=>(string)($_POST['entidad']??''),'entidad_id'=>(int)($_POST['entidad_id']??0)];
    elseif($col==='economia') $dest=['grupo_id'=>(int)($_POST['grupo_id']??0),'actividad_id'=>(int)($_POST['actividad_id']??0)];
    if(!can($u,'upload',$col,$dest??[])) fail($col==='economia'?'Solo puedes subir facturas de los grupos que coordinas y de sus actividades':'Solo puedes subir archivos a los grupos que coordinas y a sus actividades',403);
  }
  if(empty($_FILES['file'])||$_FILES['file']['error']!==UPLOAD_ERR_OK) fail('No se recibió el archivo',422);
  $f=$_FILES['file']; if($f['size']>5*1024*1024) fail('El archivo supera 5 MB',422);
  if(!is_uploaded_file($f['tmp_name'])) fail('Subida no válida',422);
  $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']); if(!in_array($mime,['application/pdf','image/png','image/jpeg'],true)) fail('Solo se admiten PDF, PNG o JPG',422);
  /* Puesta en escena: el archivo sube a un nombre temporal (.staging). Si
     algo falla después, se borra: nunca queda un archivo sin registro ni
     un registro sin archivo. */
  $dir=data_dir().'/uploads';
  if(!is_dir($dir)&&!@mkdir($dir,0700,true)) fail('No se pudo preparar la carpeta de archivos',500);
  $name=bin2hex(random_bytes(16)).'.bin'; $stage=$dir.'/'.$name.'.staging';
  if(!move_uploaded_file($f['tmp_name'],$stage)) fail('No se pudo guardar el archivo',500); @chmod($stage,0600);
  $orig=preg_replace('/[^\\p{L}\\p{N} ._()-]/u','_',mb_substr(basename((string)$f['name']),0,100));
  $sha=hash_file('sha256',$stage);
  try{
    /* Ritmo y cuota DENTRO de la transacción (BEGIN IMMEDIATE): dos subidas
       concurrentes no pueden pasar la cuota a la vez, porque la segunda
       espera a que la primera registre su archivo. La cuota cuenta el
       archivo nuevo: uso actual + tamaño. */
    $id=tx(function() use($u,$col,$orig,$mime,$f,$name,$sha,$dest){
      if((int)qv('SELECT COUNT(*) FROM files WHERE owner_id=? AND ts>?',[$u['id'],time()-3600])>=30) fail('Límite de 30 archivos por hora',429);
      if((int)qv('SELECT COUNT(*) FROM files WHERE owner_id=? AND ts>?',[$u['id'],time()-86400])>=100) fail('Límite de 100 archivos por día',429);
      if(uploads_uso((int)$u['id'])[1]+(int)$f['size']>100*1024*1024) fail('Cuota de archivos alcanzada (100 MB por usuario)',429);
      if(uploads_uso()[1]+(int)$f['size']>500*1024*1024) fail('Almacenamiento de archivos lleno (500 MB)',429);
      q('INSERT INTO files(name,mime,size,sha,path,col,owner_id,ts) VALUES(?,?,?,?,?,?,?,?)',[$orig,$mime,(int)$f['size'],$sha,$name,$col,$u['id'],time()]);
      return (int)db()->lastInsertId();
    });
  }catch(Throwable $e){ @unlink($stage); throw $e; }
  /* Publicar: renombrar es atómico dentro de la misma carpeta. Si falla,
     se borra el registro: nunca queda un registro sin archivo. */
  if(!@rename($stage,$dir.'/'.$name)){ @unlink($stage); q('DELETE FROM files WHERE id=?',[$id]); fail('No se pudo guardar el archivo',500); }
  audit('upload','files',$id,['col'=>$col,'mime'=>$mime,'destino'=>$dest],$u);
  return ['file'=>['id'=>$id,'name'=>$orig,'size'=>(int)$f['size'],'mime'=>$mime]];
}
function a_file(array $in,array $u){
  $id=(int)($in['id']??0); $f=q1('SELECT * FROM files WHERE id=?',[$id]); if(!$f) fail('Archivo no encontrado',404);
  /* Descargable si algún registro que referencia el archivo es visible para
     el usuario (documento público/propio/de su grupo, factura de un gasto
     de su grupo o de una actividad de su grupo, justificante visible).
     La regla vive en can('ver_documento'). */
  if(!can($u,'ver_documento',null,['file_id'=>$id,'file'=>$f])) fail('No tienes acceso a este archivo',403);
  $p=data_dir().'/uploads/'.basename((string)$f['path']); if(!is_file($p)) fail('El archivo no está disponible en el servidor',404);
  /* 2.1.4: la subida guarda el SHA-256; la descarga lo comprueba. Si el contenido
     no coincide, no se sirve un archivo corrupto o manipulado. */
  if(!empty($f['sha'])&&hash_file('sha256',$p)!==$f['sha']){ audit('file_corrupt','files',$id,['name'=>$f['name']],$u); fail('El archivo está dañado (no coincide con su hash guardado)',500); }
  audit('file_download','files',$id,null,$u);
  header_remove('Content-Type'); $mime=in_array($f['mime']??'', ['application/pdf','image/png','image/jpeg'], true)?$f['mime']:'application/octet-stream'; header('Content-Type: '.$mime); header('Content-Length: '.filesize($p));
  header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode((string)$f['name'])); header('Content-Security-Policy: sandbox'); header('X-Content-Type-Options: nosniff');
  readfile($p); exit;
}

/* ---------- Email (solo a personas ya registradas, con límites) ---------- */
function a_enviar_email(array $in,array $u){
  need($u,PRIV); $from=(string)setting('mail_from','');
  if(!filter_var($from,FILTER_VALIDATE_EMAIL)) fail('Configura el remitente en Ajustes antes de enviar emails',422);
  $to=$in['to']??[]; if(!is_array($to)||!$to||count($to)>50) fail('Indica entre 1 y 50 destinatarios',422);
  $asunto=trim((string)preg_replace('/[\r\n]+/',' ',(string)($in['asunto']??''))); $cuerpo=str_replace(["\r\n","\r"],"\n",(string)($in['cuerpo']??''));
  if($asunto===''||mb_strlen($asunto)>150||trim($cuerpo)===''||mb_strlen($cuerpo)>5000) fail('El asunto (máx. 150) y el mensaje (máx. 5000) son obligatorios',422);
  if(rl_hits('mail','u:'.$u['id'],3600)+count($to)>50) fail('Límite de 50 emails por hora',429);
  $known=[];
  foreach(rec_all('socios') as $r) if(!empty($r['data']['email'])&&($r['data']['estado']??'')!=='Baja') $known[$r['data']['email']]=1;
  foreach(rec_all('voluntarios') as $r) if(!empty($r['data']['email'])&&($r['data']['estado']??'')!=='Baja') $known[$r['data']['email']]=1;
  foreach(qa("SELECT email FROM users WHERE estado='Activo'") as $r) $known[strtolower($r['email'])]=1;
  $sent=0;
  foreach($to as $e){
    $e=strtolower(trim((string)$e)); if(!filter_var($e,FILTER_VALIDATE_EMAIL)||!isset($known[$e])) continue;
    $h="From: $from\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nX-Mailer: GestGam";
    if(@mail($e,'=?UTF-8?B?'.base64_encode($asunto).'?=',wordwrap($cuerpo,70,"\n",false),$h)){ $sent++; rl_add('mail','u:'.$u['id']); }
  }
  audit('email',null,null,['n'=>$sent,'asunto'=>mb_substr($asunto,0,60)],$u); return ['enviados'=>$sent];
}

/* ---------- Administración: usuarios y ajustes ---------- */
/* Usuarios del CRM para el selector de asignación de tareas (Admin/Editor).
   Devuelve nombre, email y roles: así se ve quién es de la Junta antes de asignar. */
function a_users_pick(array $in,array $u){
  need($u,PRIV); $o=[];
  foreach(qa("SELECT id,nombre,email,roles FROM users WHERE estado='Activo' ORDER BY nombre") as $r)
    $o[]=['id'=>(int)$r['id'],'nombre'=>$r['nombre'],'email'=>$r['email'],'roles'=>jd($r['roles'])?:[]];
  return ['users'=>$o];
}
function a_users_list(array $in,array $u){
  /* Junta ve la lista en solo lectura y recortada (sin 2FA, sin último acceso,
     sin socio vinculado). Crear/editar usuarios sigue siendo solo Admin (a_user_save). */
  $junta=!has_role($u,['Admin'])&&has_role($u,['Junta']);
  need($u,$junta?['Junta']:['Admin']);
  $o=[];
  foreach(qa('SELECT id,email,nombre,roles,estado,totp_secret,last_login,socio_id,token_exp FROM users ORDER BY id') as $r)
    $o[]=$junta?['id'=>(int)$r['id'],'email'=>$r['email'],'nombre'=>$r['nombre'],'roles'=>jd($r['roles'])?:[],'estado'=>$r['estado'],'invite_pending'=>!empty($r['token_exp'])&&(int)$r['token_exp']>time()]
    :['id'=>(int)$r['id'],'email'=>$r['email'],'nombre'=>$r['nombre'],'roles'=>jd($r['roles'])?:[],'estado'=>$r['estado'],'totp'=>!empty($r['totp_secret']),'last_login'=>$r['last_login']?(int)$r['last_login']:null,'socio_id'=>$r['socio_id']?(int)$r['socio_id']:null,'invite_pending'=>!empty($r['token_exp'])&&(int)$r['token_exp']>time()];
  return ['users'=>$o];
}
function new_token(int $uid,int $horas=72):string{ $t=bin2hex(random_bytes(32)); q('UPDATE users SET token_hash=?,token_exp=? WHERE id=?',[hash('sha256',$t),time()+$horas*3600,$uid]); return $t; }
function admins_left():int{ return (int)qv('SELECT COUNT(*) FROM users WHERE estado=\'Activo\' AND roles LIKE \'%"Admin"%\''); }
function a_user_save(array $in,array $u){
  need($u,['Admin']); $id=(int)($in['id']??0);
  $nombre=vfield(['t'=>'s','l'=>'Nombre','max'=>100,'req'=>1],$in['nombre']??null);
  $roles=$in['roles']??[]; if(!is_array($roles)||!$roles) fail('Indica al menos un rol',422);
  foreach($roles as $r) if(!in_array($r,ROLES,true)) fail('Rol no válido',422);
  $roles=array_values(array_unique($roles));
  $estado=(string)($in['estado']??'Activo'); if(!in_array($estado,['Activo','Bloqueado','Pendiente'],true)) fail('Estado no válido',422);
  $socio=!empty($in['socio_id'])?(int)$in['socio_id']:null; if($socio&&!rec_get('socios',$socio)) fail('El socio indicado no existe',422);
  $tok=null;
  tx(function() use($in,$u,&$id,$nombre,$roles,$estado,$socio,&$tok){
    if($id){
      $old=q1('SELECT * FROM users WHERE id=?',[$id]); if(!$old) fail('Usuario no encontrado',404); $oldr=jd($old['roles'])?:[];
      /* Cambio sensible: cualquier cambio de roles (también quitar Admin),
         de estado (bloquear/desbloquear) o de vinculación de cuenta exige
         reautenticación, no solo conceder Admin. */
      $ra=$roles; $rb=$oldr; sort($ra); sort($rb);
      if($ra!==$rb||$estado!==($old['estado']??'')||($socio??0)!==(int)($old['socio_id']??0)) reauth($u,$in);
      if($id===(int)$u['id']&&($estado!=='Activo'||!in_array('Admin',$roles,true))) fail('No puedes quitarte tu propio acceso de administrador',422);
      q('UPDATE users SET nombre=?,roles=?,estado=?,socio_id=? WHERE id=?',[$nombre,je($roles),$estado,$socio,$id]);
      if($estado!=='Activo') q('DELETE FROM sessions WHERE user_id=?',[$id]);
      if(admins_left()<1) fail('Debe quedar al menos un administrador activo',422);
      audit('user_update','users',$id,['roles'=>$roles,'estado'=>$estado],$u);
    } else {
      $email=vfield(['t'=>'e','l'=>'Email','req'=>1],$in['email']??null);
      if(q1('SELECT id FROM users WHERE email=?',[$email])) fail('Ya existe un usuario con ese email',409);
      /* Crear una cuenta define sus roles y su vinculación: cambio sensible. */
      reauth($u,$in);
      q('INSERT INTO users(email,nombre,roles,estado,socio_id,created_at) VALUES(?,?,?,?,?,?)',[$email,$nombre,je($roles),'Pendiente',$socio,time()]);
      $id=(int)db()->lastInsertId(); $tok=new_token($id); audit('user_create','users',$id,['roles'=>$roles],$u);
    }
    // Sincronizar ficha de voluntario: un usuario con rol Voluntario debe aparecer en Voluntarios.
    if(in_array('Voluntario',$roles,true)) heal_voluntarios($u);
  });
  return ['id'=>$id,'invite'=>$tok];
}
function a_user_invite(array $in,array $u){
  need($u,['Admin']); reauth($u,$in); $id=(int)($in['id']??0); $x=q1('SELECT id FROM users WHERE id=?',[$id]); if(!$x) fail('Usuario no encontrado',404);
  $t=tx(function() use($id,$u){ $t=new_token($id); audit('user_invite','users',$id,null,$u); return $t; });
  return ['invite'=>$t];
}
/* La ficha de usuario permite cambiar la contraseña y enviarla por correo.
   Solo Admin, con reautenticación. Cierra las sesiones del usuario y registra la acción. */
/* Dirección de la aplicación para los enlaces por correo (ajuste app_url).
   Solo https://, sin parámetros ni fragmentos; nunca se usa el encabezado Host. */
/* Carpeta de datos (ajuste data_dir): ruta absoluta, sin barra final.
   data_dir_norm no falla (para db(): un valor malo se ignora y se sigue
   con la carpeta de por defecto); data_dir_valid sí falla (para Ajustes). */
/* ===== 20. Ajustes y migración de datos ===== */

function data_dir_norm(string $v):string{
  $v=trim($v); if($v==='') return '';
  if(str_contains($v,"\0")) return '';
  if(!preg_match('#^(/|[a-zA-Z]:[\\\\/]|\\\\)#',$v)) return '';
  return rtrim($v,'/\\');
}
function data_dir_valid(string $v):string{
  if(trim($v)==='') return '';
  $n=data_dir_norm($v);
  if($n==='') fail('La carpeta de datos debe ser una ruta absoluta (p. ej. /home/bojosxj/data/gestgam_data)',422);
  $app=realpath(__DIR__)?:__DIR__; $rp=realpath($n)?:$n;
  if($rp===$app||strpos($rp.DIRECTORY_SEPARATOR,$app.DIRECTORY_SEPARATOR)===0) fail('La carpeta de datos debe estar fuera de la web (fuera de la carpeta de la aplicación)',422);
  /* DOCUMENT_ROOT real: una ruta puede estar fuera de la carpeta de la
     app y seguir dentro del webroot (p. ej. /public_html/datos/).
     En Nginx el .htaccess no se interpreta, así que se rechaza. */
  $doc=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false;
  if($doc&&($rp===$doc||strpos($rp.DIRECTORY_SEPARATOR,$doc.DIRECTORY_SEPARATOR)===0)) fail('La carpeta de datos debe estar fuera del webroot (DOCUMENT_ROOT: '.$doc.')',422);
  /* Escritura real: la carpeta (o su ancestro existente más cercano)
     debe ser escribible por el servidor; si no, el ajuste se rechaza
     aquí con un mensaje claro en vez de fallar después al guardar. */
  $p=$rp; while(!is_dir($p)&&dirname($p)!==$p) $p=dirname($p);
  if(!is_writable($p)) fail('La carpeta de datos no tiene permisos de escritura para el servidor ('.$p.')',422);
  return $n;
}
function app_url_valid(string $v):string{
  $v=trim($v);
  if($v==='') return '';
  $p=parse_url($v);
  if(!$p||($p['scheme']??'')!=='https'||empty($p['host'])||!empty($p['query'])||!empty($p['fragment'])||!empty($p['user'])||!empty($p['pass'])) fail('La dirección de la aplicación debe ser una URL https:// válida, sin parámetros ni fragmentos (p. ej. https://tu-dominio/GestGam/)',422);
  return rtrim($v,'/');
}
function app_url():string{
  $v=app_url_valid((string)setting('app_url',''));
  if($v==='') fail('Configura la dirección de la aplicación (app_url) en Ajustes antes de enviar el enlace',422);
  return $v;
}
function a_user_set_password(array $in,array $u){
  need($u,['Admin']); reauth($u,$in);
  $id=(int)($in['id']??0); $x=q1('SELECT * FROM users WHERE id=?',[$id]); if(!$x) fail('Usuario no encontrado',404);
  if($id===(int)$u['id']) fail('Para cambiar tu propia contraseña usa «Seguridad de mi cuenta»',422);
  $send=!empty($in['send_email']);
  if($send){
    /* Enlace de un solo uso, no contraseña: mismo mecanismo que user_invite
       (token aleatorio, solo el hash en la base de datos, caduca en 1 h). */
    $from=(string)setting('mail_from','');
    if(!filter_var($from,FILTER_VALIDATE_EMAIL)) fail('Configura el remitente en Ajustes antes de enviar emails',422);
    if(rl_hits('mail','u:'.$u['id'],3600)+1>50) fail('Límite de 50 emails por hora',429);
    $base=app_url();
    $tok=tx(function() use($id,$u){
      $t=new_token($id,1);
      q('DELETE FROM sessions WHERE user_id=?',[$id]);
      audit('password_reset_link','users',$id,null,$u);
      return $t;
    });
    $org=(string)setting('org_nombre','GestGam');
    $link=$base.'/#set='.$tok;
    $asunto='Crea tu contraseña de '.$org;
    $cuerpo="Hola ".($x['nombre']?:$x['email']).",\n\nUn administrador de ".$org." (GestGam) te ha enviado un enlace para que crees tu contraseña de acceso.\n\n".$link."\n\nEl enlace caduca en 1 hora y solo sirve una vez.\n\nSi no esperabas este mensaje, avisa a la entidad. No respondas a este correo.";
    $h="From: $from\r\nReply-To: $from\r\nContent-Type: text/plain; charset=UTF-8\r\nX-Mailer: GestGam";
    $email_enviado=false;
    if(@mail($x['email'],'=?UTF-8?B?'.base64_encode($asunto).'?=',wordwrap($cuerpo,70,"\n",false),$h)){ $email_enviado=true; rl_add('mail','u:'.$u['id']); }
    return ['email_enviado'=>$email_enviado];
  }
  $new=(string)($in['password']??''); pw_check($new,$x['email']);
  tx(function() use($id,$new,$u){
    q('UPDATE users SET pass_hash=?,pw_changed_at=? WHERE id=?',[pw_hash($new),time(),$id]);
    q('DELETE FROM sessions WHERE user_id=?',[$id]);
    audit('password_reset_admin','users',$id,null,$u);
  });
  return ['email_enviado'=>false];
}
function a_user_logout_all(array $in,array $u){ need($u,['Admin']); $id=(int)($in['id']??0); q('DELETE FROM sessions WHERE user_id=?',[$id]); audit('user_logout_all','users',$id,null,$u); return []; }
function settings_all():array{
  $d=['org_nombre'=>'Asociación','mail_from'=>'','max_horas_dia'=>'12','retencion_anios'=>'5','require_2fa_privileged'=>'1','app_url'=>'','data_dir'=>''];
  foreach($d as $k=>$v) $d[$k]=(string)setting($k,$v);
  /* VERI*FACTU: Ajustes los lee para rellenar los controles. Si no se devuelven, los campos aparecen vacíos y al guardar otros ajustes se sobrescribe la configuración fiscal con valores por defecto. */
  $d['verifactu_enabled']=(string)setting('verifactu_enabled','0');
  $d['verifactu_nif']=(string)setting('verifactu_nif','');
  $d['verifactu_nombre']=(string)setting('verifactu_nombre','');
  $d['verifactu_entorno']=(string)setting('verifactu_entorno','test');
  $d['verifactu_modo']=(string)setting('verifactu_modo','verifactu');
  $d['verifactu_endpoint']=(string)setting('verifactu_endpoint','');
  $d['verifactu_envio_real']=(string)setting('verifactu_envio_real','0');
    /* Auditoría 2.4.1: el certificado sí se configura en Ajustes (rutas).
       La contraseña NUNCA se devuelve al frontend: solo si está
       configurada (variable de entorno o ajuste heredado). */
    $d['verifactu_cert_path']=(string)setting('verifactu_cert_path','');
    $d['verifactu_cert_key']=(string)setting('verifactu_cert_key','');
    $envPass=getenv('GESTGAM_VERIFACTU_CERT_PASS');
    $d['verifactu_cert_pass_configurada']=(($envPass!==false&&(string)$envPass!=='')||setting('verifactu_cert_pass','')!=='')?'1':'0';
  foreach(['org_nif','org_direccion','idioma','sepa_acreedor_id','sepa_nombre','sepa_iban','sepa_bic','sepa_preaviso_dias'] as $k) $d[$k]=(string)setting($k,$k==='idioma'?'es':'');
  $d['data_dir_actual']=data_dir(); $d['data_dir_error']=(string)($GLOBALS['GG_DATA_DIR_ERROR']??'');
  $d['data_en_webroot']=!empty($GLOBALS['GG_DATA_IN_WEBROOT']);
  $doc=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false;
  $d['migracion_sugerida']=$doc?dirname($doc).'/gestgam_data':'';
  return $d;

}
function a_settings_get(array $in,array $u){ need($u,['Admin']); return ['settings'=>settings_all()]; }
function a_settings_save(array $in,array $u){
  need($u,['Admin']); $s=(array)($in['settings']??[]); $new=[];
  $new['org_nombre']=(string)vfield(['t'=>'s','l'=>'Nombre de la entidad','max'=>80,'req'=>1],$s['org_nombre']??null);
  $new['org_nif']=strtoupper(str_replace([' ','-'],'',(string)($s['org_nif']??'')));
  if($new['org_nif']!==''&&!nif_ok($new['org_nif'])) fail('El NIF de la entidad no es válido',422);
  $new['org_direccion']=(string)(vfield(['t'=>'s','l'=>'Dirección de la entidad','max'=>200],$s['org_direccion']??null)??'');
  $new['mail_from']=(string)(vfield(['t'=>'e','l'=>'Remitente de emails'],$s['mail_from']??null)??'');
  $new['app_url']=app_url_valid((string)($s['app_url']??''));
  $new['data_dir']=data_dir_valid((string)($s['data_dir']??''));
  $new['max_horas_dia']=(string)vfield(['t'=>'n','l'=>'Máximo de horas por día','min'=>1,'max'=>24,'req'=>1],$s['max_horas_dia']??null);
  $new['retencion_anios']=(string)vfield(['t'=>'i','l'=>'Años de conservación','min'=>1,'max'=>30,'req'=>1],$s['retencion_anios']??null);
  $new['require_2fa_privileged']=(!empty($s['require_2fa_privileged'])&&$s['require_2fa_privileged']!=='0')?'1':'0';
  $new['idioma']=in_array($s['idioma']??'es',['es','ca'],true)?$s['idioma']:'es';
  $new['sepa_acreedor_id']=strtoupper((string)preg_replace('/[^A-Za-z0-9]/','',(string)($s['sepa_acreedor_id']??'')));
  $new['sepa_nombre']=(string)(vfield(['t'=>'s','l'=>'Nombre del acreedor SEPA','max'=>70],$s['sepa_nombre']??null)??'');
  $new['sepa_iban']=sepa_normalizar_iban((string)($s['sepa_iban']??''));
  if($new['sepa_iban']!==''&&!sepa_validar_iban($new['sepa_iban'])) fail('El IBAN del acreedor SEPA no es válido',422);
  $new['sepa_bic']=strtoupper((string)preg_replace('/[^A-Za-z0-9]/','',(string)($s['sepa_bic']??'')));
  $new['sepa_preaviso_dias']=(string)max(0,min(30,(int)($s['sepa_preaviso_dias']??14)));
  if($new['sepa_bic']!==''&&!preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/',$new['sepa_bic'])) fail('El BIC del acreedor SEPA no es válido',422);
  $new['verifactu_enabled']=(!empty($s['verifactu_enabled'])&&$s['verifactu_enabled']!=='0')?'1':'0';
  $new['verifactu_nif']=strtoupper(str_replace([' ','-'],'',(string)($s['verifactu_nif']??'')));
  if($new['verifactu_nif']!==''&&!nif_ok($new['verifactu_nif'])) fail('El NIF del obligado tributario VERI*FACTU no es válido',422);
  if($new['verifactu_enabled']==='1'&&$new['verifactu_nif']==='') fail('Para activar VERI*FACTU indica el NIF del obligado tributario',422);
  $new['verifactu_nombre']=(string)(vfield(['t'=>'s','l'=>'Nombre del obligado tributario','max'=>120],$s['verifactu_nombre']??null)??'');
  $new['verifactu_entorno']=in_array($s['verifactu_entorno']??'test',['test','prod'],true)?$s['verifactu_entorno']:'test';
  if(($s['verifactu_modo']??'verifactu')==='no_verifactu') fail('El modo sin remisión (no VERI*FACTU) exige firma electrónica XAdES, que GestGam aún no implementa: no se puede activar',422);
  $new['verifactu_modo']='verifactu';
  /* VERI*FACTU: endpoint oficial de la AEAT. Sin URL por defecto: la
     publica la AEAT y puede cambiar. Debe ser https. */
  $new['verifactu_endpoint']=trim((string)($s['verifactu_endpoint']??''));
  if($new['verifactu_endpoint']!==''&&!vf_endpoint_ok($new['verifactu_endpoint'])) fail('El endpoint VERI*FACTU debe ser uno de los oficiales de la AEAT: www1/www2.agenciatributaria.gob.es o prewww1/prewww2.aeat.es, ruta /wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP',422);
  $new['verifactu_envio_real']=(!empty($s['verifactu_envio_real'])&&$s['verifactu_envio_real']!=='0')?'1':'0'; /* Idioma ES/CA: lo lee me_payload y el esquema */
    /* Certificado digital: solo rutas (nunca la contraseña). La ruta debe
       ser un fichero fuera del webroot: un certificado dentro del webroot
       podría descargarse por URL. La contraseña NO se acepta por Ajustes:
       va por variable de entorno GESTGAM_VERIFACTU_CERT_PASS; un ajuste
       heredado verifactu_cert_pass sigue funcionando como respaldo. */
    $docRoot=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false;
    $certPath=trim((string)($s['verifactu_cert_path']??''));
    if($certPath!==''){
      $rp=realpath($certPath);
      if($rp===false||!is_file($rp)||!preg_match('/\.(pem|crt|cer)$/i',$rp)) fail('El certificado VERI*FACTU debe ser un fichero .pem, .crt o .cer válido',422);
      if($docRoot!==false&&str_starts_with($rp,$docRoot.DIRECTORY_SEPARATOR)) fail('El certificado VERI*FACTU debe estar fuera del webroot',422);
      $certPath=$rp;
    }
    $new['verifactu_cert_path']=$certPath;
    $certKey=trim((string)($s['verifactu_cert_key']??''));
    if($certKey!==''){
      $rk=realpath($certKey);
      if($rk===false||!is_file($rk)||!preg_match('/\.(pem|key)$/i',$rk)) fail('La clave del certificado VERI*FACTU debe ser un fichero .pem o .key válido',422);
      if($docRoot!==false&&str_starts_with($rk,$docRoot.DIRECTORY_SEPARATOR)) fail('La clave del certificado VERI*FACTU debe estar fuera del webroot',422);
      $certKey=$rk;
    }
    $new['verifactu_cert_key']=$certKey;
  if($new['require_2fa_privileged']==='0'&&setting('require_2fa_privileged','1')==='1') reauth($u,$in);
  if($new['data_dir']!==(string)setting('data_dir','')) reauth($u,$in);
  tx(function() use($new,$u){ foreach($new as $k=>$v) set_setting($k,$v); audit('settings',null,null,['claves'=>array_keys($new)],$u); });
  /* VERI*FACTU: Ajustes es la única vía para activar/desactivar. Sincroniza la fila del obligado en verifactu_config; los registros fiscales nunca se borran al desactivar. */
  tx(function() use($new){ if($new['verifactu_nif']!==''){ q("INSERT INTO verifactu_config(taxpayer_nif,taxpayer_name,enabled,environment,operating_mode,created_at,updated_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(taxpayer_nif) DO UPDATE SET taxpayer_name=excluded.taxpayer_name,enabled=excluded.enabled,environment=excluded.environment,operating_mode=excluded.operating_mode,updated_at=excluded.updated_at",[$new['verifactu_nif'],$new['verifactu_nombre']!==''?$new['verifactu_nombre']:$new['org_nombre'],$new['verifactu_enabled'],$new['verifactu_entorno'],$new['verifactu_modo'],time(),time()]); } else { q('UPDATE verifactu_config SET enabled=0,updated_at=?',[time()]); } });
  $aviso='';
  if($new['data_dir']!==''&&!is_file($new['data_dir'].'/gestgam.sqlite')) $aviso='La carpeta de datos configurada no existe o no contiene gestgam.sqlite: se seguirá usando la actual hasta que exista.';
  elseif($new['data_dir']!==''&&(!is_writable($new['data_dir'])||!is_writable($new['data_dir'].'/gestgam.sqlite'))) $aviso='La carpeta de datos configurada no es escribible por el servidor (permisos): se seguirá usando la actual hasta que lo sea. La carpeta y gestgam.sqlite deben poder escribirlos el usuario de PHP.';

  return ['settings'=>settings_all(),'aviso_data_dir'=>$aviso];
}

/* Migración de la carpeta de datos fuera del webroot (instalaciones
   antiguas). Solo Admin, con reauth. Copia la base de datos viva y
   toda la carpeta de datos a la ruta de destino (validada: fuera del
   webroot), verifica la copia y apunta el ajuste data_dir a la nueva
   ruta. La siguiente petición ya usa la nueva carpeta; la antigua
   queda como copia de seguridad y no se borra. La app sigue arrancando
   con datos dentro del webroot, pero Ajustes ofrece esta migración. */
function a_migrar_datos(array $in,array $u){
  need($u,['Admin']); reauth($u,$in);
  $dest=data_dir_valid((string)($in['destino']??''));
  if($dest==='') fail('Indica la carpeta de destino (ruta absoluta, fuera del webroot)',422);
  $actual=data_dir(); if($dest===$actual) fail('La carpeta de destino es la actual',422);
  if(is_file($dest.'/gestgam.sqlite')) fail('La carpeta de destino ya contiene una base de datos de GestGam',422);
  if(!is_dir($dest)&&!@mkdir($dest,0700,true)) fail('No se pudo crear la carpeta de destino',500);
  /* Copia bajo bloqueo: BEGIN IMMEDIATE retiene el candado de escritura
     durante toda la copia, así ninguna escritura concurrente puede dejar
     la copia desactualizada. Se copia también el WAL (si lo hay): con el
     candado retenido, base + WAL son un estado consistente. Antes de
     cambiar la ruta activa se verifica la copia: integrity_check,
     esquema y recuentos por tabla. Si algo falla, se borran los archivos
     copiados y la ruta activa no cambia. */
  $copiados=[]; $copiadosN=0;
  try{
    tx(function() use($dest,$actual,&$copiados,&$copiadosN){
      try{ db()->exec('PRAGMA wal_checkpoint(TRUNCATE)'); }catch(Throwable $e){}
      $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($actual,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
      foreach($it as $f){
        $rel=substr($f->getPathname(),strlen($actual)+1);
        if(preg_match('/\\.sqlite-shm$/',$rel)) continue;
        $t=$dest.'/'.$rel;
        if($f->isDir()){ if(!is_dir($t)&&!@mkdir($t,0700,true)) fail('No se pudo crear '.$rel.' en el destino',500); }
        else{ if(!@copy($f->getPathname(),$t)) fail('No se pudo copiar '.$rel,500); @chmod($t,0600); $copiados[]=$t; $copiadosN++; }
      }
      if(!is_file($dest.'/gestgam.sqlite')) fail('La copia no contiene gestgam.sqlite',500);
      $cp=new PDO('sqlite:'.$dest.'/gestgam.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
      if($cp->query('PRAGMA integrity_check')->fetchColumn()!=='ok') fail('La copia no pasa integrity_check',500);
      $esq=function($p){ $r=$p->query("SELECT type,name,tbl_name,sql FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type,name"); return hash('sha256',json_encode($r->fetchAll(PDO::FETCH_ASSOC))); };
      if($esq(db())!==$esq($cp)) fail('La copia no coincide en esquema',500);
      foreach(db()->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $tb){
        $tb=str_replace('"','',(string)$tb);
        if((int)db()->query('SELECT COUNT(*) FROM "'.$tb.'"')->fetchColumn()!==(int)$cp->query('SELECT COUNT(*) FROM "'.$tb.'"')->fetchColumn()) fail('La copia no coincide en recuentos ('.$tb.')',500);
      }
    });
  }catch(Throwable $e){ foreach($copiados as $c) @unlink($c); throw $e; }
  /* El ajuste vive en la base de datos de arranque (la de por defecto),
     no en la viva: se actualiza allí. */
  $e=getenv('GESTGAM_DATA_DIR');
  $boot=($e!==false&&$e!=='')?rtrim($e,'/\\'):(@is_dir(dirname(__DIR__).'/gestgam_data')?dirname(__DIR__).'/gestgam_data':__DIR__.'/data');
  try{
    $pb=new PDO('sqlite:'.$boot.'/gestgam.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $st=$pb->prepare("INSERT INTO settings(k,v) VALUES('data_dir',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v"); $st->execute([$dest]);
  }catch(Throwable $e2){ fail('No se pudo guardar el ajuste en la base de datos de arranque: '.$e2->getMessage(),500); }
  /* El evento debe quedar en la cadena de auditoría de la base NUEVA:
     db() sigue siendo la conexión abierta antes de la migración en esta
     petición, así que audit() lo escribiría en la base anterior. */
  try{
    $nd=new PDO('sqlite:'.$dest.'/gestgam.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $prev=(string)($nd->query('SELECT hash FROM audit ORDER BY id DESC LIMIT 1')->fetchColumn()?:'');
    $row=[time(),isset($u['id'])?(int)$u['id']:null,$u['email']??null,client_ip(),'migrar_datos',null,null,je(['de'=>$actual,'a'=>$dest,'archivos'=>$copiadosN])];
    $h=hash('sha256',$prev.'|'.je($row));
    $st=$nd->prepare('INSERT INTO audit(ts,user_id,email,ip,action,col,rid,detail,prev,hash) VALUES(?,?,?,?,?,?,?,?,?,?)');
    $st->execute(array_merge($row,[$prev,$h]));
  }catch(Throwable $e3){ error_log('GestGam migrar_datos: no se pudo registrar el evento en la base nueva: '.$e3->getMessage()); }
  return ['migrado'=>true,'de'=>$actual,'a'=>$dest,'archivos'=>$copiadosN];
}

/* ---------- Auditoría ---------- */
/* ===== 21. Auditoría y copias ===== */

function a_audit_list(array $in,array $u){
  need($u,['Admin']); $lim=min(200,max(1,(int)($in['limit']??100))); $off=max(0,(int)($in['offset']??0)); $a=trim((string)($in['accion']??''));
  $w=$a!==''?' WHERE action=?':''; $p=$a!==''?[$a]:[];
  $rows=qa('SELECT id,ts,email,ip,action,col,rid,detail FROM audit'.$w.' ORDER BY id DESC LIMIT '.$lim.' OFFSET '.$off,$p);
  $tot=(int)qv('SELECT COUNT(*) FROM audit'.$w,$p);
  return ['rows'=>$rows,'total'=>$tot];
}
function audit_verify():array{
  $st=q('SELECT * FROM audit ORDER BY id ASC'); $prev=''; $n=0;
  while($r=$st->fetch()){
    $row=[(int)$r['ts'],$r['user_id']===null?null:(int)$r['user_id'],$r['email'],$r['ip'],$r['action'],$r['col'],$r['rid']===null?null:(int)$r['rid'],$r['detail']];
    if($r['prev']!==$prev||!hash_equals($r['hash'],hash('sha256',$prev.'|'.je($row)))) return ['ok'=>false,'n'=>$n,'primer_error'=>(int)$r['id']];
    $prev=$r['hash']; $n++;
  }
  return ['ok'=>true,'n'=>$n];
}
function a_audit_verify(array $in,array $u){ need($u,['Admin']); return ['resultado'=>audit_verify()]; }

/* ---------- Copias de seguridad (cifradas con frase propia) ---------- */
function vf_tablas():array{ return ['verifactu_config','verifactu_records','verifactu_chain','verifactu_events','verifactu_queue','verifactu_submissions','verifactu_submission_records','verifactu_responses','verifactu_envios']; }
/* Copia: vuelca las tablas fiscales VERI*FACTU. Sin esto, una restauración
   recuperaba facturas y ajustes pero perdía todo el historial fiscal. */
function vf_dump_tablas():array{ $out=[]; foreach(vf_tablas() as $t){ /* P1: si la tabla existe y no se puede leer, la copia se cancela: un array vacío silencioso ocultaría la pérdida del historial fiscal. Si no existe, VeriFactu nunca se inicializó y se vuelca vacía. */ $ex=qa("SELECT name FROM sqlite_master WHERE type='table' AND name=?",[$t]); if(!$ex){ $out[$t]=[]; continue; } try{ $out[$t]=qa('SELECT * FROM '.$t); }catch(Throwable $e){ audit('backup_vf_error','verifactu',null,['tabla'=>$t,'error'=>$e->getMessage()]); fail('Copia cancelada: no se pudo leer la tabla fiscal '.$t.' ('.$e->getMessage().')',500); } } return $out; }
function dump_payload():array{
  $files=[]; $tot=0; $omitidos=[];
  foreach(qa('SELECT * FROM files') as $f){
    $row=['id'=>(int)$f['id'],'name'=>$f['name'],'mime'=>$f['mime'],'size'=>(int)$f['size'],'sha'=>$f['sha'],'col'=>$f['col'],'owner_id'=>$f['owner_id'],'ts'=>(int)$f['ts']];
    $p=data_dir().'/uploads/'.basename((string)$f['path']);
    if(is_file($p)&&$tot+(int)$f['size']<=15*1048576){ $row['b64']=base64_encode((string)file_get_contents($p)); $tot+=(int)$f['size']; } else $omitidos[]=(string)$f['name'];
    $files[]=$row;
  }
  $T=['records'=>qa('SELECT col,id,data,owner_id,version,created_at,updated_at,deleted_at FROM records'),'seq'=>qa('SELECT col,n FROM seq'),
      'settings'=>qa('SELECT k,v FROM settings WHERE k NOT IN (\'dummy_hash\',\'verifactu_cert_pass\')') /* Auditoría 2.4.2: la contraseña heredada del certificado nunca sale en la copia (la restauración ya la ignoraba; el volcado la exponía). */,'users'=>qa('SELECT id,email,nombre,roles,estado,socio_id,created_at FROM users'),'verifactu'=>vf_dump_tablas()];
  return ['json'=>je(['format'=>'gg-backup','v'=>3,'created'=>date('c'),'app'=>GG_VERSION,'files_omitted'=>!empty($omitidos),'files_omitted_names'=>$omitidos,'tables'=>$T,'files'=>$files]),'omitidos'=>$omitidos];
}
function make_backup(string $pass):array{
  $dp=dump_payload(); $payload=$dp['json']; $salt=random_bytes(16); $iv=random_bytes(12); $key=hash_pbkdf2('sha256',$pass,$salt,600000,32,true);
  $ct=openssl_encrypt($payload,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'ggbk2');
  return ['enc'=>je(['gg'=>'bk2','kdf'=>'pbkdf2-sha256','iter'=>600000,'salt'=>base64_encode($salt),'iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'ct'=>base64_encode($ct)]),'omitidos'=>$dp['omitidos']];
}
function read_backup(string $json,string $pass):array{
  $b=jd($json); if(!is_array($b)||($b['gg']??'')!=='bk2'||($b['iter']??0)!==600000) fail('El archivo no es una copia válida de GestGam',422);
  $salt=base64_decode((string)($b['salt']??''),true); $iv=base64_decode((string)($b['iv']??''),true); $tag=base64_decode((string)($b['tag']??''),true); $ct=base64_decode((string)($b['ct']??''),true);
  if(!$salt||!$iv||!$tag||$ct===false) fail('Copia dañada',422);
  $key=hash_pbkdf2('sha256',$pass,$salt,600000,32,true); $p=openssl_decrypt($ct,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'ggbk2');
  if($p===false) fail('Frase incorrecta o copia manipulada',422);
  $d=jd($p); if(!is_array($d)||($d['format']??'')!=='gg-backup'||!isset($d['tables']['records'],$d['tables']['seq'],$d['tables']['users'])) fail('Contenido de la copia no válido',422);
  return $d;
}
function a_backup(array $in,array $u){
  need($u,['Admin']); reauth($u,$in); $pw=(string)($in['passphrase']??'');
  if(mb_strlen($pw)<14) fail('La frase de la copia debe tener al menos 14 caracteres',422);
  $b=make_backup($pw); audit('backup',null,null,['omitidos'=>$b['omitidos']],$u); return ['file'=>$b['enc'],'name'=>'gestgam-'.date('Ymd-His').'.ggbak','omitidos'=>$b['omitidos']];
}
/* Restaurar una fila desde una copia de seguridad. La tabla ($t) viene de una
   lista cerrada, pero las columnas y los valores vienen del JSON de la copia
   (no fiable): se valida cada columna contra PRAGMA table_info, se
   entrecomilla el identificador y se comprueba que cada valor encaja con el
   tipo real de la columna (INTEGER/REAL/TEXT/BLOB). Un valor que no encaja
   rechaza la copia entera (la restauración corre dentro de tx()). */
function restore_fila(string $t,$row):void{
  if(!is_array($row)||empty($row)) return;
  $info=qa('PRAGMA table_info("'.str_replace('"','""',$t).'")');
  $tipos=[]; $nn=[];
  foreach($info as $c){ $tipos[(string)$c['name']]=(string)($c['type']??''); $nn[(string)$c['name']]=(int)($c['notnull']??0); }
  $cols=[]; $vals=[];
  foreach($row as $c=>$v){
    $c=(string)$c;
    if(!array_key_exists($c,$tipos)) fail('Copia no válida: columna desconocida en '.$t.': '.$c,422);
    if($v===null){ if(!empty($nn[$c])) fail('Copia no válida: '.$t.'.'.$c.' no admite NULL',422); $cols[]='"'.str_replace('"','""',$c).'"'; $vals[]=null; continue; }
    if(is_bool($v)) $v=$v?1:0;
    if(!is_scalar($v)) fail('Copia no válida: '.$t.'.'.$c.' debe ser un valor escalar',422);
    $tipo=strtoupper($tipos[$c]);
    if(str_contains($tipo,'INT')){ if(!is_numeric($v)||(float)$v!=(int)$v) fail('Copia no válida: '.$t.'.'.$c.' debe ser entero',422); $v=(int)$v; }
    elseif(str_contains($tipo,'REAL')||str_contains($tipo,'FLOA')||str_contains($tipo,'DOUB')||str_contains($tipo,'NUMERIC')||str_contains($tipo,'DECIMAL')){ if(!is_numeric($v)) fail('Copia no válida: '.$t.'.'.$c.' debe ser numérico',422); $v=(float)$v; }
    else $v=(string)$v; /* TEXT, VARCHAR, CHAR, BLOB y resto: texto */
    $cols[]='"'.str_replace('"','""',$c).'"'; $vals[]=$v;
  }
  if(!$cols) return;
  q('INSERT INTO "'.str_replace('"','""',$t).'"('.implode(',',$cols).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')',$vals);
}

function a_restore_backup(array $in,array $u){
  need($u,['Admin']); reauth($u,$in); if(($in['confirm']??'')!=='RESTAURAR') fail('Escribe RESTAURAR para confirmar',422);
  /* La copia llega como archivo subido (multipart), no en el cuerpo JSON, para
     que las copias grandes (>1 MB) también se puedan restaurar. Se mantiene la
     vía JSON anterior para compatibilidad con copias ya descargadas. */
  if(!empty($_FILES['file']['tmp_name'])&&is_uploaded_file($_FILES['file']['tmp_name'])){
    if(($_FILES['file']['error']??UPLOAD_ERR_OK)!==UPLOAD_ERR_OK) fail('No se pudo subir el archivo de la copia',400);
    if((int)$_FILES['file']['size']>64*1048576) fail('La copia supera 64 MB',413);
    $json=(string)file_get_contents($_FILES['file']['tmp_name']);
  } else $json=(string)($in['file']??'');
  $p=read_backup($json,(string)($in['passphrase']??''));
  $dir=data_dir().'/backups'; if(!is_dir($dir)&&!@mkdir($dir,0700,true)) fail('No se pudo crear la carpeta de copias',500);
  $snap=$dir.'/pre-restore-'.date('Ymd-His').'.ggsnap'; if(file_put_contents($snap,enc(dump_payload()['json'],'snap'))===false) fail('No se pudo guardar la copia previa; restauración cancelada',500); @chmod($snap,0600);
  $T=$p['tables']; $written=[];
  try{ tx(function() use($p,$T,$u,&$written){
    q('DELETE FROM records'); q('DELETE FROM seq');
    foreach($T['records'] as $r){ if(!isset(schema()[$r['col']])||!is_array(jd($r['data']))) continue;
      q('INSERT INTO records(col,id,data,owner_id,version,created_at,updated_at,deleted_at) VALUES(?,?,?,?,?,?,?,?)',[$r['col'],(int)$r['id'],$r['data'],$r['owner_id'],(int)$r['version'],(int)$r['created_at'],(int)$r['updated_at'],$r['deleted_at']]); }
    foreach($T['seq'] as $s) if(preg_match('/^[a-z0-9_-]{1,40}$/',(string)$s['col']) /* El guion es necesario: factura-AAAA-serie */) q('INSERT INTO seq(col,n) VALUES(?,?)',[$s['col'],(int)$s['n']]);
    /* VERI*FACTU: restaurar las tablas fiscales. Las copias antiguas (v2) no
       las traen: se tratan como vacías, así que no queda historial fiscal
       huérfano de una copia anterior. Los triggers de solo-añadir impiden
       DELETE: se quitan y se recrean al final. La cadena se verifica antes
       de confirmar: si la copia trae una cadena rota, rollback total. */
    if(q1("SELECT COUNT(*) c FROM sqlite_master WHERE type='table' AND name='verifactu_config'")['c']>0){
      $vf=is_array($T['verifactu']??null)?$T['verifactu']:array_fill_keys(vf_tablas(),[]);
      foreach(['verifactu_records_no_update','verifactu_records_no_delete','verifactu_events_no_update','verifactu_events_no_delete'] as $tr) q('DROP TRIGGER IF EXISTS '.$tr);
      foreach(['verifactu_envios','verifactu_responses','verifactu_submission_records','verifactu_submissions','verifactu_queue','verifactu_events','verifactu_chain','verifactu_records','verifactu_config'] as $t) q('DELETE FROM '.$t); /* Auditoría 2.4.1: también verifactu_envios, o el historial viejo quedaba en la base restaurada. */
      foreach(['verifactu_config','verifactu_records','verifactu_envios','verifactu_chain','verifactu_events','verifactu_queue','verifactu_submissions','verifactu_submission_records','verifactu_responses'] as $t){ /* Auditoría 2.4.1: verifactu_envios después de records (referencia registro_id). */
        $rows=$vf[$t]??[]; if(!is_array($rows)) continue;
        if($t==='verifactu_records') usort($rows,fn($a,$b)=>(int)($a['id']??0)<=>(int)($b['id']??0));
        foreach($rows as $row) restore_fila($t,$row);
      }
      q("CREATE TRIGGER IF NOT EXISTS verifactu_records_no_update BEFORE UPDATE ON verifactu_records BEGIN SELECT RAISE(ABORT,'verifactu_records es solo de añadir'); END");
      q("CREATE TRIGGER IF NOT EXISTS verifactu_records_no_delete BEFORE DELETE ON verifactu_records BEGIN SELECT RAISE(ABORT,'verifactu_records es solo de añadir'); END");
      q("CREATE TRIGGER IF NOT EXISTS verifactu_events_no_update BEFORE UPDATE ON verifactu_events BEGIN SELECT RAISE(ABORT,'verifactu_events es solo de añadir'); END");
      q("CREATE TRIGGER IF NOT EXISTS verifactu_events_no_delete BEFORE DELETE ON verifactu_events BEGIN SELECT RAISE(ABORT,'verifactu_events es solo de añadir'); END");
      foreach(qa('SELECT id FROM verifactu_config') as $cfg){ $v=verifactu_verificar_cadena((int)$cfg['id']); if(empty($v['ok'])) fail('La copia trae la cadena VERI*FACTU rota ('.($v['error']??'').'); restauración cancelada',422); $ch=q1('SELECT * FROM verifactu_chain WHERE taxpayer_id=?',[(int)$cfg['id']]); if($ch){ $last=q1('SELECT current_hash FROM verifactu_records WHERE taxpayer_id=? ORDER BY id DESC LIMIT 1',[(int)$cfg['id']]); if($last&&($ch['last_hash']??'')!==$last['current_hash']) fail('La copia trae el puntero de cadena VERI*FACTU incoherente; restauración cancelada',422); } }
    }
    q('DELETE FROM files'); $dir=data_dir().'/uploads'; if(!is_dir($dir)) @mkdir($dir,0700,true);
    foreach(($p['files']??[]) as $f){ $name=bin2hex(random_bytes(16)).'.bin';
      if(!empty($f['b64'])){ $bin=base64_decode($f['b64'],true); if($bin===false||hash('sha256',$bin)!==$f['sha']) continue; if(isset($f['size'])&&strlen($bin)!==(int)$f['size']) continue; $w=file_put_contents($dir.'/'.$name,$bin); if($w===false||$w!==strlen($bin)) fail('No se pudo restaurar un archivo de la copia; restauración cancelada',500); $written[]=$dir.'/'.$name; @chmod($dir.'/'.$name,0600); } else continue;
      q('INSERT INTO files(id,name,mime,size,sha,path,col,owner_id,ts) VALUES(?,?,?,?,?,?,?,?,?)',[(int)$f['id'],$f['name'],in_array($f['mime']??'', ['application/pdf','image/png','image/jpeg'], true)?$f['mime']:'application/octet-stream',(int)$f['size'],$f['sha'],$name,$f['col'],$f['owner_id'],(int)$f['ts']]); }
    foreach($T['users'] as $bu){
      $em=strtolower((string)($bu['email']??'')); if(!filter_var($em,FILTER_VALIDATE_EMAIL)) continue; $ro=jd($bu['roles'])?:['Lector']; $ro=array_values(array_intersect($ro,ROLES)); if(!$ro) $ro=['Lector'];
      $ex=q1('SELECT id FROM users WHERE email=?',[$em]);
      if($ex){ if((int)$ex['id']!==(int)$u['id']) q('UPDATE users SET nombre=?,roles=?,estado=?,socio_id=? WHERE id=?',[(string)$bu['nombre'],je($ro),in_array($bu['estado'],['Activo','Bloqueado','Pendiente'],true)?$bu['estado']:'Bloqueado',$bu['socio_id'],$ex['id']]); }
      else q('INSERT INTO users(email,nombre,roles,estado,socio_id,created_at) VALUES(?,?,?,?,?,?)',[$em,(string)$bu['nombre'],je($ro),'Pendiente',$bu['socio_id'],time()]);
    }
    $enCopia=array_map(fn($x)=>strtolower((string)($x['email']??'')),$T['users']??[]);
    foreach(qa('SELECT id,email FROM users') as $cu){ if((int)$cu['id']!==(int)$u['id']&&!in_array(strtolower((string)$cu['email']),$enCopia,true)) q('UPDATE users SET estado=? WHERE id=?',['Bloqueado',(int)$cu['id']]); }
    foreach($T['settings']??[] as $s){ if(!in_array($s['k'],['org_nombre','org_nif','org_direccion','idioma','mail_from','max_horas_dia','retencion_anios','require_2fa_privileged','sepa_acreedor_id','sepa_nombre','sepa_iban','sepa_bic','verifactu_enabled','verifactu_nif','verifactu_nombre','verifactu_entorno','verifactu_modo','verifactu_endpoint','verifactu_envio_real','verifactu_cert_path','verifactu_cert_key'],true)) continue;
      if(in_array($s['k'],['verifactu_cert_path','verifactu_cert_key'],true)&&(string)$s['v']!==''){ $rp=realpath((string)$s['v']); $dr=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false; if($rp===false||!is_file($rp)||!preg_match('/\.(pem|crt|cer|key)$/i',$rp)||($dr!==false&&str_starts_with($rp,$dr.DIRECTORY_SEPARATOR))) continue; set_setting($s['k'],$rp); continue; }
      set_setting($s['k'],(string)$s['v']); } /* Auditoría 2.4.1: todos los parámetros fiscales salvo verifactu_cert_pass (la contraseña nunca se restaura desde una copia: va por variable de entorno). */
    if(admins_left()<1) fail('La restauración dejaría el sistema sin administradores activos; cancelada',422);
    q('DELETE FROM sessions WHERE id<>?',[$u['sid']]);
    audit('restore',null,null,['creada'=>$p['created']??null,'archivos_omitidos'=>!empty($p['files_omitted'])],$u);
  }); }catch(Throwable $e){ foreach($written as $w) @unlink($w); throw $e; }
  /* Limpieza de huérfanos: archivos físicos que ya no referencia ninguna ficha
     tras la restauración (los antiguos no se borraban). La copia previa
     pre-restore-*.ggsnap permite revertir. */
  $keep=[]; foreach(qa('SELECT path FROM files') as $f) $keep[basename((string)$f['path'])]=1;
  foreach(glob(data_dir().'/uploads/*')?:[] as $f){ if(is_file($f)&&empty($keep[basename($f)])) @unlink($f); }
    $om=[]; foreach(($p['files']??[]) as $f) if(empty($f['b64'])) $om[]=(string)$f['name'];
  return ['aviso'=>'Restaurado. Los usuarios nuevos necesitan un enlace de invitación para fijar su contraseña. AVISO: la copia de seguridad NO incluye app.key (es un fichero aparte). Si has restaurado en otro servidor o has perdido app.key, restáuralo junto a la copia antes de seguir usando la app: sin la clave original, las contraseñas cifradas, el 2FA y los IBAN no se pueden leer, y los manifiestos de esquemas quedan como legado sin HMAC. Si se perdió: vuelve a descargar los esquemas; los IBAN hay que volver a introducirlos desde una fuente externa (extracto bancario o mandato), no se pueden regenerar; las contraseñas se restablecen con un enlace de invitación nuevo y el 2FA se vuelve a configurar con ayuda de un Admin.','omitidos'=>$om];
}

/* ---------- Estado del sistema ---------- */
/* Salud del sistema (solo Admin): checks de entorno, datos fuera del
   webroot, integridad de la base, cadena de auditoría, 2FA, copias y
   uso de almacenamiento. Lo que muestra la pantalla «Copias y estado». */
/* ===== 22. Salud, mantenimiento, CLI y router ===== */

function a_health(array $in,array $u){
  need($u,['Admin']); $c=[]; $add=function($n,$ok,$d='') use(&$c){ $c[]=['name'=>$n,'ok'=>(bool)$ok,'detail'=>(string)$d]; };
  $add('PHP 8.1 o superior',version_compare(PHP_VERSION,'8.1.0','>='),PHP_VERSION);
  foreach(['pdo_sqlite','openssl','mbstring','json','fileinfo'] as $e) $add('Extensión '.$e,extension_loaded($e));
  $add('Conexión HTTPS',is_https(),is_https()?'':'Accedes por HTTP');
  $dd=realpath(data_dir()); $dr=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false;
  $inside=$dd&&$dr&&strpos($dd.DIRECTORY_SEPARATOR,$dr.DIRECTORY_SEPARATOR)===0;
  $add('Datos fuera del web root',!$inside,$inside?'Están dentro del web root. GestGam creó un .htaccess de protección en la carpeta; lo recomendado es moverla fuera (define GESTGAM_DATA_DIR)':'Correcto');
  $add('Integridad de la base de datos',qv('PRAGMA integrity_check')==='ok');
  $add('Claves foráneas',count(qa('PRAGMA foreign_key_check'))===0);
  $av=audit_verify(); $add('Cadena de auditoría',$av['ok'],$av['ok']?($av['n'].' entradas verificadas'):('Rota en la entrada '.$av['primer_error']));
  $kf=data_dir().'/app.key'; $perm=is_file($kf)?substr(sprintf('%o',fileperms($kf)),-3):'?'; $add('Permisos de app.key (600)',$perm==='600',$perm);
  $np=(int)qv('SELECT COUNT(*) FROM users WHERE estado=\'Activo\' AND totp_secret IS NULL AND (roles LIKE \'%"Admin"%\' OR roles LIKE \'%"Editor"%\')'); $add('Admin/Editor con 2FA',$np===0,$np?($np.' sin 2FA'):'');
  $nb=0; $last=0; foreach(glob(data_dir().'/backups/*.ggbak')?:[] as $f){ $nb++; $last=max($last,filemtime($f)); }
  $add('Copia automática reciente (cron)',$last>time()-3*86400,$nb?('Última: '.date('Y-m-d H:i',$last)):'No hay copias automáticas');
  $add('Remitente de email configurado',filter_var(setting('mail_from',''),FILTER_VALIDATE_EMAIL)!==false);
  $dbf=data_dir().'/gestgam.sqlite'; $dbs=is_file($dbf)?filesize($dbf):0;
  $add('Tamaño de la base de datos',true,$dbs>=1048576?round($dbs/1048576,1).' MB':round($dbs/1024).' KB');
  [$nUp,$tUp]=uploads_uso();
  $add('Archivos subidos',$tUp<500*1024*1024,$nUp.' archivos · '.round($tUp/1048576,1).' MB de 500 MB');
  $faltan=0; foreach(qa('SELECT path FROM files') as $fr){ if(!is_file(data_dir().'/uploads/'.basename((string)$fr['path']))) $faltan++; }
  $add('Adjuntos con archivo físico',$faltan===0,$faltan?($faltan.' referencias sin archivo físico: revisa los adjuntos'):'Todos presentes');
  /* 2.1.4: integridad de contenido, no solo existencia. */
  $malos=0; $sin_sha=0; foreach(qa('SELECT path,sha FROM files') as $fr){ $fp=data_dir().'/uploads/'.basename((string)$fr['path']); if(!is_file($fp)) continue; if(empty($fr['sha'])){ $sin_sha++; continue; } if(hash_file('sha256',$fp)!==$fr['sha']) $malos++; }
  $add('Adjuntos con SHA-256 correcto',$malos===0,$malos?($malos.' archivos con hash distinto: posible corrupción'):($sin_sha?('Todos correctos ('.$sin_sha.' sin hash legado)'):'Todos correctos'));
  /* 2.1.4: la última copia automática puede ser incompleta (marcada -INCOMPLETO). */
  $ultimo=null; foreach(glob(data_dir().'/backups/*.ggbak')?:[] as $bf){ if($ultimo===null||filemtime($bf)>filemtime($ultimo)) $ultimo=$bf; }
  if($ultimo!==null){ $inc=str_contains(basename($ultimo),'-INCOMPLETO'); $add('Última copia automática completa',!$inc,$inc?('INCOMPLETA: '.basename($ultimo).' — faltan adjuntos, ver el .txt del mismo nombre'):('Completa: '.basename($ultimo))); }
  else $add('Última copia automática completa',false,'No hay copias automáticas');
  return ['checks'=>$c,'version'=>GG_VERSION];
}

/* ---------- Mantenimiento y CLI (php api.php cron) ---------- */
function cleanup():void{
  q('DELETE FROM sessions WHERE expires<?',[time()]); q('DELETE FROM attempts WHERE ts<?',[time()-86400]);
  q('UPDATE users SET token_hash=NULL,token_exp=NULL WHERE token_exp IS NOT NULL AND token_exp<?',[time()]);
  $used=[]; foreach(['documentos'=>'archivo','economia'=>'factura','subvenciones'=>'justificante'] as $col=>$k) foreach(rec_all($col,false) as $r) if(!empty($r['data'][$k])) $used[(int)$r['data'][$k]]=1;
  foreach(qa('SELECT id,path FROM files WHERE ts<?',[time()-86400]) as $f) if(!isset($used[(int)$f['id']])){ @unlink(data_dir().'/uploads/'.basename((string)$f['path'])); q('DELETE FROM files WHERE id=?',[$f['id']]); }
  /* 2.1.4: subida interrumpida entre el commit y el rename. El registro existe
     pero el archivo sigue en .staging: recuperarlo, no borrarlo. */
  foreach(glob(data_dir().'/uploads/*.staging')?:[] as $st){ $nm=substr(basename($st),0,-strlen('.staging')); if(q1('SELECT id FROM files WHERE path=?',[$nm])) @rename($st,data_dir().'/uploads/'.$nm); }
  /* Restos de subidas interrumpidas: temporales sin publicar. */
  foreach(glob(data_dir().'/uploads/*.staging')?:[] as $st) if(is_file($st)&&filemtime($st)<time()-86400) @unlink($st);
}
function auto_backup():void{
  $pw=getenv('GESTGAM_BACKUP_PASS'); if(!$pw||strlen($pw)<14){ fwrite(STDERR,"GESTGAM_BACKUP_PASS no definida (min. 14 caracteres): sin copia automática\n"); return; }
  $dir=data_dir().'/backups'; if(!is_dir($dir)) @mkdir($dir,0700,true);
  $b=make_backup($pw); $omitidos=$b['omitidos']; $base='gestgam-'.date('Ymd-His');
  /* 2.1.4: una copia automática incompleta se guarda MARCADA, nunca como buena.
     El nombre lleva -INCOMPLETO, hay un .txt con los adjuntos omitidos y se
     escribe una alerta en STDERR (log del cron). Salud la muestra en rojo. */
  if(!empty($omitidos)){
    $f=$dir.'/'.$base.'-INCOMPLETO.ggbak';
    $tmp=$f.'.tmp'; file_put_contents($tmp,$b['enc']); @chmod($tmp,0600); @rename($tmp,$f);
    file_put_contents($dir.'/'.$base.'-INCOMPLETO.txt',"Copia automatica incompleta (".date('c').")\nAdjuntos NO incluidos:\n".implode("\n",$omitidos)."\n");
    fwrite(STDERR,"GestGam: copia automatica INCOMPLETA (omitidos ".count($omitidos)." adjuntos): ".implode(', ',$omitidos)."\n");
  } else {
    $f=$dir.'/'.$base.'.ggbak';
    $tmp=$f.'.tmp'; file_put_contents($tmp,$b['enc']); @chmod($tmp,0600); @rename($tmp,$f);
  }
  $all=glob($dir.'/*.ggbak')?:[]; sort($all); foreach(array_slice($all,0,max(0,count($all)-14)) as $old){ @unlink($old); $txt=str_replace('.ggbak','.txt',$old); if(is_file($txt)) @unlink($txt); }
}
function run_automations():void{
  $hoy=date('Y-m-d');
  foreach(rec_all('automatizaciones') as $a){ $d=$a['data']; if(empty($d['activa'])) continue; $dias=(int)($d['dias_antes']??1);
    if(($d['disparador']??'')==='Actividad próxima'){ $obj=date('Y-m-d',strtotime("+$dias days"));
      foreach(rec_all('actividades') as $r){ $x=$r['data']; if(($x['estado']??'')!=='Planificada'||($x['fecha']??'')!==$obj) continue;
        $tit='Recordatorio: '.$x['titulo'].' ('.$obj.')'; $dup=false; foreach(rec_all('notificaciones') as $n) if(($n['data']['titulo']??'')===$tit) $dup=true;
        if(!$dup) insert_rec('notificaciones',['titulo'=>mb_substr($tit,0,150),'cuerpo'=>mb_substr((string)($d['texto']??''),0,1000),'para_rol'=>'Todos','fecha'=>$hoy]); } }
    if(($d['disparador']??'')==='Cuota pendiente'){ $n=0; foreach(rec_all('pagos') as $r) if(($r['data']['estado']??'')==='Pendiente') $n++;
      $tit='Cuotas pendientes a '.$hoy.': '.$n; $dup=false; foreach(rec_all('notificaciones') as $x) if(($x['data']['titulo']??'')===$tit) $dup=true;
      if($n>0&&!$dup) insert_rec('notificaciones',['titulo'=>$tit,'cuerpo'=>'Revisa la sección de cuotas.','para_rol'=>'Admin','fecha'=>$hoy]); }
  }
}
function cli(array $argv):void{
  $c=$argv[1]??'help';
  if($c==='cron'){ cleanup(); auto_backup(); tx(function(){ heal_voluntarios(); run_automations(); iban_migrar(null,null,['id'=>0,'email'=>'cron']); }); echo "cron ok\n"; }
  elseif($c==='cleanup'){ cleanup(); echo "ok\n"; }
  elseif($c==='backup'){ auto_backup(); echo "ok\n"; }
  else echo "Uso: php api.php cron|cleanup|backup\n";
}

/* ===== 26. DDE: Datos y documentos (importar, exportar, plantillas) ===== */
/* El DDE vive DENTRO de este monolito (como todo en GestGam): sin archivos
   dde.php/dde.js sueltos que se puedan quedar sin subir y dejar la app en 500.
   Las colecciones dde_* viven en `records` como cualquier otra: no hay
   tablas nuevas ni cambios en migrate(). */
const DDE_COLS=['socios','voluntarios','grupos','actividades','contactos','entidades','pertenencias','pagos','donativos','facturas','proyectos','subvenciones','eventos'];
function dde_dedupe(string $col):array{
  return ['socios'=>['dni','email'],'voluntarios'=>['email'],'grupos'=>['nombre'],'actividades'=>['titulo'],'contactos'=>['email'],'entidades'=>['nombre'],'pertenencias'=>['grupo_id','socio_id'],'pagos'=>['socio_id','concepto','vencimiento'],'donativos'=>['donante_email','fecha','importe'],'facturas'=>['serie','numero'],'proyectos'=>['titulo'],'subvenciones'=>['nombre'],'eventos'=>['nombre']][$col]??[];
}
function dde_key(array $d,array $keys):string{
  $parts=[]; foreach($keys as $k){ $v=trim((string)($d[$k]??'')); if($v==='') return ''; $parts[]=mb_strtolower($v); }
  return implode('|',$parts);
}
function dde_csv_parse(string $txt):array{
  /* 2.5.0 RC: se lee con fgetcsv sobre un flujo, que respeta los campos entrecomillados con saltos de línea. El explode("\n") anterior partía esos campos y rompía el CSV. */
  if(str_starts_with($txt,"\xEF\xBB\xBF")) $txt=substr($txt,3);
  $txt=str_replace(["\r\n","\r"],"\n",$txt);
  $nl=strpos($txt,"\n"); $first=$nl===false?$txt:substr($txt,0,$nl);
  $delim=(substr_count($first,';')>=substr_count($first,','))?';':',';
  $fh=fopen('php://temp','r+'); fwrite($fh,$txt); rewind($fh);
  $cols=null; $rows=[];
  while(($vals=fgetcsv($fh,0,$delim))!==false){
    $vacio=true; foreach($vals as $v) if(trim((string)$v)!==''){ $vacio=false; break; }
    if($vacio) continue;
    if($cols===null){ $cols=array_map(fn($c)=>trim((string)$c),$vals); if(!$cols||$cols[0]===''){ fclose($fh); fail('El archivo no tiene cabecera',422); } continue; }
    $r=[]; foreach($cols as $i=>$c) $r[$c]=$vals[$i]??''; $rows[]=$r;
  }
  fclose($fh);
  if($cols===null) fail('El archivo está vacío',422);
  return [$cols,$rows];
}
function dde_xlsx_parse(string $bin):array{
  if(!class_exists('ZipArchive')) fail('Este servidor no tiene la extensión ZIP de PHP: exporta a CSV o pide que la activen.',422);
  $tmp=tempnam(sys_get_temp_dir(),'ggx'); file_put_contents($tmp,$bin);
  $z=new ZipArchive(); if($z->open($tmp)!==true){ @unlink($tmp); fail('El archivo XLSX no se puede abrir',422); }
  $guard=function(string $name) use($z,$tmp){
    $st=$z->statName($name); if($st===false) return false;
    $size=(int)($st['size']??0); $comp=(int)($st['comp_size']??0);
    if($size>20*1024*1024||($comp>0&&$size/$comp>100)){ $z->close(); @unlink($tmp); fail('El archivo XLSX es demasiado grande o sospechoso',422); }
    $data=$z->getFromName($name);
    if($data!==false&&(stripos($data,'<!DOCTYPE')!==false||stripos($data,'<!ENTITY')!==false)){ $z->close(); @unlink($tmp); fail('El archivo XLSX es demasiado grande o sospechoso',422); }
    return $data;
  };
  if($z->numFiles>200){ $z->close(); @unlink($tmp); fail('El archivo XLSX es demasiado grande o sospechoso',422); }
  $ss=[]; $sxml=$guard('xl/sharedStrings.xml');
  if($sxml!==false){ $x=simplexml_load_string($sxml,'SimpleXMLElement',LIBXML_NONET); if($x!==false) foreach($x->si as $si){ $t=''; foreach($si->t as $tt) $t.=(string)$tt; $ss[]=$t; } }
  $dateStyles=[]; $styles=$guard('xl/styles.xml');
  if($styles!==false){ $sx=simplexml_load_string($styles,'SimpleXMLElement',LIBXML_NONET); if($sx!==false){
    $custom=[]; if(isset($sx->numFmts)) foreach($sx->numFmts->numFmt as $nf){ $code=strtolower((string)$nf['formatCode']); if(str_contains($code,'y')||str_contains($code,'d')) $custom[(int)$nf['numFmtId']]=1; }
    $built=[14,15,16,17,22,27,28,29,30,31,32,33,34,35,36,45,46,47,50,57,165,166,167,168,169];
    if(isset($sx->cellXfs)) foreach($sx->cellXfs->xf as $i=>$xf){ $id=(int)$xf['numFmtId']; if(in_array($id,$built,true)||isset($custom[$id])) $dateStyles[(int)$i]=1; }
  } }
  $sheet=$guard('xl/worksheets/sheet1.xml'); $z->close(); @unlink($tmp);
  if($sheet===false) fail('El XLSX no tiene hoja 1',422);
  $x=simplexml_load_string($sheet,'SimpleXMLElement',LIBXML_NONET); if($x===false) fail('El XLSX no se puede leer',422);
  $grid=[];
  foreach($x->sheetData->row as $row){ $n=(int)$row['r']; $grid[$n]=[];
    foreach($row->c as $c){ $ref=(string)$c['r']; $col=''; $i=0; while($i<strlen($ref)&&ctype_alpha($ref[$i])){ $col.=$ref[$i]; $i++; }
      $v=(string)($c->v??''); $t=(string)($c['t']??''); $s=(int)($c['s']??0);
      if($t==='s') $v=$ss[(int)$v]??'';
      elseif($t==='inlineStr'){ $v=''; foreach($c->is->t as $tt) $v.=(string)$tt; }
      elseif($t==='b') $v=$v==='1'?'1':'0';
      elseif($t===''&&is_numeric($v)&&isset($dateStyles[$s])){ $ser=(float)$v; if($ser>=1) $v=date('Y-m-d',(int)round(($ser-25569)*86400)); elseif($ser>0) $v=sprintf('%02d:%02d',(int)floor($ser*24),(int)round((($ser*24)%1)*60)); }
      $grid[$n][$col]=$v;
    }
  }
  if(!isset($grid[1])||!$grid[1]) fail('El XLSX no tiene cabecera',422);
  $cols=[]; $letterToIdx=[];
  foreach($grid[1] as $letter=>$h){ $h=trim((string)$h); if($h==='') continue; $cols[]=$h; $letterToIdx[$letter]=$h; }
  $rows=[];
  foreach($grid as $n=>$g){ if($n===1) continue; $r=[]; foreach($letterToIdx as $letter=>$h) $r[$h]=$g[$letter]??''; if(array_filter($r,fn($v)=>trim((string)$v)!=='')) $rows[]=$r; }
  return [$cols,$rows];
}
function dde_parse_upload(array $in):array{
  $nombre=(string)($in['nombre']??'archivo');
  $b64=(string)($in['contenido']??'');
  if($b64==='') fail('Envía el contenido del archivo',422);
  $bin=base64_decode($b64,true); if($bin===false) fail('El contenido no es base64 válido',422);
  if(strlen($bin)>1048576) fail('El archivo es demasiado grande (máx. 1 MB)',413);
  $ext=strtolower(pathinfo($nombre,PATHINFO_EXTENSION));
  if($ext==='csv') return dde_csv_parse($bin);
  if($ext==='xlsx') return dde_xlsx_parse($bin);
  fail('Formato no soportado: usa CSV o XLSX',422);
}
function dde_row_map(array $row,array $mapeo):array{
  $out=[]; foreach($mapeo as $fc=>$f){ if(is_string($fc)&&is_string($f)&&$f!==''&&array_key_exists($fc,$row)) $out[$f]=$row[$fc]; }
  return $out;
}
function dde_fecha_larga(string $f):string{
  $meses=['','enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];
  if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$f,$m)) return $f;
  return ((int)$m[3]).' de '.$meses[(int)$m[2]].' de '.$m[1];
}
function dde_lineas_factura(int $fid):string{
  $trs='';
  foreach(rec_all('factura_lineas') as $x){ if((int)($x['data']['factura_id']??0)!==$fid) continue; $d=$x['data'];
    $trs.='<tr><td>'.htmlspecialchars((string)($d['descripcion']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.htmlspecialchars((string)($d['cantidad']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.htmlspecialchars((string)($d['precio']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.htmlspecialchars((string)($d['importe']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td></tr>'; }
  if($trs==='') return '';
  return '<table><thead><tr><th>Descripción</th><th>Cantidad</th><th>Precio</th><th>Importe</th></tr></thead><tbody>'.$trs.'</tbody></table>';
}
function vf_tiene_alta(int $fid):bool{
  try{ return (bool)q1("SELECT id FROM verifactu_records WHERE invoice_col='facturas' AND invoice_id=? AND record_type='alta'",[$fid]); }
  catch(Throwable $e){ return false; }
}
function dde_ctx(string $col,?int $id):array{
  $ctx=['fecha'=>date('Y-m-d'),'fecha_larga'=>dde_fecha_larga(date('Y-m-d')),'ejercicio'=>date('Y'),
    'org.nombre'=>(string)setting('org_nombre','Asociación'),'org.email'=>(string)setting('mail_from',''),
    'org.direccion'=>(string)setting('org_direccion',''),'org.nif'=>(string)setting('org_nif',''),'sepa_acreedor_id'=>(string)setting('sepa_acreedor_id','')];
  if($id!==null){ $r=rec_get($col,$id); if($r){ $d=$r['data'];
    foreach($d as $k=>$v){ if(preg_match('/password|passwd|token|secret|hash|clave|2fa/i',$k)) continue; $ctx[$k]=is_array($v)?implode(', ',$v):$v; }
    if($col==='socios'){ $ib=sepa_normalizar_iban((string)(iban_descifrar($d['iban']??'')??'')); $ctx['iban_enmascarado']=$ib===''?'':str_repeat('*',max(0,strlen($ib)-4)).substr($ib,-4); $ctx['iban']=$ctx['iban_enmascarado']; }
    $S=schema()[$col]??[];
    foreach(($S['f']??[]) as $k=>$sp){ if(($sp['t']??'')==='ref'&&!empty($d[$k])){ $tgt=rec_get($sp['c'],(int)$d[$k]); if($tgt){ $sing=rtrim($sp['c'],'s'); foreach($tgt['data'] as $kk=>$vv) $ctx[$sing.'.'.$kk]=is_array($vv)?implode(', ',$vv):$vv; } } }
    if($col==='proyectos'){
      $rp=a_proyecto_resumen(['id'=>$id],['roles'=>['Admin']]);
      foreach(['presupuesto','gastado','ingresado','pendiente_ejecutar','financiacion','concedido','cobrado','justificado'] as $k)
        $ctx[$k]=number_format($rp[$k],2,',','.');
      $ctx['ejecucion_pct']=(string)$rp['ejecucion_pct'];
      $trs=''; foreach($rp['partidas'] as $p) $trs.='<tr><td>'.htmlspecialchars($p['concepto'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.number_format($p['previsto'],2,',','.').'</td><td>'.number_format($p['ejecutado'],2,',','.').'</td></tr>';
      $ctx['partidas_tabla']=$trs===''?'<p>Sin partidas.</p>':'<table><thead><tr><th>Partida</th><th>Previsto (€)</th><th>Ejecutado (€)</th></tr></thead><tbody>'.$trs.'</tbody></table>';
      $trs=''; foreach($rp['indicadores'] as $i) $trs.='<tr><td>'.htmlspecialchars($i['nombre'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.$i['objetivo'].' '.htmlspecialchars($i['unidad'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.$i['resultado'].' '.htmlspecialchars($i['unidad'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td></tr>';
      $ctx['indicadores_tabla']=$trs===''?'<p>Sin indicadores.</p>':'<table><thead><tr><th>Indicador</th><th>Objetivo</th><th>Resultado</th></tr></thead><tbody>'.$trs.'</tbody></table>';
    }
    if($col==='subvenciones'){
      $rs=a_subvencion_resumen(['id'=>$id],['roles'=>['Admin']]);
      $ctx['justificado']=number_format($rs['justificado'],2,',','.');
      $ctx['pendiente_justificar']=number_format($rs['pendiente'],2,',','.');
      $ctx['gastos_sin_factura']=(string)$rs['sin_factura'];
      $ctx['gastos_fuera_plazo']=(string)$rs['fuera_plazo'];
      $trs=''; foreach($rs['partidas'] as $p) $trs.='<tr><td>'.htmlspecialchars($p['concepto'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.number_format($p['previsto'],2,',','.').'</td><td>'.number_format($p['justificado'],2,',','.').'</td><td>'.number_format($p['previsto']-$p['justificado'],2,',','.').'</td></tr>';
      $ctx['partidas_tabla']=$trs===''?'<p>Sin partidas.</p>':'<table><thead><tr><th>Partida</th><th>Previsto (€)</th><th>Justificado (€)</th><th>Diferencia (€)</th></tr></thead><tbody>'.$trs.'</tbody></table>';
      $pids=[]; foreach($rs['partidas'] as $p) $pids[$p['id']]=$p['concepto'];
      $trs=''; foreach(rec_all('economia') as $m){ $md=$m['data'];
        if(($md['tipo']??'')!=='Gasto'||($md['estado']??'')!=='Confirmado') continue;
        if((int)($md['subvencion_id']??0)!==$id&&!isset($pids[(int)($md['subv_partida_id']??0)])) continue;
        $imp=subv_imp($md);
        $trs.='<tr><td>'.htmlspecialchars((string)($md['fecha']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.htmlspecialchars((string)($md['concepto']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.htmlspecialchars((string)($md['proveedor']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.htmlspecialchars($pids[(int)($md['subv_partida_id']??0)]??'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</td><td>'.number_format((float)($md['importe']??0),2,',','.').'</td><td>'.number_format($imp,2,',','.').'</td></tr>'; }
      $ctx['gastos_tabla']=$trs===''?'<p>Sin gastos imputados.</p>':'<table><thead><tr><th>Fecha</th><th>Concepto</th><th>Proveedor</th><th>Partida</th><th>Importe (€)</th><th>Imputado (€)</th></tr></thead><tbody>'.$trs.'</tbody></table>';
    }
    if($col==='facturas'){ $ctx['lineas']=dde_lineas_factura($id);
      $ctx['verifactu_qr']=''; $ctx['verifactu_qr_url']=''; $ctx['verifactu_leyenda']='';
      if(($d['tipo']??'Emitida')==='Emitida'&&($d['estado']??'')!=='Anulada'&&verifactu_activo()&&vf_tiene_alta((int)$id)){ try{ $ctx['verifactu_qr_url']=verifactu_qr_url($d); $qr=vf_qr_svg($ctx['verifactu_qr_url']); $ctx['verifactu_qr']='<img src="data:image/svg+xml;base64,'.base64_encode($qr['svg']).'" alt="Código QR VERI*FACTU" width="35mm" height="35mm">'; $ctx['verifactu_leyenda']='VERI*FACTU — Factura verificable en la sede electrónica de la AEAT'; }catch(Throwable $e){} } }
  } }
  return $ctx;
}
function dde_sanitize_html(string $html):string{
  /* 2.5.2: lista blanca con parser DOM (sustituye al filtro por regex de
     2.5.0 RC). Solo se permiten las etiquetas y atributos necesarios para
     documentos. Se elimina por completo el subárbol de script, style,
     iframe, object, embed, formularios, SVG, vídeo, controles y demás
     contenido ejecutable o no controlado; las demás etiquetas no
     permitidas se "desenvuelven" (se conserva su texto). Los enlaces
     solo admiten http, https, mailto, tel, anclas y relativas sin
     esquema; las imágenes, http/https y data:image base64. Se aplica la
     misma política al previsualizar, guardar y generar (todo pasa por
     dde_render o por plantilla_version). Los <style> embebidos se
     eliminan: la plantilla usa el estilo del documento. */
  if(trim($html)==='') return '';
  if(!class_exists('DOMDocument')) fail('El servidor no tiene la extensión DOM de PHP, obligatoria desde 2.5.3 para sanitizar plantillas. Pide a tu hosting que la active (php-xml).',500);
  $allowed=[
    'p'=>[],'h1'=>[],'h2'=>[],'h3'=>[],'h4'=>[],'h5'=>[],'h6'=>[],
    'ul'=>[],'ol'=>[],'li'=>[],'dl'=>[],'dt'=>[],'dd'=>[],
    'table'=>[],'thead'=>[],'tbody'=>[],'tfoot'=>[],'tr'=>[],'th'=>['colspan','rowspan'],'td'=>['colspan','rowspan'],
    'colgroup'=>[],'col'=>['span'],'caption'=>[],
    'strong'=>[],'em'=>[],'b'=>[],'i'=>[],'u'=>[],'s'=>[],'small'=>[],'sub'=>[],'sup'=>[],'code'=>[],'pre'=>[],
    'abbr'=>[],'cite'=>[],'q'=>[],'mark'=>[],'time'=>[],'address'=>[],
    'a'=>['href','title'],'br'=>[],'hr'=>[],'blockquote'=>[],'div'=>[],'span'=>[],
    'img'=>['src','alt','width','height'],'figure'=>[],'figcaption'=>[],
  ];
  $dropEntire=['script','style','iframe','object','embed','form','base','link','meta','title','noscript','template','svg','math','video','audio','source','track','button','input','select','textarea','label','fieldset','canvas','map','area','frame','frameset','applet','plaintext','xmp','listing','noembed','noframes','dialog','details','summary'];
  $doc=new DOMDocument('1.0','UTF-8');
  $prev=libxml_use_internal_errors(true);
  $doc->loadHTML('<?xml encoding="utf-8"?><div id="gg-sanitize">'.$html.'</div>',LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);
  libxml_clear_errors(); libxml_use_internal_errors($prev);
  $root=$doc->getElementsByTagName('div')->item(0);
  if(!$root) return '';
  $clean=function(DOMNode $node) use(&$clean,$allowed,$dropEntire){
    $again=true;
    while($again){ $again=false;
    foreach(iterator_to_array($node->childNodes) as $ch){
      if($ch instanceof DOMComment||$ch instanceof DOMProcessingInstruction){ $node->removeChild($ch); continue; }
      if(!($ch instanceof DOMElement)) continue;
      $tag=strtolower($ch->tagName);
      if(in_array($tag,$dropEntire,true)){ $node->removeChild($ch); continue; }
      if(!isset($allowed[$tag])){
        foreach(iterator_to_array($ch->childNodes) as $gc) $node->insertBefore($gc,$ch);
        $node->removeChild($ch); $again=true; break;
      }
      $keep=array_merge($allowed[$tag],['class','style']);
      foreach(iterator_to_array($ch->attributes) as $at){
        $an=strtolower($at->name);
        if(!in_array($an,$keep,true)){ $ch->removeAttributeNode($at); continue; }
        if($an==='style'){
          $props=['color','background-color','border','border-top','border-bottom','border-left','border-right','border-width','border-style','border-color','margin','margin-top','margin-bottom','margin-left','margin-right','padding','padding-top','padding-bottom','padding-left','padding-right','text-align','font-size','font-weight','font-family','font-style','line-height','width','max-width','text-decoration','vertical-align'];
          $out=[];
          foreach(explode(';',$at->value) as $decl){ $kv=explode(':',$decl,2); if(count($kv)!==2) continue;
            $p=strtolower(trim($kv[0])); $v=trim($kv[1]);
            if(!in_array($p,$props,true)) continue;
            if(!preg_match('/^[a-zA-Z0-9#(),.%\s\x27\x22-]+$/',$v)) continue;
            if(preg_match('/url|expression|javascript|import|behavior/i',$v)) continue;
            if($p==='font-family'&&!preg_match('/^(Arial|Helvetica|Georgia|Times New Roman|Verdana|Courier New|sans-serif|serif|monospace)(\s*,\s*(Arial|Helvetica|Georgia|Times New Roman|Verdana|Courier New|sans-serif|serif|monospace))*$/i',$v)) continue;
            $out[]=$p.':'.$v;
          }
          if($out) $ch->setAttribute('style',implode(';',$out)); else $ch->removeAttribute('style');
          continue;
        }
        if($an==='href'||$an==='src'){
          $v=preg_replace('/[\x00-\x1F\x7F]/','',trim($at->value));
          $ok=false;
          if($tag==='a'&&$an==='href'){
            if(preg_match('#^(https?://|mailto:|tel:|#)#i',$v)) $ok=true;
            elseif($v!==''&&$v[0]!=='/'&&strpos($v,':')===false) $ok=true;
          }
          if($tag==='img'&&$an==='src'&&(preg_match('#^https?://#i',$v)||preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i',$v))) $ok=true;
          if($ok) $ch->setAttribute($an,$v); else $ch->removeAttributeNode($at);
        }
        if($an==='width'||$an==='height'){ if(!preg_match('/^\d{1,4}$/',$at->value)) $ch->removeAttributeNode($at); }
      }
      $clean($ch);
    }
    }
  };
  $clean($root);
  $out='';
  foreach(iterator_to_array($root->childNodes) as $ch) $out.=$doc->saveHTML($ch);
  return $out;
}
function dde_render(string $html,array $ctx,array &$vacias):string{
  $vacias=[];
  $html=preg_replace('/\{\{\s*verifactu_qr\s*\}\}/i','%%GG_VERIFACTU_QR%%',$html);
  $html=dde_sanitize_html($html);
  $out=preg_replace_callback('/\{\{\s*([a-z_][a-z0-9_.]*)\s*\}\}/i',function($m) use($ctx,&$vacias){
    $k=$m[1]; if(!array_key_exists($k,$ctx)){ $vacias[]=$k; return ''; }
    if($k==='lineas') return (string)$ctx[$k];
    return htmlspecialchars((string)$ctx[$k],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
  },$html);
  $out=dde_sanitize_html((string)$out);
  return str_replace('%%GG_VERIFACTU_QR%%',(string)($ctx['verifactu_qr']??''),$out);
}
/* ---------- 2.6.0: PDF generado por backend (PHP puro, sin librerías) ----------
   Convierte el HTML sanitizado del documento a bloques (títulos,
   párrafos, listas, tablas, citas) y los maqueta en A4 con Helvetica
   (fuente core de PDF, sin incrustar). Orientación según la plantilla.
   Las imágenes no se renderizan todavía. */
function dde_pdf_w(string $s,float $size,bool $bold=false):float{
  static $W=null;
  if($W===null){
    $W=array_fill(0,256,556);
    $base=[32=>278,33=>278,34=>355,35=>556,36=>556,37=>889,38=>667,39=>191,40=>333,41=>333,42=>389,43=>584,44=>278,45=>333,46=>278,47=>278,
    48=>556,49=>556,50=>556,51=>556,52=>556,53=>556,54=>556,55=>556,56=>556,57=>556,58=>278,59=>278,60=>584,61=>584,62=>584,63=>556,64=>1015,
    65=>667,66=>667,67=>722,68=>722,69=>667,70=>611,71=>778,72=>722,73=>278,74=>500,75=>667,76=>556,77=>833,78=>722,79=>778,80=>667,81=>778,82=>722,83=>667,84=>611,85=>722,86=>667,87=>944,88=>667,89=>667,90=>611,
    91=>278,92=>278,93=>278,94=>469,95=>556,96=>222,
    97=>556,98=>556,99=>500,100=>556,101=>556,102=>278,103=>556,104=>556,105=>222,106=>222,107=>500,108=>222,109=>833,110=>556,111=>556,112=>556,113=>556,114=>333,115=>500,116=>278,117=>556,118=>500,119=>722,120=>500,121=>500,122=>500,
    123=>334,124=>260,125=>334,126=>584,
    128=>556,133=>1000,145=>222,146=>222,147=>400,148=>400,149=>500,150=>556,151=>1000,
    160=>278,161=>333,162=>556,163=>556,164=>556,165=>556,166=>260,167=>556,168=>333,169=>737,170=>370,171=>556,172=>584,173=>333,174=>737,175=>333,
    176=>400,177=>584,178=>333,179=>333,180=>333,181=>556,182=>537,183=>278,184=>333,185=>333,186=>365,187=>556,188=>834,189=>834,190=>834,191=>611,
    192=>667,193=>667,194=>667,195=>667,196=>667,197=>667,198=>1000,199=>722,200=>667,201=>667,202=>667,203=>667,204=>278,205=>278,206=>278,207=>278,
    208=>722,209=>722,210=>778,211=>778,212=>778,213=>778,214=>778,215=>584,216=>778,217=>722,218=>722,219=>722,220=>722,221=>667,222=>667,223=>611,
    224=>556,225=>556,226=>556,227=>556,228=>556,229=>556,230=>889,231=>500,232=>556,233=>556,234=>556,235=>556,236=>278,237=>278,238=>278,239=>278,
    240=>556,241=>556,242=>556,243=>556,244=>556,245=>556,246=>556,247=>584,248=>611,249=>556,250=>556,251=>556,252=>556,253=>500,254=>556,255=>500];
    foreach($base as $k=>$v) $W[$k]=$v;
  }
  $w=0; $n=strlen($s);
  for($i=0;$i<$n;$i++) $w+=$W[ord($s[$i])];
  return $w*$size/1000*($bold?1.03:1);
}
function dde_pdf_enc(string $s):string{ return mb_convert_encoding($s,'Windows-1252','UTF-8'); }
function dde_pdf_esc(string $s):string{
  $o=''; $n=strlen($s);
  for($i=0;$i<$n;$i++){ $c=$s[$i]; $b=ord($c);
    if($c==='\\'||$c==='('||$c===')') $o.='\\'.$c;
    elseif($b<32||$b>126) $o.='\\'.str_pad(decoct($b),3,'0',STR_PAD_LEFT);
    else $o.=$c;
  }
  return $o;
}
function dde_style_parse(string $style):array{
  $o=[]; foreach(explode(';',$style) as $d){ $kv=explode(':',$d,2); if(count($kv)===2) $o[strtolower(trim($kv[0]))]=trim($kv[1]); }
  return $o;
}
function dde_color_rgb(string $v):?array{
  $v=strtolower(trim($v));
  $named=['black'=>'#000000','white'=>'#ffffff','red'=>'#ff0000','green'=>'#008000','blue'=>'#0000ff','gray'=>'#808080','grey'=>'#808080','orange'=>'#ffa500','purple'=>'#800080','brown'=>'#a52a2a','pink'=>'#ffc0cb','yellow'=>'#ffff00','navy'=>'#000080','teal'=>'#008080','maroon'=>'#800000','silver'=>'#c0c0c0'];
  if(isset($named[$v])) $v=$named[$v];
  if(preg_match('/^#([0-9a-f]{3})$/',$v,$m)) $v='#'.$m[1][0].$m[1][0].$m[1][1].$m[1][1].$m[1][2].$m[1][2];
  if(preg_match('/^#([0-9a-f]{6})$/',$v,$m)) return [hexdec(substr($m[1],0,2))/255,hexdec(substr($m[1],2,2))/255,hexdec(substr($m[1],4,2))/255];
  if(preg_match('/^rgb\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*\)$/',$v,$m)) return [min(255,(int)$m[1])/255,min(255,(int)$m[2])/255,min(255,(int)$m[3])/255];
  return null;
}
function dde_px(string $v):float{ return preg_match('/^([0-9.]+)(px|pt|mm)?$/',trim($v),$m)?(float)$m[1]*(($m[2]??'px')==='mm'?2.83:(($m[2]??'px')==='px'?0.75:1)):0; }
function dde_pad(array $st):array{ $p=[0,0,0,0];
  if(!empty($st['padding'])){ $v=array_map('dde_px',preg_split('/\s+/',trim($st['padding'])));
    $p=count($v)===1?[$v[0],$v[0],$v[0],$v[0]]:(count($v)===2?[$v[0],$v[1],$v[0],$v[1]]:(count($v)===3?[$v[0],$v[1],$v[2],$v[1]]:array_pad($v,4,0))); }
  foreach(['padding-top'=>0,'padding-right'=>1,'padding-bottom'=>2,'padding-left'=>3] as $k=>$i) if(isset($st[$k])) $p[$i]=dde_px($st[$k]);
  return $p; }
function dde_html_blocks(string $html):array{
  $doc=new DOMDocument('1.0','UTF-8');
  $prev=libxml_use_internal_errors(true);
  $doc->loadHTML('<?xml encoding="utf-8"?><div>'.$html.'</div>',LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);
  libxml_clear_errors(); libxml_use_internal_errors($prev);
  $root=$doc->getElementsByTagName('div')->item(0);
  $blocks=[];
  $runs=function(DOMNode $node,bool $b=false,bool $i=false) use(&$runs):array{
    $out=[];
    foreach($node->childNodes as $ch){
      if($ch instanceof DOMText){
        $t=preg_replace('/\s+/u',' ',$ch->nodeValue);
        if($t!=='') $out[]=['t'=>$t,'b'=>$b,'i'=>$i];
      } elseif($ch instanceof DOMElement){
        $tag=strtolower($ch->tagName);
        if($tag==='br'){ $out[]=['t'=>"\n",'b'=>$b,'i'=>$i]; continue; }
        if($tag==='img') continue;
        $nb=$b||in_array($tag,['strong','b'],true);
        $ni=$i||in_array($tag,['em','i'],true);
        foreach($runs($ch,$nb,$ni) as $r) $out[]=$r;
      }
    }
    return $out;
  };
  $walk=function(DOMNode $node,array $inherit=[]) use(&$walk,&$blocks,$runs){
    foreach($node->childNodes as $ch){
      if($ch instanceof DOMText){
        $t=trim(preg_replace('/\s+/u',' ',$ch->nodeValue));
        if($t!=='') $blocks[]=['type'=>'p','runs'=>[['t'=>$t,'b'=>false,'i'=>false]],'style'=>$inherit];
        continue;
      }
      if(!($ch instanceof DOMElement)) continue;
      $tag=strtolower($ch->tagName);
      if(in_array($tag,['h1','h2','h3','h4','h5','h6','p','blockquote','figcaption','address','pre'],true)){
        $r=$runs($ch); if($r) $blocks[]=['type'=>$tag,'runs'=>$r,'style'=>array_merge($inherit,dde_style_parse($ch->getAttribute('style')))];
      } elseif($tag==='ul'||$tag==='ol'){
        $n=0;
        foreach($ch->childNodes as $li){
          if($li instanceof DOMElement&&strtolower($li->tagName)==='li'){
            $n++; $r=$runs($li);
            array_unshift($r,['t'=>($tag==='ol'?$n.'. ':'• '),'b'=>false,'i'=>false]);
            $blocks[]=['type'=>'li','runs'=>$r,'style'=>array_merge($inherit,dde_style_parse($li->getAttribute('style')))];
          }
        }
      } elseif($tag==='table'){
        $rows=[];
        foreach($ch->getElementsByTagName('tr') as $tr){
          $cells=[]; $head=false;
          foreach($tr->childNodes as $td){
            if($td instanceof DOMElement&&in_array(strtolower($td->tagName),['td','th'],true)){
              if(strtolower($td->tagName)==='th') $head=true;
              $cells[]=['runs'=>$runs($td),'style'=>dde_style_parse($td->getAttribute('style'))];
            }
          }
          if($cells) $rows[]=['cells'=>$cells,'head'=>$head];
        }
        if($rows) $blocks[]=['type'=>'table','rows'=>$rows];
      } elseif($tag==='hr'){
        $blocks[]=['type'=>'hr'];
      } else {
        /* Contenedor (div de cabecera, etc.): sus estilos se heredan. */
        $walk($ch,array_merge($inherit,dde_style_parse($ch->getAttribute('style'))));
      }
    }
  };
  if($root) $walk($root);
  return $blocks;
}
function dde_pdf_lines(array $runs,float $size,float $maxW):array{
  $words=[];
  foreach($runs as $r){
    $t=dde_pdf_enc($r['t']);
    foreach(preg_split('/(\s+)/',$t,-1,PREG_SPLIT_DELIM_CAPTURE|PREG_SPLIT_NO_EMPTY) as $part){
      if(strpos($part,"\n")!==false){ $words[]=['t'=>"\n",'b'=>$r['b'],'i'=>$r['i'],'w'=>0]; continue; }
      $words[]=['t'=>$part,'b'=>$r['b'],'i'=>$r['i'],'w'=>dde_pdf_w($part,$size,$r['b'])];
    }
  }
  $lines=[]; $line=[]; $lw=0;
  foreach($words as $wd){
    if($wd['t']==="\n"){ $lines[]=$line; $line=[]; $lw=0; continue; }
    $isSpace=trim($wd['t'])==='';
    if($lw+$wd['w']>$maxW&&$line){
      while($line&&trim(end($line)['t'])==='') array_pop($line);
      $lines[]=$line; $line=[]; $lw=0;
      if($isSpace) continue;
    }
    $line[]=$wd; $lw+=$wd['w'];
  }
  if($line) $lines[]=$line;
  if(!$lines) $lines[]=[];
  return $lines;
}
function dde_pdf_build(array $blocks,string $orient,?array $qr=null):string{
  $landscape=($orient==='Horizontal');
  $PW=$landscape?841.89:595.28; $PH=$landscape?595.28:841.89;
  $M=56.0; $maxW=$PW-2*$M; $top=$PH-$M; $bottom=$M+18;
  $pages=[]; $ops=''; $y=$top;
  $newPage=function() use(&$pages,&$ops,&$y,$top){ $pages[]=$ops; $ops=''; $y=$top; };
  $text=function(float $x,float $yy,array $line,float $size) use(&$ops){
    $cx=$x;
    foreach($line as $r){
      if($r['t']==='') continue;
      $f=$r['b']&&$r['i']?'F4':($r['b']?'F2':($r['i']?'F3':'F1'));
      $ops.='BT /'.$f.' '.number_format($size,1,'.','').' Tf '.number_format($cx,1,'.','').' '.number_format($yy,1,'.','').' Td ('.dde_pdf_esc($r['t']).") Tj ET\n";
      $cx+=$r['w'];
    }
  };
  foreach($blocks as $bl){
    $type=$bl['type'];
    if($type==='hr'){
      if($y-18<$bottom) $newPage();
      $y-=8; $ops.='0.75 G 0.6 w '.$M.' '.number_format($y,1,'.','').' m '.number_format($PW-$M,1,'.','').' '.number_format($y,1,'.','')." l S 0 G\n"; $y-=10; continue;
    }
    if($type==='table'){
      $cols=0; foreach($bl['rows'] as $row) $cols=max($cols,count($row['cells']));
      if($cols===0) continue;
      $nat=array_fill(0,$cols,0);
      foreach($bl['rows'] as $row) foreach($row['cells'] as $ci=>$cell){
        $w=0; foreach(($cell['runs']??$cell) as $r) $w+=dde_pdf_w(dde_pdf_enc($r['t']),10,$r['b']||$row['head']);
        $nat[$ci]=max($nat[$ci],$w);
      }
      $sum=array_sum($nat); if($sum<=0) $sum=1;
      $widths=[]; foreach($nat as $n) $widths[]=max(40,$maxW*$n/$sum);
      $tw=array_sum($widths); if($tw>$maxW){ $f=$maxW/$tw; foreach($widths as $i=>$w) $widths[$i]=$w*$f; }
      $y-=6;
      foreach($bl['rows'] as $row){
        $cellLines=[]; $maxLines=1;
        foreach($row['cells'] as $ci=>$cell){
          $runs=$cell['runs']??$cell;
          if($row['head']) foreach($runs as $ri=>$r) $runs[$ri]['b']=true;
          $cp=dde_pad($cell['style']??[]); $ls=dde_pdf_lines($runs,10,max(20,$widths[$ci]-8-$cp[1]-$cp[3]));
          $cellLines[$ci]=$ls; $maxLines=max($maxLines,count($ls));
        }
        $vpad=0; foreach($row['cells'] as $cell){ $cp=dde_pad($cell['style']??[]); $vpad=max($vpad,$cp[0]+$cp[2]); }
        $rowH=$maxLines*13+6+$vpad;
        if($y-$rowH<$bottom) $newPage();
        $x=$M;
        foreach($cellLines as $ci=>$ls){
          $cst=$row['cells'][$ci]['style']??[];
          $bg=isset($cst['background-color'])?dde_color_rgb($cst['background-color']):null;
          if($bg) $ops.=number_format($bg[0],3,'.','').' '.number_format($bg[1],3,'.','').' '.number_format($bg[2],3,'.','').' rg '.$x.' '.number_format($y-$rowH+4,1,'.','').' '.number_format($widths[$ci],1,'.','').' '.number_format($rowH,1,'.','')." re f 0 g\n";
          $fg=isset($cst['color'])?dde_color_rgb($cst['color']):null;
          if($fg) $ops.=number_format($fg[0],3,'.','').' '.number_format($fg[1],3,'.','').' '.number_format($fg[2],3,'.','')." rg\n";
          $cp=dde_pad($cst); $ly=$y-13-$cp[0];
          foreach($ls as $line){ $lw=0; foreach($line as $r) $lw+=$r['w'];
            $ax=$x+4+$cp[3];
            if(($cst['text-align']??'')==='center') $ax=$x+max(0,($widths[$ci]-$lw)/2);
            elseif(($cst['text-align']??'')==='right') $ax=$x+max(0,$widths[$ci]-$lw-4-$cp[1]);
            $text($ax,$ly,$line,10); $ly-=13; }
          if($fg) $ops.="0 g\n";
          $ops.='0.85 G 0.5 w '.number_format($x,1,'.','').' '.number_format($y+4,1,'.','').' m '.number_format($x,1,'.','').' '.number_format($y-$rowH+4,1,'.','')." l S 0 G\n";
          $x+=$widths[$ci];
        }
        $ops.='0.85 G 0.5 w '.$M.' '.number_format($y-$rowH+4,1,'.','').' m '.number_format($M+array_sum($widths),1,'.','').' '.number_format($y-$rowH+4,1,'.','')." l S 0 G\n";
        $y-=$rowH;
      }
      $y-=8; continue;
    }
    $size=['h1'=>20,'h2'=>16,'h3'=>13,'h4'=>12,'h5'=>11,'h6'=>11][$type]??11;
    $before=['h1'=>14,'h2'=>12,'h3'=>10][$type]??0;
    $after=['h1'=>8,'h2'=>6,'h3'=>5,'li'=>2][$type]??6;
    $indent=$type==='li'?18:($type==='blockquote'?18:0);
    $runs=$bl['runs'];
    if(in_array($type,['h1','h2','h3','h4','h5','h6'],true)) foreach($runs as $ri=>$r) $runs[$ri]['b']=true;
    if($type==='blockquote') foreach($runs as $ri=>$r) $runs[$ri]['i']=true;
    $st=$bl['style']??[];
    if(!empty($st['font-size'])&&preg_match('/^([0-9.]+)(px|pt)?$/',$st['font-size'],$m)) $size=max(7,min(36,(float)$m[1]*(($m[2]??'pt')==='px'?0.75:1)));
    if(($st['font-weight']??'')==='bold'||(int)($st['font-weight']??0)>=600) foreach($runs as $ri=>$r) $runs[$ri]['b']=true;
    $bp=dde_pad($st); $lines=dde_pdf_lines($runs,$size,$maxW-$indent-$bp[1]-$bp[3]);
    $lh=$size*1.35;
    $y-=$before+$bp[0]+(isset($st['margin-top'])?dde_px($st['margin-top']):0);
    $bg=isset($st['background-color'])?dde_color_rgb($st['background-color']):null;
    if($bg) $ops.=number_format($bg[0],3,'.','').' '.number_format($bg[1],3,'.','').' '.number_format($bg[2],3,'.','').' rg '.$M.' '.number_format($y-count($lines)*$lh-$bp[2],1,'.','').' '.number_format($maxW,1,'.','').' '.number_format(count($lines)*$lh+$bp[0]+$bp[2],1,'.','')." re f 0 g\n";
    $fg=isset($st['color'])?dde_color_rgb($st['color']):null;
    if($fg) $ops.=number_format($fg[0],3,'.','').' '.number_format($fg[1],3,'.','').' '.number_format($fg[2],3,'.','')." rg\n";
    foreach($lines as $line){
      if($y-$lh<$bottom) $newPage();
      $y-=$lh;
      $lw=0; foreach($line as $r) $lw+=$r['w'];
      $ax=$M+$indent+$bp[3];
      if(($st['text-align']??'')==='center') $ax=$M+max(0,($maxW-$lw)/2);
      elseif(($st['text-align']??'')==='right') $ax=$M+max(0,$maxW-$lw);
      $text($ax,$y+$size*0.35,$line,$size);
    }
    if($fg) $ops.="0 g\n";
    $y-=$bp[2]+(isset($st['margin-bottom'])?dde_px($st['margin-bottom']):0);
    $y-=$after;
  }
  if($qr&&!empty($qr['modulos'])){ $size=(int)$qr['modulos']; $mm=35*72/25.4; $cell=$mm/($size+8); if($y-$mm-30<$bottom) $newPage(); $y-=$mm; $x0=$M;
    $ops.='1 g '.number_format($x0,1,'.','').' '.number_format($y,1,'.','').' '.number_format($mm,1,'.','').' '.number_format($mm,1,'.','')." re f 0 g\n";
    foreach($qr['matriz'] as $ry=>$row) foreach($row as $rx=>$on){ if(!$on) continue; $ops.=number_format($x0+($rx+4)*$cell,2,'.','').' '.number_format($y+$mm-($ry+5)*$cell,2,'.','').' '.number_format($cell,2,'.','').' '.number_format($cell,2,'.','')." re f\n"; }
    $y-=16; $ley='VERI*FACTU — Factura verificable en la sede electrónica de la AEAT'; $ops.='BT /F1 9 Tf '.number_format($M,1,'.','').' '.number_format($y,1,'.','').' Td ('.dde_pdf_esc(dde_pdf_enc($ley)).") Tj ET\n"; }
  $pages[]=$ops;
  $total=count($pages);
  foreach($pages as $i=>$pg){
    $foot=dde_pdf_enc('Página '.($i+1).' de '.$total);
    $fw=dde_pdf_w($foot,8);
    $pages[$i]=$pg.'BT /F1 8 Tf 0.45 g '.number_format(($PW-$fw)/2,1,'.','').' '.number_format($M-22,1,'.','').' Td ('.dde_pdf_esc($foot).") Tj ET 0 g\n";
  }
  $objs=[];
  $objs[1]='<< /Type /Catalog /Pages 2 0 R >>';
  $kids=''; $next=3; $pageIds=[];
  foreach($pages as $i=>$pg){ $pageIds[]=$next; $kids.=$next.' 0 R '; $next+=2; }
  $objs[2]='<< /Type /Pages /Kids ['.trim($kids).'] /Count '.$total.' >>';
  $fontBase=$next;
  foreach($pages as $i=>$pg){
    $pid=$pageIds[$i]; $cid=$pid+1;
    $objs[$pid]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.number_format($PW,2,'.','').' '.number_format($PH,2,'.','').'] /Resources << /Font << /F1 '.$fontBase.' 0 R /F2 '.($fontBase+1).' 0 R /F3 '.($fontBase+2).' 0 R /F4 '.($fontBase+3).' 0 R >> >> /Contents '.$cid.' 0 R >>';
    if(function_exists('gzcompress')){ $c=gzcompress($pg,9); if($c!==false){ $objs[$cid]='<< /Length '.strlen($c).' /Filter /FlateDecode >>'."\nstream\n".$c."\nendstream"; continue; } }
    $objs[$cid]='<< /Length '.strlen($pg).' >>'."\nstream\n".$pg."\nendstream";
  }
  $objs[$fontBase]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
  $objs[$fontBase+1]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
  $objs[$fontBase+2]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';
  $objs[$fontBase+3]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-BoldOblique /Encoding /WinAnsiEncoding >>';
  $pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
  $offsets=[]; ksort($objs);
  foreach($objs as $id=>$body){ $offsets[$id]=strlen($pdf); $pdf.=$id." 0 obj\n".$body."\nendobj\n"; }
  $xref=strlen($pdf); $maxId=max(array_keys($objs));
  $pdf.="xref\n0 ".($maxId+1)."\n0000000000 65535 f \n";
  for($i=1;$i<=$maxId;$i++) $pdf.=str_pad((string)($offsets[$i]??0),10,'0',STR_PAD_LEFT)." 00000 n \n";
  $pdf.="trailer\n<< /Size ".($maxId+1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
  return $pdf;
}
function a_dde_documento_pdf(array $in,array $u){
  need($u,PRIV);
  $id=(int)($in['id']??0); $doc=rec_get('dde_documentos',$id); if(!$doc) fail('Documento no encontrado',404);
  $qrPdf=null;
  if(($doc['data']['coleccion']??'')==='facturas'&&!empty($doc['data']['registro_id'])){ $fr=rec_get('facturas',(int)$doc['data']['registro_id']); if($fr&&($fr['data']['tipo']??'Emitida')==='Emitida'&&($fr['data']['estado']??'')!=='Anulada'&&verifactu_activo()&&vf_tiene_alta((int)$fr['id'])){ try{ [$mat,$sz]=vf_qr_matrix(verifactu_qr_url($fr['data'])); $qrPdf=['matriz'=>$mat,'modulos'=>$sz]; }catch(Throwable $e){} } }
  $pdf=dde_pdf_build(dde_html_blocks((string)($doc['data']['contenido']??'')),(string)($doc['data']['orientacion']??'Vertical'),$qrPdf);
  audit('dde_documento_pdf','dde_documentos',$id,[],$u);
  header('Content-Type: application/pdf');
  header('Content-Disposition: attachment; filename="documento-'.$id.'.pdf"');
  header('Content-Length: '.strlen($pdf));
  header('X-Content-Type-Options: nosniff');
  echo $pdf; exit;
}
function dde_default_templates():array{
  return [
    ['nombre'=>'Orden de domiciliación de adeudo directo SEPA','coleccion'=>'socios','orientacion'=>'Vertical','contenido'=>'<h1>Orden de domiciliación de adeudo directo SEPA</h1><p><strong>Acreedor:</strong> {{org.nombre}}<br>Identificador del acreedor: {{sepa_acreedor_id}}<br>Dirección: {{org.direccion}}</p><p><strong>Deudor:</strong> {{nombre}} {{apellidos}}<br>IBAN: {{iban_enmascarado}}</p><p>Referencia del mandato: {{mandato_ref}}<br>Tipo de pago: {{mandato_tipo}} (recurrente)</p><p>Mediante la firma de esta orden, el deudor autoriza al acreedor a enviar instrucciones a su entidad para adeudar su cuenta, y a su entidad para efectuar los adeudos siguiendo las instrucciones del acreedor.</p><p>Como parte de sus derechos, el deudor está legitimado al reembolso por su entidad en los términos y condiciones del contrato suscrito con la misma. La solicitud de reembolso deberá efectuarse dentro de las ocho semanas que siguen a la fecha de adeudo en cuenta.</p><p>Esta autorización caduca a los 36 meses sin uso.</p><p>Fecha: {{fecha_larga}}<br>Lugar: {{poblacion}}</p><p>Firma del deudor:</p><p>___________________________</p>'],
    ['nombre'=>'Certificado de socio','coleccion'=>'socios','orientacion'=>'Vertical','contenido'=>'<h1>Certificado</h1><p>{{org.nombre}} certifica que <strong>{{nombre}} {{apellidos}}</strong> es socio/a de la entidad.</p><p>En {{org.direccion}}, a {{fecha_larga}}.</p>'],
    ['nombre'=>'Memoria económica de subvención','coleccion'=>'subvenciones','orientacion'=>'Vertical','contenido'=>'<h1>Memoria económica</h1><p><strong>Subvención:</strong> {{nombre}}<br>Entidad concedente: {{entidad}}<br>Expediente: {{expediente}} · Convocatoria: {{convocatoria}}</p><p>Importe concedido: {{importe_concedido}} €<br>Justificado: {{justificado}} €<br>Pendiente de justificar: {{pendiente_justificar}} €</p><h2>Partidas</h2>{{partidas_tabla}}<h2>Relación clasificada de gastos</h2>{{gastos_tabla}}<p>En {{org.direccion}}, a {{fecha_larga}}.</p>'],
    ['nombre'=>'Memoria técnica de subvención','coleccion'=>'subvenciones','orientacion'=>'Vertical','contenido'=>'<h1>Memoria técnica</h1><p><strong>Subvención:</strong> {{nombre}}<br>Entidad concedente: {{entidad}}<br>Expediente: {{expediente}} · Convocatoria: {{convocatoria}}<br>Periodo de ejecución: {{ejecucion_desde}} a {{ejecucion_hasta}}</p><h2>Actividades realizadas</h2><p>Describe aquí las actividades, participantes y resultados.</p><h2>Objetivos alcanzados</h2><p>Describe aquí el grado de cumplimiento de los objetivos.</p><p>En {{org.direccion}}, a {{fecha_larga}}.</p>'],
    ['nombre'=>'Memoria de proyecto','coleccion'=>'proyectos','orientacion'=>'Vertical','contenido'=>'<h1>Memoria del proyecto {{codigo}}</h1><p><strong>{{titulo}}</strong><br>Periodo: {{fecha_inicio}} a {{fecha_fin}} · Estado: {{estado}}</p><h2>Justificación</h2><p>{{justificacion}}</p><h2>Objetivos</h2><p>{{objetivos}}</p><p>{{objetivos_especificos}}</p><h2>Indicadores</h2>{{indicadores_tabla}}<h2>Economía</h2><p>Presupuesto: {{presupuesto}} € · Gastado: {{gastado}} € ({{ejecucion_pct}}%) · Ingresado: {{ingresado}} €</p>{{partidas_tabla}}<p>En {{org.direccion}}, a {{fecha_larga}}.</p>'],
    ['nombre'=>'Carta de bienvenida','coleccion'=>'socios','orientacion'=>'Vertical','contenido'=>'<h1>Bienvenido/a, {{nombre}}</h1><p>Nos alegra tenerte en {{org.nombre}}. Tu alta es del {{fecha_alta}}.</p><p>Si tienes dudas, escríbenos a {{org.email}}.</p>'],
    ['nombre'=>'Certificado de voluntariado','coleccion'=>'voluntarios','orientacion'=>'Vertical','contenido'=>'<h1>Certificado de voluntariado</h1><p>{{org.nombre}} certifica que <strong>{{nombre}} {{apellidos}}</strong> colabora como voluntario/a de la entidad.</p><p>En {{org.direccion}}, a {{fecha_larga}}.</p>'],
    ['nombre'=>'Recibo de donativo','coleccion'=>'donativos','orientacion'=>'Vertical','contenido'=>'<h1>Recibo de donativo</h1><p>{{org.nombre}} ha recibido de <strong>{{donante_nombre}}</strong> la cantidad de <strong>{{importe}} €</strong> el {{fecha}}.</p><p>En {{org.direccion}}, a {{fecha_larga}}.</p>'],
    ['nombre'=>'Factura simple','coleccion'=>'facturas','orientacion'=>'Vertical','contenido'=>'<h1>Factura {{serie}}{{numero}}</h1><p>Cliente: {{cliente_nombre}} · Fecha: {{fecha}}</p>{{lineas}}<p><strong>Total: {{total}} €</strong></p>{{verifactu_qr}}<p>{{verifactu_leyenda}}</p>'],
  ];
}
function dde_seed_defaults():void{
  $have=[]; foreach(rec_all('dde_plantillas') as $r) $have[(string)($r['data']['nombre']??'')]=$r;
  foreach(dde_default_templates() as $t){
    if(isset($have[$t['nombre']])){
      /* Actualización controlada: solo si la plantilla guardada es
         exactamente la antigua por defecto de factura (sin QR); una
         personalizada no se toca nunca. */
      $ex=$have[$t['nombre']];
      $vieja='<h1>Factura {{serie}}{{numero}}</h1><p>Cliente: {{cliente_nombre}} · Fecha: {{fecha}}</p>{{lineas}}<p><strong>Total: {{total}} €</strong></p>';
      if($t['nombre']==='Factura simple'&&($ex['data']['contenido']??'')===$vieja){
        $d=$ex['data']; $d['contenido']=$t['contenido']; $d['version']=(int)($d['version']??1)+1;
        q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'dde_plantillas',(int)$ex['id']]);
      }
      continue;
    }
    $d=['nombre'=>$t['nombre'],'coleccion'=>$t['coleccion'],'contenido'=>$t['contenido'],'orientacion'=>$t['orientacion'],'estado'=>'Activa','grupo_id'=>0,'version'=>1];
    $id=insert_rec('dde_plantillas',$d,null);
    $d['grupo_id']=$id; q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'dde_plantillas',$id]);
  }
}
function dde_csv_safe(string $v):string{
  /* 2.5.0 RC (CSV Injection), reforzado en 2.5.3: un valor que empiece
     por = + - @ | % lo interpretaría Excel como fórmula (=HYPERLINK,
     @SUM, +123, -123…). Se prefija con apóstrofo: Excel lo trata como
     texto y no muestra el apóstrofo. El prefijo cubre también
     espacios, tabuladores y caracteres de control iniciales, que
     algunos programas ignoran antes de la fórmula. */
  if(preg_match('/^[\x00-\x20]*[=+\-@|%]/',$v)) return "'".$v;
  return $v;
}
function dde_export_val($v):string{ if(is_array($v)) return implode(', ',$v); if($v===true) return 'Sí'; if($v===false) return 'No'; if($v===null) return ''; return (string)$v; }
function dde_export_xml(array $rows,string $col,array $fields):string{
  $o='<?xml version="1.0" encoding="UTF-8"?>'."\n".'<gestgam coleccion="'.htmlspecialchars($col,ENT_QUOTES,'UTF-8').'">'."\n";
  foreach($rows as $d){ $o.='  <registro>'."\n"; foreach($fields as $f){ $tag=str_replace('-','_',$f); $o.='    <'.$tag.'>'.htmlspecialchars(dde_export_val($d[$f]??''),ENT_QUOTES,'UTF-8').'</'.$tag.'>'."\n"; } $o.='  </registro>'."\n"; }
  return $o.'</gestgam>'."\n";
}
function dde_export_xlsx(array $rows,array $fields,array $labels):string{
  $strs=[]; $idx=[]; $add=function($v) use(&$strs,&$idx){ $v=(string)$v; if(!isset($idx[$v])){ $idx[$v]=count($strs); $strs[]=$v; } return $idx[$v]; };
  $cells=[]; $head=[]; foreach($fields as $f) $head[]=$add($labels[$f]??$f); $cells[]=$head;
  foreach($rows as $d){ $row=[]; foreach($fields as $f) $row[]=$add(dde_export_val($d[$f]??'')); $cells[]=$row; }
  $colLetter=function($i){ $s=''; $i++; while($i>0){ $m=($i-1)%26; $s=chr(65+$m).$s; $i=(int)(($i-1)/26); } return $s; };
  $sheetRows='';
  foreach($cells as $ri=>$row){ $sheetRows.='<row r="'.($ri+1).'">'; foreach($row as $ci=>$v) $sheetRows.='<c r="'.$colLetter($ci).($ri+1).'" t="s"><v>'.$v.'</v></c>'; $sheetRows.='</row>'; }
  $ss=''; foreach($strs as $s) $ss.='<si><t xml:space="preserve">'.htmlspecialchars($s,ENT_QUOTES,'UTF-8').'</t></si>';
  $zip=new ZipArchive(); $tmp=tempnam(sys_get_temp_dir(),'ggx'); $zip->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE);
  $zip->addFromString('[Content_Types].xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
  $zip->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
  $zip->addFromString('xl/workbook.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Hoja1" sheetId="1" r:id="rId1"/></sheets></workbook>');
  $zip->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
  $zip->addFromString('xl/worksheets/sheet1.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetRows.'</sheetData></worksheet>');
  $zip->addFromString('xl/sharedStrings.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($strs).'" uniqueCount="'.count($strs).'">'.$ss.'</sst>');
  $zip->close(); $out=(string)file_get_contents($tmp); @unlink($tmp); return $out;
}
function a_dde_export(array $in,array $u){
  $col=(string)($in['col']??''); $S=schema()[$col]??fail('Colección desconocida',404);
  if(!in_array($col,DDE_COLS,true)) fail('Esta colección no se puede exportar',422);
  $scope=read_scope($col,$u); if($scope==='') fail('No tienes acceso a esta sección',403);
  $formato=strtolower((string)($in['formato']??'csv')); if(!in_array($formato,['csv','xlsx','xml','json'],true)) fail('Formato no válido',422);
  $qs=mb_strtolower(trim((string)($in['q']??'')));
  $rows=[]; foreach(rec_all($col) as $r){ if(!can_see($col,$r,$u,$scope)) continue; $d=project($col,$r,$u); if($qs!==''&&strpos(mb_strtolower(je($d)),$qs)===false) continue; $rows[]=$d; }
  $fields=array_keys($S['f']); $labels=[]; foreach($fields as $f) $labels[$f]=$S['f'][$f]['l']??$f;
  $nombre='gestgam-'.$col.'-'.date('Ymd-His');
  audit('dde_export',$col,null,['formato'=>$formato,'n'=>count($rows)],$u);
  if($formato==='csv'){ header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="'.$nombre.'.csv"'); header('X-Content-Type-Options: nosniff'); echo "\xEF\xBB\xBF"; $fh=fopen('php://output','w'); fputcsv($fh,array_values($labels),';'); foreach($rows as $d){ $o=[]; foreach($fields as $f) $o[]=dde_csv_safe(dde_export_val($d[$f]??'')); fputcsv($fh,$o,';'); } fclose($fh); exit; }
  if($formato==='xlsx'){ if(!class_exists('ZipArchive')) fail('Este servidor no tiene la extensión ZIP de PHP: exporta a CSV o pide que la activen.',422); header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="'.$nombre.'.xlsx"'); header('X-Content-Type-Options: nosniff'); echo dde_export_xlsx($rows,$fields,$labels); exit; }
  if($formato==='xml'){ header('Content-Type: application/xml; charset=utf-8'); header('Content-Disposition: attachment; filename="'.$nombre.'.xml"'); header('X-Content-Type-Options: nosniff'); echo dde_export_xml($rows,$col,$fields); exit; }
  header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="'.$nombre.'.json"'); header('X-Content-Type-Options: nosniff'); echo je(['col'=>$col,'generado'=>date('c'),'rows'=>$rows]); exit;
}
/* ===== 2.5.1: resolutor de relaciones para importar =====
   El Excel trae nombres/emails, no IDs internos. Para cada campo 'ref',
   la importación puede resolver el ID buscando en la colección destino
   por una clave (nombre, email, dni...). Si el valor ya es un ID numérico
   de un registro existente, se acepta tal cual (compatibilidad con los
   Excel que ya traían IDs). Si no se encuentra o es ambiguo, la fila
   es un error de importación, nunca se guarda un ID inventado. */
/* 2.5.2 (revisión 24076c0): la clave de búsqueda se normaliza en los
   dos lados (minúsculas, sin acentos, espacios colapsados), así «María
   García», «MARIA  GARCIA» y «Maria Garcia» resuelven al mismo registro.
   Se admite clave compuesta «nombre+apellidos»: el Excel trae el nombre
   completo en una celda y se compara con nombre+' '+apellidos. La caché
   se invalida cuando cambia CUALQUIER cosa en la colección destino
   (firma COUNT + SUM(version) + MAX(updated_at)): crear cambia el
   COUNT, modificar un nombre cambia SUM(version) y MAX(updated_at),
   borrar cambia el COUNT. Así, si durante la importación un grupo
   pasa de «Voluntariado» a «Acompañamiento», la caché se reconstruye
   y la fila siguiente resuelve con el nombre nuevo. */
function dde_norm_clave(string $v):string{
  $v=trim(preg_replace('/\s+/u',' ',(string)$v));
  $v=mb_strtolower($v,'UTF-8');
  $map=['á'=>'a','à'=>'a','ä'=>'a','â'=>'a','ã'=>'a','å'=>'a','é'=>'e','è'=>'e','ë'=>'e','ê'=>'e','í'=>'i','ì'=>'i','ï'=>'i','î'=>'i','ó'=>'o','ò'=>'o','ö'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ù'=>'u','ü'=>'u','û'=>'u','ñ'=>'n','ç'=>'c','ß'=>'ss','ø'=>'o','æ'=>'ae','œ'=>'oe','đ'=>'d','ł'=>'l','þ'=>'th','ð'=>'d','ý'=>'y','ÿ'=>'y'];
  $v=strtr($v,$map);
  return $v;
}
function dde_default_lookup(string $col):string{
  $S=schema()[$col]??[];
  foreach(['nombre','titulo','email','dni','codigo','nif'] as $k) if(isset($S['f'][$k])) return $k;
  foreach($S['f']??[] as $k=>$sp) if(in_array($sp['t']??'', ['s','t'], true)) return $k;
  return 'nombre';
}
function dde_resolve_ref(string $target,string $clave,string $valor):int{
  $valor=trim($valor);
  if($valor==='') fail('Falta el valor de la relación',422);
  $S=schema()[$target]??null; if(!$S) fail('Colección destino desconocida: '.$target,422);
  $campos=explode('+',$clave);
  foreach($campos as $c) if(!isset($S['f'][$c])) fail('Clave de búsqueda no válida: '.$clave,422);
  if(ctype_digit($valor)){ $r=rec_get($target,(int)$valor); if($r) return (int)$valor; fail('La relación no existe: '.$target.' #'.$valor,422); }
  $buscar=function() use($target,$campos){
    $map=[];
    foreach(rec_all($target) as $r){
      $partes=[]; foreach($campos as $c) $partes[]=trim((string)($r['data'][$c]??''));
      $v=dde_norm_clave(implode(' ',$partes));
      if($v==='') continue;
      if(isset($map[$v])) $map[$v]=-1; else $map[$v]=(int)$r['id'];
    }
    return $map;
  };
  static $cache=[];
  $ck=$target.'|'.$clave;
  $sig=(string)qv('SELECT COUNT(*)||"|"||COALESCE(SUM(version),0)||"|"||COALESCE(MAX(updated_at),0) FROM records WHERE col=? AND deleted_at IS NULL',[$target]);
  if(!isset($cache[$ck])||$cache[$ck]['sig']!==$sig) $cache[$ck]=['sig'=>$sig,'map'=>$buscar()];
  $k=dde_norm_clave($valor);
  if(!isset($cache[$ck]['map'][$k])) fail('No se encontró «'.$valor.'» en '.$target.' (por '.$clave.')',422);
  if($cache[$ck]['map'][$k]===-1) fail('«'.$valor.'» es ambiguo en '.$target.' (por '.$clave.'): hay más de un registro',422);
  return $cache[$ck]['map'][$k];
}
function a_dde_import_preview(array $in,array $u){
  need($u,PRIV);
  $col=(string)($in['col']??''); $S=schema()[$col]??fail('Colección desconocida',404);
  if(!in_array($col,DDE_COLS,true)) fail('Esta colección no se puede importar',422);
  [$cols,$rows]=dde_parse_upload($in);
  $mapeo=$in['mapeo']??[];
  $campos=[]; foreach($S['f'] as $k=>$sp) $campos[]=['k'=>$k,'l'=>$sp['l']??$k,'t'=>$sp['t']??'s'];
  $dup=0; $dupRows=[];
  if(is_array($mapeo)&&$mapeo){ $keys=dde_dedupe($col);
    if($keys){ $seen=[]; foreach(rec_all($col) as $r){ $kk=dde_key($r['data'],$keys); if($kk!=='') $seen[$kk]=1; }
      foreach($rows as $i=>$row){ $raw=dde_row_map($row,$mapeo); $kk=dde_key($raw,$keys); if($kk!==''&&isset($seen[$kk])){ $dup++; $dupRows[]=$i+1; } } } }
  return ['columnas'=>$cols,'campos'=>$campos,'muestra'=>array_slice($rows,0,5),'total'=>count($rows),'duplicados'=>$dup,'filas_duplicadas'=>$dupRows];
}
function dde_revert_cambios(array $cambios):int{
  $n=0; $GLOBALS['dde_revert_conflictos']=0;
  foreach(array_reverse($cambios) as $c){
    if(($c['op']??'')==='crear'){
      $r=rec_get((string)$c['col'],(int)$c['id'],true);
      if(!$r||($r['deleted_at']??null)!==null) continue;
      /* Reversión segura (2.5.0 RC): si el registro cambió después de la importación (versión distinta a la resultante), no se toca: se cuenta como conflicto y se deja intacto. Las importaciones antiguas sin 'version' guardada mantienen el comportamiento anterior. */
      if(isset($c['version'])&&(int)$r['version']!==(int)$c['version']){ $GLOBALS['dde_revert_conflictos']++; continue; }
      $st=q('UPDATE records SET deleted_at=? WHERE col=? AND id=? AND deleted_at IS NULL AND version=?',[time(),(string)$c['col'],(int)$c['id'],(int)$r['version']]);
      if($st->rowCount()>0) $n++;
    } elseif(($c['op']??'')==='actualizar'){
      $r=rec_get((string)$c['col'],(int)$c['id'],true);
      if(!$r||!isset($c['prev'])){ $GLOBALS['dde_revert_conflictos']++; continue; }
      if(isset($c['version'])&&(int)$r['version']!==(int)$c['version']){ $GLOBALS['dde_revert_conflictos']++; continue; }
      $st=q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=? AND version=?',[je($c['prev']),time(),(string)$c['col'],(int)$c['id'],(int)$r['version']]);
      if($st->rowCount()>0) $n++; else $GLOBALS['dde_revert_conflictos']++;
    } elseif(($c['op']??'')==='crear_usuario'){
      $st=q('UPDATE users SET estado=?,token_hash=NULL,token_exp=NULL WHERE id=? AND estado=? AND last_login IS NULL',['Bloqueado',(int)$c['id'],'Pendiente']);
      if($st->rowCount()>0) $n++; else $GLOBALS['dde_revert_conflictos']++;
    }
  }
  return $n;
}
function a_dde_import_commit(array $in,array $u){
  need($u,PRIV);
  $col=(string)($in['col']??''); $S=schema()[$col]??fail('Colección desconocida',404);
  if(!in_array($col,DDE_COLS,true)) fail('Esta colección no se puede importar',422);
  $mapeo=$in['mapeo']??[]; if(!is_array($mapeo)||!$mapeo) fail('Indica el mapeo de columnas',422);
  $modo=(string)($in['modo']??'crear_actualizar'); if(!in_array($modo,['crear_actualizar','solo_crear','solo_actualizar'],true)) fail('Modo no válido',422);
  $omitir=!empty($in['omitir_errores']);
  $rel=$in['relaciones']??[]; if(!is_array($rel)) $rel=[];
  [$cols,$rows]=dde_parse_upload($in);
  if(count($rows)>1000) fail('Máximo 1000 filas por importación',422);
  $keys=dde_dedupe($col);
  $nombre=(string)($in['nombre']??'archivo');
  /* 2.5.1 atomicidad: TODO (filas + registro de la importación + auditoría)
     dentro de una sola transacción. Si hay errores y no se marcó omitir,
     fail() hace ROLLBACK de todo: no queda ni una fila a medias ni una
     importación registrada. La compensación manual ya no hace falta. */
  $imp=null; $cre=0; $act=0; $omi=0; $errs=[]; $cambios=[];
  tx(function() use($col,$S,$rows,$mapeo,$modo,$omitir,$keys,$rel,$nombre,$u,&$imp,&$cre,&$act,&$omi,&$errs,&$cambios){
    $seen=[]; foreach(rec_all($col) as $r){ $kk=dde_key($r['data'],$keys); if($kk!=='') $seen[$kk]=$r; }
    foreach($rows as $i=>$row){
      $n=$i+1;
      try{
        $raw=dde_row_map($row,$mapeo);
        $raw=array_intersect_key($raw,$S['f']);
        /* 2.5.1 resolutor: cada campo relación con valor no numérico se
           resuelve por la clave indicada (o la de por defecto). */
        foreach($S['f'] as $fk=>$sp){
          if(($sp['t']??'')!=='ref'||!isset($raw[$fk])||$raw[$fk]===''||$raw[$fk]===null) continue;
          $clave=(string)($rel[$fk]['clave']??$rel[$fk]??'');
          if($clave==='') $clave=dde_default_lookup((string)($sp['c']??''));
          $raw[$fk]=dde_resolve_ref((string)($sp['c']??''),$clave,(string)$raw[$fk]);
        }
        $kk=dde_key($raw,$keys);
        $ex=($kk!==''&&isset($seen[$kk]))?$seen[$kk]:null;
        if($ex&&$modo==='solo_crear'){ $omi++; continue; }
        if(!$ex&&$modo==='solo_actualizar'){ $omi++; continue; }
        if($ex){
          $raw=array_filter($raw,fn($v)=>$v!==''&&$v!==null);
          $prev=$ex['data'];
          $res=rec_write($col,'update',(int)$ex['id'],$raw,$u);
          if((int)($res['version']??0)>(int)($ex['version']??0)){ $act++; $cambios[]=['op'=>'actualizar','col'=>$col,'id'=>(int)$ex['id'],'prev'=>$prev,'version'=>(int)($res['version']??((int)($ex['version']??0)+1))]; }
          else $omi++;
        } else {
          $res=rec_write($col,'create',null,$raw,$u);
          $cre++; $cambios[]=['op'=>'crear','col'=>$col,'id'=>(int)$res['id'],'version'=>(int)($res['version']??1)];
          $kk2=dde_key($raw,$keys); if($kk2!=='') $seen[$kk2]=['id'=>(int)$res['id'],'data'=>$raw,'version'=>(int)($res['version']??1)];
        }
      }catch(ApiError $e){ $errs[]=['fila'=>$n,'error'=>$e->getMessage()]; }
    }
    if($errs&&!$omitir){
      $lista=array_slice(array_map(fn($e)=>'Fila '.$e['fila'].': '.$e['error'],$errs),0,20);
      $mas=count($errs)>20?' (+'.(count($errs)-20).' más)':'';
      fail('La importación no se guardó ('.count($errs).' errores): '.implode(' | ',$lista).$mas,422,['errores'=>$errs]);
    }
    $d=['coleccion'=>$col,'archivo'=>$nombre,'modo'=>$modo,'filas_total'=>count($rows),'filas_creadas'=>$cre,'filas_actualizadas'=>$act,'filas_omitidas'=>$omi,'filas_error'=>count($errs),'detalle'=>je($cambios),'estado'=>'Completada','fecha'=>date('Y-m-d'),'usuario'=>(string)($u['email']??'')];
    $imp=insert_rec('dde_importaciones',$d,(int)($u['id']??0));
    audit('dde_import',$col,null,['importacion'=>$imp,'creadas'=>$cre,'actualizadas'=>$act,'errores'=>count($errs)],$u);
  });
  return ['importacion'=>$imp,'creadas'=>$cre,'actualizadas'=>$act,'omitidas'=>$omi,'errores'=>$errs,'guardado'=>true];
}
function a_dde_import_revert(array $in,array $u){
  need($u,['Admin']);
  $id=(int)($in['id']??0);
  /* 2.5.2 (concurrencia): la comprobación del estado se hace DENTRO de
     la transacción, releyendo el registro. tx() usa BEGIN IMMEDIATE, así
     que dos peticiones simultáneas se serializan: la segunda ve la
     importación ya como «Revertida» y falla, en vez de revertir dos
     veces. */
  $GLOBALS['dde_revert_conflictos']=0; $nRev=0;
  tx(function() use($id,$u,&$nRev){
    $r=rec_get('dde_importaciones',$id); if(!$r) fail('Importación no encontrada',404);
    if(($r['data']['estado']??'')!=='Completada') fail('Esta importación ya está revertida',422);
    $cambios=jd((string)($r['data']['detalle']??'[]'))?:[];
    $nRev=dde_revert_cambios($cambios);
    $d=$r['data']; $d['estado']='Revertida';
    q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'dde_importaciones',(int)$r['id']]);
    audit('dde_import_revert','dde_importaciones',(int)$r['id'],['cambios'=>count($cambios),'revertidos'=>$nRev,'conflictos'=>(int)($GLOBALS['dde_revert_conflictos']??0)],$u);
  });
  return ['revertidos'=>$nRev,'conflictos'=>(int)($GLOBALS['dde_revert_conflictos']??0)];
}
function a_dde_plantilla_preview(array $in,array $u){
  need($u,PRIV);
  $col=(string)($in['coleccion']??''); if(!in_array($col,DDE_COLS,true)) fail('Colección no válida',422);
  $rid=isset($in['registro_id'])&&$in['registro_id']!==''?(int)$in['registro_id']:null;
  if($rid!==null){ $rec=rec_get($col,$rid);
    /* Mismo control que a_dde_generar; respuesta genérica para no
       revelar si el registro existe o está en papelera. */
    if(!$rec||!can_see($col,$rec,$u,read_scope($col,$u))) fail('Registro no encontrado',404); }
  $ctx=dde_ctx($col,$rid);
  $vacias=[]; $html=dde_render((string)($in['contenido']??''),$ctx,$vacias);
  return ['html'=>$html,'vacias'=>$vacias];
}
function subv_imp(array $d):float{
  /* Ausente/vacío = gasto completo (compatibilidad); 0 explícito = imputación nula. */
  if(!array_key_exists('importe_imputado',$d)||$d['importe_imputado']===null||$d['importe_imputado']==='') return (float)($d['importe']??0);
  return min(max(0.0,(float)$d['importe_imputado']),(float)($d['importe']??0));
}
function a_subvencion_resumen(array $in,array $u){
  need($u,PRIV);
  $sid=(int)($in['id']??0); $sub=rec_get('subvenciones',$sid); if(!$sub) fail('Subvención no encontrada',404);
  $partidas=[]; $pids=[];
  foreach(rec_all('subv_partidas') as $r) if((int)($r['data']['subvencion_id']??0)===$sid){
    $pids[(int)$r['id']]=true;
    $partidas[]=['id'=>(int)$r['id'],'concepto'=>(string)($r['data']['concepto']??''),
      'previsto'=>(float)($r['data']['importe_previsto']??0),'justificado'=>0.0];
  }
  $total=0.0; $n=0; $sinFactura=0; $fueraPlazo=0; $sinFecha=0; $cobrado=0.0;
  $conImp=[]; foreach(rec_all('subv_imputaciones') as $x) $conImp[(int)($x['data']['gasto_id']??0)]=true;
  foreach(rec_all('economia') as $m){ $d=$m['data'];
    if(($d['tipo']??'')==='Ingreso'&&($d['estado']??'')==='Confirmado'&&(int)($d['subvencion_id']??0)===$sid) $cobrado+=(float)($d['importe']??0); }
  foreach(rec_all('subv_imputaciones') as $x){ $xd=$x['data'];
    if((int)($xd['subvencion_id']??0)!==$sid) continue;
    $g=rec_get('economia',(int)($xd['gasto_id']??0)); if(!$g||($g['data']['tipo']??'')!=='Gasto'||($g['data']['estado']??'')!=='Confirmado') continue;
    if((float)($xd['importe']??0)<=0||(float)($xd['importe']??0)>(float)($g['data']['importe']??0)+0.005) continue;
    $total+=(float)($xd['importe']??0);
    foreach($partidas as $k=>$p) if($p['id']===(int)($xd['subv_partida_id']??0)) $partidas[$k]['justificado']+=(float)($xd['importe']??0); }
  $desde=(string)($sub['data']['ejecucion_desde']??''); $hasta=(string)($sub['data']['ejecucion_hasta']??'');
  foreach(rec_all('economia') as $m){ $d=$m['data'];
    if(($d['tipo']??'')!=='Gasto'||($d['estado']??'')!=='Confirmado') continue;
    $pid=(int)($d['subv_partida_id']??0);
    if(isset($conImp[(int)$m['id']])) continue;
    if((int)($d['subvencion_id']??0)!==$sid&&!isset($pids[$pid])) continue;
    $imp=subv_imp($d);
    $total+=$imp; $n++;
    if(empty($d['factura'])&&empty($d['factura_id'])) $sinFactura++;
    $f=(string)($d['fecha']??'');
    if(!$f) $sinFecha++; elseif(($desde&&$f<$desde)||($hasta&&$f>$hasta)) $fueraPlazo++;
    foreach($partidas as $k=>$p) if($p['id']===$pid) $partidas[$k]['justificado']+=$imp;
  }
  return ['concedido'=>(float)($sub['data']['importe_concedido']??0),'justificado'=>$total,
    'pendiente'=>max(0,(float)($sub['data']['importe_concedido']??0)-$total),'cobrado'=>$cobrado,'pendiente_cobro'=>max(0,(float)($sub['data']['importe_concedido']??0)-$cobrado),
    'gastos'=>$n,'sin_factura'=>$sinFactura,'fuera_plazo'=>$fueraPlazo,'sin_fecha'=>$sinFecha,'partidas'=>$partidas];
}
function a_subvenciones_resumen(array $in,array $u){
  need($u,PRIV);
  /* Una pasada: se cargan subvenciones, partidas, economía e
     imputaciones una vez y se agrupa por subvención. Misma regla
     que a_subvencion_resumen. */
  $out=[]; $partSub=[]; $partIdx=[];
  foreach(rec_all('subvenciones') as $s){ $sid=(int)$s['id'];
    $out[$sid]=['concedido'=>(float)($s['data']['importe_concedido']??0),'justificado'=>0.0,'cobrado'=>0.0,
      'gastos'=>0,'sin_factura'=>0,'fuera_plazo'=>0,'sin_fecha'=>0,'partidas'=>[],
      '_desde'=>(string)($s['data']['ejecucion_desde']??''),'_hasta'=>(string)($s['data']['ejecucion_hasta']??'')]; }
  foreach(rec_all('subv_partidas') as $r){ $sid=(int)($r['data']['subvencion_id']??0); if(!isset($out[$sid])) continue;
    $partSub[(int)$r['id']]=$sid; $partIdx[(int)$r['id']]=count($out[$sid]['partidas']);
    $out[$sid]['partidas'][]=['id'=>(int)$r['id'],'concepto'=>(string)($r['data']['concepto']??''),
      'previsto'=>(float)($r['data']['importe_previsto']??0),'justificado'=>0.0]; }
  $eco=[]; foreach(rec_all('economia') as $m) $eco[(int)$m['id']]=$m['data']; $huerfanas=0;
  $conImp=[];
  foreach(rec_all('subv_imputaciones') as $x){ $xd=$x['data']; $gid=(int)($xd['gasto_id']??0);
    $sid=(int)($xd['subvencion_id']??0); $pid=(int)($xd['subv_partida_id']??0); $g=$eco[$gid]??null;
    if(!isset($out[$sid])||!$g||($g['tipo']??'')!=='Gasto'||($pid&&(!isset($partIdx[$pid])||($partSub[$pid]??0)!==$sid))||(float)($xd['importe']??0)<=0||(float)($xd['importe']??0)>(float)($g['importe']??0)+0.005){ $huerfanas++; continue; }
    $conImp[$gid]=true;
    if(($g['estado']??'')!=='Confirmado') continue;
    $out[$sid]['justificado']+=(float)($xd['importe']??0);
    if($pid) $out[$sid]['partidas'][$partIdx[$pid]]['justificado']+=(float)($xd['importe']??0); }
  foreach($eco as $mid=>$d){
    if(($d['estado']??'')!=='Confirmado') continue;
    if(($d['tipo']??'')==='Ingreso'){ $sid=(int)($d['subvencion_id']??0);
      if(isset($out[$sid])) $out[$sid]['cobrado']+=(float)($d['importe']??0); continue; }
    if(($d['tipo']??'')!=='Gasto'||isset($conImp[$mid])) continue;
    $pid=(int)($d['subv_partida_id']??0);
    $sid=(int)($d['subvencion_id']??0); if(!isset($out[$sid])) $sid=$partSub[$pid]??0;
    if(!isset($out[$sid])) continue;
    $imp=subv_imp($d); $out[$sid]['justificado']+=$imp; $out[$sid]['gastos']++;
    if(empty($d['factura'])&&empty($d['factura_id'])) $out[$sid]['sin_factura']++;
    $f=(string)($d['fecha']??'');
    if(!$f) $out[$sid]['sin_fecha']++;
    elseif(($out[$sid]['_desde']&&$f<$out[$sid]['_desde'])||($out[$sid]['_hasta']&&$f>$out[$sid]['_hasta'])) $out[$sid]['fuera_plazo']++;
    if(isset($partIdx[$pid])&&($partSub[$pid]??0)===$sid) $out[$sid]['partidas'][$partIdx[$pid]]['justificado']+=$imp; }
  foreach($out as $sid=>$r){ $out[$sid]['pendiente']=max(0,$r['concedido']-$r['justificado']);
    $out[$sid]['pendiente_cobro']=max(0,$r['concedido']-$r['cobrado']);
    unset($out[$sid]['_desde'],$out[$sid]['_hasta']); }
  return ['resumenes'=>$out,'imputaciones_huerfanas'=>$huerfanas];
}
function a_proyecto_resumen(array $in,array $u){
  need($u,PRIV); $pid=(int)($in['id']??0); $p=rec_get('proyectos',$pid); if(!$p) fail('Proyecto no encontrado',404);
  $gasto=0.0;$ingreso=0.0;
  foreach(rec_all('economia') as $m){ $d=$m['data'];
    if((int)($d['proyecto_id']??0)!==$pid||($d['estado']??'')!=='Confirmado') continue;
    if(($d['tipo']??'')==='Gasto') $gasto+=(float)($d['importe']??0);
    if(($d['tipo']??'')==='Ingreso') $ingreso+=(float)($d['importe']??0); }
  $fases=0;$fasesOk=0; foreach(rec_all('fases') as $f) if((int)($f['data']['proyecto_id']??0)===$pid){ $fases++; if(($f['data']['estado']??'')==='Completada') $fasesOk++; }
  $tareas=0;$tareasOk=0; foreach(rec_all('tareas') as $t) if((int)($t['data']['proyecto_id']??0)===$pid){ $tareas++; if(in_array($t['data']['estado']??'',['Completada','Hecha','Finalizada'],true)) $tareasOk++; }
  $conc=0.0;$cob=0.0;$just=0.0;$nsub=0;
  foreach(rec_all('subvenciones') as $s) if((int)($s['data']['proyecto_id']??0)===$pid){ $nsub++;
    $rs=a_subvencion_resumen(['id'=>(int)$s['id']],$u); $conc+=$rs['concedido']; $cob+=$rs['cobrado']; $just+=$rs['justificado']; }
  $partidas=[];$pidx=[];
  foreach(rec_all('proyecto_partidas') as $r) if((int)($r['data']['proyecto_id']??0)===$pid){
    $pidx[(int)$r['id']]=count($partidas);
    $partidas[]=['id'=>(int)$r['id'],'concepto'=>(string)($r['data']['concepto']??''),'previsto'=>(float)($r['data']['importe_previsto']??0),'ejecutado'=>0.0]; }
  foreach(rec_all('economia') as $m){ $d=$m['data'];
    if(($d['tipo']??'')!=='Gasto'||($d['estado']??'')!=='Confirmado') continue;
    $pp=(int)($d['proyecto_partida_id']??0);
    if(isset($pidx[$pp])) $partidas[$pidx[$pp]]['ejecutado']+=(float)($d['importe']??0); }
  $financiacion=0.0;$fuentes=[];
  foreach(rec_all('proyecto_financiacion') as $f) if((int)($f['data']['proyecto_id']??0)===$pid){
    $financiacion+=(float)($f['data']['importe_asignado']??0);
    $fuentes[]=['fuente'=>(string)($f['data']['fuente']??''),'importe'=>(float)($f['data']['importe_asignado']??0)]; }
  $hitos=0;$hitosOk=0;$hitosRetraso=0;
  foreach(rec_all('proyecto_hitos') as $h) if((int)($h['data']['proyecto_id']??0)===$pid){ $hitos++;
    if(($h['data']['estado']??'')==='Alcanzado') $hitosOk++;
    if(($h['data']['estado']??'')==='Retrasado') $hitosRetraso++; }
  $indicadores=[];
  foreach(rec_all('proyecto_indicadores') as $i) if((int)($i['data']['proyecto_id']??0)===$pid)
    $indicadores[]=['nombre'=>(string)($i['data']['nombre']??''),'unidad'=>(string)($i['data']['unidad']??''),
      'objetivo'=>(float)($i['data']['objetivo']??0),'resultado'=>(float)($i['data']['resultado']??0)];
  $pres=(float)($p['data']['presupuesto']??0);
  return ['presupuesto'=>$pres,'gastado'=>$gasto,'ingresado'=>$ingreso,
    'pendiente_ejecutar'=>max(0,$pres-$gasto),'ejecucion_pct'=>$pres>0?round($gasto/$pres*100,1):0,
    'actividades'=>count((array)($p['data']['actividades']??[])),
    'fases'=>$fases,'fases_completadas'=>$fasesOk,'tareas'=>$tareas,'tareas_completadas'=>$tareasOk,
    'subvenciones'=>$nsub,'concedido'=>$conc,'cobrado'=>$cob,'justificado'=>$just,'partidas'=>$partidas,'financiacion'=>$financiacion,'fuentes'=>$fuentes,'hitos'=>$hitos,'hitos_alcanzados'=>$hitosOk,'hitos_retrasados'=>$hitosRetraso,'indicadores'=>$indicadores];
}
function a_dde_generar(array $in,array $u){
  need($u,PRIV);
  $tid=(int)($in['plantilla_id']??0); $tpl=rec_get('dde_plantillas',$tid); if(!$tpl) fail('Plantilla no encontrada',404);
  $col=(string)($in['coleccion']??($tpl['data']['coleccion']??'')); if(!in_array($col,DDE_COLS,true)) fail('Colección no válida',422);
  $rid=(int)($in['registro_id']??0); if(!$rid) fail('Elige el registro',422);
  $rec=rec_get($col,$rid); if(!$rec) fail('Registro no encontrado',404);
  $scope=read_scope($col,$u); if(!can_see($col,$rec,$u,$scope)) fail('No tienes acceso a este registro',403);
  $ctx=dde_ctx($col,$rid); $vacias=[]; $html=dde_render((string)($tpl['data']['contenido']??''),$ctx,$vacias);
  $id=0; tx(function() use($tpl,$col,$rid,$html,$u,&$id){ $id=insert_rec('dde_documentos',['plantilla_nombre'=>(string)($tpl['data']['nombre']??''),'coleccion'=>$col,'registro_id'=>$rid,'contenido'=>$html,'orientacion'=>(string)($tpl['data']['orientacion']??'Vertical'),'generado_por'=>(string)($u['email']??''),'fecha'=>date('Y-m-d')],(int)($u['id']??0)); audit('dde_generar','dde_documentos',$id,['plantilla'=>(int)$tpl['id'],'registro'=>$rid],$u); });
  return ['id'=>$id,'html'=>$html,'vacias'=>$vacias];
}
function a_dde_documento_regenerar(array $in,array $u){
  need($u,PRIV);
  $id=(int)($in['id']??0); $doc=rec_get('dde_documentos',$id); if(!$doc) fail('Documento no encontrado',404);
  $col=(string)($doc['data']['coleccion']??''); if(!in_array($col,DDE_COLS,true)) fail('Colección no válida',422);
  $rid=(int)($doc['data']['registro_id']??0); $rec=$rid?rec_get($col,$rid):null;
  if(!$rec) fail('El registro de este documento ya no existe',404);
  if(!can_see($col,$rec,$u,read_scope($col,$u))) fail('No tienes acceso a este registro',403);
  $tid=(int)($in['plantilla_id']??0); $tpl=null;
  if($tid){ $tpl=rec_get('dde_plantillas',$tid); if(!$tpl) fail('Plantilla no encontrada',404); }
  else foreach(rec_all('dde_plantillas') as $r)
    if(($r['data']['estado']??'')==='Activa'&&($r['data']['coleccion']??'')===$col&&($r['data']['nombre']??'')===($doc['data']['plantilla_nombre']??'')){$tpl=$r;break;}
  if(!$tpl) fail('No hay plantilla activa con ese nombre: elige otra plantilla',422);
  if(($tpl['data']['coleccion']??'')!==$col) fail('La plantilla no es de la colección del documento',422);
  if(($tpl['data']['estado']??'')!=='Activa') fail('La plantilla no está activa',422);
  $ctx=dde_ctx($col,$rid); $vacias=[]; $html=dde_render((string)($tpl['data']['contenido']??''),$ctx,$vacias);
  $ver=(int)($doc['version']??0);
  tx(function() use($id,$tpl,$html,$u,$ver){
    $cur=rec_get('dde_documentos',$id); if(!$cur) fail('Documento no encontrado',404);
    if((int)($cur['version']??0)!==$ver) fail('El documento cambió mientras regenerabas: recarga y vuelve a intentarlo',409);
    $tplNow=rec_get('dde_plantillas',(int)$tpl['id']);
    if(!$tplNow||($tplNow['data']['estado']??'')!=='Activa') fail('La plantilla ya no está activa',409);
    $prev=$cur['data']; $prev['plantilla_nombre']=(string)($prev['plantilla_nombre']??'').' (anterior)';
    $prevId=insert_rec('dde_documentos',$prev,(int)($u['id']??0));
    $d=$cur['data']; $d['plantilla_nombre']=(string)($tpl['data']['nombre']??''); $d['contenido']=$html;
    $d['orientacion']=(string)($tpl['data']['orientacion']??'Vertical');
    $d['generado_por']=(string)($u['email']??''); $d['fecha']=date('Y-m-d');
    $st=q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=? AND version=?',[je($d),time(),'dde_documentos',$id,$ver]);
    if($st->rowCount()!==1) fail('El documento cambió mientras regenerabas: recarga y vuelve a intentarlo',409);
    audit('dde_documento_regenerar','dde_documentos',$id,['plantilla'=>(int)$tpl['id'],'anterior'=>$prevId],$u);
  });
  return ['id'=>$id,'html'=>$html,'vacias'=>$vacias];
}
function a_dde_plantilla_version(array $in,array $u){
  need($u,PRIV);
  $id=(int)($in['id']??0);
  $cont=dde_sanitize_html((string)($in['contenido']??'')); if(trim($cont)==='') fail('El contenido no puede estar vacío',422);
  $newId=0;
  tx(function() use($id,$cont,$in,$u,&$newId){
    /* Relectura dentro de la transacción (BEGIN IMMEDIATE): dos guardados
       concurrentes no crean dos activas ni pierden cambios en silencio. */
    $old=rec_get('dde_plantillas',$id); if(!$old) fail('Plantilla no encontrada',404);
    if(($old['data']['estado']??'')!=='Activa') fail('Esta versión ya no es la activa: recarga la plantilla',409);
    if(isset($in['version_esperada'])&&(int)$in['version_esperada']!==(int)($old['data']['version']??1))
      fail('La plantilla cambió mientras editabas: recarga antes de guardar',409);
    if(isset($in['coleccion'])&&(string)$in['coleccion']!==(string)($old['data']['coleccion']??''))
      fail('No se puede cambiar la colección de una plantilla: crea una nueva o duplica la existente',422);
    $gid=(int)($old['data']['grupo_id']??0); if($gid<=0) $gid=$id;
    $maxV=0;
    foreach(rec_all('dde_plantillas') as $r){
      if((int)($r['data']['grupo_id']??0)!==$gid&&(int)$r['id']!==$gid) continue;
      $maxV=max($maxV,(int)($r['data']['version']??1));
      if(($r['data']['estado']??'')==='Activa'){
        $d=$r['data']; $d['grupo_id']=$gid; $d['estado']='Histórica';
        q('UPDATE records SET data=?,version=version+1,updated_at=? WHERE col=? AND id=?',[je($d),time(),'dde_plantillas',(int)$r['id']]);
      }
    }
    $nd=$old['data']; $nd['grupo_id']=$gid; $nd['estado']='Activa'; $nd['version']=$maxV+1; $nd['contenido']=$cont;
    if(isset($in['nombre'])&&trim((string)$in['nombre'])!=='') $nd['nombre']=trim((string)$in['nombre']);
    if(isset($in['orientacion'])&&in_array($in['orientacion'],['Vertical','Horizontal'],true)) $nd['orientacion']=$in['orientacion'];
    $newId=insert_rec('dde_plantillas',$nd,(int)($u['id']??0));
    audit('dde_plantilla_version','dde_plantillas',$newId,['anterior'=>$id,'grupo'=>$gid,'version'=>$maxV+1],$u);
  });
  return ['id'=>$newId];
}
function a_dde_plantillas_defecto(array $in,array $u){
  need($u,PRIV); $antes=count(rec_all('dde_plantillas')); dde_seed_defaults(); $despues=count(rec_all('dde_plantillas'));
  return ['creadas'=>$despues-$antes];
}
function dde_usuarios_map(array $row,array $mapeo):array{
  $out=[]; foreach($mapeo as $fc=>$f){ if(is_string($fc)&&is_string($f)&&$f!==''&&!in_array($f,['password','contraseña','pass_hash','pass'],true)&&array_key_exists($fc,$row)) $out[$f]=$row[$fc]; }
  return $out;
}
function dde_usuarios_validar(array $raw):array{
  $nombre=trim((string)($raw['nombre']??'')); if($nombre==='') fail('Falta el nombre',422);
  $email=strtolower(trim((string)($raw['email']??''))); if(!filter_var($email,FILTER_VALIDATE_EMAIL)) fail('Email no válido: '.$email,422);
  $roles=$raw['roles']??[]; if(is_string($roles)) $roles=array_values(array_filter(array_map('trim',explode(',',$roles))));
  if(!is_array($roles)||!$roles) $roles=['Lector'];
  foreach($roles as $r) if(!in_array($r,ROLES,true)) fail('Rol no válido: '.$r,422);
  return [$nombre,$email,array_values(array_unique($roles))];
}
function a_dde_import_usuarios_preview(array $in,array $u){
  need($u,['Admin']);
  [$cols,$rows]=dde_parse_upload($in);
  $mapeo=$in['mapeo']??[]; $existe=[]; $dup=0;
  $emails=[]; foreach(qa('SELECT email FROM users') as $x) $emails[strtolower((string)$x['email'])]=1;
  if(is_array($mapeo)&&$mapeo){ foreach($rows as $i=>$row){ try{ [$n,$e,$r]=dde_usuarios_validar(dde_usuarios_map($row,$mapeo)); if(isset($emails[$e])){ $dup++; $existe[]=$i+1; } }catch(ApiError $e){} } }
  return ['columnas'=>$cols,'muestra'=>array_slice($rows,0,5),'total'=>count($rows),'ya_existen'=>$dup,'filas_existentes'=>$existe];
}
function a_dde_import_usuarios_commit(array $in,array $u){
  need($u,['Admin']); reauth($u,$in);
  [$cols,$rows]=dde_parse_upload($in);
  if(count($rows)>1000) fail('Máximo 1000 filas por importación',422);
  $mapeo=$in['mapeo']??[]; if(!is_array($mapeo)||!$mapeo) fail('Indica el mapeo de columnas',422);
  $omitir=!empty($in['omitir_errores']);
  $emails=[]; foreach(qa('SELECT email FROM users') as $x) $emails[strtolower((string)$x['email'])]=1;
  $valid=[]; $errs=[];
  foreach($rows as $i=>$row){
    try{ [$n,$e,$r]=dde_usuarios_validar(dde_usuarios_map($row,$mapeo));
      if(isset($emails[$e])) fail('El usuario ya existe: '.$e,409);
      $emails[$e]=1; $valid[]=[$n,$e,$r];
    }catch(ApiError $e){ $errs[]=['fila'=>$i+1,'error'=>$e->getMessage()]; }
  }
  if($errs&&!$omitir) return ['creados'=>0,'invites'=>[],'errores'=>$errs,'guardado'=>false];
  $invites=[]; $cambios=[];
  tx(function() use($valid,$u,&$invites,&$cambios){
    foreach($valid as [$n,$e,$r]){
      q('INSERT INTO users(email,nombre,roles,estado,pass_hash,created_at,pw_changed_at) VALUES(?,?,?,?,?,?,?)',[$e,$n,je($r),'Pendiente',null,time(),time()]);
      $uid=(int)qv('SELECT id FROM users WHERE email=?',[$e]);
      $invites[]=['email'=>$e,'invite'=>new_token($uid)];
      $cambios[]=['op'=>'crear_usuario','id'=>$uid];
      audit('dde_import_usuarios','users',$uid,['email'=>$e,'roles'=>$r],$u);
    }
  });
  $imp=0; tx(function() use($in,$rows,$valid,$errs,$cambios,$u,&$imp){
    $d=['coleccion'=>'usuarios','archivo'=>(string)($in['nombre']??'archivo'),'modo'=>'usuarios','filas_total'=>count($rows),'filas_creadas'=>count($valid),'filas_actualizadas'=>0,'filas_omitidas'=>0,'filas_error'=>count($errs),'detalle'=>je($cambios),'estado'=>'Completada','fecha'=>date('Y-m-d'),'usuario'=>(string)($u['email']??'')];
    $imp=insert_rec('dde_importaciones',$d,(int)($u['id']??0));
  });
  return ['importacion'=>$imp,'creados'=>count($valid),'invites'=>$invites,'errores'=>$errs,'guardado'=>true];
}

/* ---------- Enrutador ---------- */
function routes():array{
  return [
  'login'=>['a_login','POST',false],'logout'=>['a_logout','POST',false],'set_password'=>['a_set_password','POST',false],'request_password_reset'=>['a_request_password_reset','POST',false],'public'=>['a_public','GET',false],
  'me'=>['a_me','GET',true],'schema'=>['a_schema','GET',true],
   'dde_export'=>['a_dde_export','GET',true],'dde_import_preview'=>['a_dde_import_preview','POST',true],'dde_import_commit'=>['a_dde_import_commit','POST',true],'dde_import_revert'=>['a_dde_import_revert','POST',true],'dde_plantilla_preview'=>['a_dde_plantilla_preview','POST',true],'dde_generar'=>['a_dde_generar','POST',true],'subvencion_resumen'=>['a_subvencion_resumen','POST',true],'subvenciones_resumen'=>['a_subvenciones_resumen','POST',true],'proyecto_resumen'=>['a_proyecto_resumen','POST',true],'dde_documento_regenerar'=>['a_dde_documento_regenerar','POST',true],'dde_documento_pdf'=>['a_dde_documento_pdf','GET',true],'dde_plantilla_version'=>['a_dde_plantilla_version','POST',true],'dde_plantillas_defecto'=>['a_dde_plantillas_defecto','POST',true],'dde_import_usuarios_preview'=>['a_dde_import_usuarios_preview','POST',true],'dde_import_usuarios_commit'=>['a_dde_import_usuarios_commit','POST',true],
   'change_password'=>['a_change_password','POST',true],
  '2fa_setup'=>['a_2fa_setup','POST',true],'2fa_verify'=>['a_2fa_verify','POST',true],'2fa_disable'=>['a_2fa_disable','POST',true],
  'sessions'=>['a_sessions','GET',true],'session_revoke'=>['a_session_revoke','POST',true],
  'list'=>['a_list','GET',true],'get'=>['a_get','GET',true],'create'=>['a_create','POST',true],'update'=>['a_update','POST',true],'delete'=>['a_delete','POST',true],'restore'=>['a_restore','POST',true],
  'asistencia_get'=>['a_asistencia_get','GET',true],'asistencia_save'=>['a_asistencia_save','POST',true],'grupo_sync_actividades'=>['a_grupo_sync_actividades','POST',true],'lista_espera_promover'=>['a_lista_espera_promover','POST',true],'pertenencias_backfill'=>['a_pertenencias_backfill','POST',true],'grupo_horas'=>['a_grupo_horas','GET',true],'grupo_inscribir'=>['a_grupo_inscribir','POST',true],'grupo_admitir_espera'=>['a_grupo_admitir_espera','POST',true],'hora_validar'=>['a_hora_validar','POST',true],
  'entrada_emitir'=>['a_entrada_emitir','POST',true],'entrada_validar'=>['a_entrada_validar','POST',true],'cuotas_generar'=>['a_cuotas_generar','POST',true],
  'tesoreria'=>['a_tesoreria','GET',true],'iban_ver'=>['a_iban_ver','GET',true],
  'remesa_crear'=>['a_remesa_crear','POST',true],
  'certificados_generar'=>['a_certificados_generar','POST',true],'remesa_cobrar'=>['a_remesa_cobrar','POST',true],'recibos_facturar'=>['a_recibos_facturar','POST',true],'remesa_devolver'=>['a_remesa_devolver','POST',true],'remesa_devolver_parcial'=>['a_remesa_devolver_parcial','POST',true],'remesa_anular'=>['a_remesa_anular','POST',true],'factura_rectificar'=>['a_factura_rectificar','POST',true],'factura_conciliar_r2'=>['a_factura_conciliar_r2','POST',true],
  'factura_recalcular'=>['a_factura_recalcular','POST',true],'remesa_sepa'=>['a_remesa_sepa','POST',true],'factura_sepa'=>['a_factura_sepa','POST',true],'remesa_sepa_enviado'=>['a_remesa_sepa_enviado','POST',true],'sepa_preaviso'=>['a_sepa_preaviso','POST',true],'sepa_preaviso_reintentar'=>['a_sepa_preaviso_reintentar','POST',true],'sepa_mandato_reset'=>['a_sepa_mandato_reset','POST',true],'factura_sepa_enviado'=>['a_factura_sepa_enviado','POST',true],'factura_sepa_cobrar'=>['a_factura_sepa_cobrar','POST',true],'factura_sepa_devolver'=>['a_factura_sepa_devolver','POST',true],'actividad_dar_baja'=>['a_actividad_dar_baja','POST',true],'grupo_dar_baja'=>['a_grupo_dar_baja','POST',true],
  'importar_socios'=>['a_importar_socios','POST',true],'socio_export'=>['a_socio_export','GET',true],'socio_anonimizar'=>['a_socio_anonimizar','POST',true],'socios_recuperar_huerfanos'=>['a_socios_recuperar_huerfanos','POST',true],'retencion_lista'=>['a_retencion_lista','GET',true],
  'search'=>['a_search','GET',true],'dashboard'=>['a_dashboard','GET',true],'informe'=>['a_informe','GET',true],
  'informe_categoria'=>['a_informe_categoria','GET',true],'estadisticas'=>['a_estadisticas','GET',true],'calendario'=>['a_calendario','GET',true],
  'upload'=>['a_upload','POST',true],'file'=>['a_file','GET',true],'enviar_email'=>['a_enviar_email','POST',true],
  'users_list'=>['a_users_list','GET',true],'users_pick'=>['a_users_pick','GET',true],'user_save'=>['a_user_save','POST',true],'user_invite'=>['a_user_invite','POST',true],'user_set_password'=>['a_user_set_password','POST',true],'user_logout_all'=>['a_user_logout_all','POST',true],'voluntario_materializar'=>['a_voluntario_materializar','POST',true],'voluntarios_reparar'=>['a_voluntarios_reparar','POST',true],
  'settings_get'=>['a_settings_get','GET',true],'settings_save'=>['a_settings_save','POST',true],'verifactu_generar'=>['a_verifactu_generar','POST',true],'verifactu_verificar'=>['a_verifactu_verificar','GET',true],'verifactu_registros'=>['a_verifactu_registros','GET',true],'verifactu_xml'=>['a_verifactu_xml','GET',true],'verifactu_registrar'=>['a_verifactu_registrar','POST',true],'verifactu_qr'=>['a_verifactu_qr','GET',true],'verifactu_enviar'=>['a_verifactu_enviar','POST',true],'verifactu_revisar'=>['a_verifactu_revisar','POST',true],'verifactu_subsanar'=>['a_verifactu_subsanar','POST',true],'verifactu_envios'=>['a_verifactu_envios','GET',true],'verifactu_xsd'=>['a_verifactu_xsd','POST',true],'verifactu_evento'=>['a_verifactu_evento','POST',true],'migrar_datos'=>['a_migrar_datos','POST',true],'audit_list'=>['a_audit_list','GET',true],'audit_verify'=>['a_audit_verify','GET',true],
  'backup'=>['a_backup','POST',true],'restore_backup'=>['a_restore_backup','POST',true],'health'=>['a_health','GET',true],
  ];
}
const SW_JS_HEAD=<<<'GGSW'
/* GestGam Service Worker — caché SOLO estática: cáscara (index.html, logo,
   iconos, manual). NUNCA se cachean respuestas de api.php, documentos,
   descargas ni sesiones/tokens: todo lo privado viaja siempre al servidor.
   Sin conexión, las navegaciones sirven la cáscara guardada y la app
   muestra el aviso de sin conexión; ninguna operación se simula guardada. */
const CACHE='gestgam-
GGSW;
const SW_JS_TAIL=<<<'GGSW'
';
const CORE=['./','./index.html','./logo.png','./icon-192.png','./icon-512.png','./manual.html'];
self.addEventListener('install',e=>{e.waitUntil(caches.open(CACHE).then(c=>Promise.all(CORE.map(u=>c.add(u).catch(()=>null)))).then(()=>self.skipWaiting()));});
self.addEventListener('activate',e=>{e.waitUntil(caches.keys().then(ks=>Promise.all(ks.filter(k=>k.startsWith('gestgam-')&&k!==CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim()));});
self.addEventListener('fetch',e=>{
 if(e.request.method!=='GET') return;
 const u=new URL(e.request.url);
 if(u.searchParams.get('action')==='sw') return;
 if(u.pathname.endsWith('/api.php')){ e.respondWith(fetch(e.request)); return; }
 /* 2.4.8: la cáscara (./, index.html, manual.html) SIEMPRE se pide a la red primero: si hay una versión nueva en el servidor, se sirve; solo sin red se usa la guardada. Antes era cache-first y una cáscara vieja podía quedarse servida tras subir archivos nuevos (la caché no se invalidaba porque GG_VERSION no cambió entre revisiones). Los recursos estáticos (logo, iconos) siguen siendo cache-first. */
 const shell=u.pathname.endsWith('/index.html')||u.pathname.endsWith('/')||u.pathname.endsWith('/manual.html');
 if(e.request.mode==='navigate'||shell){ e.respondWith(fetch(e.request).then(res=>{ if(res.ok){ const c=res.clone(); caches.open(CACHE).then(ch=>ch.put(e.request,c)); } return res; }).catch(()=>caches.match(e.request).then(r=>r||caches.match('./index.html')))); return; }
 e.respondWith(caches.match(e.request).then(r=>r||fetch(e.request).then(res=>{ if(res.ok){ const c=res.clone(); caches.open(CACHE).then(ch=>ch.put(e.request,c)); } return res; }).catch(()=>caches.match(e.request))));
});
GGSW;
const SW_JS=SW_JS_HEAD.GG_VERSION.SW_JS_TAIL;

function main():void{
  ini_set('display_errors','0'); error_reporting(E_ALL);
  set_error_handler(function($no,$str,$file,$line){ error_log("GestGam PHP[$no]: $str @$file:$line"); return true; });
  sec_headers();
  try{
    if(!is_https()&&!http_allowed()) fail('Se requiere HTTPS.',426);
    /* PWA: service worker servido por el propio monolito (sin archivo extra).
       Antes del router: sin autenticación, sin sobre JSON, y con CSP propia
       (sec_headers() pone default-src 'none', que impediría al worker hacer fetch). */
    if((string)($_GET['action']??'')==='sw'&&($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
      header('Content-Type: application/javascript; charset=utf-8');
      header('Cache-Control: no-cache');
      header('Service-Worker-Allowed: ./');
      header("Content-Security-Policy: default-src 'self'");
      echo SW_JS; exit;
    }
    $act=preg_replace('/[^a-z0-9_]/','',strtolower((string)($_GET['action']??''))); $R=routes();
    if(!isset($R[$act])) fail('Acción desconocida',404);
    [$fn,$M,$needAuth]=$R[$act]; $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='OPTIONS'){ http_response_code(204); exit; }
    if($method!==$M) fail('Método no permitido',405);
    /* Límite global anti-DoS: 600 peticiones por IP cada 5 minutos, en
       cualquier endpoint (los sensibles tienen además su propio límite). */
    $ip=client_ip(); if(rl_hits('api','ip:'.$ip,300)>=600) fail('Demasiadas peticiones. Inténtalo en unos minutos.',429); rl_add('api','ip:'.$ip); if(random_int(1,200)===1) q('DELETE FROM attempts WHERE ts<?',[time()-86400]);
    $in=[];
    if($M==='GET') $in=$_GET;
    else{
      if(!origin_ok()) fail('Origen no permitido',403);
      if($act==='upload'||$act==='restore_backup') $in=$_POST;
      else{
        if(strpos(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json')!==0) fail('El tipo de contenido debe ser application/json',415);
        $raw=(string)file_get_contents('php://input',false,null,0,1048577); if(strlen($raw)>1048576) fail('Petición demasiado grande',413);
        $in=$raw===''?[]:jd($raw); if(!is_array($in)) fail('JSON no válido',400);
      }
    }
    $u=null;
    if($needAuth){
      $u=auth();
      if($M==='POST'&&!hash_equals((string)$u['csrf'],(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''))) fail('Token de seguridad no válido. Recarga la página.',403,['code'=>'csrf']);
      if(needs2fa($u)&&!in_array($act,['me','schema','2fa_setup','2fa_verify','change_password'],true)) fail('Debes activar la verificación en dos pasos para continuar',403,['code'=>'2fa_enroll']);
    }
    $res=$fn($in,$u); json_out(['ok'=>true]+(is_array($res)?$res:[]));
  }catch(ApiError $e){
    json_out(['ok'=>false,'error'=>$e->getMessage()]+$e->extra,$e->getCode()>=400?$e->getCode():400);
  }catch(PDOException $e){
    error_log('GestGam DB: '.$e->getMessage()); $m=$e->getMessage();
    if(stripos($m,'locked')!==false||stripos($m,'busy')!==false) json_out(['ok'=>false,'error'=>'El sistema está ocupado. Inténtalo de nuevo.'],503);
    if(stripos($m,'UNIQUE')!==false) json_out(['ok'=>false,'error'=>'Ya existe un registro con esos datos'],409);
    json_out(['ok'=>false,'error'=>'Error interno de datos'],500);
  }catch(Throwable $e){
    error_log('GestGam: '.$e->getMessage().' @'.$e->getFile().':'.$e->getLine()); json_out(['ok'=>false,'error'=>'Error interno'],500);
  }
}
if(!defined('GG_LIB')){ if(PHP_SAPI==='cli') cli($argv??[]); else main(); }
