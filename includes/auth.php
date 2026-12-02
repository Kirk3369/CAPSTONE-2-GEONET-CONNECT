<?php
require_once __DIR__ . '/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$mockContext=$_SERVER['HTTP_X_GEONET_MOCK']??($_POST['_geonet_mock_context']??null);
if($mockContext!==null && (!is_string($mockContext)||!geonet_system_mock_enabled()||!hash_equals($_SESSION['system_mock']['nonce']??'',$mockContext))){
    http_response_code(409);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    echo json_encode(['ok'=>false,'error'=>'This mock environment has ended. Refresh before continuing.']);exit;
}

function geonet_home($role)
{
    if ($role === "technician") {
        return "technician.php";
    }
    if ($role === "subscriber") {
        return "subscriber.php";
    }
    return "dashboard.php";
}

function geonet_require_login($allowedRoles = null)
{
    if (!isset($_SESSION["logged_in"])) {
        header("Location: index.php");
        exit();
    }

    $role = $_SESSION["role"] ?? "admin";

    if ($allowedRoles !== null) {
        $allowed = (array) $allowedRoles;
        if (!in_array($role, $allowed, true)) {
            header("Location: " . geonet_home($role));
            exit();
        }
    }
}
