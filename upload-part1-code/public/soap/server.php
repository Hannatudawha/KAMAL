<?php
declare(strict_types=1);

/**
 * SOAP endpoint:  POST /soap/server.php   (SOAP 1.1 envelope)
 * Contract:       GET  /soap/server.php?wsdl
 */
require dirname(__DIR__, 2) . '/app/bootstrap.php';
require APP_ROOT . '/soap/PickupStatusService.php';

ini_set('soap.wsdl_cache_enabled', '0');
$wsdlFile = APP_ROOT . '/soap/pickup-status.wsdl';

if (isset($_GET['wsdl']) || isset($_GET['WSDL'])) {
    $scheme = is_https() ? 'https' : 'http';
    $endpoint = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . url('soap/server.php');
    header('Content-Type: text/xml; charset=utf-8');
    echo str_replace('{{ENDPOINT}}', htmlspecialchars($endpoint, ENT_XML1), file_get_contents($wsdlFile));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo "POST a SOAP 1.1 envelope to this endpoint. The contract is at ?wsdl\n";
    exit;
}

$server = new SoapServer($wsdlFile, ['cache_wsdl' => WSDL_CACHE_NONE, 'encoding' => 'UTF-8']);
$server->setObject(new App\Soap\PickupStatusService());
$server->handle();
