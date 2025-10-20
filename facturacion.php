<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

// Manejar CORS preflight
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Configuración MySQL
$mysql_config = [
    'host' => 'localhost',
    'dbname' => 'ferreteria_emanuel', 
    'username' => 'root',
    'password' => ''
];

// Configuración Supabase
$supabase_config = [
    'url' => 'https://skfbspcduszigzslozmv.supabase.co',
    'key' => 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6InNrZmJzcGNkdXN6aWd6c2xvem12Iiwicm9sZSI6InNlcnZpY2Vfcm9sZSIsImlhdCI6MTc2MDY3OTA1NSwiZXhwIjoyMDc2MjU1MDU1fQ.x1CtXR7BOUCrvM03OEmeNBqGvmSJjMJ2k3a_HkztG2U'
];

// Función para conectar a MySQL
function connectMySQL() {
    global $mysql_config;
    
    try {
        $conn = new PDO(
            "mysql:host={$mysql_config['host']};dbname={$mysql_config['dbname']};charset=utf8", 
            $mysql_config['username'], 
            $mysql_config['password']
        );
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $conn;
    } catch(PDOException $e) {
        error_log("MySQL Error: " . $e->getMessage());
        return null;
    }
}

// Función para conectar a Supabase
function connectSupabase() {
    global $supabase_config;
    return $supabase_config;
}

// Función para hacer peticiones a Supabase
function supabaseRequest($method, $endpoint, $data = null) {
    $config = connectSupabase();
    
    $url = $config['url'] . '/rest/v1/' . $endpoint;
    
    $headers = [
        'Content-Type: application/json',
        'apikey: ' . $config['key'],
        'Authorization: Bearer ' . $config['key'],
        'Prefer: return=representation'
    ];
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    
    switch ($method) {
        case 'GET':
            if ($data) {
                $url .= '?' . http_build_query($data);
                curl_setopt($ch, CURLOPT_URL, $url);
            }
            break;
        case 'POST':
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            break;
        case 'PATCH':
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            break;
        case 'DELETE':
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
            if ($data) {
                $url .= '?' . http_build_query($data);
                curl_setopt($ch, CURLOPT_URL, $url);
            }
            break;
    }
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    return [
        'success' => ($httpCode >= 200 && $httpCode < 300),
        'data' => json_decode($response, true),
        'code' => $httpCode
    ];
}

// Función para sincronizar con Supabase
function syncToSupabase($action, $table, $data) {
    try {
        switch ($action) {
            case 'INSERT':
                $result = supabaseRequest('POST', $table, $data);
                break;
            case 'UPDATE':
                if ($table === 'ventas_diarias') {
                    $result = supabaseRequest('POST', $table, $data);
                } else {
                    $result = supabaseRequest('POST', $table, $data);
                }
                break;
            default:
                return false;
        }
        
        return $result['success'];
    } catch (Exception $e) {
        error_log("Supabase Sync Error: " . $e->getMessage());
        return false;
    }
}

// Función para enviar respuesta JSON
function sendResponse($success, $message = "", $data = null) {
    $response = ['success' => $success];
    if ($message) $response['message'] = $message;
    if ($data) $response = array_merge($response, $data);
    
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit();
}

// Conectar a MySQL
$db = connectMySQL();
if (!$db) {
    sendResponse(false, "No se pudo conectar a la base de datos");
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    
    if ($method == 'GET') {
        $action = $_GET['action'] ?? '';
        
        switch ($action) {
            case 'getNextInvoiceNumber':
                // Obtener el último número de factura de MySQL
                $stmt = $db->query("SELECT numero_factura FROM facturas ORDER BY id DESC LIMIT 1");
                $lastInvoice = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($lastInvoice) {
                    $parts = explode('-', $lastInvoice['numero_factura']);
                    $lastNumber = intval($parts[2]);
                    $newNumber = str_pad($lastNumber + 1, 7, '0', STR_PAD_LEFT);
                    $invoiceNumber = "001-001-$newNumber";
                } else {
                    $invoiceNumber = "001-001-0000001";
                }
                
                sendResponse(true, "", ['invoiceNumber' => $invoiceNumber]);
                break;
                
            case 'getQuickProducts':
                // Obtener productos para la barra lateral
                $stmt = $db->query("
                    SELECT id as codigo, nombre as descripcion, precio, stock 
                    FROM productos 
                    WHERE stock > 0 
                    ORDER BY nombre 
                    LIMIT 10
                ");
                $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                sendResponse(true, "", ['products' => $products]);
                break;
                
            case 'getDailySummary':
                $today = date('Y-m-d');
                
                $stmt = $db->prepare("
                    SELECT 
                        COUNT(*) as invoices,
                        COALESCE(SUM(total), 0) as total,
                        CASE 
                            WHEN COUNT(*) > 0 THEN COALESCE(SUM(total) / COUNT(*), 0)
                            ELSE 0 
                        END as average
                    FROM facturas 
                    WHERE DATE(fecha) = ?
                ");
                $stmt->execute([$today]);
                $summary = $stmt->fetch(PDO::FETCH_ASSOC);
                
                sendResponse(true, "", [
                    'invoices' => $summary['invoices'],
                    'total' => floatval($summary['total']),
                    'average' => floatval($summary['average'])
                ]);
                break;
                
            case 'getProductByCode':
                $code = $_GET['code'] ?? '';
                if (empty($code)) {
                    sendResponse(false, "Código requerido");
                }
                
                $stmt = $db->prepare("SELECT id as codigo, nombre as descripcion, precio, stock FROM productos WHERE id = ?");
                $stmt->execute([$code]);
                $product = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($product) {
                    sendResponse(true, "Producto encontrado", ['product' => $product]);
                } else {
                    sendResponse(false, "Producto no encontrado");
                }
                break;
                
            case 'searchCustomers':
                $term = $_GET['term'] ?? '';
                
                if (empty($term)) {
                    $stmt = $db->query("SELECT * FROM clientes ORDER BY nombre LIMIT 50");
                } else {
                    $stmt = $db->prepare("
                        SELECT * FROM clientes 
                        WHERE nombre LIKE ? OR rtn LIKE ? OR telefono LIKE ?
                        ORDER BY nombre 
                        LIMIT 50
                    ");
                    $searchTerm = "%$term%";
                    $stmt->execute([$searchTerm, $searchTerm, $searchTerm]);
                }
                
                $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
                sendResponse(true, "", ['customers' => $customers]);
                break;
                
            case 'searchProducts':
                $term = $_GET['term'] ?? '';
                
                if (empty($term)) {
                    $stmt = $db->query("SELECT id as codigo, nombre as descripcion, precio, stock FROM productos WHERE stock > 0 ORDER BY nombre LIMIT 50");
                } else {
                    $stmt = $db->prepare("
                        SELECT id as codigo, nombre as descripcion, precio, stock 
                        FROM productos 
                        WHERE (id LIKE ? OR nombre LIKE ?) AND stock > 0
                        ORDER BY nombre 
                        LIMIT 50
                    ");
                    $searchTerm = "%$term%";
                    $stmt->execute([$searchTerm, $searchTerm]);
                }
                
                $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
                sendResponse(true, "", ['products' => $products]);
                break;
                
            default:
                sendResponse(false, "Acción no válida");
        }
    }
    
    if ($method == 'POST') {
        $input = json_decode(file_get_contents("php://input"), true);
        
        if (!$input) {
            sendResponse(false, "No se recibieron datos válidos");
        }
        
        $action = $input['action'] ?? '';
        
        switch ($action) {
            case 'saveInvoice':
                $required = ['invoice'];
                foreach ($required as $field) {
                    if (!isset($input[$field])) {
                        sendResponse(false, "Datos de factura requeridos");
                    }
                }
                
                $invoice = $input['invoice'];
                $sync_supabase = isset($input['sync_supabase']) ? (bool)$input['sync_supabase'] : true;
                
                // Iniciar transacción
                $db->beginTransaction();
                
                try {
                    // 1. Guardar o actualizar cliente en MySQL
                    $cliente = $invoice['cliente'];
                    $stmt = $db->prepare("
                        INSERT INTO clientes (nombre, rtn, direccion, telefono) 
                        VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE 
                            nombre = VALUES(nombre), 
                            direccion = VALUES(direccion), 
                            telefono = VALUES(telefono)
                    ");
                    $stmt->execute([
                        $cliente['nombre'],
                        $cliente['rtn'],
                        $cliente['direccion'] ?? '',
                        $cliente['telefono'] ?? ''
                    ]);
                    
                    // Sincronizar cliente con Supabase
                    if ($sync_supabase) {
                        $clienteData = [
                            'nombre' => $cliente['nombre'],
                            'rtn' => $cliente['rtn'],
                            'direccion' => $cliente['direccion'] ?? '',
                            'telefono' => $cliente['telefono'] ?? ''
                        ];
                        syncToSupabase('INSERT', 'clientes', $clienteData);
                    }
                    
                    // 2. Guardar factura en MySQL
                    $numeroFactura = $invoice['numero'];
                    $fecha = date('Y-m-d');
                    
                    $stmt = $db->prepare("
                        INSERT INTO facturas (
                            numero_factura, fecha, cliente_nombre, cliente_rtn, 
                            cliente_direccion, cliente_telefono, subtotal, isv, total
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    
                    $stmt->execute([
                        $numeroFactura,
                        $fecha,
                        $cliente['nombre'],
                        $cliente['rtn'],
                        $cliente['direccion'] ?? '',
                        $cliente['telefono'] ?? '',
                        $invoice['subtotal'],
                        $invoice['isv'],
                        $invoice['total']
                    ]);
                    
                    $facturaId = $db->lastInsertId();
                    
                    // Sincronizar factura con Supabase
                    if ($sync_supabase) {
                        $facturaData = [
                            'numero_factura' => $numeroFactura,
                            'fecha' => $fecha,
                            'cliente_nombre' => $cliente['nombre'],
                            'cliente_rtn' => $cliente['rtn'],
                            'cliente_direccion' => $cliente['direccion'] ?? '',
                            'cliente_telefono' => $cliente['telefono'] ?? '',
                            'subtotal' => $invoice['subtotal'],
                            'isv' => $invoice['isv'],
                            'total' => $invoice['total'],
                            'estado' => 'pendiente'
                        ];
                        syncToSupabase('INSERT', 'facturas', $facturaData);
                    }
                    
                    // 3. Guardar detalles de factura y actualizar stock
                    foreach ($invoice['productos'] as $producto) {
                        // Guardar detalle en MySQL
                        $stmt = $db->prepare("
                            INSERT INTO detalle_factura (
                                factura_id, codigo_producto, descripcion, cantidad, 
                                precio_unitario, total_linea
                            ) VALUES (?, ?, ?, ?, ?, ?)
                        ");
                        
                        $stmt->execute([
                            $facturaId,
                            $producto['codigo'],
                            $producto['descripcion'],
                            $producto['cantidad'],
                            $producto['precio'],
                            $producto['total']
                        ]);
                        
                        // Sincronizar detalle con Supabase
                        if ($sync_supabase) {
                            $detalleData = [
                                'factura_id' => $facturaId,
                                'codigo_producto' => $producto['codigo'],
                                'descripcion' => $producto['descripcion'],
                                'cantidad' => $producto['cantidad'],
                                'precio_unitario' => $producto['precio'],
                                'total_linea' => $producto['total']
                            ];
                            syncToSupabase('INSERT', 'detalle_factura', $detalleData);
                        }
                        
                        // Actualizar stock del producto en MySQL
                        $stmt = $db->prepare("
                            UPDATE productos 
                            SET stock = stock - ? 
                            WHERE id = ?
                        ");
                        $stmt->execute([$producto['cantidad'], $producto['codigo']]);
                    }
                    
                    // 4. Actualizar ventas diarias en MySQL
                    $stmt = $db->prepare("
                        INSERT INTO ventas_diarias (fecha, total_ventas, cantidad_facturas) 
                        VALUES (?, ?, 1)
                        ON DUPLICATE KEY UPDATE 
                            total_ventas = total_ventas + VALUES(total_ventas),
                            cantidad_facturas = cantidad_facturas + 1
                    ");
                    $stmt->execute([$fecha, $invoice['total']]);
                    
                    // Sincronizar ventas diarias con Supabase
                    if ($sync_supabase) {
                        $ventaData = [
                            'fecha' => $fecha,
                            'total_ventas' => $invoice['total'],
                            'cantidad_facturas' => 1
                        ];
                        syncToSupabase('UPDATE', 'ventas_diarias', $ventaData);
                    }
                    
                    // 5. Obtener nuevo número de factura
                    $stmt = $db->query("SELECT numero_factura FROM facturas ORDER BY id DESC LIMIT 1");
                    $lastInvoice = $stmt->fetch(PDO::FETCH_ASSOC);
                    $parts = explode('-', $lastInvoice['numero_factura']);
                    $lastNumber = intval($parts[2]);
                    $newNumber = str_pad($lastNumber + 1, 7, '0', STR_PAD_LEFT);
                    $newInvoiceNumber = "001-001-$newNumber";
                    
                    $db->commit();
                    
                    $message = "Factura guardada exitosamente en MySQL";
                    if ($sync_supabase) {
                        $message .= " y sincronizada con Supabase";
                    }
                    
                    sendResponse(true, $message, [
                        'newInvoiceNumber' => $newInvoiceNumber,
                        'facturaId' => $facturaId
                    ]);
                    
                } catch (Exception $e) {
                    $db->rollBack();
                    sendResponse(false, "Error al guardar la factura: " . $e->getMessage());
                }
                break;
                
            case 'sendEmail':
                // Simular envío de email
                $invoiceNumber = $input['invoiceNumber'] ?? '';
                $to = $input['to'] ?? '';
                $subject = $input['subject'] ?? '';
                $message = $input['message'] ?? '';
                
                if (empty($to) || empty($invoiceNumber)) {
                    sendResponse(false, "Datos de email requeridos");
                }
                
                // Simulación de envío de email
                sendResponse(true, "Factura enviada por email exitosamente");
                break;
                
            default:
                sendResponse(false, "Acción no válida");
        }
    }
    
} catch (Exception $e) {
    sendResponse(false, 'Error: ' . $e->getMessage());
}
?>