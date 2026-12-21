<?php
/**
 * Fase 5 — Solicitudes de creación y motor de validación.
 *
 * Una SOLICITUD (tabla proc_lote) agrupa los productos que se capturan y validan juntos; no es el lote de SIESA
 * (ese es PH001 para todos y no se valida). Cada producto (proc_lote_item) lleva las columnas que se digitan en la
 * hoja FORMATO del Excel «CREAR ITEMS»; lo demás se calcula desde los catálogos y las bases vigentes.
 *
 * Reglas aprobadas por el usuario (2026-10-03), ver PLAN_DE_TRABAJO.md (fase 5):
 *   ERROR: E01 obligatorios · E03 COD AUF no está en COD GEN · E04 laboratorio · E05 presentación · E06 código ya existe
 *          en SIESA · E07 ya creado en el aplicativo · E08 CUM activo en SIESA · E09 INVIMA (registro no vigente) ·
 *          E10 no está en la Maestra Tarifaria / no está en el contrato · E12 la línea de la Maestra Tarifaria tiene errores · E13 precio vacío o 1 ·
 *          E14 repetido en la solicitud · E15 subplán · E16 RIPS · E17 COD GEN en «ASIGNAR».
 *   (Molécula ya en Medicar: no es regla; el producto se crea y la molécula no va en el formato 1 de la fase 6.)
 *   ERROR E18: el CUM ya está creado en SIESA pero inactivo (activar el PLU) · ALERTA: A05 precio 1 aprobado · A07 base desactualizada ·
 *           A08 fecha / estado INVIMA distintos a INVIMA.
 * E03, E04, E05, E17 y E10 (no está en la Maestra Tarifaria) generan una APROBACIÓN del Administrador (proc_aprobacion).
 */
require_once __DIR__ . '/datos.php';
require_once __DIR__ . '/reglas.php';
require_once __DIR__ . '/nota_tecnica.php';
require_once __DIR__ . '/catalogos_admin.php';
require_once __DIR__ . '/xlsx_writer.php';

/** Columnas que se digitan (hoja FORMATO): campo => [encabezado del Excel, obligatorio]. */
const SOL_CAMPOS = [
    'codigo_generico_audifarma' => ['CODIGO GENERICO AUDIFARMA', true],
    'iva'                       => ['IVA', true],
    'cum'                       => ['CUM', true],
    'codigo_cum_auxiliar'       => ['CODIGO CUM AUXILIAR', true],
    'registro_sanitario'        => ['REGISTRO SANITARIO', true],
    'codigo_ium'                => ['CODIGO IUM', true],
    'nombre_comercial'          => ['NOMBRE COMERCIAL', true],
    'laboratorio'               => ['LABORATORIO', true],
    'codigo_atc'                => ['CODIGO ATC', true],
    'tipo_medicamento'          => ['TIPO DE MEDICAMENTO', true],
    'fecha_reg_invima'          => ['FECHA REG INVIMA', false], // obligatoria en insumos (como el Excel)
    'estado_invima'             => ['ESTADO INVIMA', true],
    'presentacion_1'            => ['PRESENTACION 1', true],
    'unidad_presentacion'       => ['UNIDAD DE PRESENTACION', true],
    'forma_farmaceutica_rips'   => ['FORMA FARMACEUTICA RIPS', true],
    'concentracion_rips'        => ['CONCENTRACION MEDICAMENTO RIPS', true],
    'unidad_medida_rips'        => ['UNIDAD MEDIDA RIPS', true],
];
/** Valores especiales del CUM / registro que se tratan como activos (como el Excel). */
const SOL_ESPECIALES = ['NO APLICA', 'VITAL NO DISPONIBLE', 'PREPARADO MAGISTRAL'];
/** Subplán principal -> línea de la Maestra Tarifaria (decisión P5-1). */
const SOL_CONTRATO_NT = ['CAPITA PBS' => 'CAPITA', 'EVENTO SAS SIN AUTORIZACION' => 'EVENTO SAS'];

// ------------------------------------------------------------------------------------------- solicitudes

/**
 * Productos por crear (decisión del usuario, 2026-10-03): no se arman solicitudes; todos los productos que se
 * capturan quedan en una sola lista abierta (internamente, la solicitud abierta) hasta que se crean en la fase 6.
 */
function sol_abierta(PDO $pdo, int $usuarioId): int {
    $id = $pdo->query("SELECT MIN(id) FROM proc_lote WHERE estado IN ('BORRADOR', 'VALIDADA')")->fetchColumn();
    return $id ? (int) $id : sol_crear($pdo, 'Productos por crear', $usuarioId);
}

function sol_crear(PDO $pdo, string $observacion, int $usuarioId): int {
    $id = insertar($pdo, 'proc_lote', ['estado' => 'BORRADOR', 'observacion' => mb_substr(trim($observacion), 0, 500) ?: null,
        'creado_por' => $usuarioId, 'creado_en' => ahora()]);
    auditar($usuarioId, 'SOLICITUD_CREAR', 'proc_lote', $id, null, ['observacion' => $observacion]);
    return $id;
}

function _sol_lote(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM proc_lote WHERE id = ?');
    $st->execute([$id]);
    $l = $st->fetch();
    if (!$l || $l['estado'] === 'ANULADA') throw new ErrorApi('Solicitud no encontrada.', 404);
    return $l;
}

/** Normaliza lo digitado de un producto. */
function _sol_normalizar(array $d): array {
    $out = [];
    foreach (array_keys(SOL_CAMPOS) as $k) {
        $v = trim(preg_replace('/\s+/u', ' ', (string) ($d[$k] ?? '')));
        $out[$k] = $v === '' ? null : mb_strtoupper($v);
    }
    // RIPS: «NOMBRE-CODIGO» (como el Excel) o solo el código -> se guarda el código (cambio C3)
    foreach (['forma_farmaceutica_rips', 'concentracion_rips', 'unidad_medida_rips'] as $k) {
        if ($out[$k] !== null && str_contains($out[$k], '-')) $out[$k] = trim(substr($out[$k], strrpos($out[$k], '-') + 1));
    }
    if ($out['unidad_presentacion'] !== null) {
        if (!preg_match('/^\d{1,6}$/', $out['unidad_presentacion'])) throw new ErrorApi('La unidad de presentación debe ser un número entero.', 422);
        $out['unidad_presentacion'] = (int) $out['unidad_presentacion'];
    }
    // FECHA REG INVIMA acepta NO APLICA (p.ej. preparados): la columna es fecha, así que se marca aparte
    $out['_fecha_no_aplica'] = in_array($out['fecha_reg_invima'], SOL_ESPECIALES, true);
    if ($out['_fecha_no_aplica']) $out['fecha_reg_invima'] = null;
    if ($out['fecha_reg_invima'] !== null) {
        $f = substr($out['fecha_reg_invima'], 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) throw new ErrorApi('La fecha INVIMA debe tener el formato AAAA-MM-DD.', 422);
        $out['fecha_reg_invima'] = $f;
    }
    if ($out['iva'] !== null && !in_array($out['iva'], ['SIN IVA', 'CON IVA'], true)) throw new ErrorApi('El IVA debe ser SIN IVA o CON IVA.', 422);
    return $out;
}

/**
 * Precio propuesto por el usuario de creación para las líneas nuevas de la Maestra Tarifaria (pedido del usuario, 2026-11-11): lo digita
 * quien crea (con la calculadora de precio de venta) y el Administrador solo lo aprueba o lo rechaza.
 * ['cod_mutual' => …, 'lineas' => [contrato => ['precio_venta', 'origen', 'regla', 'precio_compra', 'porcentaje']]]
 */
function _sol_nt_propuesta($d): ?array {
    if (!is_array($d) || !is_array($d['lineas'] ?? null)) return null;
    $num = fn($v) => ($v = str_replace(',', '.', trim((string) ($v ?? '')))) === '' || !is_numeric($v) || (float) $v < 0 ? null : round((float) $v, 2);
    $lineas = [];
    foreach ($d['lineas'] as $k => $l) {
        $k = nt_contrato((string) $k);
        if (!$k || !is_array($l)) continue;
        $lineas[$k] = ['precio_venta' => $num($l['precio_venta'] ?? null), 'origen' => mb_substr((string) ($l['origen'] ?? 'MANUAL'), 0, 20) ?: 'MANUAL',
            'regla' => mb_substr((string) ($l['regla'] ?? ''), 0, 200), 'precio_compra' => $num($l['precio_compra'] ?? null), 'porcentaje' => $num($l['porcentaje'] ?? null)];
    }
    if (!$lineas) return null;
    return ['cod_mutual' => mb_strtoupper(trim((string) ($d['cod_mutual'] ?? ''))) ?: null, 'lineas' => $lineas];
}

/** ¿Los datos de una aprobación son los mismos? (para no volver a enviar lo que el Administrador ya rechazó sin cambios) */
/**
 * Código del laboratorio de una inclusión en la Maestra Tarifaria (2026-12-18): el que traía la creación; si el laboratorio era nuevo
 * (se aprobó después) o la solicitud es anterior al cambio, se busca por el nombre o por el producto del lote con ese CUM.
 */
function _sol_laboratorio_codigo(PDO $pdo, array $d): ?string {
    if (preg_match('/^\d{1,6}$/', trim((string) ($d['_laboratorio_codigo'] ?? '')))) return trim((string) $d['_laboratorio_codigo']);
    $nombre = trim((string) ($d['_laboratorio'] ?? ''));
    if ($nombre === '' && ($cum = trim((string) ($d['cum_facturar'] ?? ''))) !== '') {
        $st = $pdo->prepare("SELECT laboratorio FROM proc_lote_item WHERE UPPER(cum) = ? AND laboratorio IS NOT NULL AND laboratorio <> '' ORDER BY id DESC LIMIT 1");
        $st->execute([mb_strtoupper($cum)]);
        $nombre = (string) ($st->fetchColumn() ?: '');
    }
    return $nombre !== '' && ($l = laboratorio_activo_por_nombre($pdo, $nombre)) ? (string) $l['codigo'] : null;
}

function _sol_mismos(?string $json, array $datos): bool {
    $a = json_decode((string) $json, true) ?: [];
    $n = fn($x) => is_array($x) ? json_encode($x) : mb_strtoupper(trim((string) $x));
    foreach ($datos as $k => $v) if (!str_starts_with((string) $k, '_') && $n($a[$k] ?? null) !== $n($v)) return false;
    return true;
}

/** Última aprobación de un tipo + clave (la más reciente). */
function _sol_ultima(PDO $pdo, string $tipo, string $clave): ?array {
    $st = $pdo->prepare('SELECT * FROM proc_aprobacion WHERE tipo = ? AND clave = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$tipo, $clave]);
    return $st->fetch() ?: null;
}

/** Pide (o actualiza) la aprobación pendiente de un tipo + clave. */
function _sol_pedir(PDO $pdo, ?int $itemId, string $tipo, string $clave, array $datos, int $usuarioId): void {
    // $itemId null: lo pidió el usuario de creación desde el catálogo, sin producto (2026-11-17)
    $u = _sol_ultima($pdo, $tipo, $clave);
    if ($u && $u['estado'] === 'PENDIENTE') {
        if (!_sol_mismos($u['datos'], $datos)) $pdo->prepare('UPDATE proc_aprobacion SET datos = ?, lote_item_id = COALESCE(?, lote_item_id), solicitado_por = ?, solicitado_en = ? WHERE id = ?')
            ->execute([json_encode($datos, JSON_UNESCAPED_UNICODE), $itemId, $usuarioId, ahora(), $u['id']]);
        return;
    }
    insertar($pdo, 'proc_aprobacion', ['lote_item_id' => $itemId, 'tipo' => $tipo, 'clave' => $clave, 'datos' => json_encode($datos, JSON_UNESCAPED_UNICODE),
        'estado' => 'PENDIENTE', 'solicitado_por' => $usuarioId, 'solicitado_en' => ahora()]);
}

/**
 * Lo nuevo que digitó el usuario de creación se crea de una vez en el catálogo, PENDIENTE de aprobación del Administrador (pedido del
 * usuario, 2026-11-11): COD GEN, laboratorio, presentación y POS / NO POS de un COD GEN en «ASIGNAR». El producto sigue su curso; la
 * creación (archivos de cargue) espera la aprobación (A09). Si el Administrador lo rechazó y los datos no cambiaron, no se vuelve a enviar.
 * Devuelve los errores por producto: [lote_item_id => [regla => mensaje]].
 */
function _sol_aplicar_propuestas(PDO $pdo, array $items, int $usuarioId): array {
    $err = [];
    $fila = function (string $sql, array $p) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetch() ?: null; };
    foreach ($items as $i) {
        $id = (int) $i['id'];
        $prop = json_decode((string) $i['datos_propuestos'], true) ?: [];
        $e = _u($i['codigo_generico_audifarma']);
        // COD GEN nuevo (o rechazado con datos corregidos)
        if ($e !== '' && is_array($prop['molecula'] ?? null)) {
            $m = $fila('SELECT * FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ?', [$e]);
            // tipo 714 / 799 del COD GEN nuevo: el del producto (INSUMOS Y DISPOSITIVOS MEDICOS = 799; 2026-12-11)
            $datos = $prop['molecula'] + ['cod_gen_audifarma' => $e];
            if ((string) $i['tipo_medicamento'] !== '') $datos['tipo_producto'] = _u($i['tipo_medicamento']) === 'MEDICAMENTOS' ? '714' : '799';
            $u = _sol_ultima($pdo, 'MOLECULA', $e);
            if ((!$m || $m['aprobacion'] === 'RECHAZADO') && !($m && $u && $u['estado'] === 'RECHAZADA' && _sol_mismos($u['datos'], $datos))) {
                try {
                    $r = molecula_guardar($pdo, ['activo' => 1] + $datos + ($m ? ['id' => $m['id'], 'codigo_medicar' => $m['codigo_medicar']] : []), $usuarioId);
                    $pdo->prepare("UPDATE cat_molecula SET aprobacion = 'PENDIENTE', activo = 1 WHERE id = ?")->execute([$r['registro']['id']]);
                    _sol_pedir($pdo, $id, 'MOLECULA', $e, $datos + ['codigo_medicar' => $r['registro']['codigo_medicar']], $usuarioId);
                } catch (ErrorApi $x) { $err[$id]['E03'] = $x->getMessage(); }
            }
        }
        // Clasificación técnica de un COD GEN existente con riesgo DM / gestión en blanco o rechazados (2026-12-11): quien crea la diligencia en el
        // producto, queda en el COD GEN y la aprueba el químico farmacéutico (el producto espera, A09). Una clasificación aprobada y completa no se toca.
        if ($e !== '' && is_array($prop['clasif'] ?? null)) {
            $m = $fila('SELECT * FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ?', [$e]);
            $vacia = $m && (trim((string) $m['riesgo_dm']) === '' || trim((string) $m['gestion_bodega']) === '');
            if ($m && ($vacia || in_array($m['clasif_aprobacion'], ['PENDIENTE', 'RECHAZADO'], true))) {
                $tipoP = (string) $i['tipo_medicamento'] === '' ? '' : (_u($i['tipo_medicamento']) === 'MEDICAMENTOS' ? '714' : '799');
                $nuevo = ['tipo_producto' => trim((string) $m['tipo_producto']) ?: $tipoP,
                    'riesgo_dm' => normalizar_lista($prop['clasif']['riesgo_dm'] ?? '') ?: trim((string) $m['riesgo_dm']),
                    'gestion_bodega' => normalizar_lista($prop['clasif']['gestion_bodega'] ?? '') ?: trim((string) $m['gestion_bodega'])];
                try {
                    foreach (['tipo_producto', 'riesgo_dm', 'gestion_bodega'] as $k) if ($nuevo[$k] !== '' && !in_array($nuevo[$k], MOLECULA_LISTAS[$k], true))
                        throw new ErrorApi("Valor no permitido en $k. Use: " . implode(', ', MOLECULA_LISTAS[$k]), 422);
                    [$nuevo['tipo_producto'], $nuevo['riesgo_dm'], $nuevo['gestion_bodega']] = molecula_reglas_dm($nuevo['tipo_producto'], $nuevo['riesgo_dm'], $nuevo['gestion_bodega'], false);
                    $cambia = array_filter($nuevo, fn($v, $k) => (string) $v !== trim((string) $m[$k]), ARRAY_FILTER_USE_BOTH);
                    if ($cambia) {
                        $pdo->prepare('UPDATE cat_molecula SET tipo_producto = ?, riesgo_dm = ?, gestion_bodega = ?, actualizado_en = ? WHERE id = ?')
                            ->execute([$nuevo['tipo_producto'] ?: null, $nuevo['riesgo_dm'] ?: null, $nuevo['gestion_bodega'] ?: null, ahora(), $m['id']]);
                        $despues = $fila('SELECT * FROM cat_molecula WHERE id = ?', [$m['id']]);
                        auditar($usuarioId, 'MOLECULA_EDITAR', 'cat_molecula', (int) $m['id'], array_intersect_key($m, $nuevo), $cambia + ['origen' => 'Crear productos']);
                        molecula_clasif_pedir($pdo, $m, $despues, $usuarioId, $id);
                    }
                } catch (ErrorApi $x) { $err[$id]['E03C'] = $x->getMessage(); }
            }
        }
        // POS / NO POS de un COD GEN en «ASIGNAR»: se asigna de una vez; si el Administrador lo rechaza, vuelve a ASIGNAR
        if ($e !== '' && in_array($prop['asignar_pos'] ?? '', ['POS', 'NO POS', NT_POS_EXCEPCION], true)) {
            $m = $fila('SELECT * FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ?', [$e]);
            $datos = ['cod_gen_audifarma' => $e, 'pos_no_pos' => $prop['asignar_pos']];
            $u = _sol_ultima($pdo, 'ASIGNAR_POS', $e);
            if ($m && _u($m['pos_no_pos']) === 'ASIGNAR' && !($u && $u['estado'] === 'RECHAZADA' && _sol_mismos($u['datos'], $datos))) {
                $pdo->prepare('UPDATE cat_molecula SET pos_no_pos = ?, actualizado_en = ? WHERE id = ?')->execute([$prop['asignar_pos'], ahora(), $m['id']]);
                auditar($usuarioId, 'MOLECULA_EDITAR', 'cat_molecula', (int) $m['id'], ['pos_no_pos' => $m['pos_no_pos']], ['pos_no_pos' => $prop['asignar_pos'], 'pendiente_aprobacion' => true]);
                _sol_pedir($pdo, $id, 'ASIGNAR_POS', $e, $datos, $usuarioId);
            }
        }
        // laboratorio nuevo
        $lab = _u((string) $i['laboratorio']);
        if ($lab !== '' && !laboratorio_activo_por_nombre($pdo, $lab) && !$fila('SELECT id FROM cat_laboratorio WHERE UPPER(TRIM(nombre)) = ?', [$lab])) {
            try {
                $r = laboratorio_guardar($pdo, ['nombre' => $lab, 'activo' => 1], $usuarioId);
                $pdo->prepare("UPDATE cat_laboratorio SET aprobacion = 'PENDIENTE' WHERE id = ?")->execute([$r['id']]);
                _sol_pedir($pdo, $id, 'LABORATORIO', $lab, ['nombre' => $lab, 'codigo' => $r['codigo']], $usuarioId);
            } catch (ErrorApi $x) { $err[$id]['E04'] = $x->getMessage(); }
        }
        // presentación nueva (o rechazada con otra unidad de orden)
        $presTxt = $i['presentacion_1'] !== null && $i['unidad_presentacion'] !== null ? _u($i['presentacion_1']) . ' X ' . (int) $i['unidad_presentacion'] : null;
        if ($presTxt !== null && is_array($prop['presentacion'] ?? null)) {
            $p = $fila('SELECT * FROM cat_presentacion WHERE UPPER(presentacion_agrupada) = ?', [$presTxt]);
            $datos = ['presentacion_agrupada' => $presTxt, 'envase' => _u($i['presentacion_1']), 'cantidad' => (int) $i['unidad_presentacion'], 'unidad_orden' => _u($prop['presentacion']['unidad_orden'] ?? '')];
            $u = _sol_ultima($pdo, 'PRESENTACION', $presTxt);
            if ((!$p || $p['aprobacion'] === 'RECHAZADO') && !($p && $u && $u['estado'] === 'RECHAZADA' && _sol_mismos($u['datos'], $datos))) {
                try {
                    $r = presentacion_guardar($pdo, $datos + ['activo' => 1] + ($p ? ['id' => $p['id']] : []), $usuarioId);
                    $pdo->prepare("UPDATE cat_presentacion SET aprobacion = 'PENDIENTE', activo = 1 WHERE id = ?")->execute([$r['registro']['id']]);
                    _sol_pedir($pdo, $id, 'PRESENTACION', $presTxt, $datos + ['codigo' => $r['registro']['codigo']], $usuarioId);
                } catch (ErrorApi $x) { $err[$id]['E05'] = $x->getMessage(); }
            }
        }
    }
    return $err;
}

/** Crea o edita un producto de la solicitud (solo en BORRADOR o VALIDADA). Queda sin validar hasta «Validar». */
function sol_item_guardar(PDO $pdo, int $loteId, array $d, int $usuarioId): int {
    $lote = _sol_lote($pdo, $loteId);
    if (!in_array($lote['estado'], ['BORRADOR', 'VALIDADA'], true)) throw new ErrorApi('La solicitud ya no se puede modificar.', 409);
    $datos = _sol_normalizar($d);
    // laboratorio digitado con otros puntos o espacios (o uno repetido inactivado): se guarda con el nombre del catálogo
    if ($datos['laboratorio'] !== null && ($lab = laboratorio_activo_por_nombre($pdo, $datos['laboratorio']))) $datos['laboratorio'] = mb_strtoupper($lab['nombre']);
    $fechaNoAplica = $datos['_fecha_no_aplica']; unset($datos['_fecha_no_aplica']);
    // datos para las aprobaciones (molécula, laboratorio o presentación nuevos; POS / NO POS en ASIGNAR)
    $propuesta = array_filter([
        'molecula'     => is_array($d['molecula_nueva'] ?? null) ? $d['molecula_nueva'] : null,
        'asignar_pos'  => in_array($d['asignar_pos'] ?? '', ['POS', 'NO POS', NT_POS_EXCEPCION], true) ? $d['asignar_pos'] : null,
        'presentacion' => is_array($d['presentacion_nueva'] ?? null) ? $d['presentacion_nueva'] : null,
        // riesgo DM / gestión de un COD GEN que ya existe y los tiene en blanco (2026-12-11): quedan en el COD GEN y los aprueba el químico
        'clasif'       => is_array($d['clasif_cod_gen'] ?? null) ? (array_filter(array_map(fn($v) => trim((string) $v), array_intersect_key($d['clasif_cod_gen'], array_flip(['riesgo_dm', 'gestion_bodega'])))) ?: null) : null,
        'fecha_no_aplica' => $fechaNoAplica ?: null,
        'nt'           => _sol_nt_propuesta($d['nt_propuesta'] ?? null), // precio de las líneas nuevas de la MT (2026-11-11)
    ]);
    $datos += ['datos_propuestos' => $propuesta ? json_encode($propuesta, JSON_UNESCAPED_UNICODE) : null,
               'resultado' => 'SIN VALIDAR', 'actualizado_en' => ahora()];
    $id = (int) ($d['id'] ?? 0);
    if ($id) {
        $st = $pdo->prepare('SELECT * FROM proc_lote_item WHERE id = ? AND lote_id = ?');
        $st->execute([$id, $loteId]);
        $antes = $st->fetch();
        if (!$antes) throw new ErrorApi('Producto no encontrado en la solicitud.', 404);
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($datos)));
        $pdo->prepare("UPDATE proc_lote_item SET $sets WHERE id = ?")->execute([...array_values($datos), $id]);
        auditar($usuarioId, 'SOLICITUD_ITEM_EDITAR', 'proc_lote_item', $id, array_intersect_key($antes, $datos), $datos);
    } else {
        $fila = (int) $pdo->query('SELECT COALESCE(MAX(fila), 0) + 1 FROM proc_lote_item WHERE lote_id = ' . $loteId)->fetchColumn();
        $id = insertar($pdo, 'proc_lote_item', $datos + ['lote_id' => $loteId, 'fila' => $fila]);
        auditar($usuarioId, 'SOLICITUD_ITEM_CREAR', 'proc_lote_item', $id, null, $datos);
    }
    $pdo->prepare("UPDATE proc_lote SET estado = 'BORRADOR' WHERE id = ?")->execute([$loteId]);
    return $id;
}

function sol_item_eliminar(PDO $pdo, int $loteId, int $itemId, int $usuarioId): void {
    $lote = _sol_lote($pdo, $loteId);
    if (!in_array($lote['estado'], ['BORRADOR', 'VALIDADA'], true)) throw new ErrorApi('La solicitud ya no se puede modificar.', 409);
    $st = $pdo->prepare('SELECT * FROM proc_lote_item WHERE id = ? AND lote_id = ?');
    $st->execute([$itemId, $loteId]);
    $item = $st->fetch();
    if (!$item) throw new ErrorApi('Producto no encontrado en la solicitud.', 404);
    // (2026-11-11) antes fallaba: las aprobaciones del producto lo referencian (llave foránea) y no dejaban borrarlo.
    // Lo pendiente que creó este producto en el catálogo (COD GEN, laboratorio, presentación, POS) se deshace, salvo que otro
    // producto por crear lo siga usando: en ese caso la aprobación pasa a ese producto.
    $otro = function (string $tipo, string $clave) use ($pdo, $itemId): ?int {
        $col = ['MOLECULA' => 'UPPER(i.codigo_generico_audifarma)', 'ASIGNAR_POS' => 'UPPER(i.codigo_generico_audifarma)', 'LABORATORIO' => 'UPPER(TRIM(i.laboratorio))',
                'PRESENTACION' => "UPPER(i.presentacion_1) || ' X ' || i.unidad_presentacion"][$tipo] ?? null;
        if ($col === null) return null;
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $col = str_replace("UPPER(i.presentacion_1) || ' X ' || i.unidad_presentacion", "CONCAT(UPPER(i.presentacion_1), ' X ', i.unidad_presentacion)", $col);
        $st = $pdo->prepare("SELECT i.id FROM proc_lote_item i JOIN proc_lote l ON l.id = i.lote_id WHERE l.estado IN ('BORRADOR', 'VALIDADA') AND i.id <> ? AND $col = ? ORDER BY i.id LIMIT 1");
        $st->execute([$itemId, $clave]);
        return ($v = $st->fetchColumn()) ? (int) $v : null;
    };
    $deshechos = [];
    $st = $pdo->prepare("SELECT * FROM proc_aprobacion WHERE lote_item_id = ? AND estado = 'PENDIENTE'");
    $st->execute([$itemId]);
    foreach ($st->fetchAll() as $a) {
        if ($a['tipo'] !== 'INCLUIR_NT' && ($o = $otro($a['tipo'], _u($a['clave'])))) {
            $pdo->prepare('UPDATE proc_aprobacion SET lote_item_id = ? WHERE id = ?')->execute([$o, $a['id']]);
            continue;
        }
        // la clasificación técnica ya quedó en el COD GEN (que sigue existiendo): sigue pendiente del químico, sin producto (2026-12-11)
        if ($a['tipo'] === 'CLASIF_TECNICA') { $pdo->prepare('UPDATE proc_aprobacion SET lote_item_id = NULL WHERE id = ?')->execute([$a['id']]); continue; }
        $clave = _u($a['clave']);
        if ($a['tipo'] === 'MOLECULA') {
            $del = $pdo->prepare("DELETE FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ? AND aprobacion = 'PENDIENTE'"); $del->execute([$clave]);
            // el COD GEN se borró: su clasificación técnica pendiente ya no aplica (2026-12-11)
            if ($del->rowCount()) $pdo->prepare("DELETE FROM proc_aprobacion WHERE tipo = 'CLASIF_TECNICA' AND clave = ? AND estado = 'PENDIENTE'")->execute([$clave]);
        }
        if ($a['tipo'] === 'LABORATORIO') $pdo->prepare("DELETE FROM cat_laboratorio WHERE UPPER(TRIM(nombre)) = ? AND aprobacion = 'PENDIENTE'")->execute([$clave]);
        if ($a['tipo'] === 'PRESENTACION') $pdo->prepare("DELETE FROM cat_presentacion WHERE UPPER(presentacion_agrupada) = ? AND aprobacion = 'PENDIENTE'")->execute([$clave]);
        if ($a['tipo'] === 'ASIGNAR_POS') $pdo->prepare("UPDATE cat_molecula SET pos_no_pos = 'ASIGNAR', actualizado_en = ? WHERE UPPER(cod_gen_audifarma) = ?")->execute([ahora(), $clave]);
        $deshechos[] = "{$a['tipo']} {$a['clave']}";
        $pdo->prepare('DELETE FROM proc_aprobacion WHERE id = ?')->execute([$a['id']]);
    }
    // las ya resueltas (aprobadas o rechazadas) quedan en la auditoría; se borran para poder quitar el producto
    $pdo->prepare('DELETE FROM proc_aprobacion WHERE lote_item_id = ?')->execute([$itemId]);
    $pdo->prepare('DELETE FROM proc_resultado WHERE lote_item_id = ?')->execute([$itemId]);
    $pdo->prepare('DELETE FROM proc_lote_item WHERE id = ?')->execute([$itemId]);
    auditar($usuarioId, 'SOLICITUD_ITEM_ELIMINAR', 'proc_lote_item', $itemId,
        ['cod_auf' => $item['codigo_generico_audifarma'], 'cum' => $item['cum'], 'laboratorio' => $item['laboratorio']], ['deshecho_en_catalogo' => $deshechos]);
}

/** La solicitud con sus productos, resultados y aprobaciones. */
function sol_detalle(PDO $pdo, int $loteId): array {
    $lote = _sol_lote($pdo, $loteId);
    $st = $pdo->prepare('SELECT * FROM proc_lote_item WHERE lote_id = ? ORDER BY fila');
    $st->execute([$loteId]);
    $items = $st->fetchAll();
    $res = [];
    $st = $pdo->prepare('SELECT r.* FROM proc_resultado r JOIN proc_lote_item i ON i.id = r.lote_item_id WHERE i.lote_id = ? ORDER BY r.severidad, r.regla_codigo');
    $st->execute([$loteId]);
    foreach ($st as $r) $res[$r['lote_item_id']][] = $r;
    $apr = [];
    $st = $pdo->prepare("SELECT a.* FROM proc_aprobacion a JOIN proc_lote_item i ON i.id = a.lote_item_id WHERE i.lote_id = ? AND a.estado <> 'ANULADA'");
    $st->execute([$loteId]);
    foreach ($st as $a) $apr[$a['lote_item_id']][] = $a + ['datos' => json_decode((string) $a['datos'], true)];
    foreach ($items as &$i) {
        $i['calculado'] = json_decode((string) $i['datos_calculados'], true) ?: [];
        $i['propuesta'] = json_decode((string) $i['datos_propuestos'], true) ?: [];
        $i['resultados'] = $res[$i['id']] ?? [];
        $i['aprobaciones'] = $apr[$i['id']] ?? [];
        unset($i['datos_calculados'], $i['datos_propuestos']);
    }
    $conteo = array_count_values(array_column($items, 'resultado'));
    return ['solicitud' => $lote, 'productos' => $items, 'conteo' => $conteo];
}

// ------------------------------------------------------------------------------------------- autocompletar
/**
 * Lo que se llena solo en el formulario del producto: COD GEN por el Cód. Audifarma; INVIMA por el CUM (registro,
 * estado, fecha de vencimiento, nombre del producto); Maestra Mutual por el CUM (ATC, IUM, nombre comercial).
 */
function sol_autocompletar(PDO $pdo, string $codAuf, string $cum): array {
    $e = _u($codAuf); $c = _u($cum);
    $r = ['molecula' => null, 'invima' => null, 'mutual' => null];
    if ($e !== '') {
        $st = $pdo->prepare('SELECT * FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ?');
        $st->execute([$e]);
        $r['molecula'] = $st->fetch() ?: null;
    }
    if ($c !== '' && !in_array($c, SOL_ESPECIALES, true)) {
        $ci = _carga_vigente($pdo, 'INVIMA');
        $st = $pdo->prepare('SELECT c.cum, c.estado_cum, c.registro_sanitario, c.estado_registro, c.producto, c.titular, r.fecha_vencimiento
                               FROM ref_invima_cum c LEFT JOIN ref_invima_registro r ON r.carga_id = c.carga_id AND r.registro_sanitario = c.registro_sanitario
                              WHERE c.carga_id = ? AND c.cum = ? ORDER BY c.id LIMIT 1');
        $st->execute([$ci, $c]);
        $r['invima'] = $st->fetch() ?: null;
        $st = $pdo->prepare('SELECT id_mutual, codigo_atc, codigo_ium, nombre_comercial, medicamento FROM ref_medicamentos_mutual WHERE carga_id = ? AND cum = ? ORDER BY id LIMIT 1');
        $st->execute([_carga_vigente($pdo, 'MEDICAMENTOS_MUTUAL'), $c]);
        $r['mutual'] = $st->fetch() ?: null;
        // ID MUTUAL de las líneas de la Maestra Tarifaria (el que se usa al crear)
        $st = $pdo->prepare('SELECT contrato, cod_mutual FROM nt_item WHERE activo = 1 AND UPPER(cum_facturar) = ? ORDER BY contrato');
        $st->execute([$c]);
        $r['nt'] = $st->fetchAll();
    }
    // si el CUM no tiene ID MUTUAL, el de la línea de la Maestra Tarifaria con el mismo COD AUF (prefiere EVENTO)
    if ($e !== '') {
        $st = $pdo->prepare("SELECT contrato, cod_mutual, cum_facturar FROM nt_item WHERE activo = 1 AND UPPER(cod_auf) = ? AND cod_mutual IS NOT NULL AND cod_mutual <> ''
                             ORDER BY CASE contrato WHEN 'EVENTO' THEN 0 WHEN 'EVENTO SAS' THEN 1 ELSE 2 END, id LIMIT 1");
        $st->execute([$e]);
        $r['nt_cod_auf'] = $st->fetch() ?: null;
    }
    $r['subplanes'] = sol_subplanes_previstos($pdo, $e, $c, $r['molecula']['pos_no_pos'] ?? null);
    return $r;
}

/**
 * Subplanes que tendrá el producto (para mostrarlos en el formulario antes de guardar). Misma regla de la validación
 * (E15), con las combinaciones de subplanes (2026-11-20): POS → Listado Cápita → CAPITA PBS; Listado EVENTO SAS → EVENTO SAS SIN
 * AUTORIZACION; Contrato Evento → EVENTO POS solo si no va por ninguno de los dos listados. NO POS → solo EVENTO NO PBS.
 * Cada uno indica si se puede crear (EVENTO exige estar en el contrato).
 */
function sol_subplanes_previstos(PDO $pdo, string $e, string $c, ?string $posNoPos): array {
    if ($e === '' && $c === '') return [];
    $q = function (string $sql, array $p) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchColumn(); };
    $out = [];
    $noPos = _u($posNoPos) === 'NO POS';
    if (!$noPos && $e !== '' && $q('SELECT 1 FROM ref_capita WHERE carga_id = ? AND UPPER(codigo_cup) = ? ORDER BY id', [_carga_vigente($pdo, 'LISTADO_CAPITA'), $e]))
        $out[] = ['subplan' => 'CAPITA PBS', 'fuente' => 'Listado Cápita', 'ok' => true, 'nota' => null];
    if (!$noPos && $q("SELECT 1 FROM ref_evento_sas WHERE carga_id = ? AND ((cum IS NOT NULL AND cum <> '' AND UPPER(cum) = ?) OR ((cum IS NULL OR cum = '') AND UPPER(cod_audifarma) = ?))", [_carga_vigente($pdo, 'LISTADO_EVENTO_SAS'), $c, $e]))
        $out[] = ['subplan' => 'EVENTO SAS SIN AUTORIZACION', 'fuente' => 'Listado EVENTO SAS', 'ok' => true, 'nota' => null];
    $mutual = $c !== '' ? $q("SELECT cod_mutual FROM nt_item WHERE activo = 1 AND contrato = 'EVENTO' AND UPPER(cum_facturar) = ?", [$c]) : false;
    $evento = _u($posNoPos) === 'NO POS' ? 'EVENTO NO PBS' : 'EVENTO POS';
    if ($mutual !== false && $mutual !== null) {
        $enContrato = (bool) $q('SELECT 1 FROM ref_contrato_evento WHERE carga_id = ? AND UPPER(id_mutual) = ? ORDER BY id', [_carga_vigente($pdo, 'CONTRATO_EVENTO_22382'), _u($mutual)]);
        if (!$out) $out[] = ['subplan' => $evento, 'fuente' => 'Contrato Evento', 'ok' => $enContrato,
            'nota' => $enContrato ? null : "El ID MUTUAL $mutual no está en el Contrato Evento: no se crea hasta que lo incluyan"];
    } elseif (!$out && $c !== '') {
        $out[] = ['subplan' => $evento, 'fuente' => 'Contrato Evento', 'ok' => false, 'nota' => 'El CUM no está en la Maestra Tarifaria: se envía solicitud al Administrador para incluirlo'];
    }
    // excepción UPC (2026-12-11): con el COD MUTUAL en el Contrato Evento va en EVENTO POS y EVENTO NO PBS (además de CAPITA / EVENTO SAS)
    // ID MUTUAL: el de la línea EVENTO; si el CUM aún no está en la Maestra Tarifaria, el de la Maestra Mutual (si es uno solo)
    if (nt_excepcion_upc($posNoPos) && !$mutual && $c !== '') {
        $st = $pdo->prepare('SELECT DISTINCT UPPER(id_mutual) FROM ref_medicamentos_mutual WHERE carga_id = ? AND cum = ? AND id_mutual IS NOT NULL');
        $st->execute([_carga_vigente($pdo, 'MEDICAMENTOS_MUTUAL'), $c]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 1) $mutual = $ids[0];
    }
    if (nt_excepcion_upc($posNoPos) && $mutual && $q('SELECT 1 FROM ref_contrato_evento WHERE carga_id = ? AND UPPER(id_mutual) = ? ORDER BY id', [_carga_vigente($pdo, 'CONTRATO_EVENTO_22382'), _u($mutual)])) {
        $out = array_values(array_filter($out, fn($x) => $x['fuente'] !== 'Contrato Evento'));
        foreach (['EVENTO POS', 'EVENTO NO PBS'] as $s) $out[] = ['subplan' => $s, 'fuente' => 'Contrato Evento (excepción UPC)', 'ok' => true, 'nota' => null];
    }
    return $out;
}

// ------------------------------------------------------------------------------------------- motor
/**
 * Valida todos los productos de la solicitud: calcula lo derivado (código de producto, subplanes, línea de la Maestra Tarifaria,
 * precio) y aplica las reglas. Guarda los resultados (proc_resultado), el estado de cada producto y las
 * aprobaciones pendientes. Las consultas son por conjunto: los catálogos y bases se leen una vez.
 */
function sol_validar(PDO $pdo, int $loteId, int $usuarioId): array {
    $lote = _sol_lote($pdo, $loteId);
    if (!in_array($lote['estado'], ['BORRADOR', 'VALIDADA'], true)) throw new ErrorApi('La solicitud ya no se puede validar.', 409);
    $st = $pdo->prepare('SELECT * FROM proc_lote_item WHERE lote_id = ? ORDER BY fila');
    $st->execute([$loteId]);
    $items = $st->fetchAll();
    if (!$items) throw new ErrorApi('La solicitud no tiene productos.', 422);
    $errProp = _sol_aplicar_propuestas($pdo, $items, $usuarioId); // lo nuevo se crea pendiente de aprobación (2026-11-11)
    $cums = array_values(array_unique(array_filter(array_map(fn($i) => _u($i['cum']), $items))));
    $enCums = $cums ? implode(',', array_fill(0, count($cums), '?')) : "''";
    $q = function (string $sql, array $p = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st; };

    // --- catálogos
    $molecula = [];
    foreach ($pdo->query('SELECT * FROM cat_molecula') as $m) $molecula[_u($m['cod_gen_audifarma'])] = $m;
    $presentacion = [];
    // lo rechazado por el Administrador no se usa (el producto queda en error con el motivo)
    foreach ($pdo->query('SELECT presentacion_agrupada, codigo, unidad_orden, activo, aprobacion FROM cat_presentacion') as $p) if ($p['aprobacion'] !== 'RECHAZADO') $presentacion[_u($p['presentacion_agrupada'])] = $p;
    $laboratorio = [];
    $labClave = []; // laboratorios activos por clave (sin puntos ni espacios): el repetido inactivado se resuelve al que quedó
    foreach ($pdo->query('SELECT nombre, codigo, activo, aprobacion FROM cat_laboratorio') as $l) {
        if ($l['aprobacion'] === 'RECHAZADO') continue;
        // inactivado al dejar uno solo de unos repetidos (2026-12-18): con su nombre se usa el que quedó
        $nomL = $l['nombre'];
        if (!(int) $l['activo'] && ($r = laboratorio_reemplazo($pdo, $l['codigo']))) $l = ['nombre' => $r['nombre'], 'codigo' => $r['codigo'], 'activo' => 1, 'aprobacion' => null];
        $laboratorio[_u($nomL)] = $l;
        if ((int) $l['activo']) $labClave[laboratorio_clave($l['nombre'])] = $l;
    }
    $subplan = [];
    foreach ($pdo->query('SELECT id_subplan, nombre, activo FROM cat_subplan') as $s) $subplan[_u($s['nombre'])] = $s;
    $rips = [];
    foreach ($pdo->query('SELECT tabla, codigo, habilitado FROM cat_rips') as $x) $rips[$x['tabla']][_u($x['codigo'])] = (int) $x['habilitado'];
    // código ya creado (también si se inactivó: el código no se reutiliza, 2026-12-14)
    $creados = [];
    foreach ($pdo->query('SELECT codigo_producto_completo, estado, motivo_inactivo FROM prod_producto') as $r) $creados[$r['codigo_producto_completo']] = $r;

    // --- bases (solo lo que corresponde a la solicitud)
    $cs = _carga_vigente($pdo, 'MAESTRO_SIESA');
    $siesaRef = array_fill_keys($q('SELECT referencia FROM ref_siesa_item WHERE carga_id = ? ORDER BY id', [$cs])->fetchAll(PDO::FETCH_COLUMN), true);
    $siesaCum = [];
    foreach ($q("SELECT cum, referencia, estado FROM ref_siesa_item WHERE carga_id = ? AND cum IN ($enCums) ORDER BY id", [$cs, ...$cums]) as $r) $siesaCum[_u($r['cum'])][] = $r;
    $molMedicar = array_fill_keys($q('SELECT DISTINCT codigo_molecula FROM ref_medicar WHERE carga_id = ?', [_carga_vigente($pdo, 'MAESTRA_MEDICAR')])->fetchAll(PDO::FETCH_COLUMN), true);
    $invima = [];
    foreach ($q("SELECT c.cum, c.estado_cum, c.registro_sanitario, c.estado_registro, r.fecha_vencimiento FROM ref_invima_cum c
                  LEFT JOIN ref_invima_registro r ON r.carga_id = c.carga_id AND r.registro_sanitario = c.registro_sanitario
                 WHERE c.carga_id = ? AND c.cum IN ($enCums) ORDER BY c.id", [_carga_vigente($pdo, 'INVIMA'), ...$cums]) as $r) $invima[_u($r['cum'])] = $r;
    $capita = array_fill_keys(array_map('_u', $q('SELECT codigo_cup FROM ref_capita WHERE carga_id = ? ORDER BY id', [_carga_vigente($pdo, 'LISTADO_CAPITA')])->fetchAll(PDO::FETCH_COLUMN)), true);
    $sasCum = []; $sasCod = [];
    foreach ($q('SELECT cod_audifarma, cum FROM ref_evento_sas WHERE carga_id = ? ORDER BY id', [_carga_vigente($pdo, 'LISTADO_EVENTO_SAS')]) as $r) {
        if ((string) $r['cum'] !== '') $sasCum[_u($r['cum'])] = true; else $sasCod[_u($r['cod_audifarma'])] = true;
    }
    // precios aprobados cuyo producto ya entró al contrato: la línea entra a la Maestra Tarifaria (2026-11-26)
    _sol_incluir_aprobadas($pdo, $usuarioId);
    // Maestra Tarifaria calculada (estado, motivos, en contrato, precio de cada línea)
    $nt = [];
    $maxGrupoM = []; // mayor PRECIO FINAL + IVA por contrato y grupo del precio M (COD AUF en CAPITA, COD MUTUAL en EVENTO / EVENTO SAS)
    foreach (nt_calcular($pdo, true)['filas'] as $f) if ((int) $f['activo']) {
        $nt[_u($f['cum_facturar']) . '|' . $f['contrato']] = $f;
        $gk = $f['contrato'] . '|' . _u($f['contrato'] === 'CAPITA' ? $f['cod_auf'] : $f['cod_mutual']);
        // por línea (no por PLU): el precio final es el mismo en todas las filas de la línea
        if ($f['precio_final'] !== null && empty($f['plu_de_varios'])) $maxGrupoM[$gk] = max($maxGrupoM[$gk] ?? 0, (float) $f['precio_final']);
    }
    // ¿PRECIO CORRECTO - M? que tendrá una línea nueva con el precio propuesto (misma regla de nt_calcular): el mayor del grupo; si ese
    // supera el precio regulado del COD AUF, la línea conserva su propio precio (pedido del usuario, 2026-11-26: el precio de creación debe coincidir)
    $mEstimado = function (string $k, string $codAuf, ?string $codMutual, float $precioFinal, ?float $regulado) use ($maxGrupoM): float {
        $v = max($maxGrupoM[$k . '|' . _u($k === 'CAPITA' ? $codAuf : (string) $codMutual)] ?? 0, $precioFinal);
        if ($regulado !== null && $v > _nt_peso($regulado) && $precioFinal < $v) $v = $precioFinal;
        return $v;
    };
    $desactualizadas = array_values(array_map(fn($b) => $b['nombre'], array_filter(bases_estado_resumen($pdo), fn($b) => $b['desactualizada'])));
    $reglas = $pdo->query('SELECT codigo, base_comparada, accion_sugerida FROM proc_regla')->fetchAll(PDO::FETCH_UNIQUE);
    $inactivas = reglas_inactivas($pdo);                    // una regla inactiva no se aplica
    $personalizadas = reglas_personalizadas($pdo, 'PRODUCTO'); // reglas creadas por el Administrador

    // aprobaciones pendientes (A09) y motivo del último rechazo por tipo + clave
    $pendientes = [];
    foreach ($pdo->query("SELECT tipo, clave FROM proc_aprobacion WHERE estado = 'PENDIENTE'") as $r) $pendientes[$r['tipo'] . '|' . $r['clave']] = true;
    $rechazo = function (string $tipo, string $clave) use ($pdo): ?string {
        $u = _sol_ultima($pdo, $tipo, $clave);
        return $u && $u['estado'] === 'RECHAZADA' ? ($u['motivo'] ?: 'sin motivo') : null;
    };
    $porCodigo = [];
    $calc = [];
    foreach ($items as $i) {
        $e = _u($i['codigo_generico_audifarma']);
        $m = $molecula[$e] ?? null;
        if ($m && $m['aprobacion'] === 'RECHAZADO') $m = null; // rechazado por el Administrador
        $presTxt = $i['presentacion_1'] !== null && $i['unidad_presentacion'] !== null ? _u($i['presentacion_1']) . ' X ' . $i['unidad_presentacion'] : null;
        $p = $presTxt !== null ? ($presentacion[$presTxt] ?? null) : null;
        $l = $i['laboratorio'] !== null ? ($labClave[laboratorio_clave($i['laboratorio'])] ?? $laboratorio[_u($i['laboratorio'])] ?? null) : null;
        $codigo = $m && $p && $l && (string) $m['codigo_medicar'] !== '' ? "{$m['codigo_medicar']}_{$p['codigo']}_{$l['codigo']}" : null;
        if ($codigo !== null) $porCodigo[$codigo][] = (int) $i['id'];
        $calc[$i['id']] = compact('m', 'p', 'l', 'codigo', 'presTxt');
    }

    $insRes = $pdo->prepare('INSERT INTO proc_resultado (lote_item_id, regla_codigo, severidad, campo, base_comparada, valor_encontrado, valor_esperado, accion, creado_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $resumen = ['VALIDADO' => 0, 'CON ALERTA' => 0, 'ERROR' => 0];
    foreach ($items as $i) {
        $id = (int) $i['id'];
        ['m' => $m, 'p' => $p, 'l' => $l, 'codigo' => $codigo, 'presTxt' => $presTxt] = $calc[$id];
        $e = _u($i['codigo_generico_audifarma']); $c = _u($i['cum']);
        $propuesta = json_decode((string) $i['datos_propuestos'], true) ?: [];
        $out = [];
        $add = function (string $regla, string $nivel, ?string $campo, $encontrado, $esperado, ?string $accion = null) use (&$out, $reglas, $inactivas) {
            if (isset($inactivas[$regla])) return;
            $out[] = [$regla, $nivel, $campo, $reglas[$regla]['base_comparada'] ?? null, $encontrado === null ? null : mb_substr((string) $encontrado, 0, 500),
                      $esperado === null ? null : mb_substr((string) $esperado, 0, 500), $accion ?? ($reglas[$regla]['accion_sugerida'] ?? null)];
        };
        $aprobaciones = [];
        $especialCum = in_array($c, SOL_ESPECIALES, true) || in_array(_u($i['codigo_cum_auxiliar']), SOL_ESPECIALES, true);
        $especialReg = in_array(_u($i['registro_sanitario']), SOL_ESPECIALES, true);
        $insumoPropio = $c !== '' && $c === $e; // insumo: su CUM es su propio código

        // E01 obligatorios (fecha INVIMA obligatoria en insumos, como el Excel)
        $faltan = array_keys(array_filter(SOL_CAMPOS, fn($x, $k) => $x[1] && ($i[$k] === null || $i[$k] === ''), ARRAY_FILTER_USE_BOTH));
        if (_u($i['tipo_medicamento']) !== 'MEDICAMENTOS' && !$i['fecha_reg_invima'] && empty($propuesta['fecha_no_aplica'])) $faltan[] = 'fecha_reg_invima';
        foreach ($faltan as $k) $add('E01', 'ERROR', SOL_CAMPOS[$k][0], '(vacío)', 'Diligenciado');

        // E03 / E17 COD GEN
        // (2026-11-11) lo nuevo ya se creó al validar, pendiente de aprobación (A09); aquí solo queda el error si falta o si se rechazó
        if ($e !== '' && !$m) {
            $rx = $rechazo('MOLECULA', $e);
            $add('E03', 'ERROR', 'CODIGO GENERICO AUDIFARMA', $e, 'Existir en COD GEN', $rx !== null
                ? "Rechazado por el Administrador: $rx. Corrija los datos de la molécula y valide de nuevo"
                : ($errProp[(int) $i['id']]['E03'] ?? 'Diligencie los datos de la molécula: se crea al validar y la aprueba el Administrador'));
        } elseif ($m && _u($m['pos_no_pos']) === 'ASIGNAR') {
            $rx = $rechazo('ASIGNAR_POS', $e);
            $add('E17', 'ERROR', 'CATEGORIA PBS (COD GEN)', 'ASIGNAR', 'POS o NO POS', $rx !== null
                ? "Rechazado por el Administrador: $rx. Elija otra vez POS o NO POS y valide" : 'Elija POS o NO POS: se asigna al validar y lo aprueba el Administrador');
        }
        // insumo (799) con un COD GEN que tiene el riesgo DM o la gestión en blanco: se diligencian en el producto (2026-12-11)
        $insumoP = (string) $i['tipo_medicamento'] !== '' && _u($i['tipo_medicamento']) !== 'MEDICAMENTOS';
        if ($m && ($insumoP || ($m['tipo_producto'] ?? '') === '799') && (trim((string) ($m['riesgo_dm'] ?? '')) === '' || trim((string) ($m['gestion_bodega'] ?? '')) === '')) {
            $add('E03', 'ERROR', 'CLASIFICACION TECNICA (COD GEN)', trim(($m['riesgo_dm'] ?? '') . ' · ' . ($m['gestion_bodega'] ?? ''), ' ·') ?: '(vacío)', 'Riesgo DM y gestión Bodega o SAF',
                $errProp[(int) $i['id']]['E03C'] ?? 'Es un insumo: diligencie el tipo de riesgo DM y la gestión Bodega o SAF en el producto (quedan en el COD GEN y los aprueba el químico farmacéutico)');
        } elseif (isset($errProp[(int) $i['id']]['E03C'])) {
            $add('E03', 'ERROR', 'CLASIFICACION TECNICA (COD GEN)', null, null, $errProp[(int) $i['id']]['E03C']);
        }
        // clasificación técnica (riesgo DM / gestión Bodega o SAF) rechazada por el químico farmacéutico (2026-12-11); mientras está pendiente: A09
        if ($m && ($m['clasif_aprobacion'] ?? null) === 'RECHAZADO') {
            $add('E03', 'ERROR', 'CLASIFICACION TECNICA (COD GEN)', trim(($m['riesgo_dm'] ?? '') . ' · ' . ($m['gestion_bodega'] ?? ''), ' ·'), 'Aprobada por el químico farmacéutico',
                'Rechazada por el químico farmacéutico: ' . ($rechazo('CLASIF_TECNICA', $e) ?? 'sin motivo') . '. Corrija el tipo de riesgo DM, la gestión Bodega / SAF o la cantidad tope en el catálogo COD GEN');
        }
        // E04 laboratorio / E05 presentación (se diligencian y aprueba el Administrador, como la molécula)
        if ($i['laboratorio'] !== null && !$l) {
            $rx = $rechazo('LABORATORIO', _u($i['laboratorio']));
            $add('E04', 'ERROR', 'LABORATORIO', $i['laboratorio'], 'Existir en Laboratorios', $rx !== null
                ? "Rechazado por el Administrador: $rx. Elija un laboratorio del catálogo o corrija el nombre"
                : ($errProp[(int) $i['id']]['E04'] ?? 'No se pudo crear el laboratorio: revise el nombre'));
        }
        if ($presTxt !== null && !$p) {
            $rx = $rechazo('PRESENTACION', $presTxt);
            $add('E05', 'ERROR', 'PRESENTACION', $presTxt, 'Existir en Presentaciones', $rx !== null
                ? "Rechazado por el Administrador: $rx. Corrija la unidad de orden y valide de nuevo"
                : ($errProp[(int) $i['id']]['E05'] ?? 'Diligencie la unidad de orden: la presentación se crea al validar y la aprueba el Administrador'));
        }
        // Molécula ya en Medicar: el producto SÍ se crea; lo que no se vuelve a crear es la molécula (COD GEN) en el
        // formato 1 de Medicar (fase 6). No se muestra como alerta (decisión del usuario, 2026-10-03).
        $moleculaEnMedicar = $m && (string) $m['codigo_medicar'] !== '' && isset($molMedicar[(string) $m['codigo_medicar']]);
        // E06 / E07 / E14 código de producto
        if ($codigo !== null) {
            if (isset($siesaRef[$codigo])) $add('E06', 'ERROR', 'CODIGO PRODUCTO COMPLETO', $codigo, 'No existir en SIESA');
            if (isset($creados[$codigo])) $add('E07', 'ERROR', 'CODIGO PRODUCTO COMPLETO', $codigo, 'No haberse creado', $creados[$codigo]['estado'] === 'INACTIVO'
                ? 'Ese código ya se creó y se inactivó (' . ($creados[$codigo]['motivo_inactivo'] ?: 'sin motivo') . '): el código no se reutiliza; corrija los datos (laboratorio o presentación) para que dé otro código'
                : null);
            if (count($porCodigo[$codigo]) > 1) $add('E14', 'ERROR', 'CODIGO PRODUCTO COMPLETO', $codigo, 'Único en la solicitud');
        }
        // INVIMA (E09, igual que la Maestra Tarifaria) y SIESA por CUM (E08 / A04)
        $inv = $c !== '' ? ($invima[$c] ?? null) : null;
        $regVigente = $especialReg || $especialCum || $insumoPropio || ($inv && _registro_vigente($inv['estado_registro']));
        if (!$especialCum && !$especialReg && !$insumoPropio && $c !== '') {
            if (!$inv) {
                // CUM que no está en INVIMA: vale el registro y su estado completados en la Maestra Tarifaria (la MT manda, 2026-11-11)
                $mtReg = null;
                foreach (NT_CONTRATOS as $kk) {
                    $x = $nt["$c|$kk"] ?? null;
                    if ($x && trim((string) ($x['registro_mt'] ?? '')) !== '' && trim((string) ($x['estado_registro_mt'] ?? '')) !== '') { $mtReg = $x; break; }
                }
                if (!$mtReg) $add('E09', 'ERROR', 'CUM', $c, 'Existir en INVIMA', 'Verificar el CUM en INVIMA o completar su registro sanitario y estado en la Maestra Tarifaria');
                elseif (!_registro_vigente($mtReg['estado_registro_mt'])) $add('E09', 'ERROR', 'REGISTRO SANITARIO', "Registro {$mtReg['registro_mt']} {$mtReg['estado_registro_mt']} (Maestra Tarifaria)",
                    'Registro vigente', 'No se puede crear: el registro no está vigente');
            }
            elseif (!$regVigente) $add('E09', 'ERROR', 'REGISTRO SANITARIO', "CUM {$inv['estado_cum']} · registro {$inv['registro_sanitario']} {$inv['estado_registro']}",
                'Registro vigente', 'No se puede crear: el registro INVIMA no está vigente');
            if ($inv) {
                // A08: lo digitado debe coincidir con INVIMA (se llena solo desde INVIMA)
                if ($i['estado_invima'] !== null && _u($i['estado_invima']) !== _u($inv['estado_registro'])) $add('A08', 'ALERTA', 'ESTADO INVIMA', $i['estado_invima'], $inv['estado_registro']);
                if ($i['fecha_reg_invima'] && $inv['fecha_vencimiento'] && substr((string) $inv['fecha_vencimiento'], 0, 10) !== $i['fecha_reg_invima']) {
                    $add('A08', 'ALERTA', 'FECHA REG INVIMA', $i['fecha_reg_invima'], substr((string) $inv['fecha_vencimiento'], 0, 10));
                }
            }
        }
        if (!$especialCum && $c !== '' && isset($siesaCum[$c])) {
            $activos = array_filter($siesaCum[$c], fn($r) => _u($r['estado']) === 'ACTIVO');
            if ($activos) $add('E08', 'ERROR', 'CUM', $c, 'No estar activo en SIESA', 'Ya está creado (PLU ' . implode(', ', array_column($activos, 'referencia')) . '): no se crea');
            // E18 (decisión del usuario, 2026-10-13; antes era la alerta A04): ya existe la creación, solo falta activarla
            else $add('E18', 'ERROR', 'CUM', $c, 'No existir en SIESA', 'Activar el PLU ' . implode(', ', array_column($siesaCum[$c], 'referencia')) . ' en SIESA: el producto ya está creado (inactivo); no se crea de nuevo');
        }
        // E15 subplanes: se asignan solos según las listas en que esté el producto (decisión del usuario, 2026-10-11):
        // Listado Cápita → CAPITA PBS; Listado EVENTO SAS → EVENTO SAS SIN AUTORIZACION; Contrato Evento →
        // EVENTO POS (EVENTO NO PBS si el COD GEN es NO POS). Si está en varias listas, va en todos esos subplanes.
        // Cada subplán se valida con su línea de la Maestra Tarifaria (P5-1) y lleva su precio.
        $lineaEvento = $c !== '' ? ($nt["$c|EVENTO"] ?? null) : null;
        // Combinaciones de subplanes (decisión del usuario, 2026-11-20): POS → CAPITA PBS y/o EVENTO SAS SIN AUTORIZACION por sus listados, y
        // EVENTO POS solo si no va por ninguno de los dos; NO POS → solo EVENTO NO PBS (TRANSFERENCIA DE PENDIENTES se valida en Inconsistencias).
        $noPosM = $m && _u($m['pos_no_pos']) === 'NO POS';
        $asignados = []; // subplán => contrato de la Maestra Tarifaria
        if (!$noPosM && isset($capita[$e])) $asignados['CAPITA PBS'] = 'CAPITA';
        if (!$noPosM && (isset($sasCum[$c]) || isset($sasCod[$e]))) $asignados['EVENTO SAS SIN AUTORIZACION'] = 'EVENTO SAS';
        // EVENTO: se asigna si está en el contrato. Si no está en ninguna otra lista, el subplán EVENTO se muestra igual
        // (es el que le corresponde) y E10 lo deja en error hasta que lo incluyan en el contrato (no se crea).
        // ID MUTUAL: CUM → Maestra Mutual → Maestra Tarifaria por COD AUF; también dice en qué contratos está el producto (2026-11-11).
        // Con el ID MUTUAL que propuso el usuario de creación, si lo digitó.
        $propNt = $propuesta['nt'] ?? null;
        $sug = $c !== '' && $e !== '' ? nt_sugerencia($pdo, $e, $c, (string) ($propNt['cod_mutual'] ?? '')) : null;
        $enCtrEvento = $lineaEvento ? $lineaEvento['en_contrato'] === 'SI' : !empty($sug['contrato_evento']);
        if (!$asignados && ($enCtrEvento || $lineaEvento)) $asignados[$m && _u($m['pos_no_pos']) === 'NO POS' ? 'EVENTO NO PBS' : 'EVENTO POS'] = 'EVENTO';
        // en ninguna lista y sin línea EVENTO en la Maestra Tarifaria: se muestra el subplán EVENTO que le corresponde; abajo, E10 y la
        // solicitud al Administrador para incluirlo en la Maestra Tarifaria (no se crea hasta tener la línea)
        if (!$asignados && $c !== '') $asignados[$m && _u($m['pos_no_pos']) === 'NO POS' ? 'EVENTO NO PBS' : 'EVENTO POS'] = 'EVENTO';
        // excepción UPC (pedido del usuario, 2026-12-11): COD GEN «POS Y NO POS» con el COD MUTUAL en el Contrato Evento → la línea EVENTO va en
        // EVENTO POS y EVENTO NO PBS, además de CAPITA / EVENTO SAS si está en esos listados (TRANSFERENCIA DE PENDIENTES por su parte POS)
        if ($m && nt_excepcion_upc($m['pos_no_pos']) && $enCtrEvento) { $asignados['EVENTO POS'] = 'EVENTO'; $asignados['EVENTO NO PBS'] = 'EVENTO'; }
        $subplanes = array_keys($asignados);
        // TRANSFERENCIA DE PENDIENTES (decisión del usuario, 2026-11-20): no es línea de la Maestra Tarifaria, pero el archivo de MEDICAR la crea
        // de una vez para los POS que están en el Contrato Evento (lo que Inconsistencias MEDICAR exige); los NO POS no van allí.
        $spTransf = array_values(array_filter(array_keys($subplan), fn($n) => str_starts_with((string) $n, 'TRANSFERENCIA DE PENDIENTES')))[0] ?? 'TRANSFERENCIA DE PENDIENTES CON AUTORIZACION';
        if (!$noPosM && $enCtrEvento && $subplanes) $subplanes[] = $spTransf;
        foreach ($subplanes as $sp) if (!isset($subplan[$sp]) || !(int) $subplan[$sp]['activo']) $add('E15', 'ERROR', 'CONTRATO MEDICAR (SUB PLAN)', $sp, 'Subplán activo con ID');
        $lineas = []; // subplán => datos de su línea de la Maestra Tarifaria
        $propuestas = []; // subplán => línea nueva pedida al Administrador, con su precio M estimado
        $primerSp = []; // la excepción UPC tiene dos subplanes con la misma línea EVENTO: se valida una vez
        foreach ($asignados as $sp => $k) {
            if (isset($primerSp[$k])) {
                if (isset($lineas[$primerSp[$k]])) $lineas[$sp] = $lineas[$primerSp[$k]];
                if (isset($propuestas[$primerSp[$k]])) $propuestas[$sp] = $propuestas[$primerSp[$k]];
                continue;
            }
            $primerSp[$k] = $sp;
            $ln = $nt["$c|$k"] ?? null;
            if (!$ln) {
                // Flujo (pedido del usuario, 2026-11-26): 1) quien crea digita el precio de compra y la calculadora propone el precio de venta;
                // 2) el Administrador aprueba ese precio; 3) quien crea envía a incluir el producto en el contrato; 4) cuando está en el contrato,
                // la línea entra sola a la Maestra Tarifaria con el precio aprobado (_sol_incluir_aprobadas) y se crea en SIESA y MEDICAR.
                if (!$sug) {
                    $add('E11', 'ERROR', 'CONTRATO', "$c (línea $k)", 'Estar en el contrato', 'PTE POR INCLUIR EN EL CONTRATO (falta el COD AUF o el CUM)');
                    continue;
                }
                $fuera = nt_fuera_de_contrato($sug, $k);
                // el precio lo propone el usuario de creación (calculadora de precio de venta); el Administrador solo aprueba o rechaza
                $pl = $propNt['lineas'][$k] ?? null;
                // opción A (pedido del usuario, 2026-12-11): si el COD MUTUAL ya tiene precio M en la Maestra Tarifaria, la línea se crea con ese
                // precio (sin calculadora), el mismo con que ya está creado en SIESA y MEDICAR. Si ese M supera el regulado, se usa la calculadora
                // (la regla del regulado deja a la línea con su propio precio).
                $mG = $sug['m_grupo'][$k] ?? null;
                if ($mG !== null && !(($sug['regulado'] ?? null) !== null && $mG > _nt_peso((float) $sug['regulado']))) {
                    $ivaL = _u($i['iva']) === 'CON IVA' ? 0.19 : 0;
                    $pl = ['precio_venta' => round($mG / (1 + $ivaL), 2), 'origen' => 'PRECIO M',
                        'regla' => 'Precio M del COD MUTUAL ' . ($sug['cod_mutual'] ?? '') . ' en la Maestra Tarifaria ($ ' . number_format($mG, 0, ',', '.') . ' con IVA)'];
                }
                if (!$pl || $pl['precio_venta'] === null) {
                    $add('E10', 'ERROR', "PRECIO ($k)", '(vacío)', 'Precio de venta propuesto', "Digite el precio de venta de la línea $k en «Precio para la Maestra Tarifaria» (calculadora) para que el Administrador lo apruebe");
                    if ($fuera) $add('E11', 'ERROR', 'CONTRATO', "$c (línea $k)", 'Estar en el contrato', "PTE POR INCLUIR EN EL CONTRATO ($fuera). Primero el Administrador aprueba el precio; después se envía a incluir en el contrato");
                    continue;
                }
                $ctrRef = $sug['contrato_evento'] ?? [];
                $datosNt = ['cum_facturar' => $c, 'cod_auf' => $e, 'contrato' => $k, 'descripcion' => $m['descripcion_general'] ?? null, 'cum' => $c,
                    'cod_mutual' => ($propNt['cod_mutual'] ?? '') ?: ($sug['cod_mutual'] ?? null), 'iva' => _u($i['iva']) === 'CON IVA' ? 0.19 : 0,
                    'precio_venta' => $pl['precio_venta'], 'calculo' => array_intersect_key($pl, array_flip(['origen', 'regla', 'precio_compra', 'porcentaje'])),
                    'referencia' => ['precio_contrato' => $k === 'CAPITA' ? null : (($ctrRef[$i['tipo_medicamento'] === 'MEDICAMENTOS' ? '714' : '799'] ?? reset($ctrRef) ?: null)['valor'] ?? null),
                        'tarifa_capita' => $k === 'CAPITA' ? ($sug['tarifa_capita'] ?? null) : null, 'precio_regulado' => $sug['regulado'] ?? null],
                    '_fuera_contrato' => $fuera, // con «_» no cuenta como cambio de datos (_sol_mismos)
                    // laboratorio de la creación: su código va a la columna CODIGO LABORATORIO de la Maestra Tarifaria (2026-12-18)
                    '_laboratorio' => $i['laboratorio'], '_laboratorio_codigo' => $l['codigo'] ?? null];
                $rx = $rechazo('INCLUIR_NT', "$c|$k");
                $ult = _sol_ultima($pdo, 'INCLUIR_NT', "$c|$k");
                // reglas de precio (pedido del usuario, 2026-11-26): el precio de la calculadora con IVA no supera el precio del contrato
                // (EVENTO / EVENTO SAS) ni el regulado y es mayor a 1; si no cumple, no se envía al Administrador
                $finP = round((float) $pl['precio_venta'] * (1 + (float) $datosNt['iva']));
                $topeCtr = $k === 'CAPITA' ? null : $datosNt['referencia']['precio_contrato'];
                $topeReg = $sug['regulado'] ?? null;
                $fallas = array_values(array_filter([
                    (float) $pl['precio_venta'] <= 1 ? 'el precio debe ser mayor a 1' : null,
                    $topeCtr !== null && $finP > (float) $topeCtr + 0.5 ? 'con IVA ($ ' . number_format($finP, 0, ',', '.') . ') supera el precio del contrato ($ ' . number_format((float) $topeCtr, 0, ',', '.') . ')' : null,
                    $topeReg !== null && $finP > (float) $topeReg + 0.5 ? 'con IVA ($ ' . number_format($finP, 0, ',', '.') . ') supera el precio regulado ($ ' . number_format((float) $topeReg, 0, ',', '.') . ')' : null,
                ]));
                if ($fallas) {
                    $add('E10', 'ERROR', "PRECIO ($k)", $pl['precio_venta'], 'Cumplir las reglas de precio', ($pl['origen'] ?? '') === 'PRECIO M'
                        ? 'El precio M del COD MUTUAL no cumple: ' . implode(' · ', $fallas) . '. Revise el precio de ese COD MUTUAL en la Maestra Tarifaria'
                        : 'El precio de la calculadora no cumple: ' . implode(' · ', $fallas) . '. Corrija el precio de compra o el margen');
                    if ($fuera) $add('E11', 'ERROR', 'CONTRATO', "$c (línea $k)", 'Estar en el contrato', "PTE POR INCLUIR EN EL CONTRATO ($fuera). Primero el Administrador aprueba el precio; después se envía a incluir en el contrato");
                    continue;
                }
                if ($rx !== null && _sol_mismos($ult['datos'], array_diff_key($datosNt, ['referencia' => 1]))) {
                    $add('E10', 'ERROR', "PRECIO ($k)", $pl['precio_venta'], null, "Rechazado por el Administrador: $rx. Corrija el precio o el ID MUTUAL y valide de nuevo");
                    continue;
                }
                // precio ya aprobado (sin cambios) y el producto aún no está en el contrato: falta enviarlo a incluir (no se vuelve a pedir aprobación)
                $aprobado = $ult && $ult['estado'] === 'APROBADA' && _sol_mismos($ult['datos'], array_diff_key($datosNt, ['referencia' => 1]));
                if ($aprobado && $fuera) $add('E11', 'ERROR', 'CONTRATO', "$c (línea $k)", 'Estar en el contrato',
                    'Precio aprobado por el Administrador ($ ' . number_format((float) $pl['precio_venta'], 2, ',', '.') . " sin IVA). PTE POR INCLUIR EN EL CONTRATO ($fuera): envíe a incluirlo; cuando esté en el contrato, entra a la Maestra Tarifaria con este precio y se crea");
                elseif (!$aprobado) {
                    $aprobaciones[] = ['INCLUIR_NT', "$c|$k", $datosNt];
                    if ($fuera) $add('E11', 'ERROR', 'CONTRATO', "$c (línea $k)", 'Estar en el contrato', "PTE POR INCLUIR EN EL CONTRATO ($fuera). El precio espera la aprobación del Administrador; después se envía a incluir en el contrato");
                }
                // precio de creación mientras se aprueba: el M que tendrá la línea con el precio propuesto (CAPITA: la tarifa del Listado Cápita,
                // sin superar el regulado, como la calcula la Maestra Tarifaria)
                $tarifa = $k === 'CAPITA' && ($sug['tarifa_capita'] ?? null) !== null ? (float) $sug['tarifa_capita'] : null;
                if ($tarifa !== null && ($sug['regulado'] ?? null) !== null && _nt_peso($tarifa) > _nt_peso((float) $sug['regulado'])) $tarifa = (float) $sug['regulado'];
                $pf = $tarifa !== null ? _nt_peso($tarifa) : round((float) $pl['precio_venta'] * (1 + (float) $datosNt['iva']));
                $propuestas[$sp] = ['contrato' => $k, 'cod_mutual' => $datosNt['cod_mutual'], 'precio' => (float) $pl['precio_venta'],
                    'precio_m' => $mEstimado($k, $e, $datosNt['cod_mutual'], (float) $pf, isset($sug['regulado']) ? (float) $sug['regulado'] : null), 'propuesto' => !$aprobado, 'aprobado' => $aprobado]; // aprobado: el Administrador ya aprobó el precio (falta el contrato)
                continue;
            }
            $pv = $ln['precio_venta'] !== null ? (float) $ln['precio_venta'] : null;
            $lineas[$sp] = ['contrato' => $k, 'cod_mutual' => $ln['cod_mutual'], 'precio' => $pv,
                'precio_m' => $ln['precio_maximo'] !== null ? (float) $ln['precio_maximo'] : null];
            if ($ln['en_contrato'] !== 'SI') $add('E11', 'ERROR', 'ID MUTUAL', "{$ln['cod_mutual']} ($k)", 'Estar en el contrato', 'PTE POR INCLUIR EN EL CONTRATO');
            // E12: otros errores de la línea (el «no está en el contrato» ya lo informa E11; NT25 «no está en el
            // Maestro SIESA», NT26 «no está en MEDICAR» y NT30 «sin PLU en SIESA ni en MEDICAR» son justamente lo que se va a crear:
            // NT30 queda como alerta, no bloquea la creación — decisión del usuario, 2026-11-03)
            $erroresNt = array_values(array_filter($ln['motivos'], fn($x) => $x['nivel'] === 'ERROR' && !in_array($x['codigo'], ['NT01', 'NT25', 'NT26', 'NT30'], true)));
            if ($erroresNt) $add('E12', 'ERROR', "Maestra Tarifaria ($k)", implode(' · ', array_map(fn($x) => "{$x['codigo']}: {$x['texto']}", $erroresNt)), 'Sin errores', 'Corregir primero la línea de la Maestra Tarifaria');
            if (in_array('NT30', array_column($ln['motivos'], 'codigo'), true)) $add('E12', 'ALERTA', "Maestra Tarifaria ($k)", 'NT30: sin PLU en SIESA ni en MEDICAR', null,
                'Es el producto que se va a crear: la alerta desaparece al cargar el Maestro SIESA y la Maestra MEDICAR con el producto creado');
            if ($pv === null || $pv <= 1) {
                if ($pv !== null && $pv <= 1 && $ln['precio1_aprobado_en']) $add('A05', 'ALERTA', "PRECIO ($k)", $pv, null, 'Precio 1 aprobado por el Administrador');
                else $add('E13', 'ERROR', "PRECIO ($k)", $pv ?? '(vacío)', 'Precio mayor a 1');
            }
        }
        // Precio de SIESA (lista L01, un solo precio): el de la línea EVENTO; si el producto no está en EVENTO, el de su
        // primera línea (CAPITA → EVENTO SAS). Decisión del usuario P6-3 (2026-10-11).
        // Un solo precio de creación (pedido del usuario, 2026-11-26): el M de esa línea va a SIESA y a todos los subplanes de MEDICAR. Si la
        // línea aún espera la aprobación del Administrador, el M que tendrá con el precio propuesto (en el orden de los subplanes).
        $conPrecio = [];
        foreach (array_keys($asignados) as $sp) if (isset($lineas[$sp]) || isset($propuestas[$sp])) $conPrecio[$sp] = $lineas[$sp] ?? $propuestas[$sp];
        $principal = array_key_first(array_filter($conPrecio, fn($x) => $x['contrato'] === 'EVENTO')) ?? array_key_first($conPrecio);
        $linea = $principal !== null ? $conPrecio[$principal] : null;
        // sin subplán (p.ej. no está en el contrato): ID MUTUAL y precio de la línea EVENTO solo como información (sigue en error)
        if (!$linea && $lineaEvento) $linea = ['contrato' => 'EVENTO', 'cod_mutual' => $lineaEvento['cod_mutual'],
            'precio' => $lineaEvento['precio_venta'] !== null ? (float) $lineaEvento['precio_venta'] : null,
            'precio_m' => $lineaEvento['precio_maximo'] !== null ? (float) $lineaEvento['precio_maximo'] : null];
        // sin línea en la Maestra Tarifaria: ID MUTUAL con la misma regla del formulario (CUM → Maestra Mutual → Maestra Tarifaria por COD AUF), solo informativo
        if (!$linea && !empty($sug['cod_mutual'])) $linea = ['contrato' => null, 'cod_mutual' => $sug['cod_mutual'], 'precio' => null, 'precio_m' => null];
        $contratoNt = $linea['contrato'] ?? null;
        $precio = $linea['precio'] ?? null;
        // A09 (2026-11-11): lo nuevo creado por el usuario de creación espera la aprobación del Administrador; la creación (archivos) espera
        $etq = ['MOLECULA' => 'COD GEN', 'ASIGNAR_POS' => 'POS / NO POS', 'LABORATORIO' => 'LABORATORIO', 'PRESENTACION' => 'PRESENTACION', 'INCLUIR_NT' => 'MAESTRA TARIFARIA',
            'CLASIF_TECNICA' => 'CLASIFICACION TECNICA (COD GEN)'];
        $espera = [['MOLECULA', $e], ['ASIGNAR_POS', $e], ['CLASIF_TECNICA', $e], ['LABORATORIO', _u((string) $i['laboratorio'])], ['PRESENTACION', (string) $presTxt]];
        foreach ($asignados as $k) $espera[] = ['INCLUIR_NT', "$c|$k"];
        foreach ($aprobaciones as [$t, $cl]) $espera[] = [$t, $cl];
        $vistos = [];
        foreach ($espera as [$t, $cl]) {
            if ($cl === '' || isset($vistos["$t|$cl"]) || !(isset($pendientes["$t|$cl"]) || in_array([$t, $cl], array_map(fn($x) => [$x[0], $x[1]], $aprobaciones), true))) continue;
            $vistos["$t|$cl"] = true;
            $add('A09', 'ALERTA', $etq[$t] ?? $t, $cl, null, $t === 'CLASIF_TECNICA'
                ? 'Pendiente de aprobación del químico farmacéutico (tipo de riesgo DM / gestión Bodega o SAF): el producto se crea cuando la apruebe'
                : 'Pendiente de aprobación del Administrador: el producto se crea cuando la apruebe');
        }
        // E16 RIPS
        foreach (['forma_farmaceutica_rips' => 'FFM', 'concentracion_rips' => 'UMM', 'unidad_medida_rips' => 'UPR'] as $k => $t) {
            if ($i[$k] !== null && empty($rips[$t][_u($i[$k])])) $add('E16', 'ERROR', SOL_CAMPOS[$k][0], $i[$k], "Código habilitado en la tabla RIPS $t");
        }
        // reglas personalizadas (Administrador): campo + condición + valor
        foreach ($personalizadas as $rp) {
            if (!regla_cumple($rp, $i[$rp['campo']] ?? null)) $add($rp['codigo'], $rp['severidad'], SOL_CAMPOS[$rp['campo']][0] ?? $rp['campo'], $i[$rp['campo']] ?? '(vacío)',
                regla_esperado($rp), $rp['accion_sugerida'] ?: $rp['descripcion']);
        }
        // A07 bases desactualizadas
        if ($desactualizadas) $add('A07', 'ALERTA', null, implode(', ', $desactualizadas), 'Bases al día', 'Actualizar la base antes de crear');

        $niveles = array_column($out, 1);
        $estado = in_array('ERROR', $niveles, true) ? 'ERROR' : ($niveles ? 'CON ALERTA' : 'VALIDADO');
        $resumen[$estado]++;
        $pdo->prepare('DELETE FROM proc_resultado WHERE lote_item_id = ?')->execute([$id]);
        foreach ($out as $o) $insRes->execute([$id, ...$o, ahora()]);
        $calculado = ['descripcion_generica' => $m['descripcion_general'] ?? null, 'cod_molecula' => $m['codigo_medicar'] ?? null,
            'categoria_pbs' => $m['pos_no_pos'] ?? null, 'presentacion' => $presTxt, 'presentacion_codigo' => $p['codigo'] ?? null,
            'unidad_orden' => $p['unidad_orden'] ?? null, 'laboratorio_codigo' => $l['codigo'] ?? null, 'subplanes' => $subplanes,
            'molecula_en_medicar' => $moleculaEnMedicar,
            'contrato_nt' => $contratoNt, 'cod_mutual' => $linea['cod_mutual'] ?? null, 'precio' => $precio,
            'precio_m' => $linea['precio_m'] ?? null, 'lineas' => $lineas,
            // precio de creación (SIESA y todos los subplanes de MEDICAR) y de qué línea sale; propuesto = la línea espera la aprobación
            'precio_creacion' => $principal !== null ? ($linea['precio_m'] ?? $linea['precio']) : null, 'precio_creacion_subplan' => $principal,
            'precio_creacion_propuesto' => !empty($linea['propuesto']), 'precio_creacion_aprobado' => !empty($linea['aprobado']), 'lineas_propuestas' => $propuestas];
        $pdo->prepare('UPDATE proc_lote_item SET codigo_producto_completo = ?, contrato_medicar = ?, categoria_pbs = ?, tipo_operacion = ?, resultado = ?,
                       datos_calculados = ?, actualizado_en = ? WHERE id = ?')
            ->execute([$codigo, implode(' + ', $subplanes), $m['pos_no_pos'] ?? null, 'CREACION', $estado, json_encode($calculado, JSON_UNESCAPED_UNICODE), ahora(), $id]);
        // aprobaciones pendientes (una por tipo + clave: si otro producto ya la pidió, no se repite)
        foreach ($aprobaciones as [$tipo, $clave, $datos]) _sol_pedir($pdo, $id, $tipo, $clave, $datos, $usuarioId);
    }
    $pdo->prepare("UPDATE proc_lote SET estado = 'VALIDADA', validado_en = ? WHERE id = ?")->execute([ahora(), $loteId]);
    auditar($usuarioId, 'SOLICITUD_VALIDAR', 'proc_lote', $loteId, null, $resumen);
    return $resumen;
}

/** Bases con su alerta de desactualización (A07). */
function bases_estado_resumen(PDO $pdo): array {
    require_once __DIR__ . '/bases.php';
    $out = [];
    foreach (bases_estado($pdo) as $b) {
        if (!(int) ($b['activo'] ?? 1)) continue;
        $out[] = ['nombre' => $b['nombre'], 'desactualizada' => !empty($b['desactualizada'])];
    }
    return $out;
}

// ------------------------------------------------------------------------------------------- aprobaciones
/**
 * El usuario de creación crea (o corrige y reenvía) un COD GEN en el catálogo (pedido del usuario, 2026-11-17): queda «Pendiente de
 * aprobación» y le llega al Administrador en Aprobaciones, igual que desde Crear productos. Los productos que lo usan esperan (A09).
 * Solo puede tocar los que están pendientes o rechazados; los aprobados los edita el Administrador.
 */
function molecula_proponer(PDO $pdo, array $in, int $usuarioId): array {
    $id = (int) ($in['id'] ?? 0);
    if ($id) {
        $st = $pdo->prepare('SELECT * FROM cat_molecula WHERE id = ?');
        $st->execute([$id]);
        $antes = $st->fetch();
        if (!$antes) throw new ErrorApi('El COD GEN no existe.', 404);
        // COD GEN aprobado con la clasificación técnica pendiente o rechazada (2026-12-11): solo corrige el tipo de riesgo DM y la gestión
        if (!in_array($antes['aprobacion'], ['PENDIENTE', 'RECHAZADO'], true) && in_array($antes['clasif_aprobacion'] ?? null, ['PENDIENTE', 'RECHAZADO'], true)) {
            $r = molecula_guardar($pdo, array_intersect_key($in, array_flip(MOLECULA_CLASIF_TECNICA)) + $antes, $usuarioId);
            $st = $pdo->prepare("SELECT DISTINCT i.lote_id FROM proc_lote_item i JOIN proc_lote l ON l.id = i.lote_id WHERE l.estado IN ('BORRADOR', 'VALIDADA') AND UPPER(i.codigo_generico_audifarma) = ?");
            $st->execute([_u($antes['cod_gen_audifarma'])]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $l) sol_validar($pdo, (int) $l, $usuarioId);
            return $r;
        }
        if (!in_array($antes['aprobacion'], ['PENDIENTE', 'RECHAZADO'], true)) throw new ErrorApi('Este COD GEN ya está aprobado: solo el Administrador lo edita.', 403);
        $in['codigo_medicar'] = $antes['codigo_medicar']; // el código Medicar lo asigna el aplicativo
    } else {
        unset($in['codigo_medicar']); // siguiente consecutivo libre
    }
    $in['activo'] = 1;
    $m = molecula_guardar($pdo, $in, $usuarioId)['registro'];
    $pdo->prepare("UPDATE cat_molecula SET aprobacion = 'PENDIENTE', activo = 1 WHERE id = ?")->execute([$m['id']]);
    $cod = _u($m['cod_gen_audifarma']);
    $datos = array_intersect_key($m, array_flip(['cod_gen_audifarma', 'descripcion_general', 'codigo_medicar', 'concentracion_agrupada', 'principio_activo',
        'forma_farmaceutica', 'via_administracion', 'grupo_farmacologico', 'pos_no_pos', 'excepcion_upc', 'cadena_frio', 'clasificacion_entrega', 'tipo_producto', 'cantidad_tope']));
    _sol_pedir($pdo, null, 'MOLECULA', $cod, $datos, $usuarioId);
    // los productos por crear que usan este COD GEN muestran la espera (A09) o dejan de mostrar el rechazo
    $st = $pdo->prepare("SELECT DISTINCT i.lote_id FROM proc_lote_item i JOIN proc_lote l ON l.id = i.lote_id WHERE l.estado IN ('BORRADOR', 'VALIDADA') AND UPPER(i.codigo_generico_audifarma) = ?");
    $st->execute([$cod]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $l) sol_validar($pdo, (int) $l, $usuarioId);
    return ['registro' => $m + ['aprobacion' => 'PENDIENTE'], 'aviso' => null];
}

/** Motivo del último rechazo de cada COD GEN rechazado (para que el usuario de creación corrija). */
function molecula_rechazos(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT cod_gen_audifarma FROM cat_molecula WHERE aprobacion = 'RECHAZADO'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        $u = _sol_ultima($pdo, 'MOLECULA', _u($c));
        if ($u && $u['estado'] === 'RECHAZADA') $out[$c] = $u['motivo'] ?: 'sin motivo';
    }
    return $out;
}

/** Motivo del rechazo de la clasificación técnica (químico farmacéutico) de cada COD GEN con la clasificación rechazada (2026-12-11). */
function molecula_clasif_rechazos(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT cod_gen_audifarma FROM cat_molecula WHERE clasif_aprobacion = 'RECHAZADO'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        $u = _sol_ultima($pdo, 'CLASIF_TECNICA', _u($c));
        if ($u && $u['estado'] === 'RECHAZADA') $out[$c] = $u['motivo'] ?: 'sin motivo';
    }
    return $out;
}

function sol_aprobaciones(PDO $pdo, string $estado = 'PENDIENTE'): array {
    $st = $pdo->prepare("SELECT a.*, i.lote_id, i.fila, i.cum, i.codigo_generico_audifarma, i.nombre_comercial, u.nombre AS solicitado_por_nombre, r.nombre AS resuelto_por_nombre
                           FROM proc_aprobacion a LEFT JOIN proc_lote_item i ON i.id = a.lote_item_id
                           LEFT JOIN seg_usuario u ON u.id = a.solicitado_por LEFT JOIN seg_usuario r ON r.id = a.resuelto_por
                          WHERE a.estado = ? ORDER BY a.id DESC LIMIT 500");
    $st->execute([$estado]);
    return array_map(fn($a) => ['datos' => json_decode((string) $a['datos'], true)] + $a, $st->fetchAll());
}

/**
 * Precios aprobados por el Administrador cuyo producto aún no estaba en el contrato (pedido del usuario, 2026-11-26): cuando el contrato ya lo
 * incluye (se cargó un Contrato Evento / Listado nuevo), la línea entra a la Maestra Tarifaria con el precio aprobado. Corre al validar.
 */
function _sol_incluir_aprobadas(PDO $pdo, int $usuarioId): void {
    $st = $pdo->query("SELECT id, datos FROM proc_aprobacion WHERE tipo = 'INCLUIR_NT' AND estado = 'APROBADA' AND datos LIKE '%_solo_precio%' ORDER BY id");
    foreach ($st->fetchAll() as $a) {
        $d = json_decode((string) $a['datos'], true) ?: [];
        if (empty($d['_solo_precio']) || !empty($d['_incluida_en'])) continue;
        $sug = nt_sugerencia($pdo, (string) $d['cod_auf'], (string) $d['cum_facturar'], (string) ($d['cod_mutual'] ?? ''));
        if (nt_fuera_de_contrato($sug, (string) $d['contrato']) !== null) continue; // aún no está en el contrato
        $ex = $pdo->prepare('SELECT 1 FROM nt_item WHERE UPPER(cum_facturar) = ? AND contrato = ? AND activo = 1');
        $ex->execute([_u($d['cum_facturar']), $d['contrato']]);
        // si no se puede incluir (p.ej. el COD AUF dejó de existir), se intenta en la próxima validación; el producto sigue con su E11 / E12
        if (!$ex->fetchColumn()) try {
            nt_guardar($pdo, ['id' => 0, 'cod_auf' => $d['cod_auf'], 'cum_facturar' => $d['cum_facturar'], 'cum' => $d['cum'] ?? $d['cum_facturar'],
                'cod_mutual' => $d['cod_mutual'] ?? '', 'iva' => $d['iva'] ?? 0, 'laboratorio_codigo' => _sol_laboratorio_codigo($pdo, $d),
                'lineas' => [['contrato' => $d['contrato'], 'precio_venta' => $d['precio_venta'], 'calculo' => $d['calculo'] ?? null]]], $usuarioId);
        } catch (ErrorApi $e) { continue; }
        $d['_incluida_en'] = ahora();
        $pdo->prepare('UPDATE proc_aprobacion SET datos = ? WHERE id = ?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $a['id']]);
        auditar($usuarioId, 'NT_INCLUIR_APROBADO', 'proc_aprobacion', (int) $a['id'], null, ['clave' => "{$d['cum_facturar']}|{$d['contrato']}", 'precio_venta' => $d['precio_venta']]);
    }
}

/**
 * El Administrador aprueba o rechaza. Al aprobar se aplica en el catálogo / Maestra Tarifaria:
 *  MOLECULA -> crea el COD GEN · LABORATORIO -> crea el laboratorio · PRESENTACION -> crea la presentación ·
 *  ASIGNAR_POS -> actualiza POS / NO POS del COD GEN · INCLUIR_NT -> agrega el producto a la Maestra Tarifaria (con sus líneas).
 * $ajustes: los datos revisados por el Administrador (reemplazan los propuestos). Luego se revalida la solicitud.
 */
function sol_resolver(PDO $pdo, int $aprobacionId, bool $aprobar, array $ajustes, string $motivo, int $usuarioId, bool $revalidar = true): array {
    $st = $pdo->prepare("SELECT a.*, i.lote_id FROM proc_aprobacion a LEFT JOIN proc_lote_item i ON i.id = a.lote_item_id WHERE a.id = ?");
    $st->execute([$aprobacionId]);
    $a = $st->fetch();
    if (!$a || $a['estado'] !== 'PENDIENTE') throw new ErrorApi('La aprobación no está pendiente.', 409);
    // (2026-11-11) el Administrador solo aprueba o rechaza lo que registró el usuario de creación: no digita ni corrige datos
    $datos = json_decode((string) $a['datos'], true) ?: [];
    if (!$aprobar && trim($motivo) === '') throw new ErrorApi('Escriba el motivo del rechazo: el usuario de creación lo ve para corregir.', 422);
    $resultado = null;
    $fila = function (string $sql, array $p) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetch() ?: null; };
    $cod = _u($datos['cod_gen_audifarma'] ?? '');
    switch ($a['tipo']) {
        case 'MOLECULA':
            $m = $fila('SELECT * FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ?', [$cod]);
            if ($aprobar) {
                if ($m) $pdo->prepare('UPDATE cat_molecula SET aprobacion = NULL, activo = 1 WHERE id = ?')->execute([$m['id']]);
                else $resultado = molecula_guardar($pdo, $datos + ['activo' => 1], $usuarioId); // solicitud anterior al cambio: aún no estaba creado
            } elseif ($m && $m['aprobacion'] === 'PENDIENTE') $pdo->prepare("UPDATE cat_molecula SET aprobacion = 'RECHAZADO', activo = 0 WHERE id = ?")->execute([$m['id']]);
            break;
        case 'ASIGNAR_POS':
            $m = $fila('SELECT * FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ?', [$cod]);
            if (!$m) throw new ErrorApi('El COD GEN ya no existe.', 404);
            if ($aprobar && _u($m['pos_no_pos']) === 'ASIGNAR') $pdo->prepare('UPDATE cat_molecula SET pos_no_pos = ?, actualizado_en = ? WHERE id = ?')->execute([$datos['pos_no_pos'], ahora(), $m['id']]);
            if (!$aprobar) $pdo->prepare("UPDATE cat_molecula SET pos_no_pos = 'ASIGNAR', actualizado_en = ? WHERE id = ?")->execute([ahora(), $m['id']]);
            break;
        case 'CLASIF_TECNICA':
            // (2026-12-11) el químico farmacéutico aprueba o rechaza el tipo de riesgo DM y la gestión Bodega / SAF del COD GEN (ya quedaron en el catálogo)
            $m = $fila('SELECT * FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ?', [$cod]);
            if (!$m) throw new ErrorApi('El COD GEN ya no existe.', 404);
            if ($aprobar) { $pdo->prepare('UPDATE cat_molecula SET clasif_aprobacion = NULL WHERE id = ?')->execute([$m['id']]); break; }
            // (2026-12-18) rechazo CON corrección: el químico escribe el valor que debe ir; queda en el COD GEN ya aprobado y la creación
            // sigue con su corrección (sin devolverla al usuario de creación ni reprocesar)
            $corr = clasif_correccion($m, $ajustes);
            $pdo->prepare('UPDATE cat_molecula SET riesgo_dm = ?, gestion_bodega = ?, cantidad_tope = ?, clasif_aprobacion = NULL, actualizado_en = ? WHERE id = ?')
                ->execute([$corr['riesgo_dm'] ?: null, $corr['gestion_bodega'] ?: null, $corr['cantidad_tope'], ahora(), $m['id']]);
            $datos['_registrado'] = ['riesgo_dm' => $m['riesgo_dm'], 'gestion_bodega' => $m['gestion_bodega'], 'cantidad_tope' => $m['cantidad_tope']];
            $datos['correccion'] = $corr;
            auditar($usuarioId, 'CLASIF_CORREGIR', 'cat_molecula', $m['id'], $datos['_registrado'], $corr + ['cod_gen_audifarma' => $m['cod_gen_audifarma'], 'motivo' => $motivo]);
            $resultado = ['corregida' => $corr];
            break;
        case 'LABORATORIO':
            $l = $fila('SELECT * FROM cat_laboratorio WHERE UPPER(TRIM(nombre)) = ?', [_u($datos['nombre'] ?? '')]);
            if ($aprobar) {
                if ($l) $pdo->prepare('UPDATE cat_laboratorio SET aprobacion = NULL, activo = 1 WHERE id = ?')->execute([$l['id']]);
                else $resultado = laboratorio_guardar($pdo, ['nombre' => $datos['nombre'], 'activo' => 1], $usuarioId);
            } elseif ($l && $l['aprobacion'] === 'PENDIENTE') $pdo->prepare("UPDATE cat_laboratorio SET aprobacion = 'RECHAZADO', activo = 0 WHERE id = ?")->execute([$l['id']]);
            break;
        case 'PRESENTACION':
            $p = $fila('SELECT * FROM cat_presentacion WHERE UPPER(presentacion_agrupada) = ?', [_u($datos['presentacion_agrupada'] ?? $a['clave'])]);
            if ($aprobar) {
                if ($p) $pdo->prepare('UPDATE cat_presentacion SET aprobacion = NULL, activo = 1 WHERE id = ?')->execute([$p['id']]);
                else $resultado = presentacion_guardar($pdo, ['envase' => $datos['envase'] ?? '', 'cantidad' => $datos['cantidad'] ?? '', 'unidad_orden' => $datos['unidad_orden'] ?? '', 'activo' => 1], $usuarioId);
            } elseif ($p && $p['aprobacion'] === 'PENDIENTE') $pdo->prepare("UPDATE cat_presentacion SET aprobacion = 'RECHAZADO', activo = 0 WHERE id = ?")->execute([$p['id']]);
            break;
        case 'INCLUIR_NT':
            if ($aprobar) {
                if (!isset($datos['precio_venta'])) throw new ErrorApi('Esta solicitud es anterior al cambio y no trae precio: recházela para que el usuario de creación digite el precio y la vuelva a enviar.', 422);
                // (2026-11-26) si el producto aún no está en el contrato se aprueba solo el precio: la línea entra a la Maestra Tarifaria cuando
                // el contrato lo incluya (_sol_incluir_aprobadas, al validar)
                $sugR = nt_sugerencia($pdo, (string) $datos['cod_auf'], (string) $datos['cum_facturar'], (string) ($datos['cod_mutual'] ?? ''));
                if (($fueraR = nt_fuera_de_contrato($sugR, (string) $datos['contrato'])) !== null) {
                    $datos['_solo_precio'] = true; $datos['_fuera_contrato'] = $fueraR;
                    $resultado = ['solo_precio' => true, 'motivo' => $fueraR];
                    break;
                }
                $resultado = nt_guardar($pdo, ['id' => 0, 'cod_auf' => $datos['cod_auf'], 'cum_facturar' => $datos['cum_facturar'], 'cum' => $datos['cum'] ?? $datos['cum_facturar'],
                    'cod_mutual' => $datos['cod_mutual'] ?? '', 'iva' => $datos['iva'] ?? 0, 'laboratorio_codigo' => _sol_laboratorio_codigo($pdo, $datos),
                    'lineas' => [['contrato' => $datos['contrato'], 'precio_venta' => $datos['precio_venta'], 'calculo' => $datos['calculo'] ?? null]]], $usuarioId);
            }
            break;
        default:
            throw new ErrorApi('Tipo de aprobación desconocido.', 422);
    }
    $pdo->prepare('UPDATE proc_aprobacion SET estado = ?, resuelto_por = ?, resuelto_en = ?, motivo = ?, datos = ? WHERE id = ?')
        ->execute([$aprobar ? 'APROBADA' : 'RECHAZADA', $usuarioId, ahora(), mb_substr(trim($motivo), 0, 500) ?: null, json_encode($datos, JSON_UNESCAPED_UNICODE), $aprobacionId]);
    auditar($usuarioId, $aprobar ? 'APROBACION_APROBAR' : 'APROBACION_RECHAZAR', 'proc_aprobacion', $aprobacionId, null, ['tipo' => $a['tipo'], 'clave' => $a['clave'], 'datos' => $datos, 'motivo' => $motivo]);
    // las solicitudes con productos afectados se revalidan
    $lotes = $pdo->prepare("SELECT DISTINCT i.lote_id FROM proc_lote_item i JOIN proc_lote l ON l.id = i.lote_id WHERE l.estado IN ('BORRADOR', 'VALIDADA')
                             AND (i.id = ? OR UPPER(i.codigo_generico_audifarma) = ? OR UPPER(i.laboratorio) = ? OR UPPER(i.cum) = ?)");
    $lotes->execute([$a['lote_item_id'], _u($datos['cod_gen_audifarma'] ?? $datos['cod_auf'] ?? ''), _u($datos['nombre'] ?? ''), _u($datos['cum_facturar'] ?? '')]);
    $afectados = array_map('intval', $lotes->fetchAll(PDO::FETCH_COLUMN));
    if (!$revalidar) return ['aprobada' => $aprobar, 'resultado' => $resultado, 'lotes' => $afectados]; // en bloque: se revalida al final
    foreach ($afectados as $l) sol_validar($pdo, $l, $usuarioId); // también al rechazar: el producto muestra el motivo
    return ['aprobada' => $aprobar, 'resultado' => $resultado];
}

/**
 * Revierte un rechazo y aprueba (pedido del usuario, 2026-12-18): p.ej. un COD GEN rechazado «por duplicado» que el Administrador revisa
 * y está correcto. La última aprobación de ese tipo y clave debe estar RECHAZADA; vuelve a PENDIENTE y se aprueba con el mismo
 * camino de siempre (sol_resolver: activa el COD GEN, quita el rechazo y revalida las solicitudes). El rechazo anterior queda en auditoría.
 */
function sol_revertir_rechazo(PDO $pdo, string $tipo, string $clave, string $motivo, int $usuarioId): array {
    if (!in_array($tipo, ['MOLECULA', 'LABORATORIO', 'PRESENTACION'], true)) throw new ErrorApi('Solo se revierte el rechazo de un COD GEN, laboratorio o presentación.', 422);
    $motivo = trim($motivo);
    if ($motivo === '') throw new ErrorApi('Escriba por qué se revierte el rechazo (queda en auditoría).', 422);
    $a = _sol_ultima($pdo, $tipo, _u($clave));
    if (!$a || $a['estado'] !== 'RECHAZADA') {
        // (2026-12-21) el registro quedó RECHAZADO en el catálogo pero no hay una aprobación rechazada con su clave actual (p.ej. al COD GEN
        // le cambiaron el código después del rechazo: 4598 → 4598M). Se aprueba directo en el catálogo y queda en auditoría.
        [$tabla, $col] = ['MOLECULA' => ['cat_molecula', 'cod_gen_audifarma'], 'LABORATORIO' => ['cat_laboratorio', 'nombre'],
            'PRESENTACION' => ['cat_presentacion', 'presentacion_agrupada']][$tipo];
        $st = $pdo->prepare("SELECT * FROM $tabla WHERE UPPER(TRIM($col)) = ?");
        $st->execute([_u($clave)]);
        $r = $st->fetch();
        if (!$r || $r['aprobacion'] !== 'RECHAZADO') throw new ErrorApi('No hay un rechazo vigente para revertir.', 409);
        $pdo->prepare("UPDATE $tabla SET aprobacion = NULL, activo = 1 WHERE id = ?")->execute([$r['id']]);
        auditar($usuarioId, 'APROBACION_REVERTIR', $tabla, (int) $r['id'], ['aprobacion' => 'RECHAZADO', 'activo' => (int) $r['activo']],
            ['aprobacion' => 'APROBADO', 'activo' => 1, 'motivo' => $motivo, 'tipo' => $tipo, 'clave' => $r[$col]]);
        $lotes = $pdo->prepare("SELECT DISTINCT i.lote_id FROM proc_lote_item i JOIN proc_lote l ON l.id = i.lote_id WHERE l.estado IN ('BORRADOR', 'VALIDADA')
                                 AND (UPPER(i.codigo_generico_audifarma) = ? OR UPPER(i.laboratorio) = ?)");
        $lotes->execute([_u($clave), _u($clave)]);
        foreach ($lotes->fetchAll(PDO::FETCH_COLUMN) as $l) sol_validar($pdo, (int) $l, $usuarioId);
        return ['aprobada' => true, 'resultado' => null];
    }
    $pdo->prepare("UPDATE proc_aprobacion SET estado = 'PENDIENTE' WHERE id = ?")->execute([$a['id']]);
    auditar($usuarioId, 'APROBACION_REVERTIR', 'proc_aprobacion', (int) $a['id'],
        ['estado' => 'RECHAZADA', 'motivo' => $a['motivo'], 'resuelto_por' => $a['resuelto_por'], 'resuelto_en' => $a['resuelto_en']],
        ['estado' => 'APROBADA', 'motivo' => $motivo, 'tipo' => $tipo, 'clave' => $a['clave']]);
    return sol_resolver($pdo, (int) $a['id'], true, [], mb_substr('Rechazo revertido: ' . $motivo, 0, 500), $usuarioId);
}

/**
 * Aprobación en bloque de la clasificación técnica (pedido del usuario, 2026-12-11: los COD GEN completados por planilla quedan pendientes
 * y el químico farmacéutico los aprueba juntos). Solo el tipo CLASIF_TECNICA; las solicitudes afectadas se revalidan una vez al final.
 */
function sol_resolver_bloque(PDO $pdo, array $ids, bool $aprobar, string $motivo, int $usuarioId): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) throw new ErrorApi('Seleccione al menos una aprobación.', 422);
    $st = $pdo->prepare('SELECT tipo, estado FROM proc_aprobacion WHERE id = ?');
    $lotes = []; $n = 0;
    foreach ($ids as $id) {
        $st->execute([$id]); $a = $st->fetch();
        if (!$a || $a['estado'] !== 'PENDIENTE') continue;
        if ($a['tipo'] !== 'CLASIF_TECNICA') throw new ErrorApi('La aprobación en bloque es solo para la clasificación técnica del COD GEN.', 422);
        $r = sol_resolver($pdo, $id, $aprobar, [], $motivo, $usuarioId, false);
        foreach ($r['lotes'] as $l) $lotes[$l] = true;
        $n++;
    }
    foreach (array_keys($lotes) as $l) sol_validar($pdo, $l, $usuarioId);
    return ['resueltas' => $n, 'aprobada' => $aprobar];
}


// ------------------------------------------------------------------------------------------- aprobación masiva de la clasificación técnica
/**
 * Plantilla de aprobación masiva de la clasificación técnica (pedido del usuario, 2026-12-11: con miles de COD GEN cargados por planilla no se
 * aprueba uno por uno). Una fila por aprobación pendiente; el químico farmacéutico diligencia DECISION (APROBAR / RECHAZAR) y el motivo.
 */
const CLASIF_EXCEL_ENC = ['ID APROBACION', 'COD GEN', 'DESCRIPCION', 'TIPO 714/799', 'TIPOS DE RIESGOS DM', 'GESTION BODEGA O SAF', 'CANTIDAD TOPE', 'RIESGO DM ANTES', 'GESTION ANTES',
    'CANTIDAD TOPE ANTES', 'SOLICITADO POR', 'FECHA SOLICITUD', 'DECISION', 'MOTIVO RECHAZO', 'RIESGO DM CORRECTO', 'GESTION CORRECTA', 'CANTIDAD TOPE CORRECTA'];

function clasif_plantilla(PDO $pdo, string $destino): string {
    require_once __DIR__ . '/xlsx_writer.php';
    $st = $pdo->query("SELECT a.id, a.clave, a.datos, a.solicitado_en, u.nombre FROM proc_aprobacion a LEFT JOIN seg_usuario u ON u.id = a.solicitado_por
                        WHERE a.tipo = 'CLASIF_TECNICA' AND a.estado = 'PENDIENTE' ORDER BY a.id");
    $filas = (function () use ($st) {
        foreach ($st as $a) {
            $d = json_decode((string) $a['datos'], true) ?: [];
            yield [(string) $a['id'], (string) $a['clave'], $d['descripcion_general'] ?? null, $d['tipo_producto'] ?? null, $d['riesgo_dm'] ?? null, $d['gestion_bodega'] ?? null,
                $d['cantidad_tope'] ?? null, $d['_antes']['riesgo_dm'] ?? null, $d['_antes']['gestion_bodega'] ?? null, $d['_antes']['cantidad_tope'] ?? null,
                $a['nombre'], substr((string) $a['solicitado_en'], 0, 16), null, null, null, null, null];
        }
    })();
    $instr = [['Aprobación masiva de la clasificación técnica del COD GEN (tipo de riesgo DM, gestión Bodega o SAF y cantidad tope).'],
        ['1. En la hoja APROBACIONES, columna DECISION: escriba APROBAR o RECHAZAR. Deje vacía la fila que no quiera resolver todavía.'],
        ['2. Si rechaza, escriba el MOTIVO RECHAZO y el valor que debe ir en RIESGO DM CORRECTO, GESTION CORRECTA y/o CANTIDAD TOPE CORRECTA (solo números).'],
        ['   La corrección queda en el COD GEN ya aprobada y la creación sigue con ella (no se devuelve al usuario de creación). La columna vacía queda como está.'],
        ['3. No cambie las demás columnas. Si una clasificación cambió después de descargar la plantilla, esa fila sale con error: descargue otra.'],
        ['4. Cárguela en Aprobaciones → «Cargar plantilla»: primero se muestra la vista previa y luego se aplica todo junto.']];
    XlsxWriter::guardar($destino, [['nombre' => 'APROBACIONES', 'encabezados' => CLASIF_EXCEL_ENC, 'filas' => $filas],
        ['nombre' => 'INSTRUCCIONES', 'encabezados' => ['INSTRUCCIONES'], 'filas' => $instr]]);
    return 'APROBACION_CLASIFICACION_TECNICA_' . date('Ymd') . '.xlsx';
}

/** Lee la plantilla diligenciada: vista previa (aprobar, rechazar, errores) y, con $aplicar, resuelve todo junto y revalida una vez al final. */
function clasif_procesar_excel(PDO $pdo, string $ruta, string $nombre, int $usuarioId, bool $aplicar): array {
    require_once __DIR__ . '/xlsx_reader.php';
    try { $x = new XlsxReader($ruta); } catch (Throwable) { throw new ErrorApi('El archivo no se pudo abrir como Excel (.xlsx).', 422); }
    $hoja = in_array('APROBACIONES', $x->hojas(), true) ? 'APROBACIONES' : $x->hojas()[0];
    $enc = fn($v) => strtr(mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $v))), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
    $mapa = null; $filas = [];
    foreach ($x->filas($hoja) as $num => $celdas) {
        if ($mapa === null) { $mapa = []; foreach ($celdas as $l => $v) $mapa[$enc($v)] = $l; continue; }
        $v = fn($k) => trim((string) ($celdas[$mapa[$k] ?? ''] ?? ''));
        if ($v('ID APROBACION') === '' && $v('DECISION') === '') continue;
        $filas[$num] = ['id' => $v('ID APROBACION'), 'cod' => mb_strtoupper($v('COD GEN')), 'decision' => $enc($v('DECISION')), 'motivo' => $v('MOTIVO RECHAZO'),
            'riesgo' => mb_strtoupper($v('TIPOS DE RIESGOS DM')), 'gestion' => mb_strtoupper($v('GESTION BODEGA O SAF')),
            'tope' => isset($mapa['CANTIDAD TOPE']) ? preg_replace('/\.0+$/', '', $v('CANTIDAD TOPE')) : null, // null = plantilla anterior, sin la columna
            // corrección del químico al rechazar (2026-12-18): solo las columnas diligenciadas
            'correccion' => array_filter(['riesgo_dm' => $v('RIESGO DM CORRECTO'), 'gestion_bodega' => $v('GESTION CORRECTA'), 'cantidad_tope' => $v('CANTIDAD TOPE CORRECTA')], fn($x) => $x !== '')];
    }
    if ($mapa === null || !isset($mapa['ID APROBACION'], $mapa['DECISION'])) throw new ErrorApi('Use la plantilla de aprobación descargada (faltan las columnas ID APROBACION o DECISION).', 422);
    $st = $pdo->prepare('SELECT * FROM proc_aprobacion WHERE id = ?');
    $errores = []; $aprobar = []; $rechazar = []; $sinDecision = 0; $vistos = [];
    $err = function (int $fila, string $cod, string $motivo) use (&$errores) { if (count($errores) < 500) $errores[] = ['fila' => $fila, 'cod' => $cod, 'motivo' => $motivo]; };
    foreach ($filas as $num => $f) {
        $dec = match (true) { in_array($f['decision'], ['APROBAR', 'APROBADO', 'APROBADA', 'SI', 'A'], true) => 'A', in_array($f['decision'], ['RECHAZAR', 'RECHAZADO', 'RECHAZADA', 'NO', 'R'], true) => 'R',
            $f['decision'] === '' => '', default => '?' };
        if ($dec === '') { $sinDecision++; continue; }
        if ($dec === '?') { $err($num, $f['cod'], "DECISION «{$f['decision']}» no válida: use APROBAR o RECHAZAR"); continue; }
        $id = (int) preg_replace('/\.0+$/', '', $f['id']);
        if (isset($vistos[$id])) { $err($num, $f['cod'], "La aprobación $id está repetida (fila {$vistos[$id]})"); continue; }
        $vistos[$id] = $num;
        $st->execute([$id]); $a = $st->fetch();
        if (!$a || $a['tipo'] !== 'CLASIF_TECNICA') { $err($num, $f['cod'], 'No es una aprobación de clasificación técnica: use la plantilla descargada'); continue; }
        if (_u($a['clave']) !== $f['cod']) { $err($num, $f['cod'], "El ID $id corresponde al COD GEN {$a['clave']}, no a {$f['cod']}"); continue; }
        if ($a['estado'] !== 'PENDIENTE') { $err($num, $f['cod'], 'Ya fue ' . ($a['estado'] === 'APROBADA' ? 'aprobada' : 'rechazada') . ': quítela o descargue otra plantilla'); continue; }
        $d = json_decode((string) $a['datos'], true) ?: [];
        if ($f['riesgo'] !== mb_strtoupper((string) ($d['riesgo_dm'] ?? '')) || $f['gestion'] !== mb_strtoupper((string) ($d['gestion_bodega'] ?? ''))
            || ($f['tope'] !== null && $f['tope'] !== (string) ($d['cantidad_tope'] ?? ''))) {
            $err($num, $f['cod'], 'La clasificación cambió después de descargar la plantilla (ahora: riesgo DM ' . ($d['riesgo_dm'] ?? '—') . ' · gestión ' . ($d['gestion_bodega'] ?? '—')
                . ' · cantidad tope ' . ($d['cantidad_tope'] ?? '—') . '): descargue otra'); continue;
        }
        if ($dec === 'R' && $f['motivo'] === '') { $err($num, $f['cod'], 'Para rechazar escriba el MOTIVO RECHAZO'); continue; }
        if ($dec === 'R') {
            if (!isset($mapa['RIESGO DM CORRECTO'])) { $err($num, $f['cod'], 'Para rechazar use la plantilla nueva: trae las columnas del valor correcto'); continue; }
            if (!$f['correccion']) { $err($num, $f['cod'], 'Para rechazar escriba el valor que debe ir (RIESGO DM CORRECTO, GESTION CORRECTA o CANTIDAD TOPE CORRECTA)'); continue; }
            $stM = $pdo->prepare('SELECT * FROM cat_molecula WHERE UPPER(cod_gen_audifarma) = ?'); $stM->execute([_u($a['clave'])]);
            try { clasif_correccion($stM->fetch() ?: throw new ErrorApi('El COD GEN ya no existe.', 404), $f['correccion']); }
            catch (ErrorApi $x) { $err($num, $f['cod'], $x->getMessage()); continue; }
        }
        if ($dec === 'A') $aprobar[] = $id; else $rechazar[] = ['id' => $id, 'motivo' => $f['motivo'], 'correccion' => $f['correccion']];
    }
    $resultado = ['archivo' => $nombre, 'resumen' => ['filas' => count($filas), 'aprobar' => count($aprobar), 'rechazar' => count($rechazar), 'sin_decision' => $sinDecision, 'errores' => count($errores)],
        'errores' => $errores, 'aplicado' => false];
    if (!$aplicar) return $resultado;
    if ($errores) throw new ErrorApi('La plantilla tiene errores: corríjalos y vuelva a cargarla. No se aplicó nada.', 422);
    if (!$aprobar && !$rechazar) throw new ErrorApi('No hay decisiones para aplicar (DECISION vacía en todas las filas).', 422);
    $lotes = [];
    foreach ($aprobar as $id) foreach (sol_resolver($pdo, $id, true, [], '', $usuarioId, false)['lotes'] as $l) $lotes[$l] = true;
    foreach ($rechazar as $r) foreach (sol_resolver($pdo, $r['id'], false, $r['correccion'], $r['motivo'], $usuarioId, false)['lotes'] as $l) $lotes[$l] = true;
    foreach (array_keys($lotes) as $l) sol_validar($pdo, $l, $usuarioId);
    auditar($usuarioId, 'CLASIF_EXCEL_CARGUE', 'proc_aprobacion', null, null, ['archivo' => $nombre, 'hash' => hash_file('sha256', $ruta), 'aprobadas' => count($aprobar), 'rechazadas' => count($rechazar)]);
    $resultado['aplicado'] = true;
    return $resultado;
}

// ------------------------------------------------------------------------------------------- listas y exportación
/** Opciones del formulario del producto (de los catálogos): lo que no se digita libre. */
function sol_listas(PDO $pdo): array {
    $lista = function (string $l) use ($pdo) {
        $st = $pdo->prepare('SELECT valor FROM cat_lista_valor WHERE lista = ? AND activo = 1 ORDER BY orden, valor');
        $st->execute([$l]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    };
    $rips = [];
    foreach ($pdo->query('SELECT tabla, codigo, nombre FROM cat_rips WHERE habilitado = 1 ORDER BY nombre') as $r) $rips[$r['tabla']][] = [$r['codigo'], "{$r['nombre']} ({$r['codigo']})"];
    return [
        'iva' => $pdo->query('SELECT etiqueta_iva FROM cat_grupo_impositivo WHERE activo = 1 ORDER BY codigo')->fetchAll(PDO::FETCH_COLUMN),
        'tipo_medicamento' => $lista('TIPO_MEDICAMENTO'),
        'estado_invima' => $lista('ESTADO_INVIMA'),
        'envase' => $lista('ENVASE'),
        'laboratorios' => $pdo->query('SELECT nombre FROM cat_laboratorio WHERE activo = 1 ORDER BY nombre')->fetchAll(PDO::FETCH_COLUMN),
        // nombre => código: el formulario de creación muestra el código del laboratorio elegido (2026-12-18)
        'laboratorios_codigo' => $pdo->query('SELECT nombre, codigo FROM cat_laboratorio WHERE activo = 1 ORDER BY nombre')->fetchAll(PDO::FETCH_KEY_PAIR),
        'presentaciones' => $pdo->query('SELECT presentacion_agrupada FROM cat_presentacion WHERE activo = 1')->fetchAll(PDO::FETCH_COLUMN),
        'rips' => $rips,
        'molecula' => molecula_sugerencias($pdo),
    ];
}

/** Excel con los productos de la solicitud, su estado y por qué (para corregir). */
function sol_exportar(PDO $pdo, int $loteId, string $destino, bool $soloErrores): string {
    $d = sol_detalle($pdo, $loteId);
    $enc = ['FILA', 'ESTADO', ...array_map(fn($x) => $x[0], array_values(SOL_CAMPOS)), 'DESCRIPCION GENERICA', 'CODIGO PRODUCTO COMPLETO', 'SUBPLANES', 'LINEA MAESTRA TARIFARIA', 'PRECIO', 'OBSERVACIONES'];
    $filas = (function () use ($d, $soloErrores) {
        foreach ($d['productos'] as $p) {
            if ($soloErrores && $p['resultado'] === 'VALIDADO') continue;
            yield [$p['fila'], $p['resultado'], ...array_map(fn($k) => $p[$k], array_keys(SOL_CAMPOS)), $p['calculado']['descripcion_generica'] ?? null,
                   $p['codigo_producto_completo'], implode(' + ', $p['calculado']['subplanes'] ?? []), $p['calculado']['contrato_nt'] ?? null, $p['calculado']['precio'] ?? null,
                   implode(' · ', array_map(fn($r) => "{$r['regla_codigo']}: {$r['campo']} = {$r['valor_encontrado']}" . ($r['accion'] ? " → {$r['accion']}" : ''), $p['resultados']))];
        }
    })();
    XlsxWriter::guardar($destino, [['nombre' => 'SOLICITUD', 'encabezados' => $enc, 'filas' => $filas]]);
    return "SOLICITUD $loteId - " . ($soloErrores ? 'A CORREGIR' : 'PRODUCTOS') . ' - ' . date('Ymd') . '.xlsx';
}

// ------------------------------------------------------------------------------- carga masiva (fase 6.9)
/** Encabezados aceptados además del nombre de SOL_CAMPOS (variantes del Excel FORMATO). */
const SOL_ALIAS = ['CONCENTRACION RIPS' => 'concentracion_rips', 'CODIGO GENERICO' => 'codigo_generico_audifarma', 'COD AUF' => 'codigo_generico_audifarma'];

/** Plantilla Excel para cargar varios productos: hoja FORMATO (las 17 columnas digitadas), INSTRUCCIONES y LISTAS. */
function sol_plantilla(PDO $pdo, string $destino): string {
    $l = sol_listas($pdo);
    $ayuda = [
        'codigo_generico_audifarma' => 'COD AUF del catálogo COD GEN. Si no existe, el producto queda pendiente de aprobación (se diligencia en el formulario)',
        'iva' => 'SIN IVA o CON IVA', 'cum' => 'CUM (expediente-consecutivo). Insumos: su código. NO APLICA / VITAL NO DISPONIBLE / PREPARADO MAGISTRAL',
        'codigo_cum_auxiliar' => 'Si existe colocarlo; si no: NO APLICA / VITAL NO DISPONIBLE / PREPARADO MAGISTRAL',
        'registro_sanitario' => 'Vacío = se toma de INVIMA por el CUM', 'codigo_ium' => 'Vacío = se toma de la Maestra Mutual; si no existe: NO APLICA',
        'nombre_comercial' => 'Vacío = se toma de la Maestra Mutual', 'laboratorio' => 'Nombre como en el catálogo Laboratorios (hoja LISTAS). Si no existe queda pendiente de aprobación',
        'codigo_atc' => 'Vacío = se toma de la Maestra Mutual; si no existe: NO APLICA', 'tipo_medicamento' => 'Hoja LISTAS',
        'fecha_reg_invima' => 'Fecha (AAAA-MM-DD o fecha de Excel). Vacío = vencimiento del registro en INVIMA. Obligatoria en insumos',
        'estado_invima' => 'Vacío = estado del registro en INVIMA', 'presentacion_1' => 'Envase (hoja LISTAS): CAJA, FRASCO…',
        'unidad_presentacion' => 'Número entero: CAJA X 30 → 30', 'forma_farmaceutica_rips' => 'Código TABLA-FFM o «NOMBRE-CODIGO» como en el Excel',
        'concentracion_rips' => 'Código TABLA-UMM o «NOMBRE-CODIGO»', 'unidad_medida_rips' => 'Código TABLA-UPR o «NOMBRE-CODIGO»',
    ];
    $instr = [];
    foreach (SOL_CAMPOS as $k => [$enc, $oblig]) $instr[] = [$enc, $oblig ? 'SI' : ($k === 'fecha_reg_invima' ? 'En insumos' : 'NO'), $ayuda[$k] ?? ''];
    $instr[] = ['', '', ''];
    $instr[] = ['Cómo se carga', '', 'Una fila por producto desde la fila 2. También sirve la hoja FORMATO del Excel CREAR ITEMS (encabezados en cualquiera de las primeras filas; las demás columnas se ignoran).'];
    $instr[] = ['', '', 'Antes de guardar se muestra la vista previa con el resultado de la validación de cada fila. Los productos quedan en «Crear productos»; los que tengan error se corrigen allí.'];
    $listas = ['IVA' => $l['iva'], 'TIPO DE MEDICAMENTO' => $l['tipo_medicamento'], 'ESTADO INVIMA' => $l['estado_invima'], 'PRESENTACION 1' => $l['envase'],
               'LABORATORIO' => $l['laboratorios'], 'FORMA FARMACEUTICA RIPS' => array_map(fn($x) => $x[1], $l['rips']['FFM'] ?? []),
               'CONCENTRACION MEDICAMENTO RIPS' => array_map(fn($x) => $x[1], $l['rips']['UMM'] ?? []), 'UNIDAD MEDIDA RIPS' => array_map(fn($x) => $x[1], $l['rips']['UPR'] ?? [])];
    $max = max(array_map('count', $listas));
    $filasListas = [];
    for ($i = 0; $i < $max; $i++) $filasListas[] = array_map(fn($v) => $v[$i] ?? null, array_values($listas));
    XlsxWriter::guardar($destino, [
        ['nombre' => 'FORMATO', 'encabezados' => array_map(fn($x) => $x[0], array_values(SOL_CAMPOS)), 'filas' => []],
        ['nombre' => 'INSTRUCCIONES', 'encabezados' => ['COLUMNA', 'OBLIGATORIA', 'CÓMO DILIGENCIARLA'], 'filas' => $instr],
        ['nombre' => 'LISTAS', 'encabezados' => array_keys($listas), 'filas' => $filasListas],
    ]);
    return 'PLANTILLA CREAR PRODUCTOS.xlsx';
}

/**
 * Carga varios productos desde Excel (la plantilla o la hoja FORMATO del Excel actual). Cada fila se guarda y se
 * valida igual que con el formulario (las celdas vacías de INVIMA y códigos se llenan solas). Vista previa: todo
 * ocurre dentro de una transacción que se deshace; al aplicar se repite y se confirma.
 * Filas que no se pueden leer (fecha o número inválido) o que ya están en la lista se informan y no se cargan.
 */
function sol_importar(PDO $pdo, string $ruta, string $nombre, int $usuarioId, bool $aplicar): array {
    require_once __DIR__ . '/xlsx_reader.php';
    $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'xlsm'], true)) throw new ErrorApi('Use un archivo de Excel (.xlsx).', 422);
    $x = new XlsxReader($ruta);
    $norm = fn($s) => trim(preg_replace('/\s+/u', ' ', strtr(mb_strtoupper((string) $s), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U'])));
    $porEnc = [];
    foreach (SOL_CAMPOS as $k => [$enc]) $porEnc[$norm($enc)] = $k;
    $porEnc += SOL_ALIAS;
    // hoja: FORMATO primero; si no, la primera que tenga el encabezado CODIGO GENERICO AUDIFARMA
    $hojas = $x->hojas();
    usort($hojas, fn($a, $b) => (int) ($norm($b) === 'FORMATO') <=> (int) ($norm($a) === 'FORMATO'));
    $hoja = null; $cols = []; $filaEnc = null;
    foreach ($hojas as $h) {
        foreach ($x->filas($h) as $num => $f) {
            $c = [];
            foreach ($f as $col => $v) if (isset($porEnc[$norm($v)])) $c[$porEnc[$norm($v)]] ??= $col;
            if (isset($c['codigo_generico_audifarma']) && count($c) >= 5) { $hoja = $h; $cols = $c; $filaEnc = $num; break 2; }
            if ($num >= 30) break;
        }
    }
    if (!$hoja) throw new ErrorApi('No se encontró la hoja con los encabezados (CODIGO GENERICO AUDIFARMA, CUM, LABORATORIO…). Use la plantilla.', 422);
    $faltan = array_values(array_map(fn($k) => SOL_CAMPOS[$k][0], array_diff(array_keys(SOL_CAMPOS), array_keys($cols))));

    $pdo->beginTransaction();
    try {
        $lote = sol_abierta($pdo, $usuarioId);
        $ya = [];
        foreach ($pdo->query('SELECT UPPER(codigo_generico_audifarma) AS e, UPPER(cum) AS c FROM proc_lote_item WHERE lote_id = ' . $lote) as $r) $ya["{$r['e']}|{$r['c']}"] = true;
        $nuevos = []; $omitidas = [];
        foreach ($x->filas($hoja) as $num => $f) {
            if ($num <= $filaEnc) continue;
            $d = [];
            foreach ($cols as $k => $col) $d[$k] = isset($f[$col]) ? trim((string) $f[$col]) : '';
            if (implode('', $d) === '') continue;
            if ($d['codigo_generico_audifarma'] === '') { $omitidas[] = ['fila' => $num, 'motivo' => 'Sin CODIGO GENERICO AUDIFARMA']; continue; }
            foreach (['codigo_generico_audifarma', 'cum', 'unidad_presentacion'] as $k) if (isset($d[$k])) $d[$k] = codigo_excel($d[$k]);
            if (($d['fecha_reg_invima'] ?? '') !== '') {
                $fv = $d['fecha_reg_invima'];
                if (is_numeric($fv)) $d['fecha_reg_invima'] = XlsxReader::fechaSerial($fv);
                elseif (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $fv, $m)) $d['fecha_reg_invima'] = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            }
            $clave = _u($d['codigo_generico_audifarma']) . '|' . _u($d['cum'] ?? '');
            if (isset($ya[$clave])) { $omitidas[] = ['fila' => $num, 'motivo' => "Ya está en la lista por crear (COD AUF {$d['codigo_generico_audifarma']}, CUM {$d['cum']})"]; continue; }
            // celdas vacías: se llenan como en el formulario (INVIMA y Maestra Mutual)
            $auto = sol_autocompletar($pdo, $d['codigo_generico_audifarma'], $d['cum'] ?? '');
            $inv = $auto['invima']; $mu = $auto['mutual'];
            $llenar = function (string $k, $v) use (&$d) { if (($d[$k] ?? '') === '' && $v !== null && $v !== '') $d[$k] = (string) $v; };
            if ($inv) {
                $llenar('registro_sanitario', $inv['registro_sanitario']);
                $llenar('estado_invima', $inv['estado_registro'] !== null ? mb_convert_case((string) $inv['estado_registro'], MB_CASE_TITLE) : null);
                $llenar('fecha_reg_invima', $inv['fecha_vencimiento'] ? substr((string) $inv['fecha_vencimiento'], 0, 10) : null);
            }
            if ($mu) { $llenar('codigo_ium', $mu['codigo_ium']); $llenar('codigo_atc', $mu['codigo_atc']); $llenar('nombre_comercial', $mu['nombre_comercial']); }
            try {
                $sp = 'imp' . $num;
                $pdo->exec("SAVEPOINT $sp");
                $id = sol_item_guardar($pdo, $lote, $d, $usuarioId);
                $pdo->exec("RELEASE SAVEPOINT $sp");
            } catch (ErrorApi $e) {
                $pdo->exec("ROLLBACK TO SAVEPOINT $sp");
                $omitidas[] = ['fila' => $num, 'motivo' => $e->getMessage()];
                continue;
            }
            $ya[$clave] = true;
            $nuevos[$id] = $num;
        }
        $resultados = [];
        if ($nuevos) {
            sol_validar($pdo, $lote, $usuarioId);
            $marcas = implode(',', array_keys($nuevos));
            $reg = [];
            foreach ($pdo->query("SELECT lote_item_id, regla_codigo, severidad, campo, valor_encontrado, accion FROM proc_resultado WHERE lote_item_id IN ($marcas) ORDER BY id") as $r) $reg[$r['lote_item_id']][] = $r;
            foreach ($pdo->query("SELECT id, codigo_generico_audifarma, cum, laboratorio, codigo_producto_completo, contrato_medicar, resultado FROM proc_lote_item WHERE id IN ($marcas)") as $r) {
                $resultados[] = ['fila_excel' => $nuevos[$r['id']], 'cod_auf' => $r['codigo_generico_audifarma'], 'cum' => $r['cum'], 'laboratorio' => $r['laboratorio'],
                    'codigo' => $r['codigo_producto_completo'], 'subplanes' => $r['contrato_medicar'], 'resultado' => $r['resultado'],
                    'motivos' => array_map(fn($m) => "{$m['regla_codigo']}: " . ($m['campo'] ? "{$m['campo']} = " : '') . ($m['valor_encontrado'] ?? '') . ($m['accion'] ? " → {$m['accion']}" : ''), $reg[$r['id']] ?? [])];
            }
            usort($resultados, fn($a, $b) => $a['fila_excel'] <=> $b['fila_excel']);
        }
        $cuenta = array_count_values(array_column($resultados, 'resultado'));
        $resumen = ['hoja' => $hoja, 'fila_encabezado' => $filaEnc, 'columnas_faltantes' => $faltan, 'filas' => count($resultados) + count($omitidas),
            'cargados' => count($resultados), 'validados' => $cuenta['VALIDADO'] ?? 0, 'con_alerta' => $cuenta['CON ALERTA'] ?? 0, 'con_error' => $cuenta['ERROR'] ?? 0,
            'omitidas' => count($omitidas)];
        if ($aplicar) {
            if (!$resultados) throw new ErrorApi('No hay filas para cargar.', 422);
            auditar($usuarioId, 'SOLICITUD_IMPORTAR', 'proc_lote', $lote, null, ['archivo' => $nombre, 'hash' => hash_file('sha256', $ruta)] + $resumen);
            $pdo->commit();
        } else {
            $pdo->rollBack();
        }
        return ['resumen' => $resumen, 'productos' => $resultados, 'omitidas' => $omitidas, 'aplicado' => $aplicar];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
