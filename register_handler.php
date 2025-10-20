<?php
require_once 'config.php'; // Incluye la configuración y las funciones

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Método no permitido.');
}

// 1. Recolección y Sanitización de Datos
$name = trim($_POST['register-name'] ?? '');
$email = filter_var(trim($_POST['register-email'] ?? ''), FILTER_SANITIZE_EMAIL);
$password = $_POST['register-password'] ?? '';
$acceptTerms = $_POST['accept-terms'] ?? '';

if (empty($name) || empty($email) || empty($password) || empty($acceptTerms)) {
    respond(false, 'Por favor, completa todos los campos y acepta los términos.');
}

// 2. Hashing de Contraseña
$password_hash = password_hash($password, PASSWORD_DEFAULT);

// 3. Insertar en MySQL (XAMPP)
try {
    global $pdo; // Accede a la conexión PDO global
    $stmt = $pdo->prepare("INSERT INTO usuarios (nombre_completo, email, password_hash) VALUES (?, ?, ?)");
    $stmt->execute([$name, $email, $password_hash]);
} catch (PDOException $e) {
    if ($e->getCode() == '23000') { // Error de clave duplicada (UNIQUE constraint)
        respond(false, 'El correo electrónico ya está registrado en MySQL.');
    }
    error_log("MySQL Error: " . $e->getMessage());
    respond(false, 'Ocurrió un error al registrar en MySQL.');
}

// 4. Insertar en Supabase (REST API)
$supabase_data = [
    'nombre_completo' => $name,
    'email' => $email,
    'password_hash' => $password_hash, 
];

$endpoint = '/rest/v1/' . $supabase_config['table']; // No es necesario el ?select=* aquí, lo añadimos en el body de la petición

$supabase_response = supabase_fetch($endpoint, $supabase_data, 'POST');

// 5. Verificación de Supabase
if ($supabase_response['code'] === 201 && !empty($supabase_response['data'])) {
    // Éxito en ambas plataformas
    respond(true, '¡Registro exitoso! Ya puedes iniciar sesión.', 'login.html'); // Puedes añadir una redirección aquí
} else {
    // --- NUEVA LÓGICA DE DEBUGGING ---
    $supabase_error_message = json_encode($supabase_response['data']);
    
    // Loguea el error completo en el archivo de log de PHP (ej. apache/logs/error.log)
    error_log("Supabase Error: HTTP Code " . $supabase_response['code'] . " | Data: " . $supabase_error_message);
    
    // Responde con el código y el mensaje de error de Supabase para el SweetAlert
    $display_message = "Registro exitoso en MySQL, pero falló en Supabase (Error: " . $supabase_response['code'] . "). Detalles: " . substr($supabase_error_message, 0, 100) . "...";

    respond(false, $display_message);
}
?>