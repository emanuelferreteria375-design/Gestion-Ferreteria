<?php
require_once 'config.php'; // Incluye la configuración y las funciones

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Método no permitido.');
}

// 1. Recolección de Datos
$email = filter_var(trim($_POST['login-email'] ?? ''), FILTER_SANITIZE_EMAIL);
$password = $_POST['login-password'] ?? '';

if (empty($email) || empty($password)) {
    respond(false, 'Por favor, ingresa tu correo y contraseña.');
}

// 2. Búsqueda en MySQL (XAMPP)
try {
    $stmt = $pdo->prepare("SELECT id, nombre_completo, password_hash FROM usuarios WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {
        // Credenciales correctas
        
        // 3. Inicio de Sesión (Sesión PHP)
        session_start();
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_name'] = $user['nombre_completo'];
        $_SESSION['is_logged_in'] = true;
        
        // 4. Respuesta Exitosa
        respond(true, 'Inicio de sesión exitoso.', 'dashboard.html');
        
    } else {
        // Credenciales incorrectas o usuario no encontrado
        respond(false, 'Credenciales incorrectas. Verifica tu correo y contraseña.');
    }

} catch (PDOException $e) {
    error_log("Login MySQL Error: " . $e->getMessage());
    respond(false, 'Error de servidor al intentar iniciar sesión.');
}

// NOTA IMPORTANTE: Para una solución de login completa con Supabase,
// se debería usar la API de Auth de Supabase (signInWithPassword).
// En este caso, solo se usó MySQL para la validación por simplicidad
// en el contexto de un proyecto final de XAMPP.
?>