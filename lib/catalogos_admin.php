<?php
/**
 * EDICIÓN DE CATÁLOGOS (solo Administrador: permiso CATALOGO.EDITAR).
 *
 * Barreras:
 *  - Los CÓDIGOS no se editan después de creados: hacen parte del código de producto
 *    (COD_MOLECULA _ PRESENTACION _ LABORATORIO). Cambiarlos rompería productos ya creados.
 *  - No se borra nada: se desactiva (un registro inactivo no se podrá usar al validar).
 *  - Nombres únicos sin importar mayúsculas ni espacios repetidos.
 *  - Todo cambio queda en auditoría con el valor anterior y el nuevo.
 */
require_once __DIR__ . '/datos.php';

/** Mayúsculas, sin espacios al inicio/fin ni repetidos (evita duplicados como 'IPCA ...\t'). */
function normalizar_texto(?string $v): string {
    return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $v)));
}

function _texto_obligatorio(array $in, string $campo, string $etiqueta, int $max): string {
    $v = normalizar_texto($in[$campo] ?? '');
    if ($v === '') throw new ErrorApi("$etiqueta es obligatorio.", 422);
    if (mb_strlen($v) > $max) throw new ErrorApi("$etiqueta supera $max caracteres.", 422);
    if (!preg_match('/[\p{L}\p{N}]/u', $v)) throw new ErrorApi("$etiqueta no puede ser solo signos ('.', '-'...). Si no aplica, escriba NO APLICA.", 422);
    return $v;
}

function _fila(PDO $pdo, string $tabla, int $id): array {
    $st = $pdo->prepare("SELECT * FROM $tabla WHERE id = ?");
    $st->execute([$id]);
    $f = $st->fetch();
    if (!$f) throw new ErrorApi('Registro no encontrado.', 404);
    return $f;
}

function _existe_otro(PDO $pdo, string $tabla, string $expr, string $valor, int $excluirId): ?array {
    $st = $pdo->prepare("SELECT * FROM $tabla WHERE $expr = ? AND id <> ? LIMIT 1");
    $st->execute([$valor, $excluirId]);
    return $st->fetch() ?: null;
}

/** Siguiente código numérico libre (los códigos de laboratorio y presentación son consecutivos). */
function siguiente_codigo(PDO $pdo, string $tipo): string {
    $tabla = ['laboratorio' => 'cat_laboratorio', 'presentacion' => 'cat_presentacion'][$tipo] ?? null;
    if (!$tabla) throw new ErrorApi('Tipo no válido.', 422);
    $max = 0;
    foreach ($pdo->query("SELECT codigo FROM $tabla") as $r) $max = max($max, (int) $r['codigo']); // sin CAST: MySQL no acepta AS INTEGER
    return (string) ($max + 1);
}

/**
 * Siguiente código Medicar (COD_GEN_SIESA) libre para un COD GEN nuevo (decisión del usuario, 2026-10-11: es
 * automático, no se digita). Es el mayor + 1 entre los códigos del catálogo COD GEN y los códigos de molécula de la
 * Maestra MEDICAR (todas las cargas), para no repetir uno que ya exista en Medicar.
 */
/** Códigos Medicar que hoy tienen varios COD GEN (el Administrador debe corregirlos): [[código, [COD AUF…]]]. */
function codigos_medicar_repetidos(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT codigo_medicar, cod_gen_audifarma FROM cat_molecula WHERE codigo_medicar IS NOT NULL AND codigo_medicar <> '' ORDER BY codigo_medicar, cod_gen_audifarma") as $r)
        $out[(string) $r['codigo_medicar']][] = $r['cod_gen_audifarma'];
    $out = array_filter($out, fn($x) => count($x) > 1);
    // COD GEN con productos (2026-11-11): tiene PLU en el Maestro SIESA o líneas en la Maestra Tarifaria. Su código Medicar es el prefijo
    // de sus PLU y la molécula en MEDICAR: no se le asigna otro solo (cambiarlo crearía otra molécula y otro prefijo de PLU).
    $con = [];
    if ($out) {
        $todos = array_values(array_unique(array_map('strtoupper', array_merge(...array_values($out)))));
        $marcas = implode(',', array_fill(0, count($todos), '?'));
        $st = $pdo->prepare("SELECT DISTINCT UPPER(cod_auf) FROM nt_item WHERE UPPER(cod_auf) IN ($marcas)");
        $st->execute($todos);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $con[$c] = true;
        $carga = (int) $pdo->query("SELECT id FROM ref_carga WHERE tipo_base = 'MAESTRO_SIESA' AND vigente = 1 ORDER BY id DESC LIMIT 1")->fetchColumn();
        if ($carga) {
            $st = $pdo->prepare("SELECT DISTINCT UPPER(cod_gen_audifarma) FROM ref_siesa_item WHERE carga_id = ? AND UPPER(cod_gen_audifarma) IN ($marcas)");
            $st->execute([$carga, ...$todos]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $con[$c] = true;
        }
    }
    return array_values(array_map(fn($c, $cs) => ['codigo' => $c, 'cod_gen' => $cs,
        'con_productos' => array_values(array_filter($cs, fn($x) => isset($con[strtoupper((string) $x)])))], array_keys($out), $out));
}

function siguiente_codigo_medicar(PDO $pdo): string {
    $max = 0;
    foreach ($pdo->query('SELECT DISTINCT codigo_medicar FROM cat_molecula')->fetchAll(PDO::FETCH_COLUMN) as $v) if (preg_match('/^\d{1,10}$/', trim((string) $v))) $max = max($max, (int) $v);
    foreach ($pdo->query('SELECT DISTINCT codigo_molecula FROM ref_medicar')->fetchAll(PDO::FETCH_COLUMN) as $v) if (preg_match('/^\d{1,10}$/', trim((string) $v))) $max = max($max, (int) $v);
    return (string) ($max + 1);
}

// ------------------------------------------------------------------ laboratorios
/** Clave de comparación de un laboratorio: sin puntos, espacios ni signos («PROCAPS S.A.» = «PROCAPS SA»). */
function laboratorio_clave(?string $nombre): string {
    return preg_replace('/[^A-Z0-9]/', '', strtr(mb_strtoupper((string) $nombre), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']));
}

/**
 * Nombre base de un laboratorio para cruzarlo con otros nombres (2026-12-18): sin signos, sin la forma societaria (S.A., S.A.S., LTDA,
 * INC, CORP, GMBH, AG, LLC…) ni palabras de relleno (DE, LA, EL, Y, CO). «LABORATORIOS DELTA S.A.» = «LABORATORIOS DELTA S.A.S.».
 */
function laboratorio_base(?string $nombre): string {
    $n = strtr(mb_strtoupper((string) $nombre), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);
    $n = preg_replace('/[^A-Z0-9 ]/', ' ', $n);
    $n = preg_replace('/\b(S ?A ?S|S ?A|LTDA|LTD|INC|CORP|GMBH|AG|LLC|SAS|SA|DE|LA|EL|Y|CO)\b/', ' ', $n);
    return preg_replace('/\s+/', '', $n);
}

/**
 * Laboratorio ACTIVO que corresponde a un nombre escrito de otra forma (p.ej. el MED-LABORATORIO del Maestro SIESA), o null.
 * Igual por nombre base; si no, el único activo cuyo nombre base empieza por el otro (los dos de al menos 10 letras, p.ej. un nombre
 * cortado a 40 caracteres en SIESA). Si hay varios posibles, null: no se adivina.
 * @param array<string, list<array>> $porBase activos agrupados por laboratorio_base
 */
function laboratorio_por_base(array $porBase, ?string $nombre): ?array {
    $k = laboratorio_base($nombre);
    if ($k === '') return null;
    $m = $porBase[$k] ?? [];
    if (!$m && strlen($k) >= 10) foreach ($porBase as $kk => $v) if (strlen($kk) >= 10 && (str_starts_with($kk, $k) || str_starts_with($k, $kk))) $m = array_merge($m, $v);
    // nombre cortado (SIESA guarda hasta 40 caracteres, p.ej. «LABORATORIO INTERNACIONAL DE COLOMBIA S.»): sin la última palabra, que
    // puede venir a medias, el único activo cuyo nombre empieza igual (2026-12-18)
    $txt = trim((string) $nombre);
    if (!$m && mb_strlen($txt) >= 38 && ($sin = preg_replace('/\s+\S*$/u', '', $txt)) !== $txt && strlen($k2 = laboratorio_base($sin)) >= 10) {
        foreach ($porBase as $kk => $v) if (str_starts_with($kk, $k2)) $m = array_merge($m, $v);
    }
    return count($m) === 1 ? $m[0] : null;
}

/** Laboratorio ACTIVO con el mismo nombre (sin importar puntos ni espacios), o null. */
function laboratorio_activo_por_nombre(PDO $pdo, ?string $nombre): ?array {
    $clave = laboratorio_clave($nombre);
    if ($clave === '') return null;
    foreach ($pdo->query('SELECT id, codigo, nombre FROM cat_laboratorio WHERE activo = 1') as $l) if (laboratorio_clave($l['nombre']) === $clave) return $l;
    return null;
}

/**
 * Depura los laboratorios repetidos (mismo nombre salvo puntos o espacios): queda el código que más usa el Maestro
 * SIESA (último segmento de la referencia); con empate, el código más antiguo. Los demás se inactivan (no se
 * borran: sus códigos existen en productos de SIESA). Queda en auditoría. Decisión del usuario (2026-10-11).
 */
function laboratorio_depurar(PDO $pdo, ?int $usuarioId): array {
    $uso = [];
    $cs = (int) $pdo->query("SELECT MAX(id) FROM ref_carga WHERE tipo_base = 'MAESTRO_SIESA' AND vigente = 1")->fetchColumn();
    if ($cs) foreach ($pdo->query("SELECT referencia FROM ref_siesa_item WHERE carga_id = $cs ORDER BY id") as $r) {
        $p = explode('_', (string) $r['referencia']);
        if (count($p) >= 3) $uso[$p[2]] = ($uso[$p[2]] ?? 0) + 1;
    }
    $grupos = [];
    foreach ($pdo->query('SELECT id, codigo, nombre FROM cat_laboratorio WHERE activo = 1') as $l) $grupos[laboratorio_clave($l['nombre'])][] = $l;
    $res = [];
    $up = $pdo->prepare('UPDATE cat_laboratorio SET activo = 0, actualizado_en = ? WHERE id = ?');
    foreach ($grupos as $g) {
        if (count($g) < 2) continue;
        // más uso en SIESA primero; con empate, el código más antiguo (menor)
        usort($g, fn($a, $b) => [($uso[$b['codigo']] ?? 0), (int) $a['codigo']] <=> [($uso[$a['codigo']] ?? 0), (int) $b['codigo']]);
        $queda = array_shift($g);
        foreach ($g as $x) {
            $up->execute([ahora(), $x['id']]);
            auditar($usuarioId, 'LABORATORIO_DEPURAR', 'cat_laboratorio', $x['id'], ['activo' => 1, 'codigo' => $x['codigo'], 'nombre' => $x['nombre']],
                ['activo' => 0, 'queda' => "{$queda['codigo']} {$queda['nombre']}", 'uso_siesa' => [$queda['codigo'] => $uso[$queda['codigo']] ?? 0, $x['codigo'] => $uso[$x['codigo']] ?? 0]]);
            $res[] = ['queda' => $queda, 'inactivo' => $x];
        }
    }
    return $res;
}

/**
 * Laboratorios ACTIVOS repetidos (pedido del usuario, 2026-12-18): mismo nombre base (sin signos, S.A., S.A.S., LTDA…), o uno
 * cuyo nombre base empieza por el del otro (los dos de al menos 10 letras). Por cada uno: cuántos ítems de SIESA, filas de la
 * Maestra Tarifaria y productos creados usan su código, para decidir cuál queda.
 */
function laboratorio_repetidos(PDO $pdo): array {
    $labs = $pdo->query('SELECT id, codigo, nombre FROM cat_laboratorio WHERE activo = 1 ORDER BY id')->fetchAll();
    $padre = [];
    $raiz = function ($k) use (&$padre, &$raiz) { return ($padre[$k] ?? $k) === $k ? $k : ($padre[$k] = $raiz($padre[$k])); };
    $bases = [];
    foreach ($labs as $l) { $b = laboratorio_base($l['nombre']); if ($b !== '') $bases[$b][] = $l; }
    $ks = array_keys($bases);
    foreach ($ks as $a) foreach ($ks as $b) {
        if ($a < $b && strlen($a) >= 10 && strlen($b) >= 10 && (str_starts_with($a, $b) || str_starts_with($b, $a))) $padre[$raiz($a)] = $raiz($b);
    }
    $grupos = [];
    foreach ($bases as $b => $ls) foreach ($ls as $l) $grupos[$raiz($b)][] = $l;
    $grupos = array_values(array_filter($grupos, fn($g) => count($g) > 1));
    if (!$grupos) return [];
    // uso de cada código: ítems del Maestro SIESA, filas de la Maestra Tarifaria (por el código del PLU) y productos creados
    $siesa = []; $mt = []; $prod = [];
    $cs = function_exists('_carga_vigente') ? _carga_vigente($pdo, 'MAESTRO_SIESA') : 0;
    if ($cs) { $st = $pdo->prepare('SELECT referencia FROM ref_siesa_item WHERE carga_id = ?'); $st->execute([$cs]);
        foreach ($st as $r) if (($c = nt_laboratorio_de_plu((string) $r['referencia'])) !== null) $siesa[(int) $c] = ($siesa[(int) $c] ?? 0) + 1; }
    if (function_exists('nt_calcular')) foreach (nt_filas_por_plu(nt_calcular($pdo)['filas']) as $f) if (($c = $f['laboratorio_codigo_plu'] ?? null) !== null) $mt[(int) $c] = ($mt[(int) $c] ?? 0) + 1;
    foreach ($pdo->query('SELECT codigo_producto_completo FROM prod_producto') as $r) if (($c = nt_laboratorio_de_plu((string) $r['codigo_producto_completo'])) !== null) $prod[(int) $c] = ($prod[(int) $c] ?? 0) + 1;
    $out = [];
    foreach ($grupos as $n => $g) {
        foreach ($g as $l) $out[] = ['grupo' => $n + 1, 'id' => (int) $l['id'], 'codigo' => (string) $l['codigo'], 'nombre' => $l['nombre'],
            'siesa' => $siesa[(int) $l['codigo']] ?? 0, 'filas_mt' => $mt[(int) $l['codigo']] ?? 0, 'productos' => $prod[(int) $l['codigo']] ?? 0, 'en_grupo' => count($g)];
    }
    return $out;
}

/**
 * Deja un solo laboratorio de unos repetidos (pedido del usuario, 2026-12-18): los demás se INACTIVAN (no se borran: sus códigos
 * siguen en los PLU ya creados) y su código queda asignado al que se conserva (cat_laboratorio_plu), así la Maestra Tarifaria
 * muestra el que queda. Los PLU no se modifican. Queda en auditoría.
 */
function laboratorio_unificar(PDO $pdo, int $conservarId, array $quitarIds, int $usuarioId): array {
    $fila = function (int $id) use ($pdo) { $st = $pdo->prepare('SELECT * FROM cat_laboratorio WHERE id = ?'); $st->execute([$id]); return $st->fetch() ?: null; };
    $queda = $fila($conservarId);
    if (!$queda || !(int) $queda['activo']) throw new ErrorApi('El laboratorio que se conserva no existe o está inactivo.', 422);
    $quitarIds = array_values(array_unique(array_filter(array_map('intval', $quitarIds), fn($x) => $x > 0 && $x !== $conservarId)));
    if (!$quitarIds) throw new ErrorApi('Indique los laboratorios repetidos que se inactivan.', 422);
    $res = [];
    foreach ($quitarIds as $id) {
        $x = $fila($id);
        if (!$x || !(int) $x['activo']) throw new ErrorApi("El laboratorio $id no existe o ya está inactivo.", 422);
        $pdo->prepare('UPDATE cat_laboratorio SET activo = 0, actualizado_en = ? WHERE id = ?')->execute([ahora(), $id]);
        $cod = (string) (int) $x['codigo'];
        $st = $pdo->prepare('SELECT id FROM cat_laboratorio_plu WHERE codigo_plu = ?'); $st->execute([$cod]);
        if ($e = $st->fetchColumn()) $pdo->prepare('UPDATE cat_laboratorio_plu SET laboratorio_id = ?, actualizado_por = ?, actualizado_en = ? WHERE id = ?')->execute([$conservarId, $usuarioId, ahora(), $e]);
        else insertar($pdo, 'cat_laboratorio_plu', ['codigo_plu' => $cod, 'laboratorio_id' => $conservarId, 'actualizado_por' => $usuarioId, 'actualizado_en' => ahora()]);
        // lo que estaba asignado al que se inactiva pasa al que queda
        $pdo->prepare('UPDATE cat_laboratorio_plu SET laboratorio_id = ?, actualizado_por = ?, actualizado_en = ? WHERE laboratorio_id = ?')->execute([$conservarId, $usuarioId, ahora(), $id]);
        auditar($usuarioId, 'LABORATORIO_UNIFICAR', 'cat_laboratorio', $id, ['activo' => 1, 'codigo' => $x['codigo'], 'nombre' => $x['nombre']],
            ['activo' => 0, 'queda' => "{$queda['codigo']} {$queda['nombre']}"]);
        $res[] = ['codigo' => $x['codigo'], 'nombre' => $x['nombre']];
    }
    if (function_exists('nt_calcular')) nt_calcular($pdo, true);
    return ['queda' => ['codigo' => $queda['codigo'], 'nombre' => $queda['nombre']], 'inactivados' => $res];
}

/** Laboratorio activo que reemplaza a uno inactivado al dejar uno solo de unos repetidos (por su código), o null. */
function laboratorio_reemplazo(PDO $pdo, $codigo): ?array {
    $st = $pdo->prepare('SELECT l.id, l.codigo, l.nombre, l.activo FROM cat_laboratorio_plu p JOIN cat_laboratorio l ON l.id = p.laboratorio_id WHERE p.codigo_plu = ? AND l.activo = 1');
    $st->execute([(string) (int) $codigo]);
    return $st->fetch() ?: null;
}

function laboratorio_guardar(PDO $pdo, array $in, int $usuarioId): array {
    $id = (int) ($in['id'] ?? 0);
    $nombre = _texto_obligatorio($in, 'nombre', 'El nombre del laboratorio', 250);
    $activo = !empty($in['activo']) ? 1 : 0;
    if ($o = _existe_otro($pdo, 'cat_laboratorio', 'UPPER(TRIM(nombre))', $nombre, $id)) {
        throw new ErrorApi("Ya existe el laboratorio '{$o['nombre']}' con código {$o['codigo']}.", 409);
    }
    // barrera: no se crean repetidos que solo cambian en puntos o espacios (PROCAPS S.A / PROCAPS S.A.)
    if (($o = laboratorio_activo_por_nombre($pdo, $nombre)) && (int) $o['id'] !== $id) {
        throw new ErrorApi("Ya existe el laboratorio '{$o['nombre']}' con código {$o['codigo']} (solo cambian puntos o espacios).", 409);
    }
    if ($id) {
        $antes = _fila($pdo, 'cat_laboratorio', $id);
        $pdo->prepare('UPDATE cat_laboratorio SET nombre = ?, activo = ?, actualizado_en = ? WHERE id = ?')->execute([$nombre, $activo, ahora(), $id]);
    } else {
        $antes = null;
        $codigo = trim((string) ($in['codigo'] ?? '')) ?: siguiente_codigo($pdo, 'laboratorio');
        if (!preg_match('/^\d{1,6}$/', $codigo)) throw new ErrorApi('El código del laboratorio debe ser numérico.', 422);
        if ($o = _existe_otro($pdo, 'cat_laboratorio', 'codigo', $codigo, 0)) throw new ErrorApi("El código $codigo ya es de '{$o['nombre']}'.", 409);
        $id = insertar($pdo, 'cat_laboratorio', ['nombre' => $nombre, 'codigo' => $codigo, 'activo' => 1, 'actualizado_en' => ahora()]);
    }
    $despues = _fila($pdo, 'cat_laboratorio', $id);
    auditar($usuarioId, $antes ? 'LABORATORIO_EDITAR' : 'LABORATORIO_CREAR', 'cat_laboratorio', $id, $antes, $despues);
    return $despues;
}

// ------------------------------------------------------------------ presentaciones
/**
 * La presentación agrupada se arma igual que en el Excel (columna AB): ENVASE + " X " + cantidad,
 * con el envase tomado de la lista oficial (LISTAS!H).
 */
function presentacion_guardar(PDO $pdo, array $in, int $usuarioId): array {
    $id = (int) ($in['id'] ?? 0);
    $unidad = normalizar_texto($in['unidad_orden'] ?? '');
    if (!preg_match('/^[A-Z0-9]{2,10}$/', $unidad)) throw new ErrorApi('La unidad de orden debe tener de 2 a 10 letras o números, sin espacios (ej. CX50).', 422);
    $activo = !empty($in['activo']) ? 1 : 0;
    $aviso = null;

    if ($id) {
        $antes = _fila($pdo, 'cat_presentacion', $id);
        $pdo->prepare('UPDATE cat_presentacion SET unidad_orden = ?, activo = ?, actualizado_en = ? WHERE id = ?')->execute([$unidad, $activo, ahora(), $id]);
    } else {
        $antes = null;
        $envase = normalizar_texto($in['envase'] ?? '');
        $st = $pdo->prepare("SELECT COUNT(*) FROM cat_lista_valor WHERE lista = 'ENVASE' AND UPPER(valor) = ? AND activo = 1");
        $st->execute([$envase]);
        if (!(int) $st->fetchColumn()) throw new ErrorApi('Seleccione un envase de la lista.', 422);
        $cantidad = trim((string) ($in['cantidad'] ?? ''));
        if (!preg_match('/^\d{1,6}$/', $cantidad) || (int) $cantidad < 1) throw new ErrorApi('La cantidad debe ser un número entero mayor a 0.', 422);
        $agrupada = $envase . ' X ' . (int) $cantidad;
        if ($o = _existe_otro($pdo, 'cat_presentacion', 'UPPER(presentacion_agrupada)', $agrupada, 0)) {
            throw new ErrorApi("La presentación '$agrupada' ya existe con código {$o['codigo']}.", 409);
        }
        $codigo = siguiente_codigo($pdo, 'presentacion');
        $id = insertar($pdo, 'cat_presentacion', ['presentacion_agrupada' => $agrupada, 'codigo' => $codigo, 'unidad_orden' => $unidad, 'activo' => 1, 'actualizado_en' => ahora()]);
    }
    if ($o = _existe_otro($pdo, 'cat_presentacion', 'unidad_orden', $unidad, $id)) {
        $aviso = "La unidad de orden $unidad también la usa '{$o['presentacion_agrupada']}'. Es permitido en SIESA, pero verifique que sea correcto.";
    }
    $despues = _fila($pdo, 'cat_presentacion', $id);
    auditar($usuarioId, $antes ? 'PRESENTACION_EDITAR' : 'PRESENTACION_CREAR', 'cat_presentacion', $id, $antes, $despues);
    return ['registro' => $despues, 'aviso' => $aviso];
}

// ------------------------------------------------------------------ COD GEN (moléculas)
const MOLECULA_LISTAS = [
    'pos_no_pos'  => ['POS', 'NO POS', 'ASIGNAR', 'POS Y NO POS'], // POS Y NO POS: excepción a la financiación de la UPC (2026-12-11)
    'cadena_frio' => ['SI', 'NO', 'NO APLICA'],
    // Clasificación de entrega (2026-11-05): obligatoria al crear; los COD GEN que ya existían pueden quedar vacíos hasta asignarla
    'clasificacion_entrega' => ['MTOS DE APLICACION', 'ALTO COSTO', 'AMBULATORIO'],
    // (2026-12-11) tipo 714 (medicamentos) / 799 (insumos); riesgo DM y gestión Bodega / SAF obligatorios en los 799
    'tipo_producto'  => ['714', '799'],
    'riesgo_dm'      => ['I', 'IIA', 'IIB', 'III', 'NO APLICA'],
    'gestion_bodega' => ['BODEGA', 'SAF', 'TODOS LOS EF'],
];
/** Campos de lista del COD GEN que pueden quedar vacíos en los registros que ya existían (se completan por la planilla). */
const MOLECULA_LISTAS_OPCIONALES = ['clasificacion_entrega', 'tipo_producto', 'riesgo_dm', 'gestion_bodega'];

/**
 * Reglas de tipo / riesgo DM / gestión (2026-12-11), con los valores ya normalizados ('' = vacío). Devuelve los valores finales:
 * 714 sin riesgo → NO APLICA; 799 → riesgo DM y gestión obligatorios. $nuevo: COD GEN que se crea (el tipo es obligatorio).
 */
function molecula_reglas_dm(string $tipo, string $riesgo, string $gestion, bool $nuevo): array {
    if ($tipo === '' && $nuevo) throw new ErrorApi('Indique el tipo del COD GEN: 714 (medicamentos) o 799 (insumos).', 422);
    if ($tipo === '714' && $riesgo === '') $riesgo = 'NO APLICA';
    if ($tipo === '799') {
        $falta = array_keys(array_filter(['el tipo de riesgo DM' => $riesgo, 'la gestión Bodega o SAF' => $gestion], fn($v) => $v === ''));
        if ($falta) throw new ErrorApi('Es un insumo (799): diligencie ' . implode(' y ', $falta) . '.', 422);
    }
    return [$tipo, $riesgo, $gestion];
}

/** COD GEN activos a los que les falta la clasificación técnica (2026-12-11): tipo, riesgo DM o gestión Bodega / SAF en blanco. */
const MOLECULA_SIN_CLASIF_SQL = "activo = 1 AND (tipo_producto IS NULL OR tipo_producto = '' OR riesgo_dm IS NULL OR riesgo_dm = '' OR gestion_bodega IS NULL OR gestion_bodega = '')";

/** Alertas del Inicio (pedido del usuario, 2026-12-11): pendientes del químico y COD GEN sin clasificación técnica. */
function molecula_clasif_resumen(PDO $pdo): array {
    $n = fn(string $sql) => (int) $pdo->query($sql)->fetchColumn();
    $vacio = fn(string $c) => "($c IS NULL OR $c = '')";
    return [
        'pendientes' => $n("SELECT COUNT(*) FROM proc_aprobacion WHERE tipo = 'CLASIF_TECNICA' AND estado = 'PENDIENTE'"),
        'rechazadas' => $n("SELECT COUNT(*) FROM cat_molecula WHERE activo = 1 AND clasif_aprobacion = 'RECHAZADO'"),
        'sin_clasificacion' => $n('SELECT COUNT(*) FROM cat_molecula WHERE ' . MOLECULA_SIN_CLASIF_SQL),
        'insumos' => $n("SELECT COUNT(*) FROM cat_molecula WHERE activo = 1 AND tipo_producto = '799' AND ({$vacio('riesgo_dm')} OR {$vacio('gestion_bodega')})"),
        'medicamentos' => $n("SELECT COUNT(*) FROM cat_molecula WHERE activo = 1 AND tipo_producto = '714' AND ({$vacio('riesgo_dm')} OR {$vacio('gestion_bodega')})"),
        'sin_tipo' => $n("SELECT COUNT(*) FROM cat_molecula WHERE activo = 1 AND {$vacio('tipo_producto')}"),
    ];
}

/** Campos de la clasificación técnica del COD GEN que aprueba el químico farmacéutico (pedido del usuario, 2026-12-11). */
const MOLECULA_CLASIF_TECNICA = ['riesgo_dm', 'gestion_bodega', 'cantidad_tope']; // cantidad tope: pedido del usuario, 2026-12-18

/**
 * Si cambió la clasificación técnica (tipo de riesgo DM o gestión Bodega / SAF), queda PENDIENTE de aprobación del químico farmacéutico
 * (aprobación CLASIF_TECNICA), lo cambie quien lo cambie: formulario, Crear productos, Administrador o planilla. El riesgo NO APLICA que
 * se pone solo en un 714 sin gestión no se pide (no hay nada que clasificar). $antes null = COD GEN nuevo.
 */
function molecula_clasif_pedir(PDO $pdo, ?array $antes, array $despues, int $usuarioId, ?int $itemId = null): bool {
    $v = fn(?array $f, string $k) => trim((string) ($f[$k] ?? ''));
    // cantidad tope (2026-12-18): entero; vacío y 0 son lo mismo (sin tope)
    $tope = fn(?array $f) => ($t = preg_replace('/\.0+$/', '', $v($f, 'cantidad_tope'))) === '' || !ctype_digit($t) || (int) $t === 0 ? ($t !== '' && !ctype_digit($t) ? $t : '') : (string) (int) $t;
    $cambio = false;
    foreach (['riesgo_dm', 'gestion_bodega'] as $k) if (mb_strtoupper($v($antes, $k)) !== mb_strtoupper($v($despues, $k))) $cambio = true;
    $cambioTope = $tope($antes) !== $tope($despues);
    if (!$cambio && !$cambioTope) return false;
    $sinAntes = $v($antes, 'riesgo_dm') === '' && $v($antes, 'gestion_bodega') === '';
    if (!$cambioTope && $sinAntes && $v($despues, 'gestion_bodega') === '' && in_array($v($despues, 'riesgo_dm'), ['', 'NO APLICA'], true)) return false;
    if (!function_exists('_sol_pedir')) require_once __DIR__ . '/solicitudes.php';
    $cod = mb_strtoupper($v($despues, 'cod_gen_audifarma'));
    $pdo->prepare("UPDATE cat_molecula SET clasif_aprobacion = 'PENDIENTE' WHERE id = ?")->execute([$despues['id']]);
    _sol_pedir($pdo, $itemId, 'CLASIF_TECNICA', $cod, ['cod_gen_audifarma' => $cod, 'descripcion_general' => $despues['descripcion_general'] ?? null,
        'tipo_producto' => $despues['tipo_producto'] ?? null, 'riesgo_dm' => $v($despues, 'riesgo_dm') ?: null, 'gestion_bodega' => $v($despues, 'gestion_bodega') ?: null,
        'cantidad_tope' => $tope($despues) ?: null,
        '_antes' => ['riesgo_dm' => $v($antes, 'riesgo_dm') ?: null, 'gestion_bodega' => $v($antes, 'gestion_bodega') ?: null, 'cantidad_tope' => $tope($antes) ?: null]], $usuarioId);
    return true;
}
/**
 * Corrección del químico farmacéutico al rechazar la clasificación técnica (pedido del usuario, 2026-12-18): escribe el valor que debe ir
 * (riesgo DM, gestión Bodega / SAF, cantidad tope); el que no envía queda como está. Valida listas, la regla del 799 y que la cantidad tope
 * sea solo numérica. Devuelve los valores corregidos; error si no cambia nada.
 */
function clasif_correccion(array $m, array $aj): array {
    $act = ['riesgo_dm' => normalizar_lista((string) $m['riesgo_dm']), 'gestion_bodega' => normalizar_lista((string) $m['gestion_bodega']),
            'cantidad_tope' => trim((string) $m['cantidad_tope'])];
    $n = $act;
    foreach (['riesgo_dm', 'gestion_bodega'] as $k) if (array_key_exists($k, $aj)) {
        $n[$k] = normalizar_lista((string) $aj[$k]);
        if ($n[$k] !== '' && !in_array($n[$k], MOLECULA_LISTAS[$k], true))
            throw new ErrorApi(($k === 'riesgo_dm' ? 'Tipo de riesgo DM' : 'Gestión Bodega o SAF') . " «{$aj[$k]}» no válido: use " . implode(', ', MOLECULA_LISTAS[$k]) . '.', 422);
    }
    if (array_key_exists('cantidad_tope', $aj)) {
        $t = preg_replace('/\.0+$/', '', trim((string) $aj['cantidad_tope']));
        if ($t !== '' && !preg_match('/^\d{1,6}$/', $t)) throw new ErrorApi('La cantidad tope es solo numérica (número entero, sin letras ni decimales).', 422);
        $n['cantidad_tope'] = $t === '' ? '' : (string) (int) $t;
    }
    [, $n['riesgo_dm'], $n['gestion_bodega']] = molecula_reglas_dm(trim((string) $m['tipo_producto']), $n['riesgo_dm'], $n['gestion_bodega'], false);
    $mismo = $n['riesgo_dm'] === $act['riesgo_dm'] && $n['gestion_bodega'] === $act['gestion_bodega']
        && ($n['cantidad_tope'] === '' ? '' : (string) (int) $n['cantidad_tope']) === ($act['cantidad_tope'] === '' || !ctype_digit($act['cantidad_tope']) ? $act['cantidad_tope'] : (string) (int) $act['cantidad_tope']);
    if ($mismo) throw new ErrorApi('Para rechazar escriba el valor correcto: lo que indicó es igual a lo registrado.', 422);
    return $n;
}

/** Valor de lista comparable: mayúsculas, sin tildes ni espacios repetidos («Mtos de Aplicación» = MTOS DE APLICACION). */
function normalizar_lista(?string $v): string {
    return strtr(normalizar_texto($v), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
}

/**
 * Dónde está en uso un COD AUF (decisión del usuario, 2026-11-17): una vez está en la Maestra Tarifaria, en un producto creado o en
 * SIESA / MEDICAR, el código queda cerrado (no se corrige, para no generar errores de creación). Antes de eso se puede corregir.
 * Devuelve los motivos; vacío = se puede corregir.
 */
function molecula_en_uso(PDO $pdo, string $cod, string $codigoMedicar = ''): array {
    $cod = mb_strtoupper(trim($cod)); $usos = [];
    $n = function (string $sql, array $p) use ($pdo): int { $st = $pdo->prepare($sql); $st->execute($p); return (int) $st->fetchColumn(); };
    if ($c = $n('SELECT COUNT(*) FROM nt_item WHERE UPPER(TRIM(cod_auf)) = ?', [$cod])) $usos[] = "está en la Maestra Tarifaria ($c línea" . ($c > 1 ? 's' : '') . ')';
    elseif ($n('SELECT COUNT(*) FROM nt_quitada WHERE UPPER(TRIM(cod_auf)) = ?', [$cod])) $usos[] = 'estuvo en la Maestra Tarifaria (líneas quitadas)';
    if ($c = $n('SELECT COUNT(*) FROM prod_producto p JOIN proc_lote_item i ON i.id = p.lote_item_id WHERE UPPER(TRIM(i.codigo_generico_audifarma)) = ?', [$cod]))
        $usos[] = "tiene $c producto" . ($c > 1 ? 's creados' : ' creado');
    if ($codigoMedicar !== '' && $n('SELECT COUNT(*) FROM prod_molecula_medicar WHERE codigo_molecula = ?', [$codigoMedicar])) $usos[] = "su código Medicar $codigoMedicar ya se envió a MEDICAR";
    if (function_exists('_carga_vigente')) {
        if (($k = _carga_vigente($pdo, 'MAESTRO_SIESA')) && $n('SELECT COUNT(*) FROM ref_siesa_item WHERE carga_id = ? AND UPPER(TRIM(cod_gen_audifarma)) = ?', [$k, $cod])) $usos[] = 'ya está en SIESA';
        if (($k = _carga_vigente($pdo, 'MAESTRA_MEDICAR')) && $n('SELECT COUNT(*) FROM ref_medicar WHERE carga_id = ? AND UPPER(TRIM(codigo_generico)) = ?', [$k, $cod])) $usos[] = 'ya está en MEDICAR';
    }
    return $usos;
}

/** Valida la corrección de un COD AUF y la lleva a lo que aún no se ha creado: productos por crear y aprobaciones (2026-11-17). */
function molecula_corregir_codigo(PDO $pdo, array $antes, string $nuevo): void {
    $viejo = mb_strtoupper(trim((string) $antes['cod_gen_audifarma']));
    if (!preg_match('/^[0-9A-Z]{1,20}$/', $nuevo)) throw new ErrorApi('El código genérico Audifarma es obligatorio (letras y números, ej. 4039M).', 422);
    if ($o = _existe_otro($pdo, 'cat_molecula', 'UPPER(cod_gen_audifarma)', $nuevo, (int) $antes['id'])) throw new ErrorApi("El código $nuevo ya existe: {$o['descripcion_general']}.", 409);
    if ($usos = molecula_en_uso($pdo, $viejo, (string) $antes['codigo_medicar']))
        throw new ErrorApi("El COD AUF $viejo ya no se puede corregir: " . implode('; ', $usos) . '. Solo se corrige antes de agregarlo a la Maestra Tarifaria.', 409);
    // productos por crear (lotes abiertos) que lo usan
    $pdo->prepare("UPDATE proc_lote_item SET codigo_generico_audifarma = ? WHERE UPPER(TRIM(codigo_generico_audifarma)) = ? AND lote_id IN (SELECT id FROM proc_lote WHERE estado IN ('BORRADOR', 'VALIDADA'))")
        ->execute([$nuevo, $viejo]);
    // aprobaciones: las del COD GEN (llave = código) y lo pendiente que lo trae en sus datos
    $st = $pdo->query("SELECT id, tipo, clave, datos, estado FROM proc_aprobacion WHERE tipo IN ('MOLECULA', 'ASIGNAR_POS') OR estado = 'PENDIENTE'");
    $upd = $pdo->prepare('UPDATE proc_aprobacion SET clave = ?, datos = ? WHERE id = ?');
    foreach ($st->fetchAll() as $a) {
        $d = json_decode((string) $a['datos'], true) ?: []; $cambio = false;
        foreach (['cod_gen_audifarma', 'cod_auf'] as $k) if (isset($d[$k]) && mb_strtoupper(trim((string) $d[$k])) === $viejo) { $d[$k] = $nuevo; $cambio = true; }
        $clave = $a['clave'];
        if (in_array($a['tipo'], ['MOLECULA', 'ASIGNAR_POS'], true) && mb_strtoupper(trim((string) $clave)) === $viejo) { $clave = $nuevo; $cambio = true; }
        if ($cambio) $upd->execute([$clave, json_encode($d, JSON_UNESCAPED_UNICODE), $a['id']]);
    }
}

function molecula_guardar(PDO $pdo, array $in, int $usuarioId): array {
    $id = (int) ($in['id'] ?? 0);
    $datos = [
        'descripcion_general'    => _texto_obligatorio($in, 'descripcion_general', 'La descripción genérica', 400),
        'codigo_medicar'         => trim((string) ($in['codigo_medicar'] ?? '')),
        'concentracion_agrupada' => _texto_obligatorio($in, 'concentracion_agrupada', 'La concentración agrupada', 150),
        'principio_activo'       => _texto_obligatorio($in, 'principio_activo', 'El principio activo', 300),
        'forma_farmaceutica'     => _texto_obligatorio($in, 'forma_farmaceutica', 'La forma farmacéutica', 150),
        'grupo_farmacologico'    => _texto_obligatorio($in, 'grupo_farmacologico', 'El grupo farmacológico', 150),
        'via_administracion'     => _texto_obligatorio($in, 'via_administracion', 'La vía de administración', 100),
        'pos_no_pos'             => normalizar_texto($in['pos_no_pos'] ?? ''),
        'cadena_frio'            => normalizar_texto($in['cadena_frio'] ?? ''),
        'clasificacion_entrega'  => normalizar_lista($in['clasificacion_entrega'] ?? ''),
        'tipo_producto'          => preg_replace('/\.0+$/', '', trim((string) ($in['tipo_producto'] ?? ''))), // 799 o 799.0 (Excel)
        'riesgo_dm'              => normalizar_lista($in['riesgo_dm'] ?? ''),
        'gestion_bodega'         => normalizar_lista($in['gestion_bodega'] ?? ''),
        'excepcion_upc'          => mb_substr(normalizar_texto($in['excepcion_upc'] ?? ''), 0, 300),
        'cantidad_tope'          => trim((string) ($in['cantidad_tope'] ?? '')),
        'activo'                 => !empty($in['activo']) ? 1 : 0,
        'actualizado_en'         => ahora(),
    ];
    // COD GEN nuevo: el código Medicar se asigna solo (siguiente consecutivo libre)
    if (!$id) $datos['codigo_medicar'] = siguiente_codigo_medicar($pdo);
    // El código Medicar no se puede repetir (decisión del usuario, 2026-10-14): si otro COD GEN ya lo tiene, error
    $st = $pdo->prepare('SELECT cod_gen_audifarma FROM cat_molecula WHERE codigo_medicar = ? AND id <> ? LIMIT 5');
    $st->execute([trim((string) $datos['codigo_medicar']), $id]);
    if ($dup = $st->fetchAll(PDO::FETCH_COLUMN)) {
        throw new ErrorApi("El código Medicar {$datos['codigo_medicar']} ya lo tiene el COD GEN " . implode(', ', $dup) . ': no se puede repetir. Use otro código Medicar o corrija el registro que lo tiene.', 409);
    }
    // El código Medicar es el COD_MOLECULA del código de producto: debe ser numérico.
    if (!preg_match('/^\d{1,10}$/', $datos['codigo_medicar'])) throw new ErrorApi('El código Medicar (COD_GEN_SIESA) es obligatorio y numérico.', 422);
    // quien no envía los campos nuevos (p.ej. datos guardados antes del cambio) conserva los actuales
    $prev = $id ? _fila($pdo, 'cat_molecula', $id) : null;
    if ($prev) foreach (['tipo_producto', 'riesgo_dm', 'gestion_bodega', 'excepcion_upc'] as $k) if (!array_key_exists($k, $in)) $datos[$k] = (string) ($prev[$k] ?? '');
    // reglas de tipo / riesgo DM / gestión: al crear, o si cambia alguno de los tres. Un COD GEN que ya existía (p.ej. un 799 de la migración M044
    // sin riesgo ni gestión) se puede seguir editando en lo demás sin que se le exijan (revisión antes de producción, 2026-12-14)
    $cambiaDm = !$prev || array_filter(['tipo_producto', 'riesgo_dm', 'gestion_bodega'], fn($k) => mb_strtoupper(trim((string) $datos[$k])) !== mb_strtoupper(trim((string) ($prev[$k] ?? ''))));
    if ($cambiaDm) [$datos['tipo_producto'], $datos['riesgo_dm'], $datos['gestion_bodega']] = molecula_reglas_dm($datos['tipo_producto'], $datos['riesgo_dm'], $datos['gestion_bodega'], !$id);
    foreach (MOLECULA_LISTAS as $campo => $validos) {
        if (in_array($campo, MOLECULA_LISTAS_OPCIONALES, true) && $datos[$campo] === '') {
            if (!$id && $campo === 'clasificacion_entrega') throw new ErrorApi('Asigne la clasificación de entrega: ' . implode(', ', $validos) . '.', 422);
            $datos[$campo] = null; // COD GEN que ya existía sin el dato (o 714 sin gestión): puede seguir vacío
            continue;
        }
        if (!in_array($datos[$campo], $validos, true)) throw new ErrorApi("Valor no permitido en $campo. Use: " . implode(', ', $validos), 422);
    }
    // la nota de la excepción UPC solo aplica a «POS Y NO POS»
    $datos['excepcion_upc'] = $datos['pos_no_pos'] === 'POS Y NO POS' && $datos['excepcion_upc'] !== '' ? $datos['excepcion_upc'] : null;
    if ($datos['cantidad_tope'] !== '' && !preg_match('/^\d{1,6}$/', $datos['cantidad_tope'])) throw new ErrorApi('La cantidad tope debe ser un número entero.', 422);

    if ($id) {
        $antes = _fila($pdo, 'cat_molecula', $id);
        // corrección del COD AUF: solo mientras no esté en uso (2026-11-17)
        $codNuevo = mb_strtoupper(trim((string) ($in['cod_gen_audifarma'] ?? '')));
        if ($antes && $codNuevo !== '' && $codNuevo !== mb_strtoupper(trim((string) $antes['cod_gen_audifarma']))) {
            molecula_corregir_codigo($pdo, $antes, $codNuevo);
            $datos['cod_gen_audifarma'] = $codNuevo;
        }
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($datos)));
        $pdo->prepare("UPDATE cat_molecula SET $set WHERE id = ?")->execute([...array_values($datos), $id]);
    } else {
        $antes = null;
        $cod = strtoupper(trim((string) ($in['cod_gen_audifarma'] ?? '')));
        if (!preg_match('/^[0-9A-Z]{1,20}$/', $cod)) throw new ErrorApi('El código genérico Audifarma es obligatorio (letras y números, ej. 4039M).', 422);
        if ($o = _existe_otro($pdo, 'cat_molecula', 'UPPER(cod_gen_audifarma)', $cod, 0)) {
            throw new ErrorApi("El código $cod ya existe: {$o['descripcion_general']}.", 409);
        }
        $id = insertar($pdo, 'cat_molecula', ['cod_gen_audifarma' => $cod] + $datos);
    }
    // si dos COD GEN nuevos tomaron el mismo código a la vez, el segundo se rechaza
    $st = $pdo->prepare('SELECT COUNT(*) FROM cat_molecula WHERE codigo_medicar = ?');
    $st->execute([$datos['codigo_medicar']]);
    if ((int) $st->fetchColumn() > 1) {
        if (!$antes) $pdo->prepare('DELETE FROM cat_molecula WHERE id = ?')->execute([$id]);
        throw new ErrorApi("El código Medicar {$datos['codigo_medicar']} quedó repetido: vuelva a intentarlo.", 409);
    }
    $aviso = null;

    $despues = _fila($pdo, 'cat_molecula', $id);
    // clasificación técnica cambiada: pendiente del químico farmacéutico (2026-12-11)
    if (molecula_clasif_pedir($pdo, $antes, $despues, $usuarioId)) {
        $despues = _fila($pdo, 'cat_molecula', $id);
        $aviso = 'La clasificación técnica (tipo de riesgo DM / gestión Bodega o SAF) quedó pendiente de aprobación del químico farmacéutico.';
    }
    auditar($usuarioId, $antes ? 'MOLECULA_EDITAR' : 'MOLECULA_CREAR', 'cat_molecula', $id, $antes, $despues);
    return ['registro' => $despues, 'aviso' => $aviso];
}

// ------------------------------------------------------------------ demás catálogos (+ Nuevo / Editar)
/**
 * Guarda un registro de: grupo_imp, tipo_inv, rips, ium, campo_tec.
 * Con $in['editar'] = true se modifica el existente (la llave no cambia); si no, se crea.
 */
function catalogo_guardar(PDO $pdo, string $tipo, array $in, int $usuarioId): array {
    $editar = !empty($in['editar']);
    $activo = !empty($in['activo']) ? 1 : 0;
    $buscar = function (string $sql, array $p) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetch() ?: null; };

    switch ($tipo) {
        case 'grupo_imp': // grupo impositivo SIESA (0016 / 0027)
            $tabla = 'cat_grupo_impositivo'; $llave = ['codigo' => trim((string) ($in['codigo'] ?? ''))];
            if (!preg_match('/^\d{4}$/', $llave['codigo'])) throw new ErrorApi('El código del grupo impositivo son 4 dígitos (ej. 0016).', 422);
            $iva = trim((string) ($in['iva_medicar'] ?? ''));
            if (!preg_match('/^\d{1,3}$/', $iva) || (int) $iva > 100) throw new ErrorApi('El IVA Medicar debe ser un porcentaje entre 0 y 100.', 422);
            $datos = ['descripcion' => _texto_obligatorio($in, 'descripcion', 'La descripción', 150), 'iva_medicar' => (int) $iva, 'activo' => $editar ? $activo : 1];
            if (!$editar) {
                $datos['etiqueta_iva'] = _texto_obligatorio($in, 'etiqueta_iva', 'La etiqueta de IVA', 20);
                if ($o = $buscar('SELECT codigo FROM cat_grupo_impositivo WHERE UPPER(etiqueta_iva) = ?', [$datos['etiqueta_iva']])) throw new ErrorApi("La etiqueta '{$datos['etiqueta_iva']}' ya la usa el grupo {$o['codigo']}.", 409);
            }
            break;

        case 'tipo_inv': // tipo de inventario SIESA según el tipo de medicamento
            $tabla = 'cat_tipo_inventario'; $llave = ['codigo' => normalizar_texto($in['codigo'] ?? '')];
            if (!preg_match('/^[A-Z0-9]{3,20}$/', $llave['codigo'])) throw new ErrorApi('Código de tipo de inventario no válido (ej. IN350501).', 422);
            $datos = ['descripcion' => _texto_obligatorio($in, 'descripcion', 'La descripción', 150), 'activo' => $editar ? $activo : 1];
            if (!$editar) {
                $tm = normalizar_texto($in['tipo_medicamento'] ?? '');
                if (!$buscar("SELECT 1 FROM cat_lista_valor WHERE lista = 'TIPO_MEDICAMENTO' AND UPPER(valor) = ? AND activo = 1", [$tm])) throw new ErrorApi('Seleccione un tipo de medicamento del catálogo "Tipo de medicamento".', 422);
                if ($o = $buscar('SELECT codigo FROM cat_tipo_inventario WHERE UPPER(tipo_medicamento) = ?', [$tm])) throw new ErrorApi("El tipo de medicamento $tm ya tiene el tipo de inventario {$o['codigo']}.", 409);
                $datos['tipo_medicamento'] = $tm;
            }
            break;

        case 'rips': // tablas RIPS: FFM (forma farmacéutica), UMM (unidad de medida), UPR (unidad de presentación)
            $tabla = 'cat_rips';
            $t = normalizar_texto($in['tabla'] ?? ''); $cod = normalizar_texto($in['codigo'] ?? '');
            if (!in_array($t, ['FFM', 'UMM', 'UPR'], true)) throw new ErrorApi('Tabla RIPS no válida (FFM, UMM o UPR).', 422);
            if (!preg_match('/^[A-Z0-9]{1,30}$/', $cod)) throw new ErrorApi('Código RIPS no válido.', 422);
            $llave = ['tabla' => $t, 'codigo' => $cod];
            $datos = ['nombre' => _texto_obligatorio($in, 'nombre', 'El nombre', 300), 'habilitado' => $editar ? $activo : 1];
            break;

        case 'ium':
            $tabla = 'cat_ium'; $llave = ['codigo' => normalizar_texto($in['codigo'] ?? '')];
            if (!preg_match('/^[A-Z0-9]{5,20}$/', $llave['codigo'])) throw new ErrorApi('Código IUM no válido (letras y números, ej. 1A1000101000100).', 422);
            $datos = ['nombre' => _texto_obligatorio($in, 'nombre', 'El nombre', 500), 'activo' => $editar ? $activo : 1];
            break;

        case 'campo_tec': // campos que se envían a SIESA como descripciones técnicas (f104_id)
            $tabla = 'cat_campo_tecnico'; $llave = ['f104_id' => normalizar_texto($in['f104_id'] ?? '')];
            if ($llave['f104_id'] === '' || mb_strlen($llave['f104_id']) > 80) throw new ErrorApi('El nombre del campo (f104_id) es obligatorio (máx. 80).', 422);
            $orden = trim((string) ($in['orden'] ?? ''));
            if ($orden !== '' && !preg_match('/^\d{1,4}$/', $orden)) throw new ErrorApi('El orden debe ser un número entero.', 422);
            if ($orden === '') $orden = (string) $pdo->query('SELECT COALESCE(MAX(orden), 0) + 1 FROM cat_campo_tecnico')->fetchColumn();
            $datos = ['orden' => (int) $orden, 'activo' => $editar ? $activo : 1];
            break;

        default:
            throw new ErrorApi('Catálogo no válido.', 422);
    }

    $where = implode(' AND ', array_map(fn($k) => "$k = ?", array_keys($llave)));
    $antes = $buscar("SELECT * FROM $tabla WHERE $where", array_values($llave));
    if ($editar && !$antes) throw new ErrorApi('Registro no encontrado.', 404);
    if (!$editar && $antes) throw new ErrorApi('Ya existe un registro con ese código.', 409);

    if ($editar) {
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($datos)));
        $pdo->prepare("UPDATE $tabla SET $set WHERE $where")->execute([...array_values($datos), ...array_values($llave)]);
    } else {
        insertar($pdo, $tabla, $llave + $datos);
    }
    $despues = $buscar("SELECT * FROM $tabla WHERE $where", array_values($llave));
    auditar($usuarioId, $editar ? 'CATALOGO_EDITAR' : 'CATALOGO_CREAR', $tabla, implode('|', $llave), $antes, $despues);
    return $despues;
}

// ------------------------------------------------------------------ listas desplegables (catálogos de lista)
/** Listas con su número de valores activos / totales (una consulta). */
function listas_estado(PDO $pdo): array {
    return $pdo->query(
        "SELECT l.codigo, l.nombre, l.descripcion, l.es_sistema, l.activo, l.orden,
                SUM(CASE WHEN v.activo = 1 THEN 1 ELSE 0 END) AS activos, COUNT(v.id) AS total
           FROM cat_lista l LEFT JOIN cat_lista_valor v ON v.lista = l.codigo
          GROUP BY l.codigo, l.nombre, l.descripcion, l.es_sistema, l.activo, l.orden
          ORDER BY l.orden, l.nombre")->fetchAll();
}

/** Crea un catálogo de lista nuevo. El código se deriva del nombre (TIPO DE X -> TIPO_DE_X). */
function lista_crear(PDO $pdo, array $in, int $usuarioId): array {
    // El nombre se muestra tal como se escribe (solo se quitan espacios sobrantes); el código y la
    // comparación de duplicados usan la versión en mayúsculas.
    $nombre = trim(preg_replace('/\s+/u', ' ', (string) ($in['nombre'] ?? '')));
    if ($nombre === '') throw new ErrorApi('El nombre del catálogo es obligatorio.', 422);
    if (mb_strlen($nombre) > 100) throw new ErrorApi('El nombre del catálogo supera 100 caracteres.', 422);
    if (mb_strlen((string) ($in['descripcion'] ?? '')) > 300) throw new ErrorApi('La descripción supera 300 caracteres.', 422);
    $mayus = normalizar_texto($nombre);
    $codigo = trim(preg_replace('/[^A-Z0-9]+/', '_', strtr($mayus, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N'])), '_');
    if ($codigo === '' || mb_strlen($codigo) > 40) throw new ErrorApi('Nombre no válido para generar el código del catálogo (máx. 40 caracteres).', 422);
    $st = $pdo->prepare('SELECT codigo, nombre FROM cat_lista WHERE codigo = ? OR UPPER(nombre) = ?');
    $st->execute([$codigo, $mayus]);
    if ($o = $st->fetch()) throw new ErrorApi("Ya existe el catálogo '{$o['nombre']}'.", 409);
    $orden = (int) $pdo->query('SELECT COALESCE(MAX(orden), 0) + 1 FROM cat_lista')->fetchColumn();
    $fila = ['codigo' => $codigo, 'nombre' => $nombre, 'descripcion' => trim(preg_replace('/\s+/u', ' ', (string) ($in['descripcion'] ?? ''))) ?: null,
             'es_sistema' => 0, 'activo' => 1, 'orden' => $orden, 'creado_en' => ahora(), 'creado_por' => $usuarioId];
    insertar($pdo, 'cat_lista', $fila);
    auditar($usuarioId, 'LISTA_CREAR', 'cat_lista', $codigo, null, $fila);
    return $fila;
}

/**
 * Crea un valor en una lista, o cambia orden/estado de uno existente.
 * El texto del valor NO se renombra: los medicamentos creados guardan ese texto (p.ej. el envase
 * forma la presentación agrupada). Para corregirlo: desactivar y crear el correcto.
 */
function lista_valor_guardar(PDO $pdo, array $in, int $usuarioId): array {
    $id = (int) ($in['id'] ?? 0);
    $orden = trim((string) ($in['orden'] ?? ''));
    if ($orden !== '' && !preg_match('/^\d{1,4}$/', $orden)) throw new ErrorApi('El orden debe ser un número entero.', 422);
    if ($id) {
        $antes = _fila($pdo, 'cat_lista_valor', $id);
        $activo = !empty($in['activo']) ? 1 : 0;
        $pdo->prepare('UPDATE cat_lista_valor SET orden = ?, activo = ? WHERE id = ?')->execute([$orden === '' ? $antes['orden'] : (int) $orden, $activo, $id]);
    } else {
        $antes = null;
        $lista = (string) ($in['lista'] ?? '');
        $st = $pdo->prepare('SELECT COUNT(*) FROM cat_lista WHERE codigo = ?');
        $st->execute([$lista]);
        if (!(int) $st->fetchColumn()) throw new ErrorApi('Catálogo de lista no encontrado.', 404);
        $valor = _texto_obligatorio($in, 'valor', 'El valor', 150);
        $st = $pdo->prepare('SELECT valor FROM cat_lista_valor WHERE lista = ? AND UPPER(valor) = ?');
        $st->execute([$lista, $valor]);
        if ($st->fetchColumn() !== false) throw new ErrorApi("El valor '$valor' ya existe en este catálogo.", 409);
        if ($orden === '') {
            $st = $pdo->prepare('SELECT COALESCE(MAX(orden), 0) + 1 FROM cat_lista_valor WHERE lista = ?');
            $st->execute([$lista]);
            $orden = (string) $st->fetchColumn();
        }
        $id = insertar($pdo, 'cat_lista_valor', ['lista' => $lista, 'valor' => $valor, 'orden' => (int) $orden, 'activo' => 1]);
    }
    $despues = _fila($pdo, 'cat_lista_valor', $id);
    auditar($usuarioId, $antes ? 'LISTA_VALOR_EDITAR' : 'LISTA_VALOR_CREAR', 'cat_lista_valor', $id, $antes, $despues);
    return $despues;
}

/** Valores existentes para sugerir al digitar (evita variantes como 'INYACTABLE'). */
function molecula_sugerencias(PDO $pdo): array {
    $r = [];
    foreach (['forma_farmaceutica', 'grupo_farmacologico', 'via_administracion'] as $c) {
        $r[$c] = $pdo->query("SELECT $c FROM cat_molecula WHERE $c <> '' GROUP BY $c ORDER BY COUNT(*) DESC LIMIT 300")->fetchAll(PDO::FETCH_COLUMN);
    }
    $r['envases'] = $pdo->query("SELECT valor FROM cat_lista_valor WHERE lista = 'ENVASE' AND activo = 1 ORDER BY orden")->fetchAll(PDO::FETCH_COLUMN);
    // Tipos de medicamento que aún no tienen tipo de inventario asignado
    $r['tipos_sin_inventario'] = $pdo->query("SELECT v.valor FROM cat_lista_valor v WHERE v.lista = 'TIPO_MEDICAMENTO' AND v.activo = 1
        AND NOT EXISTS (SELECT 1 FROM cat_tipo_inventario t WHERE UPPER(t.tipo_medicamento) = UPPER(v.valor)) ORDER BY v.orden")->fetchAll(PDO::FETCH_COLUMN);
    $r['listas'] = MOLECULA_LISTAS;
    return $r;
}
