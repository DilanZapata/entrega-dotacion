<?php
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_inventario.php';
require_once __DIR__ . '/_actas.php';

require_admin();

$method = $_SERVER['REQUEST_METHOD'];
$entregas = read_json_file('entregas.json');

if ($method === 'GET') {
    if (isset($_GET['id'])) {
        foreach ($entregas as $e) {
            if ($e['id'] === $_GET['id']) json_response($e);
        }
        json_response(null);
    }
    if (isset($_GET['periodo_id'])) {
        $filtradas = array_values(array_filter($entregas, fn($e) => $e['periodo_id'] === $_GET['periodo_id']));
        json_response($filtradas);
    }
    json_response($entregas);
}

// Adjuntar (o reemplazar) el acta ya firmada de una entrega: multipart/form-data.
if ($method === 'POST' && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') !== false) {
    // Si el archivo supera post_max_size, PHP descarta todo el formulario y $_POST llega vacío.
    if (!$_POST) json_error('El archivo es demasiado grande. El máximo es ' . ini_get('upload_max_filesize') . '.', 413);

    $indice = array_search($_POST['id'] ?? '', array_column($entregas, 'id'), true);
    if ($indice === false) json_error('Entrega no encontrada.', 404);

    $anterior = $entregas[$indice]['acta_firmada'] ?? null;
    $entregas[$indice]['acta_firmada'] = [
        'archivo' => acta_guardar_archivo($entregas[$indice]['id']),
        'fecha' => date('Y-m-d H:i:s'),
    ];
    write_json_file('entregas.json', $entregas);
    acta_borrar_archivo($anterior);
    json_response(['status' => 'success', 'entrega' => $entregas[$indice]]);
}

if ($method === 'POST') {
    $input = read_body();

    // Quitar un acta firmada subida por error.
    if (($input['action'] ?? '') === 'quitar_acta') {
        $indice = array_search($input['id'] ?? '', array_column($entregas, 'id'), true);
        if ($indice === false) json_error('Entrega no encontrada.', 404);
        $anterior = $entregas[$indice]['acta_firmada'] ?? null;
        unset($entregas[$indice]['acta_firmada']);
        write_json_file('entregas.json', $entregas);
        acta_borrar_archivo($anterior);
        json_response(['status' => 'success']);
    }

    $cedula = trim($input['cedula'] ?? '');
    $periodoId = trim($input['periodo_id'] ?? '');
    $items = $input['items_entregados'] ?? [];

    if ($cedula === '' || $periodoId === '' || empty($items)) {
        json_error('Faltan datos obligatorios (cedula, periodo_id o items_entregados).');
    }

    $indice = -1;
    foreach ($entregas as $k => $e) {
        if ($e['cedula'] === $cedula && $e['periodo_id'] === $periodoId) {
            $indice = $k;
            break;
        }
    }

    // Inventario: si se está corrigiendo una entrega previa, primero se reintegra lo que
    // había descontado y luego se descuenta lo nuevo.
    $referencia = 'Entrega a ' . ($input['nombre'] ?? $cedula);
    if ($indice !== -1) {
        inv_reintegrar($entregas[$indice]['inventario_descontado'] ?? [], 'Corrección: ' . $referencia);
    }
    $descontado = inv_descontar($items, $referencia);

    $registro = [
        'id' => $indice !== -1 ? $entregas[$indice]['id'] : uuid_v4(),
        'periodo_id' => $periodoId,
        'solicitud_id' => $input['solicitud_id'] ?? null,
        'cedula' => $cedula,
        'nombre' => $input['nombre'] ?? '',
        'cargo' => $input['cargo'] ?? '',
        'items_entregados' => $items,
        'inventario_descontado' => $descontado,
        'fecha_entrega' => date('Y-m-d H:i:s'),
    ];

    // Al corregir una entrega se conserva el acta firmada, pero queda marcada: lo firmado
    // ya no corresponde a lo que dice el registro.
    if ($indice !== -1 && !empty($entregas[$indice]['acta_firmada'])) {
        $registro['acta_firmada'] = ['desactualizada' => true] + $entregas[$indice]['acta_firmada'];
    }

    if ($indice !== -1) {
        $entregas[$indice] = $registro;
    } else {
        $entregas[] = $registro;
    }
    write_json_file('entregas.json', $entregas);

    // Marcar la solicitud correspondiente (si existe) como entregada.
    $solicitudes = read_json_file('solicitudes.json');
    foreach ($solicitudes as &$s) {
        if ($s['cedula'] === $cedula && $s['periodo_id'] === $periodoId) {
            $s['estado'] = 'entregado';
            break;
        }
    }
    unset($s);
    write_json_file('solicitudes.json', $solicitudes);

    json_response(['status' => 'success', 'entrega' => $registro]);
}

if ($method === 'DELETE') {
    $input = read_body();
    $id = $input['id'] ?? ($_GET['id'] ?? '');
    if ($id === '') json_error('Falta el identificador de la entrega.');

    $objetivo = null;
    foreach ($entregas as $e) {
        if ($e['id'] === $id) { $objetivo = $e; break; }
    }
    if (!$objetivo) json_error('Entrega no encontrada.', 404);

    $filtered = array_values(array_filter($entregas, fn($e) => $e['id'] !== $id));
    write_json_file('entregas.json', $filtered);
    acta_borrar_archivo($objetivo['acta_firmada'] ?? null);
    inv_reintegrar($objetivo['inventario_descontado'] ?? [], 'Entrega eliminada: ' . ($objetivo['nombre'] ?? ''));

    // Revertir el estado de la solicitud asociada a "pendiente".
    $solicitudes = read_json_file('solicitudes.json');
    foreach ($solicitudes as &$s) {
        if ($s['cedula'] === $objetivo['cedula'] && $s['periodo_id'] === $objetivo['periodo_id']) {
            $s['estado'] = 'pendiente';
            break;
        }
    }
    unset($s);
    write_json_file('solicitudes.json', $solicitudes);

    json_response(['status' => 'success']);
}

json_error('Método no soportado.', 405);
