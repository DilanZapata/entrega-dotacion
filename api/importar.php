<?php
// Carga empleados, periodo, solicitudes y catálogo desde un "Informe para Proveedor" en Excel
// generado por este mismo sistema. El archivo se interpreta en el navegador (admin/importar.html).
require_once __DIR__ . '/_lib.php';

require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Método no soportado.', 405);

$input = read_body();
$periodoPedido = is_array($input['periodo'] ?? null) ? $input['periodo'] : [];
$personas = $input['personas'] ?? [];
if (empty($periodoPedido['id']) && trim((string)($periodoPedido['nombre'] ?? '')) === '') json_error('Elige el periodo o escribe el nombre del periodo nuevo.');
if (!is_array($personas) || !$personas) json_error('El archivo no trae solicitudes.');

// ---- Validar todo antes de escribir: o se carga completo o no se carga nada ----
$limpias = [];
foreach ($personas as $n => $p) {
    $cedula = trim((string)($p['cedula'] ?? ''));
    $nombre = trim((string)($p['nombre'] ?? ''));
    $cargo = trim((string)($p['cargo'] ?? ''));
    $fila = $n + 1;
    if (!preg_match('/^\d{4,15}$/', $cedula)) json_error("La persona $fila tiene una cédula no válida.");
    if ($nombre === '' || $cargo === '') json_error("A la persona con cédula $cedula le falta nombre o cargo.");
    if (isset($limpias[$cedula])) json_error("La cédula $cedula está repetida en el archivo.");

    $items = [];
    foreach (($p['items'] ?? []) as $it) {
        $desc = trim((string)($it['descripcion'] ?? ''));
        $cant = (int)($it['cantidad'] ?? 0);
        if ($desc === '' || $cant < 1) json_error("$nombre tiene un item no válido.");
        $items[] = [
            'categoria' => trim((string)($it['categoria'] ?? '')),
            'descripcion' => $desc,
            'talla' => trim((string)($it['talla'] ?? '')),
            'cantidad' => $cant,
        ];
    }
    if (!$items) json_error("$nombre no tiene items.");

    $limpias[$cedula] = [
        'nombre' => $nombre, 'cargo' => $cargo,
        'genero' => strtoupper(trim((string)($p['genero'] ?? ''))) === 'MUJER' ? 'MUJER' : 'HOMBRE',
        'items' => $items,
        'estado' => ($p['estado'] ?? '') === 'entregado' ? 'entregado' : 'pendiente',
    ];
}

$periodos = read_json_file('periodos.json');
$empleados = read_json_file('empleados.json');
$solicitudes = read_json_file('solicitudes.json');
$config = read_json_file('config.json');
$r = ['periodo_creado' => false, 'periodo_nombre' => '', 'empleados_nuevos' => 0, 'empleados_actualizados' => 0,
      'solicitudes_nuevas' => 0, 'solicitudes_reemplazadas' => 0, 'solicitudes_omitidas' => 0, 'tipos_agregados' => 0];

// ---- Periodo: el que eligió el administrador, o uno nuevo ----
$norm = function ($s) {
    $s = preg_replace('/\s+/', ' ', trim((string)$s));
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
};
$periodoId = null;
if (!empty($periodoPedido['id'])) {
    foreach ($periodos as $p) {
        if ($p['id'] === $periodoPedido['id']) { $periodoId = $p['id']; $r['periodo_nombre'] = $p['nombre']; break; }
    }
    if ($periodoId === null) json_error('El periodo elegido ya no existe. Recarga la página.', 404);
} else {
    $nombrePeriodo = trim((string)$periodoPedido['nombre']);
    foreach ($periodos as $p) {
        if ($norm($p['nombre']) === $norm($nombrePeriodo)) json_error("Ya existe un periodo llamado \"{$p['nombre']}\". Elígelo en la lista.");
    }
    $activar = !empty($periodoPedido['activar']);
    if ($activar) {
        foreach ($periodos as &$p) { if ($p['estado'] === 'activo') $p['estado'] = 'cerrado'; }
        unset($p);
    }
    $fecha = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? $v : '';
    $inicio = $fecha($periodoPedido['fecha_inicio'] ?? '');
    $fin = $fecha($periodoPedido['fecha_fin'] ?? '');
    if ($inicio && $fin && $fin < $inicio) json_error('La fecha de fin del periodo es anterior a la de inicio.');
    $periodoId = uuid_v4();
    $periodos[] = [
        'id' => $periodoId, 'nombre' => $nombrePeriodo, 'estado' => $activar ? 'activo' : 'planificado',
        'fecha_inicio' => $inicio,
        'fecha_fin' => $fin,
        'creado' => date('Y-m-d H:i:s'),
    ];
    $r['periodo_creado'] = true;
    $r['periodo_nombre'] = $nombrePeriodo;
}

// ---- Empleados ----
$porCedula = array_flip(array_column($empleados, 'cedula'));
foreach ($limpias as $cedula => $p) {
    $cedula = (string)$cedula;
    $datos = ['nombre' => $p['nombre'], 'cargo' => $p['cargo'], 'genero' => $p['genero']];
    if (!isset($porCedula[$cedula])) {
        $empleados[] = ['cedula' => $cedula] + $datos + ['activo' => true, 'limite_camisas' => null, 'tipo_vinculacion' => 'EMPLEADO'];
        $r['empleados_nuevos']++;
    } elseif (!empty($input['actualizar_empleados'])) {
        $actual = $empleados[$porCedula[$cedula]];
        if (array_intersect_key($actual, $datos) != $datos) {
            $empleados[$porCedula[$cedula]] = array_merge($actual, $datos);
            $r['empleados_actualizados']++;
        }
    }
}

// ---- Solicitudes: las que ya existan en el periodo solo se reemplazan si se pidió ----
$existentes = [];
foreach ($solicitudes as $k => $s) {
    if ($s['periodo_id'] === $periodoId) $existentes[$s['cedula']] = $k;
}
foreach ($limpias as $cedula => $p) {
    $cedula = (string)$cedula;
    $k = $existentes[$cedula] ?? null;
    if ($k !== null && empty($input['reemplazar_solicitudes'])) { $r['solicitudes_omitidas']++; continue; }
    $registro = [
        'id' => $k !== null ? $solicitudes[$k]['id'] : uuid_v4(),
        'periodo_id' => $periodoId, 'cedula' => $cedula, 'nombre' => $p['nombre'], 'cargo' => $p['cargo'],
        'genero' => $p['genero'], 'items' => $p['items'],
        'fecha_solicitud' => date('Y-m-d H:i:s'), 'estado' => $p['estado'], 'importada' => true,
    ];
    if ($k !== null) { $solicitudes[$k] = $registro; $r['solicitudes_reemplazadas']++; }
    else { $solicitudes[] = $registro; $r['solicitudes_nuevas']++; }
}

// ---- Catálogo: tipos de camisa que aparecen en el archivo y faltan para ese cargo ----
$config['relacion_camisas'] = $config['relacion_camisas'] ?? [];
foreach ($limpias as $p) {
    foreach ($p['items'] as $it) {
        if ($it['categoria'] !== 'Camisa') continue;
        $i = array_search($p['cargo'], array_column($config['relacion_camisas'], 'cargo'), true);
        if ($i === false) {
            $config['relacion_camisas'][] = ['cargo' => $p['cargo'], 'tipos' => []];
            $i = count($config['relacion_camisas']) - 1;
        }
        if (!in_array($it['descripcion'], $config['relacion_camisas'][$i]['tipos'], true)) {
            $config['relacion_camisas'][$i]['tipos'][] = $it['descripcion'];
            $r['tipos_agregados']++;
        }
    }
}

write_json_file('periodos.json', $periodos);
write_json_file('empleados.json', $empleados);
write_json_file('config.json', $config);
write_json_file('solicitudes.json', $solicitudes);
json_response(['status' => 'success', 'resultado' => $r]);
