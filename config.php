<?php
// Configuración General
header('Content-Type: application/json');
ini_set('display_errors', 1); // <-- TEMPORALMENTE ACTIVADO PARA DEBUGGING
error_reporting(E_ALL);

// ==========================================================
// 1. CONFIGURACIÓN DE CONEXIONES
// ==========================================================

// Configuración MySQL (XAMPP)
// Por favor, verifica tu contraseña y nombre de DB
$mysql_config = [
    'host' => 'localhost',
    'dbname' => 'ferreteria_emanuel', 
    'username' => 'root',
    'password' => '' 
];

// Configuración Supabase
$supabase_config = [
    // Asegúrate que esta sea la URL base correcta de tu proyecto
    'url' => 'https://skfbspcduszigzslozmv.supabase.co', 
    // Asegúrate que esta sea la CLAVE COMPLETA 'service_role'
    'key' => 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6InNrZmJzcGNkdXN6aWd6c2xvem12Iiwicm9sZSI6InNlcnZpY2Vfcm9sZSIsImlhdCI6MTc2MDY3OTA1NSwiZXhwIjoyMDc2MjU1MDU1fQ.x1CtXR7BOUCrvM03OEmeNBqGvmSJjMJ2k3a_HkztG2U',
    'table' => 'usuarios' // Nombre de la tabla de usuarios en Supabase
];

// ==========================================================
// 2. CONEXIÓN MySQL (PDO)
// ==========================================================

global $pdo; // Hace la conexión globalmente accesible

try {
    $pdo = new PDO(
        "mysql:host={$mysql_config['host']};dbname={$mysql_config['dbname']};charset=utf8mb4",
        $mysql_config['username'],
        $mysql_config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    // Si la conexión falla, se detiene el script y se informa.
    echo json_encode([
        'success' => false,
        'message' => 'Error de conexión a la base de datos MySQL. Revisa tu XAMPP.'
    ]);
    exit();
}

// ==========================================================
// 3. FUNCIÓN DE RESPUESTA Y FETCH DE SUPABASE
// ==========================================================

/**
 * Función para generar una respuesta JSON.
 */
function respond($success, $message, $redirect = null) {
    echo json_encode(['success' => $success, 'message' => $message, 'redirect' => $redirect]);
    exit();
}

/**
 * Función para interactuar con la API REST de Supabase.
 */
function supabase_fetch($endpoint, $data = [], $method = 'GET') {
    global $supabase_config;
    
    $url = $supabase_config['url'] . $endpoint;
    
    $curl = curl_init();
    
    $headers = [
        'Content-Type: application/json',
        'apikey: ' . $supabase_config['key'],
        'Authorization: Bearer ' . $supabase_config['key']
    ];
    
    if ($method === 'POST') {
        // AÑADE ESTE HEADER CRUCIAL: Asegura que el servidor devuelva el objeto insertado
        $headers[] = 'Prefer: return=representation'; 
    }
    
    curl_setopt($curl, CURLOPT_URL, $url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
    
    if ($method === 'POST' || $method === 'PATCH') {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
    }
    
    $response = curl_exec($curl);
    $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    
    if (curl_errno($curl)) {
        return ['error' => 'cURL error: ' . curl_error($curl), 'code' => 500];
    }
    
    curl_close($curl);
    
    $result = json_decode($response, true);
    
    return [
        'data' => $result, 
        'code' => $http_code
    ];
}

// ==========================================================
// 4. ESTRUCTURA REQUERIDA EN TU BASE DE DATOS (Mismos nombres)
// ==========================================================
// - nombre_completo
// - email
// - password_hash
// ==========================================================
?>