<?php

require_once __DIR__ . '/rate_limiter.php';

/** Signs in the Account and redirects on success, or returns errors for the form. */
function submit_login_form(array $post, mysqli $db, AppLogger $logger): array {
  $errors = [];
  $rate_limiter = new RateLimiter($db);
  if (!$rate_limiter->checkAndRecord('login', 5, 900)) {
    $errors[] = 'Too many login attempts. Please try again in 15 minutes.';
  }

  $username = $post['username'] ?? '';
  $password = $post['password'] ?? '';
  if (is_blank($username)) {
    $errors[] = 'Username or email cannot be blank.';
  }
  if (is_blank($password)) {
    $errors[] = 'Password cannot be blank.';
  }
  if ($errors) {
    return $errors;
  }

  $account = accounts()->logIn($username, $password);
  if (!$account) {
    $logger->logAuth('login_failed', ['username' => $username]);
    return ['Log in was unsuccessful.'];
  }

  $logger->logAuth('login_success', ['username' => $username]);
  log_in_user($account, isset($post['remember_me']));
  redirect_to(url_for(login_return_path($post['redirectURL'] ?? null)));
}
