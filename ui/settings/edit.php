<?php

require_once('../../private/initialize.php');
global $db;

require_login();
require_once(PRIVATE_PATH . '/classes/SettingsPage.php');

$page_title = 'Edit User Settings';
$settings = (new SettingsPage($db, (int) $_SESSION['user_id'], accounts()))->page(is_post_request() ? $_POST : null);
$profile = $settings['profile'];
$preferences = $settings['preferences'];
$bgg_import = $settings['import'];

?>

<?php include(SHARED_PATH . '/header.php'); ?>

<main>
  <header class="page-header">
    <p class="section-label">Account</p>
    <h1><?php echo h($page_title); ?></h1>
    <p class="page-lede">Profile, intervals, email, and notification preferences.</p>
  </header>

  <?php
    if ($settings['profile_errors'] !== []) {
      echo display_errors($settings['profile_errors']);
    } elseif ($settings['profile_message'] !== null) {
      echo '<p id="message">' . h($settings['profile_message']) . '</p>';
    }
    if ($settings['reviewer_error'] !== null) {
      echo '<p class="errors">' . h($settings['reviewer_error']) . '</p>';
    } elseif ($settings['reviewer_message'] !== null) {
      echo '<p id="bgg_message">' . h($settings['reviewer_message']) . '</p>';
    }
    if ($settings['type_error'] !== null) {
      echo '<p class="errors">' . h($settings['type_error']) . '</p>';
    } elseif ($settings['type_message'] !== null) {
      echo '<p id="bgg_default_type_message">' . h($settings['type_message']) . '</p>';
    }
  ?>

  <form class="surface-panel form-layout" method='POST'>
    <?php echo csrf_input(); ?>
    <div class="form-field">
      <label for="first_name">First Name</label>
      <input
        type="text"
        name="first_name"
        id="first_name"
        value="<?php echo h($profile['first_name']); ?>"
        required minlength="2" maxlength="255"
      >
    </div>

    <div class="form-field">
      <label for="last_name">Last Name</label>
      <input
        type="text"
        name="last_name"
        id="last_name"
        value="<?php echo h($profile['last_name']); ?>"
        required minlength="2" maxlength="255"
      >
    </div>

    <div class="form-field">
      <label for="email">Email</label>
      <input
        type="email"
        name="email"
        id="email"
        value="<?php echo h($profile['email']); ?>"
        required maxlength="255"
      >
    </div>

    <div class="form-field">
      <label for="username">Username</label>
      <input
        type="text"
        name="username"
        id="username"
        value="<?php echo h($profile['username']); ?>"
        required minlength="8" maxlength="255"
      >
    </div>

    <div class="form-field">
      <label for="default_use_interval">Default Use Interval</label>
      <input
        type="number"
        step="0.1"
        name="default_use_interval"
        id="default_use_interval"
        value="<?php echo h($preferences['default_use_interval']); ?>"
        required min="1"
      >
    </div>

    <div class="form-field">
      <label for="default_snooze_days">Snooze length (days)</label>
      <input
        type="number"
        step="1"
        name="default_snooze_days"
        id="default_snooze_days"
        value="<?php echo h($preferences['default_snooze_days']); ?>"
        required min="1" max="365"
      >
    </div>

    <div class="form-field">
      <label for="default_setting">Default Setting</label>
      <input
        type="text"
        name="default_setting"
        id="default_setting"
        value="<?php echo h($preferences['default_setting']); ?>"
      >
    </div>

    <div class="form-field form-field-check">
      <label for="daily_email">
        <input
          type="checkbox"
          name="daily_email"
          id="daily_email"
          value="1"
          <?php if ($preferences['daily_email']) echo 'checked'; ?>
        >
        Receive daily use-by email
      </label>
    </div>

    <div class="form-field">
      <label for="daily_email_hour">Preferred email time (Eastern Time)</label>
      <select name="daily_email_hour" id="daily_email_hour">
        <?php
          for ($h = 0; $h <= 23; $h++) {
            $label = ($h === 0) ? '12:00 AM (midnight)' :
                     (($h < 12) ? $h . ':00 AM' :
                     (($h === 12) ? '12:00 PM (noon)' :
                     ($h - 12) . ':00 PM'));
            $selected = ((int)$preferences['daily_email_hour'] === $h) ? 'selected' : '';
            echo "<option value=\"$h\" $selected>$label</option>";
          }
        ?>
      </select>
    </div>

    <h2 class="form-field-span">BoardGameGeek</h2>
    <p class="form-field-span" id="bgg_username_help">The BoardGameGeek user whose ratings and comments you follow on your items: your own account or someone else's. Items and Search BGG show a column for them, and Edit Item can request or enter their rating. Leave blank for none.</p>

    <div class="form-field">
      <label for="bgg_username">BoardGameGeek reviewer</label>
      <input
        type="text"
        name="bgg_username"
        id="bgg_username"
        value="<?php echo h($settings['reviewer_input']); ?>"
        maxlength="64"
        autocomplete="off"
        aria-describedby="bgg_username_help"
      >
    </div>

    <div class="form-field">
      <label for="bgg_default_type_id">Type for BoardGameGeek items</label>
      <select name="bgg_default_type_id" id="bgg_default_type_id" aria-describedby="bgg_default_type_help">
        <option value="">Keep Create Item's type</option>
        <?php foreach ($settings['types'] as $type) { ?>
          <option value="<?php echo $type['id']; ?>"<?php if ($settings['selected_type_id'] === $type['id']) echo ' selected'; ?>><?php echo h($type['name']); ?></option>
        <?php } ?>
      </select>
    </div>
    <p class="form-field-span" id="bgg_default_type_help">When you use a BoardGameGeek match on Create Item, the item gets this type unless you already picked one, such as table game.</p>

    <h2 class="form-field-span">App notifications</h2>
    <p class="form-field-span">These settings control notifications from the Keeplore Android app.</p>

    <div class="form-field form-field-check">
      <label for="native_notify_enabled">
        <input
          type="checkbox"
          name="native_notify_enabled"
          id="native_notify_enabled"
          value="1"
          <?php if ($preferences['native_notify_enabled']) echo 'checked'; ?>
        >
        Enable app notifications
      </label>
    </div>

    <div class="form-field">
      <label for="native_notify_hour">Notification time (your device's local time)</label>
      <select name="native_notify_hour" id="native_notify_hour">
        <?php
          for ($h = 0; $h <= 23; $h++) {
            $label = ($h === 0) ? '12:00 AM (midnight)' :
                     (($h < 12) ? $h . ':00 AM' :
                     (($h === 12) ? '12:00 PM (noon)' :
                     ($h - 12) . ':00 PM'));
            $selected = ((int)$preferences['native_notify_hour'] === $h) ? 'selected' : '';
            echo "<option value=\"$h\" $selected>$label</option>";
          }
        ?>
      </select>
    </div>

    <div class="form-field">
      <label for="native_notify_lead_days">Days before due to notify me (0 to skip the early heads-up)</label>
      <input
        type="number"
        name="native_notify_lead_days"
        id="native_notify_lead_days"
        value="<?php echo h($preferences['native_notify_lead_days']); ?>"
        min="0" max="14" step="1"
      >
    </div>

    <div class="form-field form-field-check">
      <label for="native_notify_past_due">
        <input
          type="checkbox"
          name="native_notify_past_due"
          id="native_notify_past_due"
          value="1"
          <?php if ($preferences['native_notify_past_due']) echo 'checked'; ?>
        >
        Remind me about overdue items
      </label>
    </div>

    <div class="form-field-span">
      <input type="submit" value="Update Settings">
    </div>
  </form>

  <section class="surface-panel" id="bgg_import" aria-labelledby="bgg_import_heading">
    <h2 id="bgg_import_heading">BoardGameGeek import</h2>
    <p>Import every rating and comment your reviewer left on items that link to BoardGameGeek. It runs in the background, a few minutes for a large collection, and you can leave this page. Your hand entries stay.</p>
    <p id="bgg_import_status" role="status" aria-live="polite"
      data-status-url="<?php echo url_for('/settings/bgg-import-status.php'); ?>"
      data-active="<?php echo $bgg_import['active'] ? '1' : '0'; ?>"><?php echo h($bgg_import['text']); ?></p>
    <form method="post" action="<?php echo url_for('/settings/bgg-import.php'); ?>">
      <?php echo csrf_input(); ?>
      <button type="submit" id="bgg_import_start"<?php if (!$bgg_import['can_queue']) echo ' disabled'; ?>>
        <?php echo h($bgg_import['button_label']); ?>
      </button>
    </form>
  </section>
  <script src="<?php echo url_for('/settings/bgg-import.js'); ?>?v=2"></script>

  <a href="<?php echo url_for('/reset-password/index.php'); ?>">
    <p>Reset password</p>
  </a>

  <a href="<?php echo url_for('/settings/agent-keys.php'); ?>">
    <p>Agent API keys</p>
  </a>


</main>

<?php include(SHARED_PATH . '/footer.php'); ?>
