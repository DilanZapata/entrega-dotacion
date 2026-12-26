<?php
require_once __DIR__ . '/_lib.php';

$method = $_SERVER['REQUEST_METHOD'];
$solicitudes = read_json_file('solicitudes.json');

if ($method === 'GET') {
    // Consulta pública puntual: una cédula en un periodo (usada por el formulario de entrega/resumen).
    if (isset($_GET['cedula']) && isset($_GET['periodo_id'])) {
        foreach ($solicitudes as $s) {
            if ($s['cedula'] === $_GET['cedula'] && $s['periodo_id'] === $_GET['periodo_id']) {
                json_response($s);
            }
        }
        json_response(null);
    }
    // Listados completos: solo administración.
    require_admin();
    if (isset($_GET['periodo_id'])) {
        $filtradas = array_values(array_filter($solicitudes, fn($s) => $s['periodo_id'] === $_GET['periodo_id']));
        json_response($filtradas);
    }
    json_response($solicitudes);
}

if ($method === 'POST') {
    $input = read_body();
    $cedula = trim($input['cedula'] ?? '');
    $periodoId = trim($input['periodo_id'] ?? '');
    $items = $input['items'] ?? [];

    if ($cedula === '' || $periodoId === '' || empty($items)) {
        json_error('Faltan datos obligatorios (cedula, periodo_id o items).');
    }

    $indice = -1;
    foreach ($solicitudes as $k => $s) {
        if ($s['cedula'] === $cedula && $s['periodo_id'] === $periodoId) {
            $indice = $k;
            break;
        }
    }

    $registro = [
        'id' => $indice !== -1 ? $solicitudes[$indice]['id'] : uuid_v4(),
        'periodo_id' => $periodoId,
        'cedula' => $cedula,
        'nombre' => $input['nombre'] ?? '',
        'cargo' => $input['cargo'] ?? '',
        'genero' => $input['genero'] ?? 'N/A',
        'items' => $items,
        'fecha_solicitud' => date('Y-m-d H:i:s'),
        'estado' => $indice !== -1 ? ($solicitudes[$indice]['estado'] ?? 'pendiente') : 'pendiente',
    ];

    if ($indice !== -1) {
        $solicitudes[$indice] = $registro;
    } else {
        $solicitudes[] = $registro;
    }

    write_json_file('solicitudes.json', $solicitudes);
    json_response(['status' => 'success', 'solicitud' => $registro]);
}

require_admin();

// Edición desde administración: crea o corrige la solicitud de una persona en un periodo.
if ($method === 'PUT') {
    $input = read_body();
    $cedula = trim((string)($input['cedula'] ?? ''));
    $periodoId = trim((string)($input['periodo_id'] ?? ''));
    if ($cedula === '' || $periodoId === '') json_error('Faltan la cédula o el periodo.');

    $periodoExiste = false;
    foreach (read_json_file('periodos.json') as $p) {
        if ($p['id'] === $periodoId) { $periodoExiste = true; break; }
    }
    if (!$periodoExiste) json_error('El periodo ya no existe. Recarga la página.', 404);

    $items = [];
    foreach ((array)($input['items'] ?? []) as $n => $it) {
        $descripcion = trim((string)($it['descripcion'] ?? ''));
        $categoria = trim((string)($it['categoria'] ?? ''));
        $talla = trim((string)($it['talla'] ?? ''));
        $cantidad = filter_var($it['cantidad'] ?? null, FILTER_VALIDATE_INT);
        if ($descripcion === '' && $talla === '') continue; // fila vacía
        $fila = $n + 1;
        if ($descripcion === '') json_error("Falta la prenda en la fila {$fila}.");
        if ($categoria === '') json_error("Falta la categoría de \"{$descripcion}\".");
        if ($talla === '') json_error("Falta la talla de \"{$descripcion}\".");
        if ($cantidad === false || $cantidad < 1 || $cantidad > 99) json_error("La cantidad de \"{$descripcion}\" debe ser un número entre 1 y 99.");
        $items[] = ['categoria' => $categoria, 'descripcion' => $descripcion, 'talla' => $talla, 'cantidad' => $cantidad];
    }
    if (!$items) json_error('Agrega al menos una prenda.');

    $indice = -1;
    foreach ($solicitudes as $k => $s) {
        if ($s['cedula'] === $cedula && $s['periodo_id'] === $periodoId) { $indice = $k; break; }
    }

    $ahora = date('Y-m-d H:i:s');
    if ($indice !== -1) {
        $registro = $solicitudes[$indice];
        $registro['items'] = $items;
        $registro['editada_admin'] = $ahora;
        $solicitudes[$indice] = $registro;
    } else {
        $empleado = null;
        foreach (read_json_file('empleados.json') as $e) {
            if ($e['cedula'] === $cedula) { $empleado = $e; break; }
        }
        if (!$empleado) json_error('El empleado ya no existe. Recarga la página.', 404);
        $registro = [
            'id' => uuid_v4(),
            'periodo_id' => $periodoId,
            'cedula' => $cedula,
            'nombre' => $empleado['nombre'],
            'cargo' => $empleado['cargo'],
            'genero' => $empleado['genero'] ?? 'N/A',
            'items' => $items,
            'fecha_solicitud' => $ahora,
            'estado' => 'pendiente',
            'registrada_admin' => true,
        ];
        $solicitudes[] = $registro;
    }

    write_json_file('solicitudes.json', $solicitudes);
    json_response(['status' => 'success', 'solicitud' => $registro]);
}

if ($method === 'DELETE') {
    $input = read_body();
    $id = $input['id'] ?? ($_GET['id'] ?? '');
    if ($id === '') json_error('Falta el identificador de la solicitud.');

    $filtered = array_values(array_filter($solicitudes, fn($s) => $s['id'] !== $id));
    if (count($filtered) === count($solicitudes)) json_error('Solicitud no encontrada.', 404);

    write_json_file('solicitudes.json', $filtered);
    json_response(['status' => 'success']);
}

json_error('Método no soportado.', 405);
