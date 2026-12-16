<?php
// Muestra el acta firmada de una entrega. Solo administración.
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_actas.php';

require_admin();

$entrega = null;
foreach (read_json_file('entregas.json') as $e) {
    if ($e['id'] === ($_GET['id'] ?? '')) { $entrega = $e; break; }
}
if (!$entrega || empty($entrega['acta_firmada']['archivo'])) json_error('Esta entrega no tiene un acta firmada.', 404);

$ruta = ACTAS_DIR . '/' . basename($entrega['acta_firmada']['archivo']);
if (!is_file($ruta)) json_error('El archivo del acta no está en el servidor.', 404);

$ext = pathinfo($ruta, PATHINFO_EXTENSION);
$mimes = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];
$nombre = preg_replace('/[^A-Za-z0-9_-]+/', '_', 'Acta_firmada_' . $entrega['cedula'] . '_' . $entrega['periodo_id']);

header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
header('Content-Disposition: inline; filename="' . $nombre . '.' . $ext . '"');
header('Content-Length: ' . filesize($ruta));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($ruta);
