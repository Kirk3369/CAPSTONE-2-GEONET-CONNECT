<?php

require_once __DIR__.'/includes/auth.php';
if(geonet_system_mock_enabled()) geonet_stop_system_mock();

session_unset();

session_destroy();

header("Location: index.php");

exit();

?>
