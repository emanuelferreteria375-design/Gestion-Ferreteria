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

// Función para calcular resumen de gastos
function calcularResumen($db) {
    $resumen = [
        'mensual' => 0,
        'mesAnterior' => 0,
        'anual' => 0,
        'promedio' => 0
    ];
    
    try {
        // Gastos del mes actual
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(monto), 0) as total 
            FROM gastos 
            WHERE YEAR(fecha) = YEAR(CURDATE()) 
            AND MONTH(fecha) = MONTH(CURDATE())
        ");
        $stmt->execute();
        $resumen['mensual'] = floatval($stmt->fetch(PDO::FETCH_ASSOC)['total']);
        
        // Gastos del mes anterior
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(monto), 0) as total 
            FROM gastos 
            WHERE YEAR(fecha) = YEAR(CURDATE() - INTERVAL 1 MONTH) 
            AND MONTH(fecha) = MONTH(CURDATE() - INTERVAL 1 MONTH)
        ");
        $stmt->execute();
        $resumen['mesAnterior'] = floatval($stmt->fetch(PDO::FETCH_ASSOC)['total']);
        
        // Gastos del año actual
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(monto), 0) as total 
            FROM gastos 
            WHERE YEAR(fecha) = YEAR(CURDATE())
        ");
        $stmt->execute();
        $resumen['anual'] = floatval($stmt->fetch(PDO::FETCH_ASSOC)['total']);
        
        // Promedio mensual (del año actual)
        $stmt = $db->prepare("
            SELECT COALESCE(AVG(monto_mensual), 0) as promedio 
            FROM (
                SELECT MONTH(fecha) as mes, SUM(monto) as monto_mensual 
                FROM gastos 
                WHERE YEAR(fecha) = YEAR(CURDATE()) 
                GROUP BY MONTH(fecha)
            ) as meses
        ");
        $stmt->execute();
        $resumen['promedio'] = floatval($stmt->fetch(PDO::FETCH_ASSOC)['promedio']);
        
    } catch (Exception $e) {
        error_log("Error calculando resumen: " . $e->getMessage());
    }
    
    return $resumen;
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
                    
                    if ($tipo == 'search' && $valor) {
                        $whereConditions[] = "(descripcion LIKE ? OR tipo LIKE ?)";
                        $params[] = "%$valor%";
                        $params[] = "%$valor%";
                    } elseif ($tipo == 'category' && $valor) {
                        $whereConditions[] = "tipo = ?";
                        $params[] = $valor;
                    }
                }
            }
            
            // Construir consulta
            $sql = "SELECT * FROM gastos";
            if (!empty($whereConditions)) {
                $sql .= " WHERE " . implode(" AND ", $whereConditions);
            }
            $sql .= " ORDER BY fecha DESC, id DESC";
            
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $gastos = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Calcular resumen
            $resumen = calcularResumen($db);
            
            sendResponse(true, "Gastos cargados", [
                'gastos' => $gastos,
                'resumen' => $resumen
            ]);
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
            case 'registrar':
                // Validar campos requeridos
                $required = ['tipo', 'monto', 'fecha'];
                foreach ($required as $field) {
                    if (!isset($input[$field]) || $input[$field] === '') {
                        sendResponse(false, "El campo '$field' es requerido");
                    }
                }
                
                $tipo = $input['tipo'];
                $monto = floatval($input['monto']);
                $fecha = $input['fecha'];
                $descripcion = $input['descripcion'] ?? '';
                
                // Validar monto positivo
                if ($monto <= 0) {
                    sendResponse(false, "El monto debe ser mayor a cero");
                }
                
                // Insertar en MySQL
                $stmt = $db->prepare("INSERT INTO gastos (tipo, monto, fecha, descripcion) VALUES (?, ?, ?, ?)");
                
                if ($stmt->execute([$tipo, $monto, $fecha, $descripcion])) {
                    $gastoId = $db->lastInsertId();
                    
                    $messages = ["Gasto registrado correctamente en MySQL"];
                    
                    // Sincronizar con Supabase
                    if ($sync_supabase) {
                        $gastoData = [
                            'tipo' => $tipo,
                            'monto' => $monto,
                            'fecha' => $fecha,
                            'descripcion' => $descripcion,
                            'created_at' => date('c')
                        ];
                        
                        if (syncToSupabase('INSERT', 'gastos', $gastoData)) {
                            $messages[] = "Sincronizado correctamente con Supabase";
                        } else {
                            $messages[] = "Error al sincronizar con Supabase (pero se guardó en MySQL)";
                        }
                    }
                    
                    sendResponse(true, implode(". ", $messages), ['id' => $gastoId]);
                } else {
                    $error = $stmt->errorInfo();
                    sendResponse(false, "Error al registrar gasto en MySQL: " . $error[2]);
                }
                break;
                
            case 'eliminar':
                $id = $input['id'] ?? '';
                if (!$id) {
                    sendResponse(false, "ID requerido");
                }
                
                // Verificar que el gasto existe
                $check = $db->prepare("SELECT id, descripcion FROM gastos WHERE id = ?");
                $check->execute([$id]);
                $gasto = $check->fetch(PDO::FETCH_ASSOC);
                
                if (!$gasto) {
                    sendResponse(false, "No se encontró el gasto");
                }
                
                // Eliminar de MySQL
                $stmt = $db->prepare("DELETE FROM gastos WHERE id = ?");
                
                if ($stmt->execute([$id])) {
                    $messages = ["Gasto eliminado correctamente de MySQL"];
                    
                    // Sincronizar con Supabase
                    if ($sync_supabase) {
                        if (syncToSupabase('DELETE', 'gastos', ['id' => $id])) {
                            $messages[] = "Eliminado correctamente de Supabase";
                        } else {
                            $messages[] = "Error al eliminar de Supabase (pero se eliminó de MySQL)";
                        }
                    }
                    
                    sendResponse(true, implode(". ", $messages));
                } else {
                    $error = $stmt->errorInfo();
                    sendResponse(false, "Error al eliminar gasto: " . $error[2]);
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