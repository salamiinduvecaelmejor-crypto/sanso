<?php
header('Content-Type: application/json; charset=utf-8');

$host = 'localhost';
$user = 'root';
$pass = '';
$db   = 'sanso';

// PIN de acceso para trabajadores
$PIN_TRABAJADOR = '293112';

// Número de WhatsApp del negocio (formato internacional: código país + número, sin + ni espacios)
$WHATSAPP_NEGOCIO = '18090000000';

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode(['error' => 'Conexión fallida a la base de datos']);
    exit;
}
$conn->set_charset('utf8mb4');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

function leerJson(): array {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    $cached = is_array($data) ? $data : [];
    return $cached;
}

function obtenerPinEnviado(array $bodyData = []): string {
    if (!empty($bodyData['_pin'])) {
        return trim((string) $bodyData['_pin']);
    }
    if (!empty($_SERVER['HTTP_X_PIN_TRABAJADOR'])) {
        return trim((string) $_SERVER['HTTP_X_PIN_TRABAJADOR']);
    }
    if (function_exists('getallheaders')) {
        $headers = array_change_key_case(getallheaders(), CASE_LOWER);
        if (!empty($headers['x-pin-trabajador'])) {
            return trim((string) $headers['x-pin-trabajador']);
        }
    }
    return '';
}

function exigirPinTrabajador(string $pinCorrecto, array $bodyData = []): void {
    $pinEnviado = obtenerPinEnviado($bodyData);
    if ($pinEnviado === '' || !hash_equals($pinCorrecto, $pinEnviado)) {
        http_response_code(401);
        echo json_encode(['error' => 'PIN de trabajador inválido o faltante', 'auth_required' => true]);
        exit;
    }
}

// Leer inventario (público para catálogo y panel)
if ($method === 'GET' && $action === 'leer') {
    $q    = trim($_GET['q'] ?? '');
    $bajo = isset($_GET['bajo']) && $_GET['bajo'] === '1';

    $sql = "SELECT id, nombre, stock, precio, descripcion FROM inventario WHERE 1=1";
    $types = '';
    $params = [];

    if ($q !== '') {
        $sql .= " AND (nombre LIKE ? OR descripcion LIKE ?)";
        $like = "%{$q}%";
        $types .= 'ss';
        $params[] = $like;
        $params[] = $like;
    }

    if ($bajo) {
        $sql .= " AND stock <= 5";
    }

    $sql .= " ORDER BY id DESC";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['error' => 'Error al preparar consulta']);
        exit;
    }

    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();
    $result = $stmt->get_result();
    $inventario = [];

    while ($row = $result->fetch_assoc()) {
        $row['id']     = (int) $row['id'];
        $row['stock']  = (int) $row['stock'];
        $row['precio'] = (float) $row['precio'];
        $inventario[]  = $row;
    }

    echo json_encode($inventario);
    $stmt->close();
    $conn->close();
    exit;
}

// Crear pedido desde el catálogo de clientes (público)
if ($method === 'POST' && $action === 'crear_pedido') {
    $data      = leerJson();
    $nombre    = trim($data['nombre_completo'] ?? '');
    $telefono  = trim($data['numero'] ?? '');
    $correo    = trim($data['correo'] ?? '');
    $direccion = trim($data['direccion'] ?? '');
    $fechaEnt  = trim($data['fecha_entrega'] ?? '');
    $items     = is_array($data['items'] ?? null) ? $data['items'] : [];

    if ($nombre === '' || $telefono === '' || $correo === '' || $direccion === '' || $fechaEnt === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Completa nombre completo, número, correo, dirección y fecha de entrega']);
        exit;
    }

    if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['error' => 'Ingresa un correo electrónico válido']);
        exit;
    }

    if (count($items) === 0) {
        http_response_code(400);
        echo json_encode(['error' => 'El carrito está vacío']);
        exit;
    }

    $itemsLimpios = [];
    $total = 0.0;

    foreach ($items as $item) {
        $idProd   = isset($item['id']) ? (int) $item['id'] : 0;
        $cant     = isset($item['cantidad']) ? max(1, (int) $item['cantidad']) : 1;
        $nomProd  = trim($item['nombre'] ?? 'Artículo');
        $precioUn = isset($item['precio']) ? max(0, (float) $item['precio']) : 0.0;
        $subtotal = round($precioUn * $cant, 2);
        $total   += $subtotal;

        $itemsLimpios[] = [
            'id'       => $idProd,
            'nombre'   => $nomProd,
            'cantidad' => $cant,
            'precio'   => $precioUn,
            'subtotal' => $subtotal
        ];
    }

    $total = round($total, 2);
    $itemsJson = json_encode($itemsLimpios, JSON_UNESCAPED_UNICODE);

    $stmt = $conn->prepare(
        "INSERT INTO pedidos (cliente_nombre, cliente_telefono, cliente_correo, cliente_direccion, fecha_entrega, items_json, total, estado)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'Pendiente')"
    );
    $stmt->bind_param("ssssssd", $nombre, $telefono, $correo, $direccion, $fechaEnt, $itemsJson, $total);
    $ok = $stmt->execute();

    echo json_encode([
        'ok'               => $ok,
        'pedido_id'        => $ok ? $conn->insert_id : null,
        'total'            => $total,
        'whatsapp_numero'  => $WHATSAPP_NEGOCIO,
        'error'            => $ok ? null : $stmt->error
    ]);
    $stmt->close();
    $conn->close();
    exit;
}

// Leer pedidos para trabajadores (requiere PIN)
if ($method === 'GET' && $action === 'leer_pedidos') {
    $pinHeaders = [];
    if (!empty($_GET['pin'])) {
        $pinHeaders['_pin'] = trim((string) $_GET['pin']);
    }
    exigirPinTrabajador($PIN_TRABAJADOR, $pinHeaders);

    $sql = "SELECT id, cliente_nombre, cliente_telefono, cliente_correo, cliente_direccion, fecha_entrega, items_json, total, estado, creado_en
            FROM pedidos ORDER BY id DESC";
    $result = $conn->query($sql);
    $pedidos = [];

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $row['id']    = (int) $row['id'];
            $row['total'] = (float) $row['total'];
            $decodedItems = json_decode($row['items_json'], true);
            $row['items'] = is_array($decodedItems) ? $decodedItems : [];
            unset($row['items_json']);
            $pedidos[] = $row;
        }
    }

    echo json_encode($pedidos);
    $conn->close();
    exit;
}

// Exigir PIN en cualquier petición POST de inventario o gestión de pedidos
if ($method === 'POST') {
    exigirPinTrabajador($PIN_TRABAJADOR, leerJson());
}

// Actualizar estado de un pedido (Pendiente / Preparando / Entregado / Cancelado)
if ($method === 'POST' && $action === 'estado_pedido') {
    $data   = leerJson();
    $id     = isset($data['id']) ? (int) $data['id'] : 0;
    $estado = trim($data['estado'] ?? '');
    $permitidos = ['Pendiente', 'Preparando', 'Entregado', 'Cancelado'];

    if ($id <= 0 || !in_array($estado, $permitidos, true)) {
        http_response_code(400);
        echo json_encode(['error' => 'ID o estado de pedido inválido']);
        exit;
    }

    $stmt = $conn->prepare("UPDATE pedidos SET estado = ? WHERE id = ?");
    $stmt->bind_param("si", $estado, $id);
    $ok = $stmt->execute();

    echo json_encode([
        'ok'    => $ok,
        'error' => $ok ? null : $stmt->error
    ]);
    $stmt->close();
    $conn->close();
    exit;
}

// Crear artículo
if ($method === 'POST' && $action === 'crear') {
    $data   = leerJson();
    $nombre = trim($data['nombre'] ?? '');
    $stock  = isset($data['stock']) ? max(0, (int) $data['stock']) : 0;
    $precio = isset($data['precio']) ? max(0, (float) $data['precio']) : 0.0;
    $desc   = trim($data['descripcion'] ?? '');

    if ($nombre === '') {
        http_response_code(400);
        echo json_encode(['error' => 'El nombre es obligatorio']);
        exit;
    }

    $stmt = $conn->prepare("INSERT INTO inventario (nombre, stock, precio, descripcion) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("sids", $nombre, $stock, $precio, $desc);
    $ok = $stmt->execute();

    echo json_encode([
        'ok'    => $ok,
        'id'    => $ok ? $conn->insert_id : null,
        'error' => $ok ? null : $stmt->error
    ]);
    $stmt->close();
    $conn->close();
    exit;
}

// Actualizar artículo completo
if ($method === 'POST' && $action === 'actualizar') {
    $data   = leerJson();
    $id     = isset($data['id']) ? (int) $data['id'] : 0;
    $nombre = trim($data['nombre'] ?? '');
    $stock  = isset($data['stock']) ? max(0, (int) $data['stock']) : 0;
    $precio = isset($data['precio']) ? max(0, (float) $data['precio']) : 0.0;
    $desc   = trim($data['descripcion'] ?? '');

    if ($id <= 0 || $nombre === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Datos inválidos para actualizar']);
        exit;
    }

    $stmt = $conn->prepare("UPDATE inventario SET nombre = ?, stock = ?, precio = ?, descripcion = ? WHERE id = ?");
    $stmt->bind_param("sidsi", $nombre, $stock, $precio, $desc, $id);
    $ok = $stmt->execute();

    echo json_encode([
        'ok'    => $ok,
        'error' => $ok ? null : $stmt->error
    ]);
    $stmt->close();
    $conn->close();
    exit;
}

// Ajuste rápido de stock (+1 / -1 o cualquier delta)
if ($method === 'POST' && $action === 'ajustar_stock') {
    $data  = leerJson();
    $id    = isset($data['id']) ? (int) $data['id'] : 0;
    $delta = isset($data['delta']) ? (int) $data['delta'] : 0;

    if ($id <= 0 || $delta === 0) {
        http_response_code(400);
        echo json_encode(['error' => 'ID o delta inválido']);
        exit;
    }

    $stmt = $conn->prepare("UPDATE inventario SET stock = GREATEST(0, stock + ?) WHERE id = ?");
    $stmt->bind_param("ii", $delta, $id);
    $ok = $stmt->execute();

    $stockActual = null;
    if ($ok) {
        $check = $conn->prepare("SELECT stock FROM inventario WHERE id = ?");
        $check->bind_param("i", $id);
        $check->execute();
        $res = $check->get_result()->fetch_assoc();
        $stockActual = $res ? (int) $res['stock'] : null;
        $check->close();
    }

    echo json_encode([
        'ok'    => $ok,
        'stock' => $stockActual,
        'error' => $ok ? null : $stmt->error
    ]);
    $stmt->close();
    $conn->close();
    exit;
}

// Eliminar artículo
if ($method === 'POST' && $action === 'eliminar') {
    $data = leerJson();
    $id   = isset($data['id']) ? (int) $data['id'] : 0;

    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'ID inválido']);
        exit;
    }

    $stmt = $conn->prepare("DELETE FROM inventario WHERE id = ?");
    $stmt->bind_param("i", $id);
    $ok = $stmt->execute();

    echo json_encode([
        'ok'    => $ok,
        'error' => $ok ? null : $stmt->error
    ]);
    $stmt->close();
    $conn->close();
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Acción no válida']);
$conn->close();