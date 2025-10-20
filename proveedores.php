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

// Función para hacer peticiones a Supabase
function supabaseRequest($method, $endpoint, $data = null) {
    global $supabase_config;
    
    $url = $supabase_config['url'] . '/rest/v1/' . $endpoint;
    
    $headers = [
        'Content-Type: application/json',
        'apikey: ' . $supabase_config['key'],
        'Authorization: Bearer ' . $supabase_config['key'],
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
    $error = curl_error($ch);
    curl_close($ch);
    
    return [
        'success' => ($httpCode >= 200 && $httpCode < 300),
        'data' => json_decode($response, true),
        'code' => $httpCode,
        'error' => $error
    ];
}

// Función para obtener el ID de Supabase basado en el teléfono (campo único)
function getSupabaseIdByTelefono($telefono) {
    $result = supabaseRequest('GET', 'proveedores', ['telefono' => 'eq.' . $telefono]);
    
    if ($result['success'] && !empty($result['data'])) {
        return $result['data'][0]['id'];
    }
    return null;
}

// Función para sincronizar con Supabase
function syncToSupabase($action, $table, $data, $mysql_id = null) {
    try {
        $result = null;
        
        switch ($action) {
            case 'INSERT':
                $result = supabaseRequest('POST', $table, $data);
                break;
            case 'UPDATE':
                // Para UPDATE, buscar el ID en Supabase usando el teléfono como identificador único
                if (isset($data['telefono'])) {
                    $supabase_id = getSupabaseIdByTelefono($data['telefono']);
                    if ($supabase_id) {
                        $result = supabaseRequest('PATCH', $table . '?id=eq.' . $supabase_id, $data);
                    } else {
                        error_log("No se encontró el proveedor en Supabase con teléfono: " . $data['telefono']);
                        return false;
                    }
                }
                break;
            case 'DELETE':
                // Para DELETE, buscar el ID en Supabase usando el teléfono
                if (isset($data['telefono'])) {
                    $supabase_id = getSupabaseIdByTelefono($data['telefono']);
                    if ($supabase_id) {
                        $result = supabaseRequest('DELETE', $table . '?id=eq.' . $supabase_id);
                    } else {
                        error_log("No se encontró el proveedor en Supabase con teléfono: " . $data['telefono']);
                        return false;
                    }
                }
                break;
        }
        
        if ($result && !$result['success']) {
            error_log("Supabase Error: " . json_encode($result));
            return false;
        }
        
        return $result ? $result['success'] : false;
    } catch (Exception $e) {
        error_log("Supabase Sync Exception: " . $e->getMessage());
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
    sendResponse(false, "No se pudo conectar a la base de datos MySQL");
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    
    if ($method == 'GET') {
        $action = $_GET['action'] ?? '';
        
        if ($action == 'listar') {
            $filtro = $_GET['filtro'] ?? '';
            $whereConditions = [];
            $params = [];
            
            // Procesar filtros
            if ($filtro) {
                $filtros = explode('|', $filtro);
                foreach ($filtros as $filtroItem) {
                    list($tipo, $valor) = explode(':', $filtroItem, 2);
                    
                    if ($tipo == 'busqueda' && $valor) {
                        $whereConditions[] = "(empresa LIKE ? OR contacto LIKE ? OR telefono LIKE ?)";
                        $params[] = "%$valor%";
                        $params[] = "%$valor%";
                        $params[] = "%$valor%";
                    } elseif ($tipo == 'categoria' && $valor) {
                        $whereConditions[] = "categoria = ?";
                        $params[] = $valor;
                    }
                }
            }
            
            // Construir consulta
            $sql = "SELECT * FROM proveedores";
            if (!empty($whereConditions)) {
                $sql .= " WHERE " . implode(" AND ", $whereConditions);
            }
            $sql .= " ORDER BY empresa ASC";
            
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $proveedores = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            sendResponse(true, "Proveedores cargados", ['proveedores' => $proveedores]);
            
        } elseif ($action == 'obtener') {
            $id = $_GET['id'] ?? '';
            
            if (!$id) {
                sendResponse(false, "ID requerido");
            }
            
            $stmt = $db->prepare("SELECT * FROM proveedores WHERE id = ?");
            $stmt->execute([$id]);
            $proveedor = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($proveedor) {
                sendResponse(true, "Proveedor encontrado", ['proveedor' => $proveedor]);
            } else {
                sendResponse(false, "Proveedor no encontrado");
            }
        } else {
            sendResponse(false, "Acción no válida");
        }
    }
    
    if ($method == 'POST') {
        $input = json_decode(file_get_contents("php://input"), true);
        
        if (!$input) {
            sendResponse(false, "No se recibieron datos válidos");
        }
        
        $action = $input['action'] ?? '';
        $sync_supabase = isset($input['sync_supabase']) ? (bool)$input['sync_supabase'] : true;
        
        switch ($action) {
            case 'agregar':
                // Validar campos requeridos
                $required = ['empresa', 'contacto', 'telefono', 'categoria'];
                foreach ($required as $field) {
                    if (!isset($input[$field]) || $input[$field] === '') {
                        sendResponse(false, "El campo '$field' es requerido");
                    }
                }
                
                $empresa = $input['empresa'];
                $contacto = $input['contacto'];
                $telefono = $input['telefono'];
                $categoria = $input['categoria'];
                
                // Verificar si la empresa ya existe
                $check = $db->prepare("SELECT id FROM proveedores WHERE empresa = ?");
                $check->execute([$empresa]);
                if ($check->fetch()) {
                    sendResponse(false, "Ya existe un proveedor con esta empresa: $empresa");
                }
                
                // Verificar si el teléfono ya existe
                $checkTel = $db->prepare("SELECT id FROM proveedores WHERE telefono = ?");
                $checkTel->execute([$telefono]);
                if ($checkTel->fetch()) {
                    sendResponse(false, "Ya existe un proveedor con este teléfono: $telefono");
                }
                
                // Insertar en MySQL
                $stmt = $db->prepare("INSERT INTO proveedores (empresa, contacto, telefono, categoria) VALUES (?, ?, ?, ?)");
                
                if ($stmt->execute([$empresa, $contacto, $telefono, $categoria])) {
                    $proveedorId = $db->lastInsertId();
                    
                    $messages = ["Proveedor agregado correctamente en MySQL"];
                    
                    // Sincronizar con Supabase
                    if ($sync_supabase) {
                        $proveedorData = [
                            'empresa' => $empresa,
                            'contacto' => $contacto,
                            'telefono' => $telefono,
                            'categoria' => $categoria,
                            'created_at' => date('c')
                        ];
                        
                        if (syncToSupabase('INSERT', 'proveedores', $proveedorData)) {
                            $messages[] = "Sincronizado correctamente con Supabase";
                        } else {
                            $messages[] = "Error al sincronizar con Supabase (pero se guardó en MySQL)";
                        }
                    }
                    
                    sendResponse(true, implode(". ", $messages), ['id' => $proveedorId]);
                } else {
                    $error = $stmt->errorInfo();
                    sendResponse(false, "Error al agregar proveedor en MySQL: " . $error[2]);
                }
                break;
                
            case 'editar':
                $id = $input['id'] ?? '';
                $empresa = $input['empresa'] ?? '';
                $contacto = $input['contacto'] ?? '';
                $telefono = $input['telefono'] ?? '';
                $categoria = $input['categoria'] ?? '';
                
                if (!$id) {
                    sendResponse(false, "ID requerido");
                }
                
                // Validar campos requeridos
                $required = ['empresa', 'contacto', 'telefono', 'categoria'];
                foreach ($required as $field) {
                    if (!isset($input[$field]) || $input[$field] === '') {
                        sendResponse(false, "El campo '$field' es requerido");
                    }
                }
                
                // Obtener el teléfono actual para la sincronización
                $stmtCurrent = $db->prepare("SELECT telefono FROM proveedores WHERE id = ?");
                $stmtCurrent->execute([$id]);
                $currentData = $stmtCurrent->fetch(PDO::FETCH_ASSOC);
                $old_telefono = $currentData['telefono'];
                
                // Verificar que el proveedor existe
                $check = $db->prepare("SELECT id FROM proveedores WHERE id = ?");
                $check->execute([$id]);
                if (!$check->fetch()) {
                    sendResponse(false, "No se encontró el proveedor");
                }
                
                // Verificar si la empresa ya existe (excluyendo el actual)
                $checkEmpresa = $db->prepare("SELECT id FROM proveedores WHERE empresa = ? AND id != ?");
                $checkEmpresa->execute([$empresa, $id]);
                if ($checkEmpresa->fetch()) {
                    sendResponse(false, "Ya existe otro proveedor con esta empresa: $empresa");
                }
                
                // Verificar si el teléfono ya existe (excluyendo el actual)
                $checkTelefono = $db->prepare("SELECT id FROM proveedores WHERE telefono = ? AND id != ?");
                $checkTelefono->execute([$telefono, $id]);
                if ($checkTelefono->fetch()) {
                    sendResponse(false, "Ya existe otro proveedor con este teléfono: $telefono");
                }
                
                // Actualizar en MySQL
                $stmt = $db->prepare("UPDATE proveedores SET empresa = ?, contacto = ?, telefono = ?, categoria = ? WHERE id = ?");
                
                if ($stmt->execute([$empresa, $contacto, $telefono, $categoria, $id])) {
                    $messages = ["Proveedor actualizado correctamente en MySQL"];
                    
                    // Sincronizar con Supabase - USANDO EL TELÉFONO COMO IDENTIFICADOR
                    if ($sync_supabase) {
                        $proveedorData = [
                            'empresa' => $empresa,
                            'contacto' => $contacto,
                            'telefono' => $telefono,
                            'categoria' => $categoria
                        ];
                        
                        // Usar el teléfono anterior para encontrar el registro en Supabase
                        if (syncToSupabase('UPDATE', 'proveedores', $proveedorData, $old_telefono)) {
                            $messages[] = "Actualizado correctamente en Supabase";
                        } else {
                            $messages[] = "Error al actualizar en Supabase (pero se actualizó en MySQL)";
                        }
                    }
                    
                    sendResponse(true, implode(". ", $messages));
                } else {
                    $error = $stmt->errorInfo();
                    sendResponse(false, "Error al actualizar proveedor: " . $error[2]);
                }
                break;
                
            case 'eliminar':
                $id = $input['id'] ?? '';
                if (!$id) {
                    sendResponse(false, "ID requerido");
                }
                
                // Verificar que el proveedor existe y obtener el teléfono
                $check = $db->prepare("SELECT id, empresa, telefono FROM proveedores WHERE id = ?");
                $check->execute([$id]);
                $proveedor = $check->fetch(PDO::FETCH_ASSOC);
                
                if (!$proveedor) {
                    sendResponse(false, "No se encontró el proveedor");
                }
                
                $telefono = $proveedor['telefono'];
                
                // Eliminar de MySQL
                $stmt = $db->prepare("DELETE FROM proveedores WHERE id = ?");
                
                if ($stmt->execute([$id])) {
                    $messages = ["Proveedor eliminado correctamente de MySQL"];
                    
                    // Sincronizar con Supabase - USANDO EL TELÉFONO COMO IDENTIFICADOR
                    if ($sync_supabase) {
                        if (syncToSupabase('DELETE', 'proveedores', ['telefono' => $telefono])) {
                            $messages[] = "Eliminado correctamente de Supabase";
                        } else {
                            $messages[] = "Error al eliminar de Supabase (pero se eliminó de MySQL)";
                        }
                    }
                    
                    sendResponse(true, implode(". ", $messages));
                } else {
                    $error = $stmt->errorInfo();
                    sendResponse(false, "Error al eliminar proveedor: " . $error[2]);
                }
                break;
                
            default:
                sendResponse(false, "Acción no válida");
        }
    }
    
} catch (Exception $e) {
    sendResponse(false, 'Error: ' . $e->getMessage());
}
?>