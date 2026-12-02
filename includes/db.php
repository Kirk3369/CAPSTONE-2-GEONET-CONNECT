<?php
require_once __DIR__ . "/system-mock.php";

function geonet_db_config()
{
    static $config = null;
    if ($config === null) {
        $config = require dirname(__DIR__) . "/config/database.php";
    }
    return $config;
}

function geonet_database_connection($database)
{
    static $connections=[];
    $cfg=geonet_db_config();
    if (isset($connections[$database])) return $connections[$database];
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
    if (!empty($cfg['ssl_ca'])) {$options[PDO::MYSQL_ATTR_SSL_CA]=$cfg['ssl_ca'];$options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]=true;}
    $dsn=sprintf('mysql:host=%s;port=%s;charset=%s;dbname=%s',$cfg['host'],$cfg['port'],$cfg['charset'],$database);
    $pdo=new PDO($dsn,$cfg['user'],$cfg['pass'],$options);
    if (preg_match('/^geonet_mock_[a-f0-9]{24}$/D',$database)) $pdo->exec("SET time_zone = '+08:00'");
    return $connections[$database]=$pdo;
}

function geonet_live_pdo()
{
    return geonet_database_connection(geonet_db_config()['name']);
}

function geonet_pdo($withDatabase = true)
{
    if ($withDatabase) return geonet_database_connection(geonet_system_mock_enabled() ? $_SESSION['system_mock']['database'] : geonet_db_config()['name']);
    static $server=null;
    if ($server instanceof PDO) return $server;
    $cfg=geonet_db_config();$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
    if (!empty($cfg['ssl_ca'])) {$options[PDO::MYSQL_ATTR_SSL_CA]=$cfg['ssl_ca'];$options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]=true;}
    return $server=new PDO(sprintf('mysql:host=%s;port=%s;charset=%s',$cfg['host'],$cfg['port'],$cfg['charset']),$cfg['user'],$cfg['pass'],$options);
}

function geonet_db_ready()
{
    try {
        $pdo = geonet_pdo(true);
        $pdo->query("SELECT 1 FROM users LIMIT 1");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function geonet_run_sql_file(PDO $pdo, $path)
{
    if (!is_readable($path)) {
        throw new RuntimeException("SQL file not found: " . $path);
    }

    $sql = file_get_contents($path);
    $sql = preg_replace("/--.*$/m", "", $sql);
    $chunks = array_filter(array_map("trim", explode(";", $sql)));

    foreach ($chunks as $statement) {
        if ($statement !== "") {
            $pdo->exec($statement);
        }
    }
}
