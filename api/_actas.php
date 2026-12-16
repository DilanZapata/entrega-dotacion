<?php
// Actas de entrega de dotación ya firmadas (escaneo o foto) que se adjuntan a cada entrega.

define('ACTAS_DIR', __DIR__ . '/../uploads/actas_firmadas');

// Crea la carpeta (y su bloqueo de acceso directo) si no existe. En Docker, un volumen creado
// antes de esta función no trae la carpeta nueva, por eso no basta con incluirla en la imagen.
function actas_preparar_carpeta(): void {
    if (!is_dir(ACTAS_DIR) && !@mkdir(ACTAS_DIR, 0775, true)) {
        json_error('No se pudo crear la carpeta uploads/actas_firmadas/. Verifica los permisos de escritura de uploads/.', 500);
    }
    $htaccess = ACTAS_DIR . '/.htaccess';
    if (!file_exists($htaccess)) @file_put_contents($htaccess, "Require all denied\n");
}

// Valida y guarda el archivo recibido en $_FILES['archivo']. Devuelve el nombre con el que quedó.
function acta_guardar_archivo(string $entregaId): string {
    $f = $_FILES['archivo'] ?? null;
    $error = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        json_error('El archivo es demasiado grande. El máximo es ' . ini_get('upload_max_filesize') . '.', 413);
    }
    if ($error !== UPLOAD_ERR_OK) json_error('No se recibió el archivo. Intenta de nuevo.');

    // El tipo se decide por el contenido real del archivo, no por su extensión.
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $extensiones = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    if (!isset($extensiones[$mime])) json_error('El archivo no es válido. Usa PDF, JPG o PNG.');

    actas_preparar_carpeta();
    $nombre = 'acta_' . $entregaId . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.' . $extensiones[$mime];
    if (!move_uploaded_file($f['tmp_name'], ACTAS_DIR . '/' . $nombre)) {
        json_error('No se pudo guardar el archivo. Verifica los permisos de escritura de uploads/actas_firmadas/.', 500);
    }
    return $nombre;
}

function acta_borrar_archivo(?array $acta): void {
    if (empty($acta['archivo'])) return;
    $ruta = ACTAS_DIR . '/' . basename($acta['archivo']);
    if (is_file($ruta)) @unlink($ruta);
}
