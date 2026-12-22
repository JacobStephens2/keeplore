<?php

// CSRF Protection
function generate_csrf_token() {
  if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['csrf_token'];
}

function csrf_input() {
  $token = generate_csrf_token();
  return '<input type="hidden" name="csrf_token" value="' . h($token) . '">';
}

function validate_csrf_token() {
  if (!isset($_POST['csrf_token']) || !isset($_SESSION['csrf_token'])) {
    return false;
  }
  return hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);
}

// A Sec-Fetch-Site value as a string, or null when it is not a string.
function sec_fetch_site_value($fetchSite): ?string {
  return is_string($fetchSite) ? $fetchSite : null;
}

// Sec-Fetch-Site as the request sent it, or null when it sent none or
// sent a value that is not a string. Browsers set this header; a page
// cannot.
function sec_fetch_site_header(): ?string {
  return sec_fetch_site_value($_SERVER['HTTP_SEC_FETCH_SITE'] ?? null);
}

// A cross-site navigation still carries a Lax session cookie. The Daily
// email, Browse as guest, Logout, Exit guest mode, and a
// cookie-authenticated API write share this refusal. same-site,
// same-origin, and a missing header are not cross-site.
function cross_site_request_refusal(?string $fetchSite, string $cannot): ?array {
  if ($fetchSite === 'cross-site') {
    return [403, ['message' => 'A cross-site request cannot ' . $cannot . '.']];
  }
  return null;
}

function url_for($script_path) {
  // add the leading '/' if not present
  if($script_path[0] != '/') {
    $script_path = "/" . $script_path;
  }
  return WWW_ROOT . $script_path;
}

// Where login sends the browser after an Account logs in. Follow the
// posted return path only when it is a same-origin path: one leading
// slash, no scheme, and not protocol-relative. A scheme has no leading
// slash. Do not decode the value: a decoded %2F would become a second
// slash. $probe is only the host decision (tabs dropped, \ read as /),
// not the path we send. A backslash later in the path stays. A CR, LF,
// or NUL cannot be a Location. Anything else is the dashboard.
function login_return_path($posted): string {
  if (!is_string($posted) || strpbrk($posted, "\r\n\0") !== false) {
    return '/index.php';
  }
  // Host decision only. Not the path we send.
  $probe = str_replace('\\', '/', str_replace("\t", '', $posted));
  $same_origin = $posted !== ''
    && $posted[0] === '/'
    && (!isset($probe[1]) || $probe[1] !== '/');
  return $same_origin ? $posted : '/index.php';
}

function u($string="") {
  return urlencode($string);
}

function raw_u($string="") {
  return rawurlencode($string);
}

function h($string="") {
  return htmlspecialchars($string ?? '');
}

function normalize_item_image_url($value) {
  $url = trim((string) $value);
  if ($url === '' || strlen($url) > 1024 || !preg_match('#^https://[^\s]+$#i', $url)) {
    return '';
  }
  return $url;
}

// An item's publication year as stored: blank is null.
function normalize_item_year($year) {
  if ($year === null) {
    return null;
  }
  $trimmed = trim((string) $year);
  return $trimmed === '' ? null : $trimmed;
}

require_once __DIR__ . '/bgg_link.php';

function error_404() {
  header($_SERVER["SERVER_PROTOCOL"] . " 404 Not Found");
  exit();
}

function error_500() {
  header($_SERVER["SERVER_PROTOCOL"] . " 500 Internal Server Error");
  exit();
}

function redirect_to($location) {
  header("Location: " . $location);
  exit;
}

function is_post_request() {
  return $_SERVER['REQUEST_METHOD'] == 'POST';
}

function is_get_request() {
  return $_SERVER['REQUEST_METHOD'] == 'GET';
}

// Display-mode preference (system / light / dark).
// The stored value lives in the browser (localStorage `keeplore-theme`);
// This module owns the value vocabulary: header.php renders it into the
// #theme-switcher select, and theme.js reads the allowed values back out of
// that DOM (the cross-language seam), so the list exists in exactly one place.
function theme_default() {
  return 'system';
}

function theme_options() {
  return ['system' => 'System', 'light' => 'Light', 'dark' => 'Dark'];
}

function theme_sanitize($value) {
  return (is_string($value) && array_key_exists($value, theme_options()))
    ? $value
    : theme_default();
}

function display_errors($errors=array()) {
  $output = '';
  if(!empty($errors)) {
    $output .= "<div class=\"errors\">";
    $output .= "Please fix the following errors:<ul style='margin: 0; padding: 0; '>";
    foreach($errors as $error) {
      $output .= "<li>" . h($error) . "</li>";
    }
    $output .= "</ul>";
    $output .= "</div>";
  }
  return $output;
}

function get_and_clear_session_message() {
  if(isset($_SESSION['message']) && $_SESSION['message'] != '') {
    $msg = $_SESSION['message'];
    unset($_SESSION['message']);
    return $msg;
  }
}

function display_session_message() {
  $msg = get_and_clear_session_message();
  if (is_blank($msg)) {
    return '';
  }
  return '<div id="flash-toast" class="toast toast-success" role="status" aria-live="polite">'
    . h($msg)
    . '</div>'
    . '<script>(function(){var t=document.getElementById("flash-toast");if(!t)return;'
    . 'requestAnimationFrame(function(){t.classList.add("is-visible");});'
    . 'setTimeout(function(){t.classList.remove("is-visible");setTimeout(function(){t.remove();},250);},4500);'
    . 't.addEventListener("click",function(){t.classList.remove("is-visible");setTimeout(function(){t.remove();},250);});'
    . '})();</script>';
}

?>
