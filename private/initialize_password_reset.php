<?php

$page_self_contained = true;
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/initialize.php';

if (is_post_request()) {
  // No-referrer can make a form send Origin: null. Check Fetch Metadata and
  // any concrete Origin the browser sends, in addition to the session token.
  $origin = $_SERVER['HTTP_ORIGIN'] ?? 'null';
  $secure = COOKIE_SECURE || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  $request_origin = ($secure ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
  if (!in_array(sec_fetch_site_header(), [null, 'same-origin'], true)
      || ($origin !== 'null' && strcasecmp($origin, $request_origin) !== 0)) {
    http_response_code(403);
    exit('Password reset forms must be submitted from Keeplore.');
  }
}
