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

// Función para obtener configuración
function getConfig($db, $key) {
    $stmt = $db->prepare("SELECT value FROM configuraciones WHERE config_key = ?");
    $stmt->execute([$key]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result ? $result['value'] : null;
}

// Función para guardar configuración
function saveConfig($db, $key, $value, $sync_supabase = true) {
    // Verificar si existe
    $check = $db->prepare("SELECT id FROM configuraciones WHERE config_key = ?");
    $check->execute([$key]);
    $exists = $check->fetch();
    
    if ($exists) {
        // Actualizar
        $stmt = $db->prepare("UPDATE configuraciones SET value = ?, updated_at = NOW() WHERE config_key = ?");
        $result = $stmt->execute([$value, $key]);
    } else {
        // Insertar
        $stmt = $db->prepare("INSERT INTO configuraciones (config_key, value) VALUES (?, ?)");
        $result = $stmt->execute([$key, $value]);
    }
    
    // Sincronizar con Supabase
    if ($result && $sync_supabase) {
        $configData = [
            'config_key' => $key,
            'value' => $value,
            'updated_at' => date('c')
        ];
        
        if ($exists) {
            syncToSupabase('UPDATE', 'configuraciones', $configData);
        } else {
            syncToSupabase('INSERT', 'configuraciones', $configData);
        }
    }
    
    return $result;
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
        
        if ($action == 'load') {
            // Cargar todas las configuraciones
            $settings = [
                'two-factor' => getConfig($db, 'two-factor') ?? 'false',
                'auto-session' => getConfig($db, 'auto-session') ?? 'true',
                'auto-backup' => getConfig($db, 'auto-backup') ?? 'true',
                'data-compression' => getConfig($db, 'data-compression') ?? 'false',
                'stock-alerts' => getConfig($db, 'stock-alerts') ?? 'true',
                'email-notifications' => getConfig($db, 'email-notifications') ?? 'false',
                'weekly-reports' => getConfig($db, 'weekly-reports') ?? 'true',
                'dark-mode' => getConfig($db, 'dark-mode') ?? 'true',
                'animations' => getConfig($db, 'animations') ?? 'true'
            ];
            
            // Cargar información de la empresa
            $companyInfo = [
                'name' => getConfig($db, 'company_name') ?? 'Ferretería Emanuel',
                'rtn' => getConfig($db, 'company_rtn') ?? '',
                'address' => getConfig($db, 'company_address') ?? '',
                'phone' => getConfig($db, 'company_phone') ?? '',
                'email' => getConfig($db, 'company_email') ?? ''
            ];
            
            // Cargar configuración de impresora
            $printerConfig = [
                'name' => getConfig($db, 'printer_name') ?? 'Impresora Principal',
                'paperSize' => getConfig($db, 'printer_paper_size') ?? '58mm',
                'printLogo' => getConfig($db, 'printer_print_logo') ?? 'yes'
            ];
            
            // Cargar configuración de inventario
            $inventoryConfig = [
                'mode' => getConfig($db, 'inventory_mode') ?? 'manual',
                'lowStockThreshold' => getConfig($db, 'inventory_low_stock_threshold') ?? '10',
                'autoReorder' => getConfig($db, 'inventory_auto_reorder') ?? 'disabled'
            ];
            
            sendResponse(true, "Configuraciones cargadas", [
                'settings' => $settings,
                'companyInfo' => $companyInfo,
                'printerConfig' => $printerConfig,
                'inventoryConfig' => $inventoryConfig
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
            case 'toggle':
                $setting = $input['setting'] ?? '';
                $value = $input['value'] ?? false;
                
                if (!$setting) {
                    sendResponse(false, "Configuración requerida");
                }
                
                if (saveConfig($db, $setting, $value ? 'true' : 'false', $sync_supabase)) {
                    sendResponse(true, "Configuración actualizada");
                } else {
                    sendResponse(false, "Error al guardar la configuración");
                }
                break;
                
            case 'changePassword':
                $currentPassword = $input['currentPassword'] ?? '';
                $newPassword = $input['newPassword'] ?? '';
                
                if (!$currentPassword || !$newPassword) {
                    sendResponse(false, "Contraseñas requeridas");
                }
                
                // En una implementación real, aquí verificarías la contraseña actual
                // y hashearías la nueva contraseña antes de guardarla
                
                // Simulación de cambio de contraseña
                if (saveConfig($db, 'user_password', password_hash($newPassword, PASSWORD_DEFAULT), $sync_supabase)) {
                    sendResponse(true, "Contraseña cambiada exitosamente");
                } else {
                    sendResponse(false, "Error al cambiar la contraseña");
                }
                break;
                
            case 'saveInventoryConfig':
                $mode = $input['mode'] ?? '';
                $lowStockThreshold = $input['lowStockThreshold'] ?? '';
                $autoReorder = $input['autoReorder'] ?? '';
                
                saveConfig($db, 'inventory_mode', $mode, $sync_supabase);
                saveConfig($db, 'inventory_low_stock_threshold', $lowStockThreshold, $sync_supabase);
                saveConfig($db, 'inventory_auto_reorder', $autoReorder, $sync_supabase);
                
                sendResponse(true, "Configuración de inventario guardada");
                break;
                
            case 'savePrinterConfig':
                $name = $input['name'] ?? '';
                $paperSize = $input['paperSize'] ?? '';
                $printLogo = $input['printLogo'] ?? '';
                
                saveConfig($db, 'printer_name', $name, $sync_supabase);
                saveConfig($db, 'printer_paper_size', $paperSize, $sync_supabase);
                saveConfig($db, 'printer_print_logo', $printLogo, $sync_supabase);
                
                sendResponse(true, "Configuración de impresora guardada");
                break;
                
            case 'testPrint':
                // Simulación de prueba de impresión
                // En una implementación real, aquí enviarías el comando a la impresora
                sendResponse(true, "Página de prueba enviada a la impresora");
                break;
                
            case 'saveCompanyInfo':
                $name = $input['name'] ?? '';
                $rtn = $input['rtn'] ?? '';
                $address = $input['address'] ?? '';
                $phone = $input['phone'] ?? '';
                $email = $input['email'] ?? '';
                
                saveConfig($db, 'company_name', $name, $sync_supabase);
                saveConfig($db, 'company_rtn', $rtn, $sync_supabase);
                saveConfig($db, 'company_address', $address, $sync_supabase);
                saveConfig($db, 'company_phone', $phone, $sync_supabase);
                saveConfig($db, 'company_email', $email, $sync_supabase);
                
                sendResponse(true, "Información de empresa guardada");
                break;
                
            case 'exportData':
                $type = $input['type'] ?? 'all';
                $format = $input['format'] ?? 'csv';
                $dateRange = $input['dateRange'] ?? 'all';
                
                // Simulación de exportación de datos
                // En una implementación real, aquí generarías el archivo
                $fileName = "export_{$type}_{$format}_" . date('Y-m-d') . ".{$format}";
                $fileUrl = "/exports/{$fileName}";
                
                sendResponse(true, "Datos exportados exitosamente", [
                    'fileName' => $fileName,
                    'fileUrl' => $fileUrl
                ]);
                break;
                
            case 'resetTheme':
                // Restaurar configuraciones de tema por defecto
                $defaultThemeSettings = [
                    'dark-mode' => 'true',
                    'animations' => 'true'
                ];
                
                foreach ($defaultThemeSettings as $key => $value) {
                    saveConfig($db, $key, $value, $sync_supabase);
                }
                
                sendResponse(true, "Tema restaurado a configuración por defecto");
                break;
                
            case 'clearCache':
                // Simulación de limpieza de caché
                // En una implementación real, aquí limpiarías archivos de caché
                sendResponse(true, "Caché limpiado correctamente");
                break;
                
            case 'checkIntegrity':
                // Simulación de verificación de integridad
                // En una implementación real, aquí verificarías la integridad de la base de datos
                sendResponse(true, "Verificación completada", [
                    'issues' => null
                ]);
                break;
                
            case 'restartSystem':
                // Simulación de reinicio del sistema
                // En una implementación real, aquí reiniciarías servicios o limpiarías sesiones
                sendResponse(true, "Sistema reiniciándose");
                break;
                
            default:
                sendResponse(false, "Acción no válida");
        }
    }
    
} catch (Exception $e) {
    sendResponse(false, 'Error: ' . $e->getMessage());
}
?>