<?php
/* BojosXtu GestGam 2.0 — verificar.php — Verificación desde el navegador.
 * Para hosting compartido SIN terminal (sin php -l ni php test_fases.php).
 * Uso: subir a /GestGam/, abrir https://tu-dominio/GestGam/verificar.php,
 * comprobar que todo sale en verde y BORRAR verificar.php del servidor.
 * No muestra datos ni secretos: solo PASS/FAIL de comprobaciones estáticas
 * y una prueba HTTP real de que api.php responde (equivale a php -l).
 * Si api.php tuviera un error de sintaxis, la prueba HTTP fallaría. */
header('Content-Type: text/html; charset=utf-8');
$D = __DIR__;
function has($f, $s){ $t = @file_get_contents($f); return $t !== false && strpos($t, $s) !== false; }
$checks = [];
function check($fase, $nombre, $cond, $ayuda = ''){ global $checks; $checks[] = [$fase, $nombre, (bool)$cond, $ayuda]; }
$A = $D . '/api.php'; $I = $D . '/index.html'; $M = $D . '/manual.html'; $V = $D . '/verificar.php';

/* --- Entorno --- */
check('Entorno', 'PHP 8.1 o superior (tienes ' . PHP_VERSION . ')', version_compare(PHP_VERSION, '8.1.0', '>='));
check('Entorno', 'Extensión SQLite disponible', extension_loaded('sqlite3') || extension_loaded('pdo_sqlite'));
check('Entorno', 'Carpeta GestGam con permiso de escritura', is_writable($D));

/* --- Archivos --- */
check('Archivos', 'Existe api.php', is_file($A));
check('Archivos', 'Existe index.html', is_file($I));
check('Archivos', 'Existe manual.html', is_file($M));
check('Archivos', 'Existe install.php (debería estar borrado tras instalar)', !is_file($D . '/install.php'), 'Si ya instalaste, borra install.php del servidor.');
check('Archivos', 'No existe migrate_1x.php (sin migración)', !is_file($D . '/migrate_1x.php'));
check('Archivos', 'Existe verificar.php (bórralo al terminar)', is_file($V), 'Borra verificar.php cuando termines.');

/* --- Sin migración --- */
check('Sin migración', 'api.php sin pass_legacy', !has($A, 'pass_legacy'));
check('Sin migración', 'api.php sin migrate_1x', !has($A, 'migrate_1x'));
check('Sin migración', 'index.html sin migrate_1x', !has($I, 'migrate_1x'));

/* --- Fase 1: reglas + informe --- */
check('Fase 1', 'Filtro clínico en servidor', has($A, 'function is_clinical'));
check('Fase 1', 'Actividad Realizada exige resultados', has($A, 'Una actividad Realizada exige resultados'));
check('Fase 1', 'Coordinadores distintos en 2 grupos', has($A, 'coordinadores distintos'));
check('Fase 1', 'Informe con Desde/Hasta', has($A, "$desde=(string)($in['desde']"));
check('Fase 1', 'Informe suma subvenciones', has($A, "subvenciones'=>['solicitadas'"));

/* --- Fase 3: Code39 + informe --- */
check('Fase 3', 'Code39 local en canvas', has($I, 'function code39'));
check('Fase 3', 'Sin servicios externos de QR', !has($I, 'qrserver'));
check('Fase 3', 'Informe muestra subvenciones', has($I, "T('Subvenciones'"));

/* --- Fase 4: catalán + ayuda --- */
check('Fase 4', 'Catalán en servidor (i18n_ca)', has($A, 'function i18n_ca'));
check('Fase 4', 'Traducción en frontend (t())', has($I, 'function t(s)'));
check('Fase 4', 'Pantalla Ayuda', has($I, 'SCREENS.ayuda'));

/* --- Fase 6: manual --- */
check('Fase 6', 'Manual cubre instalación limpia', has($M, 'instalación limpia'));
check('Fase 6', 'Manual cubre calendario', has($M, '23. Calendario'));
check('Fase 6', 'Manual en catalán (23. Calendari)', has($M, '23. Calendari'));

/* --- Fase 8: calendario --- */
check('Fase 8', 'Endpoint a_calendario', has($A, 'function a_calendario'));
check('Fase 8', 'Ruta calendario', has($A, "'calendario'=>['a_calendario'"));
check('Fase 8', 'Pantalla SCREENS.calendario', has($I, 'SCREENS.calendario=async()=>'));
check('Fase 8', 'Calendario en el menú', has($I, "['calendario','Calendario']"));

/* --- Prueba HTTP real: api.php debe responder JSON (equivale a php -l) --- */
$proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $proto . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/') . '/';
$http_ok = null; $http_detalle = '';
if (!ini_get('allow_url_fopen')) {
  $http_detalle = 'Tu hosting bloquea peticiones a sí mismo: abre ' . $base . 'api.php?action=me en el navegador; debe mostrar un JSON de error, no una página en blanco.';
} else {
  $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
  $resp = @file_get_contents($base . 'api.php?action=me', false, $ctx);
  if ($resp === false || $resp === '') {
    $http_ok = false;
    $http_detalle = 'api.php no responde (puede tener un error de sintaxis o el servidor bloquea la petición). Abre ' . $base . 'api.php?action=me en el navegador para ver el error.';
  } else {
    $j = json_decode($resp, true);
    $http_ok = is_array($j) && array_key_exists('ok', $j);
    $http_detalle = $http_ok ? 'api.php responde JSON (ok=' . ($j['ok'] ? 'true' : 'false') . ', sin sesión: error esperado).' : 'api.php responde pero no con JSON válido. Respuesta: ' . htmlspecialchars(substr($resp, 0, 200));
  }
}
$ok = 0; foreach ($checks as $c) if ($c[2]) $ok++;
$bad = count($checks) - $ok;
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Verificación GestGam 2.0</title>
<style>body{font-family:system-ui,sans-serif;max-width:760px;margin:0 auto;padding:24px;line-height:1.5}table{border-collapse:collapse;width:100%}td,th{border-bottom:1px solid #e5e7eb;padding:6px 8px;text-align:left}.pass{color:#15803d}.fail{color:#b91c1c}.warn{background:#fef3c7;border:1px solid #f59e0b;border-radius:10px;padding:12px 16px}</style></head><body>
<h1>Verificación BojosXtu GestGam 2.0</h1>
<p><strong><?= $ok ?> PASS</strong> · <strong><?= $bad ?> FAIL</strong> · Prueba HTTP api.php: <strong><?= $http_ok === null ? 'no se pudo hacer' : ($http_ok ? 'PASS' : 'FAIL') ?></strong></p>
<?php if ($http_detalle !== ''): ?><p class="warn"><?= htmlspecialchars($http_detalle) ?></p><?php endif; ?>
<table><tr><th>Fase</th><th>Comprobación</th><th>Resultado</th></tr>
<?php foreach ($checks as [$fase, $nombre, $cond, $ayuda]): ?>
<tr><td><?= htmlspecialchars($fase) ?></td><td><?= htmlspecialchars($nombre) ?><?= $ayuda !== '' && !$cond ? '<br><small>' . htmlspecialchars($ayuda) . '</small>' : '' ?></td><td class="<?= $cond ? 'pass' : 'fail' ?>"><?= $cond ? 'PASS' : 'FAIL' ?></td></tr>
<?php endforeach; ?></table>
<p class="warn">⚠️ <strong>Borra verificar.php del servidor</strong> cuando termines (igual que install.php). Esta página no muestra datos ni secretos, pero no debe quedar publicada.</p>
</body></html>
