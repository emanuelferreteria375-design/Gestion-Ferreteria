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

// Función para sincronizar con Supabase
function syncToSupabase($action, $table, $data) {
    try {
        $result = null;
        
        switch ($action) {
            case 'INSERT':
                $result = supabaseRequest('POST', $table, $data);
                break;
            case 'UPDATE':
                if (isset($data['id'])) {
                    $result = supabaseRequest('PATCH', $table . '?id=eq.' . $data['id'], $data);
                }
                break;
            case 'DELETE':
                if (isset($data['id'])) {
                    $result = supabaseRequest('DELETE', $table . '?id=eq.' . $data['id']);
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
            // Obtener todos los clientes
            $stmt = $db->query("SELECT * FROM clientes ORDER BY id DESC");
            $clientes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            sendResponse(true, "Clientes cargados", ['clientes' => $clientes]);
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
                // Validar campos requeridos - SOLO nombre y teléfono son requeridos
                $required = ['nombre', 'telefono'];
                foreach ($required as $field) {
                    if (!isset($input[$field]) || $input[$field] === '') {
                        sendResponse(false, "El campo '$field' es requerido");
                    }
                }
                
                $nombre = $input['nombre'];
                $rtnDni = $input['rtnDni'] ?? null; // Ahora es opcional
                $telefono = $input['telefono'];
                $email = $input['email'] ?? null; // Nuevo campo
                $direccion = $input['direccion'] ?? null; // Nuevo campo
                
                // Verificar si el RTN/DNI ya existe (solo si se proporciona)
                if ($rtnDni) {
                    $check = $db->prepare("SELECT id FROM clientes WHERE rtn_dni = ?");
                    $check->execute([$rtnDni]);
                    if ($check->fetch()) {
                        sendResponse(false, "Ya existe un cliente con este RTN/DNI: $rtnDni");
                    }
                }
                
                // Insertar en MySQL con los nuevos campos
                $stmt = $db->prepare("INSERT INTO clientes (nombre, rtn_dni, telefono, email, direccion) VALUES (?, ?, ?, ?, ?)");
                
                if ($stmt->execute([$nombre, $rtnDni, $telefono, $email, $direccion])) {
                    $clienteId = $db->lastInsertId();
                    
                    $messages = ["Cliente agregado correctamente en MySQL"];
                    
                    // Sincronizar con Supabase
                    if ($sync_supabase) {
                        $clienteData = [
                            'nombre' => $nombre,
                            'rtn_dni' => $rtnDni,
                            'telefono' => $telefono,
                            'email' => $email,
                            'direccion' => $direccion,
                            'created_at' => date('c') // Fecha de creación
                        ];
                        
                        if (syncToSupabase('INSERT', 'clientes', $clienteData)) {
                            $messages[] = "Sincronizado correctamente con Supabase";
                        } else {
                            $messages[] = "Error al sincronizar con Supabase (pero se guardó en MySQL)";
                        }
                    }
                    
                    sendResponse(true, implode(". ", $messages), ['id' => $clienteId]);
                } else {
                    $error = $stmt->errorInfo();
                    sendResponse(false, "Error al agregar cliente en MySQL: " . $error[2]);
                }
                break;
                
            case 'eliminar':
                $id = $input['id'] ?? '';
                if (!$id) {
                    sendResponse(false, "ID requerido");
                }
                
                // Verificar que el cliente existe
                $check = $db->prepare("SELECT id, nombre FROM clientes WHERE id = ?");
                $check->execute([$id]);
                $cliente = $check->fetch(PDO::FETCH_ASSOC);
                
                if (!$cliente) {
                    sendResponse(false, "No se encontró el cliente");
                }
                
                // Eliminar de MySQL
                $stmt = $db->prepare("DELETE FROM clientes WHERE id = ?");
                
                if ($stmt->execute([$id])) {
                    $messages = ["Cliente eliminado correctamente de MySQL"];
                    
                    // Sincronizar con Supabase
                    if ($sync_supabase) {
                        if (syncToSupabase('DELETE', 'clientes', ['id' => $id])) {
                            $messages[] = "Eliminado correctamente de Supabase";
                        } else {
                            $messages[] = "Error al eliminar de Supabase (pero se eliminó de MySQL)";
                        }
                    }
                    
                    sendResponse(true, implode(". ", $messages));
                } else {
                    $error = $stmt->errorInfo();
                    sendResponse(false, "Error al eliminar cliente: " . $error[2]);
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