<?php
/**
 * Serves existing files unchanged and answers 404 for every other request.
 *
 * WordPress permalinks only rewrite a request to index.php when it is not an
 * existing file or directory. See WP_Rewrite::mod_rewrite_rules() in
 * WordPress 6.8.3 (RewriteCond %{REQUEST_FILENAME} !-f / !-d). PHP's built-in
 * server has no .htaccess, so returning false here is that same choice:
 * let the server send the file as static content, with no login check.
 */

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($requestPath) || $requestPath === '') {
	$requestPath = '/';
}

$documentRoot = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/');
$fullPath = $documentRoot . rawurldecode($requestPath);

if (is_file($fullPath)) {
	return false;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'not found';
