<?php
require_once __DIR__ . '/../../private/initialize_password_reset.php';
require_once PRIVATE_PATH . '/login_form.php';

$errors = is_post_request() ? submit_login_form($_POST, $db, $logger) : [];

?>

<?php $page_title = 'Log in'; ?>
<?php include(SHARED_PATH . '/header.php'); ?>
  
    <main class="auth-main">
      <section class="auth-layout auth-layout-compact">
        <div class="auth-intro">
          <div class="auth-copy">
            <p class="section-label">Account Access</p>
            <h1>Log in</h1>
            <p>
              Sign in to continue with password reset and account recovery tools.
            </p>
          </div>

          <div class="auth-actions">
            <a class="secondary-link" href="<?php echo url_for('/register.php'); ?>">Create an account</a>
          </div>
        </div>

        <div class="auth-panel">
          <?php echo display_errors($errors); ?>

          <form action="login.php" method="post" class="auth-form">
            <?php echo csrf_input(); ?>
            <label for="username">Username or email</label>
            <input class="input-box" type="text" name="username" id="username" value="" required/>

            <label for="password">Password</label>
            <input class="input-box" type="password" name="password" id="password" value="" required/>

            <input class="submit auth-submit" type="submit" name="submit" value="Log in" />
          </form>

          <a class="auth-text-link" href="<?php echo url_for('/reset-password/index.php'); ?>">Reset password</a>
        </div>
      </section>
    </main>

<?php include(SHARED_PATH . '/footer.php'); ?>
