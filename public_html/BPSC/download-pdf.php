<?php
if (!defined('BPSC_ROOT')) define('BPSC_ROOT', is_dir(dirname(__DIR__, 2) . '/bpsc') ? dirname(__DIR__, 2) . '/bpsc' : __DIR__);
/**
 * Infinity Learning - BPSC TRE 4.0 Portal
 * Documentation (.pdf) Download Handler
 */
$filePath = BPSC_ROOT . '/BPSC_TRE_PORTAL_DOCUMENTATION.pdf';

if (!file_exists($filePath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Documentation PDF file not found on server.";
    exit;
}

$fileName = 'BPSC_TRE_PORTAL_DOCUMENTATION.pdf';
$fileSize = filesize($filePath);

header('Content-Description: File Transfer');
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $fileName . '"');
header('Content-Transfer-Encoding: binary');
header('Expires: 0');
header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
header('Pragma: public');
header('Content-Length: ' . $fileSize);

if (ob_get_level()) {
    ob_end_clean();
}
readfile($filePath);
exit;

