<?php
/* BojosXtu GestGam 2.0 — test_fases.php — Verificación estática de las Fases 1-5.
 * Uso en el servidor: php test_fases.php
 * Comprueba que cada cambio de las fases esté presente en api.php / index.html / migrate_1x.php.
 * No sustituye a las pruebas funcionales (ver LEEME al final); no necesita base de datos. */
$ok = 0; $bad = 0;
function check($name, $cond){ global $ok, $bad; if($cond){ $ok++; echo "PASS $name\n"; } else { $bad++; echo "FAIL $name\n"; } }
function has($f, $s){ return strpos((string)file_get_contents($f), $s) !== false; }
function balance($txt){
  $i=0; $n=strlen($txt); $mode='code'; $b=$p=$c=0;
  while($i<$n){ $ch=$txt[$i];
    if($mode==='linecomment'){ if($ch==="\n") $mode='code'; $i++; continue; }
    if($mode==='blockcomment'){ if(substr($txt,$i,2)==='*/'){ $mode='code'; $i+=2; } else $i++; continue; }
    if($mode==='sq'||$mode==='dq'){ if($ch==='\\'){ $i+=2; continue; } if($ch===($mode==='sq'?"'":'"')) $mode='code'; $i++; continue; }
    if(substr($txt,$i,2)==='//'){ $mode='linecomment'; $i+=2; continue; }
    if($ch==='#'){ $mode='linecomment'; $i++; continue; }
    if(substr($txt,$i,2)==='/*'){ $mode='blockcomment'; $i+=2; continue; }
    if($ch==="'"){ $mode='sq'; $i++; continue; }
    if($ch==='"'){ $mode='dq'; $i++; continue; }
    if($ch==='{') $b++; if($ch==='}') $b--; if($ch==='(') $p++; if($ch===')') $p--; if($ch==='[') $c++; if($ch===']') $c--;
    $i++; }
  return [$b,$p,$c,$mode];
}
$A = 'api.php'; $I = 'index.html'; $M = 'migrate_1x.php';

echo "== FASE 1: reglas + informe + migración de contraseñas ==\n";
check('F1 pass_legacy en esquema users', has($A, "pass_legacy INTEGER NOT NULL DEFAULT 0"));
check('F1 migrate() añade pass_legacy a BD ya creadas', has($A, "ALTER TABLE users ADD COLUMN pass_legacy"));
check('F1 pw_ok() admite hash legado', has($A, "function pw_ok(string \$p,?string \$h,bool \$legacy=false)"));
check('F1 login rehashea legado en primer acceso', has($A, "pass_legacy=0,pw_changed_at"));
check('F1 bloqueo clínico en servidor', has($A, "function is_clinical"));
check('F1 clínico en notas de socio', has($A, "Las notas administrativas no deben contener datos clínicos"));
check('F1 clínico en objetivo de acompañamiento', has($A, "El objetivo no debe contener datos clínicos"));
check('F1 clínico en resumen de sesión', has($A, "El resumen no debe contener datos clínicos"));
check('F1 actividad Realizada exige resultados', has($A, "Una actividad Realizada exige resultados"));
check('F1 2 grupos con coordinadores distintos', has($A, "coordinadores distintos"));
check('F1 informe acepta desde/hasta', has($A, "\$desde=(string)(\$in['desde']??'')"));
check('F1 informe valida fechas AAAA-MM-DD', has($A, "debe ser una fecha AAAA-MM-DD"));
check('F1 informe usa rango en socios', has($A, "if(\$inR(\$d['fecha_alta']"));
check('F1 informe usa rango en donativos', has($A, "if(!\$inR(\$d['fecha']??'')||(\$d['estado']"));
check('F1 informe usa rango en cuotas (fecha_pago)', has($A, "!\$inR(\$d['fecha_pago']"));
check('F1 informe audita el rango', has($A, "'desde'=>\$desde,'hasta'=>\$hasta"));

echo "== FASE 2: migrador 1.x ==\n";
check('F2 existe migrate_1x.php', is_file($M));
check('F2 se niega sin --force si la BD tiene datos', has($M, "Usa --force"));
check('F2 --force guarda snapshot previo', has($M, "pre-migrate-"));
check('F2 usuarios con pass_legacy=1', has($M, "pass_legacy"));
check('F2 TOTP 1.x se cifra con enc()', has($M, "enc((string)\$x['totp_secret'])"));
check('F2 debe_cambiar_password -> sin hash', has($M, "debe_cambiar_password"));
check('F2 gastos_generales -> economia', has($M, "gastos_generales→economia"));
check('F2 archivos data-URI -> tabla files', has($M, "function import_file"));
check('F2 entradas resuelven evento por título', has($M, "eventosByName"));
check('F2 ajustes 1.x -> settings', has($M, "Ajustes 1.x"));
check('F2 audita la migración', has($M, "audit('migrate_1x'"));

echo "== FASE 3: frontend Code39 + informe ==\n";
check('F3 Code39 local en canvas', has($I, "function code39"));
check('F3 Code39 sin servicios externos', !has($I, "qrserver"));
check('F3 entrada muestra el código de barras', has($I, "code39(cv,r.entrada.codigo)"));
check('F3 informe tiene Desde/Hasta', has($I, "id:'id1'") && has($I, "id:'id2'"));
check('F3 informe envía desde/hasta al API', has($I, "pr.desde=d1.value"));

echo "== FASE 4: catalán + ayuda ==\n";
check('F4 i18n_ca en servidor', has($A, "function i18n_ca"));
check('F4 esquema se traduce según idioma', has($A, "traducir_esquema(\$S)"));
check('F4 me_payload incluye idioma', has($A, "'idioma'=>setting('idioma','es')"));
check('F4 settings_save guarda idioma', has($A, "\$new['idioma']"));
check('F4 frontend CA + t()', has($I, "function t(s)"));
check('F4 menú se traduce con t()', has($I, "t(g)"));
check('F4 pantalla Ayuda', has($I, "SCREENS.ayuda"));
check('F4 Ajustes tiene selector de idioma', has($I, "id:'si'"));

echo "== Equilibrio de llaves/paréntesis/corchetes en PHP ==\n";
foreach ([$A, $M, 'install.php'] as $f) {
  [$b, $p, $c, $mode] = balance(file_get_contents($f));
  check("balance $f (b=$b p=$p c=$c mode=$mode)", $b === 0 && $p === 0 && $c === 0 && $mode === 'code');
}

echo "\n$ok PASS, $bad FAIL\n";
echo "Pruebas funcionales en el servidor (con PHP): php -l api.php; php -l migrate_1x.php;\n";
echo "luego crear una instalación de prueba, migrar datos 1.x de ejemplo y probar:\n";
echo "  1) login con contraseña 1.x -> pass_legacy pasa a 0\n";
echo "  2) guardar socio con 'depresión' en notas -> error 422\n";
echo "  3) actividad Realizada sin resultados -> error 422\n";
echo "  4) informe con desde/hasta -> cifras del periodo\n";
echo "  5) Ajustes -> Idioma Català -> menú y etiquetas en catalán\n";
exit($bad > 0 ? 1 : 0);
